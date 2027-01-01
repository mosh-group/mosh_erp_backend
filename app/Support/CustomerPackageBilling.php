<?php

namespace App\Support;

use App\Models\{Customer, Invoice, Task, User};
use App\Services\R34\{CommandContext, SalesTaskBilling};
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Private commercial terms. The publishing workflow only sees the net funding balance. */
trait CustomerPackageBilling
{
    public const DRAFT_CONTEXT = 'customer-package-invoice-draft';

    private static function priceRules(): array
    {
        return array_fill_keys(['serviceFee', 'adFee'], ['required', 'string', self::AMOUNT_FORMAT]);
    }

    private static function prices(array $package, array $values): array
    {
        abort_unless(self::balance($package), 422, 'تحقق من صافي التمويل وعملة الباقة أولاً.');
        $service = self::decimalAmount($values['serviceFee']);
        $advertising = self::decimalAmount($values['adFee']);
        $total = bcadd($service, $advertising, 2);
        abort_unless(Money::minor($total, $package['currency']) > 0, 422, 'يجب أن يكون إجمالي الباقة أكبر من صفر.');
        abort_if(bccomp($advertising, $package['budget'], 2) < 0, 422, 'سعر التمويل للعميل أقل من صافي التمويل.');

        return ['serviceFee' => $service, 'adFee' => $advertising,
            'customerTotal' => $total, 'adMargin' => bcsub($advertising, $package['budget'], 2)];
    }

    public static function pricing(User $actor, string $id, array $input): array
    {
        abort_unless(self::permissions($actor)['price'], 403);
        $values = Validator::make($input, [
            'requestId' => 'required|string', 'version' => 'required|integer|min:1', ...self::priceRules(),
        ])->validate();
        R19Store::commit($actor, 'customer-packages:price:'.$id, $values, function (string $tx) use ($actor, $id, $values) {
            abort_unless(self::permissions($actor)['price'], 403);
            $package = self::find($id);
            abort_unless(SalesCustomerScope::assigned($actor, $package['customerId']), 404);
            abort_if(self::invoices([$id]), 409, 'ألغِ الفاتورة المرتبطة قبل تغيير سعر الباقة.');
            $prior = $package['pricing'] ?? null;
            $package['pricing'] = self::prices($package, $values);
            R19Store::put(self::PREFIX.$id, $package, (int) $values['version']);
            Audit::record($actor, 'sales', 'customer-packages', $id, 'pricing', $prior, $package['pricing'], $tx);
            return ['id' => $id];
        });

        return self::show($actor, $id);
    }

    /** One active invoice per agreement. A cancelled document remains in the financial history. */
    private static function invoices(array $ids): array
    {
        $linked = [];
        foreach (Invoice::whereIn('data->finance21->customerPackageId', $ids)->get([
            'id', 'data->number as number', 'data->finance21->status as status',
            'data->finance21->customerPackageId as packageId',
        ]) as $invoice) {
            if ($invoice->status === 'cancelled') continue;
            $linked[$invoice->packageId] = ['id' => (string) $invoice->id, 'number' => $invoice->number, 'status' => $invoice->status];
        }
        return $linked;
    }

