<?php

namespace App\Support;

use App\Models\{Customer, Quotation, User};
use App\Services\R34\CommandContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class SalesOrderBilling
{
    public const DRAFT = 'sales-order-invoice';

    private static function visible(User $actor, Quotation $order): bool
    {
        return TaskPricing::canBill($actor) && SalesCustomerScope::permits($actor, 'invoices', $order->document());
    }

    /** The outlook is a projection. It does not create invoices, journal entries or balances. */
    public static function outlook(User $actor): array
    {
        abort_unless(TaskPricing::canBill($actor), 403);
        $items = [];
        Quotation::where('status','order')->orWhere(fn ($q) => $q->whereNull('status')->where('data->status', 'order'))
            ->orderByDesc('updated_at')->orderBy('id')
            ->chunk(100, function ($records) use ($actor, &$items) {
                $orders = $records->filter(fn ($row) => ($row->data['status'] ?? '') === 'order'
                    && self::visible($actor, $row))->values()->all();
                if (!$orders) return;
                $work = SalesOrderWork::collect($orders);
                $customers = Customer::whereIn('id', array_map(fn ($q) => $q->customer_id, $orders))
                    ->get(['id','data->name as name','data->deletedAt as deleted'])->keyBy('id');
                foreach ($orders as $order) {
                    $customer = $customers->get($order->customer_id);
                    $items[] = self::item($order, $work[$order->id], $customer && !$customer->deleted ? $customer->name : null);
                }
            });
        return $items;
    }

    private static function item(Quotation $order, array $work, ?string $customer): array
    {
        $quote = $order->data;
        $item = array_intersect_key($work, array_flip(['id','number','stage','completed','count','invoice','reason','withoutTasks']))
            + ['kind'=>'order','title'=>$quote['title'] ?? '', 'customer'=>$quote['customer'] ?? '', 'currency'=>'','total'=>null];
        try {
            $currency = QuotationAmounts::currency($quote);
            Money::currency($currency);
            $totals = Money::totals(QuotationAmounts::invoiceLines($quote, $currency), $currency);
            $places = $currency === 'JOD' ? 3 : 2;
            $item['currency'] = $currency;
            $item['total'] = bcdiv((string)$totals['total'], (string)(10 ** $places), $places);
        } catch (HttpExceptionInterface $error) {
            $item['reason'] = 'راجع العملة وقيمة بنود أمر البيع.';
        }
        if ($work['invoice']) return $item;
        if (!$customer || $customer !== $item['customer']) $item['reason'] = 'راجع عميل أمر البيع.';
        if (!SalesOrderWork::managed($quote)) {
            if ($item['reason'] ?? null) $item['stage'] = 'review';
            $item['reason'] ??= 'أمر سابق. تابع فوترته من قائمة الفواتير.';
            return $item;
        }
        if (!empty($item['reason'])) $item['stage'] = 'review';
        if ($item['stage'] === 'ready') {
            ksort($work['versions']);
            $item['reviewKey'] = hash('sha256', json_encode([$order->id, $order->version, $work['version'],
                $work['versions'], $item['currency'], $item['total']], JSON_THROW_ON_ERROR));
        }
        return $item;
    }

    public static function draft(User $actor, string $id, string $key): array
    {
        abort_unless(TaskPricing::canBill($actor), 403);
        return DB::transaction(function () use ($actor, $id, $key) {
            $user = SalesOrderWork::lockedActor($actor);
            abort_unless(TaskPricing::canBill($user), 403);
            $order = Quotation::lockForUpdate()->findOrFail($id);
            abort_unless(self::visible($user, $order), 403);
            abort_unless(SalesOrderWork::managed($order->data), 409, 'تأكد من موافقة العميل على أمر البيع.');
            $work = SalesOrderWork::collect([$order])[$id];
            if ($work['invoice']) return ['created'=>false,'invoice'=>$work['invoice']];
            $customer = Customer::find($order->customer_id)?->data;
            $item = self::item($order, $work, empty($customer['deletedAt']) ? ($customer['name'] ?? null) : null);
            abort_unless(isset($item['reviewKey']) && hash_equals($item['reviewKey'], $key), 409,
                'تغيّرت حالة أمر البيع أو مهامه. حدّث القائمة قبل الفوترة.');
            $tasks = array_column($work['tasks'], 'id');
            abort_if(CustomerPackages::hasTaskInvoices($tasks, true), 409, 'توجد فاتورة سابقة مرتبطة بمهام الأمر.');
            $date = now()->toDateString();
            $invoice = (string)Str::ulid();
            $data = ['number'=>'INV/S-'.$invoice,'source'=>$item['number'],'customer'=>$item['customer'],
                'currency'=>$item['currency'],'status'=>'مسودة',
                'finance21'=>['status'=>'draft','currency'=>$item['currency'],'date'=>$date,'dueDate'=>$date,
                    'lines'=>QuotationAmounts::invoiceLines($order->data, $item['currency']),
                    'partyId'=>(string)$order->customer_id,'sourceId'=>$id,'salesOrderId'=>$id,
                    'sourceLabel'=>$item['number'],'taskIds'=>$tasks,
                    'createdAt'=>now()->toIso8601String(),'createdBy'=>$user->name]];
            $tx = (string)Str::ulid();
            $changes = [CommandContext::run(self::DRAFT, $invoice, fn () => Records::change($user, [
                'resource'=>'invoices','action'=>'create','id'=>$invoice,'data'=>$data], $tx))];
            BusinessRules::afterTransaction($user, $changes, $tx);
            DB::table('app_locks')->where('id','business')->increment('revision');
            return ['created'=>true, 'invoice'=>['id'=>$invoice,'number'=>$data['number'],'status'=>'draft']];
        }, 3);
    }

    /** The signed source and its amounts are not editable in the generic finance editor. */
    public static function guardInvoice(?array $old, array $invoice): void
    {
        $before = $old['finance21'] ?? [];
        $after = $invoice['finance21'];
        $id = $after['salesOrderId'] ?? null;
        if (isset($before['salesOrderId'])) {
            foreach (['salesOrderId','sourceId','sourceLabel','taskIds','partyId','party','currency','number',
                'total','net','tax','opening22','customerPackageId','pricedTaskId'] as $field) {
                abort_if(($before[$field] ?? null) !== ($after[$field] ?? null), 409, 'لا يمكن تعديل بيانات فاتورة أمر البيع.');
            }
            abort_if(($before['lines'] ?? []) != ($after['lines'] ?? []) || ($old['source'] ?? '') !== ($invoice['source'] ?? ''),
                409, 'لا يمكن تعديل بنود أمر البيع.');
        } elseif ($id !== null) {
            abort_unless(!$old && $id === ($after['sourceId'] ?? '') && CommandContext::permits(self::DRAFT, (string)$invoice['id']),
                403, 'أنشئ الفاتورة من المبيعات المتوقعة.');
        } elseif (!empty($after['sourceId'])) {
            $quote = Quotation::find($after['sourceId']);
            abort_if($quote && SalesOrderWork::managed($quote->data), 409,
                'أنشئ فاتورة أمر البيع من المبيعات المتوقعة بعد اكتمال العمل.');
        }
    }
}