    /** Accounting sees one agreement, including finished work still awaiting invoicing. */
    public static function salesOutlook(User $actor): array
    {
        if (!TaskPricing::canBill($actor) || !self::permissions($actor)['bill']) return [];
        $packages = self::index($actor)['items'];
        if (!$packages) return [];

        $active = Customer::whereIn('id', array_unique(array_column($packages, 'customerId')))
            ->get(['id', 'data->active as active', 'data->deletedAt as deletedAt'])
            ->filter(fn (Customer $customer) => !$customer->deletedAt && filter_var($customer->active ?? true, FILTER_VALIDATE_BOOLEAN))
            ->keyBy('id');
        $conflicts = in_array('ready', array_column($packages, 'billingStatus'), true)
            ? self::legacyTaskInvoicePackages() : [];
        $rows = [];
        foreach ($packages as $package) {
            $counts = $package['counts'];
            $created = array_sum(array_column($counts, 'created'));
            $done = array_sum(array_column($counts, 'done'));
            $stage = $package['billingStatus'];
            $currency = $package['currency'] ?? '';
            // These are the exact two fees used by invoiceDraft. Never substitute budget or spend.
            $total = $package['customerTotal'] ?? null;
            if (!in_array($currency, explode(',', self::CURRENCIES), true)
                || !is_string($total) || !preg_match('/^[0-9]{1,12}\.\d{2}$/D', $total)
                || bccomp($total, '0', 2) <= 0) $total = null;
            $reason = null;
            if (!isset($package['invoice'])) {
                if ($total === null) $reason = 'يلزم تحديد سعر الباقة وعملتها.';
                elseif (!isset($active[$package['customerId']]) || blank($package['customer'])) $reason = 'راجع حساب عميل الباقة.';
                elseif (($stage === 'ready' && isset($conflicts[$package['id']])) || ($stage === 'pending' && self::allDelivered($package['targets'], $counts))) {
                    $reason = 'راجع ارتباط مهام الباقة بفواتير سابقة.';
                }
                $stage = $reason ? 'review' : ($stage === 'ready' ? 'ready' : ($created ? 'in_progress' : 'waiting'));
            }
            $rows[] = [
                'kind' => 'package', 'id' => $package['id'], 'number' => $package['number'], 'title' => $package['name'],
                'customer' => $package['customer'], 'currency' => $currency, 'total' => $total, 'stage' => $stage,
                'completed' => $done, 'count' => array_sum($package['targets']),
                ...($reason ? ['reason' => $reason] : []),
                ...(isset($package['invoice']) ? ['invoice' => $package['invoice']] : []),
            ];
        }
        return $rows;
    }

    /** Old manual invoices can reference a deliverable or its child without a package ID.
     * Walk their parent IDs in batches instead of loading each package tree and its history. */
    private static function legacyTaskInvoicePackages(): array
    {
        $ids = $seen = $blocked = [];
        $manual = Invoice::whereNull('data->finance21->customerPackageId')->whereNotNull('data->finance21->taskIds')
            ->where(fn ($query) => $query->whereNull('data->finance21->status')->orWhere('data->finance21->status', '!=', 'cancelled'))
            ->select(['data->finance21->taskIds as refs'])->withCasts(['refs' => 'array'])->cursor();
        foreach ($manual as $invoice) {
            foreach ((array) $invoice->refs as $id) if (is_scalar($id)) $ids[(string) $id] = true;
        }
        while ($ids) {
            $seen += $ids;
            $next = [];
            foreach (array_chunk(array_keys($ids), 400) as $chunk) {
                $tasks = Task::whereIn('id', array_map('strval', $chunk))->whereNotIn('status', ['cancelled', 'canceled'])
                    ->get(['parent_id', 'data->customerPackageId as packageId', 'data->deletedAt as deletedAt']);
                foreach ($tasks as $task) {
                    if ($task->deletedAt) continue;
                    if ($task->packageId) $blocked[$task->packageId] = true;
                    elseif ($task->parent_id && !isset($seen[$task->parent_id])) $next[$task->parent_id] = true;
                }
            }
            $ids = $next;
        }
        return $blocked;
    }

    public static function invoiceDraft(User $actor, string $id, array $input): array
    {
        abort_unless(self::permissions($actor)['bill'], 403);
        $values = Validator::make($input, ['requestId' => 'required|string', 'version' => 'required|integer|min:1'])->validate();
        $receipt = R19Store::commit($actor, 'customer-packages:invoice:'.$id, $values, function (string $tx) use ($actor, $id, $values) {
            abort_unless(self::permissions($actor)['bill'], 403);
            $package = self::find($id);
            abort_unless(SalesCustomerScope::assigned($actor, $package['customerId']), 404);
            $projected = self::project([$package], $actor, true)[0];
            if (isset($projected['invoice'])) return ['invoiceId' => $projected['invoice']['id'], 'created' => false];
            abort_unless($package['_version'] === (int) $values['version'], 409, 'تغيّرت الباقة. راجع سعرها قبل الفوترة.');
            abort_unless($projected['billingStatus'] === 'ready', 409, 'حدّد سعر الباقة وأكمل جميع بنودها ومهامها أولاً.');
            $customer = self::activeCustomer($package['customerId']);
            self::guardInvoices(array_keys(self::taskTree($id)), true);
            $invoiceId = (string) Str::ulid();
            $date = now()->toDateString();
            $lines = [];
            foreach (['serviceFee' => 'إنتاج المحتوى', 'adFee' => 'التمويل الإعلاني'] as $fee => $label) {
                if (bccomp($projected[$fee], '0', 2) > 0) {
                    $lines[] = ['name' => $label.' — '.$package['name'], 'qty' => 1, 'price' => $projected[$fee]];
                }
            }
            $data = [
                'number' => 'INV/P-'.$invoiceId, 'customer' => $customer->data['name'],
                'currency' => $package['currency'], 'status' => 'مسودة',
                'finance21' => [
                    'status' => 'draft', 'currency' => $package['currency'], 'date' => $date, 'dueDate' => $date,
                    'lines' => $lines, 'customerPackageId' => $id, 'sourceLabel' => $package['number'],
                    'taskIds' => array_column($projected['tasks'], 'id'), 'partyId' => $package['customerId'],
                    'createdAt' => now()->toIso8601String(), 'createdBy' => $actor->name,
                ],
            ];
            $changes = [CommandContext::run(self::DRAFT_CONTEXT, $invoiceId, fn () => Records::change($actor, [
                'resource' => 'invoices', 'action' => 'create', 'id' => $invoiceId, 'data' => $data,
            ], $tx))];
            BusinessRules::afterTransaction($actor, $changes, $tx);
            return ['invoiceId' => $invoiceId, 'created' => true];
        });

        abort_unless(self::permissions($actor)['bill'], 403);
        $invoice = Invoice::findOrFail($receipt['invoiceId']);
        return ['invoice' => ['id' => (string) $invoice->id, 'number' => $invoice->data['number'],
            'status' => $invoice->data['finance21']['status']], 'created' => $receipt['created']];
    }

    /** Keep the deliverables behind a live invoice complete, including any nested work. */
    private static function guardBilledWork(?array $old, array $task): void
    {
        $moved = ($old['parentTaskId'] ?? null) !== ($task['parentTaskId'] ?? null);
        $billed = in_array($task['status'] ?? '', ['invoiced', 'archived_invoiced', 'archived_no_invoice'], true)
            && ($old['status'] ?? '') !== $task['status'];
        $linked = ($task['finance21InvoiceId'] ?? '') !== ($old['finance21InvoiceId'] ?? '')
            || ($task['finance21ExternalInvoice'] ?? '') !== ($old['finance21ExternalInvoice'] ?? '');
        $reopened = $old && ((self::done($old) && !self::done($task))
            || ($task['deletedAt'] ?? '') !== ($old['deletedAt'] ?? '')
            || (($old['status'] ?? '') === 'cancelled' && ($task['status'] ?? '') !== 'cancelled'));
        if (!$moved && !$billed && !$linked && !$reopened) return;

        $ids = array_values(array_filter([self::packageId($task), $moved && $old ? self::packageId($old) : null]));
        if (!$ids) return;
        $invoices = self::invoices($ids);
        abort_if(($moved || $reopened) && $invoices, 409, 'توجد فاتورة مرتبطة بالباقة. ألغِ الفاتورة قبل تغيير نطاق العمل.');
        if ($billed || $linked) {
            $invoice = $invoices[$ids[0]] ?? null;
            abort_unless(($invoice['status'] ?? '') === 'posted' && ($task['finance21InvoiceId'] ?? '') === 'INV:'.$invoice['id']
                && empty($task['finance21ExternalInvoice']) && ($task['status'] ?? '') !== 'archived_no_invoice', 409,
                'لا يمكن فوترة مهمة من الباقة على حدة.');
        }
    }

    /** A manual invoice may not bypass the package workflow by selecting an individual deliverable. */
    public static function guardInvoice(?array $old, array $invoice): void
    {
        $before = $old['finance21'] ?? [];
        $after = $invoice['finance21'];
        if (isset($before['customerPackageId'])) {
            foreach (['customerPackageId', 'taskIds', 'partyId', 'party', 'number', 'sourceLabel', 'sourceId',
                'currency', 'lines', 'total', 'opening22'] as $field) {
                abort_unless(($before[$field] ?? null) === ($after[$field] ?? null), 409,
                    'بنود فاتورة الباقة وسعرها وعميلها محددة بالاتفاق. ألغِ المسودة قبل تغييرها.');
            }
            return;
        }
        if (isset($after['customerPackageId'])) {
            abort_unless(!$old && CommandContext::permits(self::DRAFT_CONTEXT, (string) $invoice['id']), 403,
                'أنشئ فاتورة الباقة من قائمة الباقات.');
            return;
        }
        $ids = $after['taskIds'] ?? [];
        if (isset($after['salesOrderId']) && CommandContext::permits(SalesOrderBilling::DRAFT, (string)$invoice['id'])) return;
        // Only the signed, single-child invoice may cross an ordinary parent's
        // independent price. Keep the full ancestor check for manual selections.
        $priced = $after['pricedTaskId'] ?? null;
        if (is_string($priced) && $ids === [$priced] && ($after['status'] ?? '') !== 'cancelled'
            && (($old && ($before['pricedTaskId'] ?? '') === $priced)
                || (!$old && CommandContext::permits(SalesTaskBilling::DRAFT_CONTEXT, (string)$invoice['id'])))) {
            $task = Task::findOrFail($priced);
            if ($task->parent_id !== null || filled($task->data['parentTaskId'] ?? null)) {
                abort_unless(SalesTaskBilling::eligibleSubtask($task)
                    && ($task->data['pricingStatus'] ?? '') === 'approved'
                    && (string)($after['partyId'] ?? '') === (string)($task->customer_id ?: ($task->data['customerId'] ?? '')),
                    409, 'راجع ارتباط المهمة الفرعية بعميلها ومهمتها الأساسية.');
                return;
            }
        }
        if (!$ids || $ids === ($before['taskIds'] ?? [])) return;
        abort_unless(is_array($ids) && array_is_list($ids) && count(array_filter($ids, 'is_scalar')) === count($ids),
            422, 'تحقق من معرّفات المهام.');
        $seen = [];
        while ($ids) {
            $next = [];
            foreach (array_chunk($ids, 400) as $chunk) {
                foreach (Task::whereIn('id', $chunk)->get(['id', 'parent_id', 'data->customerPackageId as packageId',
                    'data->pricingStatus as pricingStatus']) as $task) {
                    abort_if($task->packageId, 409, 'تُفوْتر الباقة كاملة بعد إنهاء جميع مهامها.');
                    // A manual invoice must not bypass the parent's signed price by referencing a subtask.
                    abort_if($task->pricingStatus && ($after['pricedTaskId'] ?? null) !== (string) $task->id,
                        409, 'أنشئ فاتورة المهمة من قائمة التسعير المعتمد.');
                    $seen[$task->id] = true;
                    if ($task->parent_id !== null) $next[$task->parent_id] = true;
                }
            }
            $ids = array_keys(array_diff_key($next, $seen));
        }
    }
}
