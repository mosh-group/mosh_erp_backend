<?php

namespace App\Services\R34;

use App\Models\{AuditEvent, Customer, Invoice, Quotation, Setting, Task, User};
use App\Support\{BusinessRules, Money, PersonalTask, RecordAccess, Records, TaskPricing};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class SalesTaskBilling
{
    public const DRAFT_CONTEXT = 'sales-task-invoice-draft';

    private const COMPLETED = ['completed', 'awaiting_invoice', 'invoiced', 'archived_invoiced'];

    private static function authorize(User $actor, bool $approved): void
    {
        abort_unless($approved ? TaskPricing::canBill($actor) : $actor->canBillSalesTasks(), 403, 'الفوترة غير متاحة لهذا الحساب.');
    }

    private static function ownedTasks(User $actor, bool $approved): Builder
    {
        if ($approved) {
            return Task::query()->with('parent')->where('department', 'المحاسبة')
                ->where('status', 'awaiting_invoice')->whereIn('data->pricingStatus', ['approved', 'free']);
        }
        $legacy = AuditEvent::where('actor_id', $actor->id)->where('resource', 'tasks')
            ->where('action', 'create')->select('record_id');

        return Task::query()->whereNull('parent_id')->whereNull('data->pricingStatus')
            ->where(fn (Builder $rows) => $rows->whereNull('data->customerPackageId')->orWhere('data->customerPackageId', ''))
            ->where(function (Builder $query) use ($actor, $legacy): void {
            $query->where('data->creatorId', (string) $actor->id)
                ->orWhere(fn (Builder $rows) => $rows->whereNull('data->creatorId')->whereIn('id', $legacy));
        });
    }

    private static function canSeeBillingTask(User $actor, Task $task): bool
    {
        return RecordAccess::taskDepartmentAccess($actor, $task->data['department'] ?? null, 'details') !== 'none'
            && \App\Support\SalesCustomerScope::permits($actor, 'invoices',
                ['customerId' => self::taskCustomerId($task), 'customer' => $task->data['customer'] ?? '']);
    }

    public static function listing(User $actor, int $page, int $perPage, bool $approved = false): array
    {
        self::authorize($actor, $approved);

        return Setting::readOnlySnapshot(function () use ($actor, $page, $perPage, $approved): array {
            $tasks = self::ownedTasks($actor, $approved)->whereIn('status', [...self::COMPLETED, 'in_progress'])
                ->orderByDesc('updated_at')->orderByDesc('id')->get()
                ->filter(fn (Task $task) => self::canSeeBillingTask($actor, $task) && self::ready($task))->values();
            $total = $tasks->count();
            $lastPage = max(1, (int) ceil($total / $perPage));
            $page = min($page, $lastPage);

            return ['items' => $tasks->forPage($page, $perPage)->map(self::item(...))->values()->all(),
                'page' => $page, 'perPage' => $perPage, 'lastPage' => $lastPage, 'total' => $total];
        });
    }

    public static function draft(User $actor, string $taskId, ?string $reviewKey, bool $approved = false): array
    {
        self::authorize($actor, $approved);

        return DB::transaction(function () use ($actor, $taskId, $reviewKey, $approved): array {
            // Finance and task transactions acquire this lock before changing source records.
            DB::table('app_locks')->where('id', 'business')->lockForUpdate()->first();
            self::authorize($actor->refresh(), $approved);
            $task = self::ownedTasks($actor, $approved)->lockForUpdate()->findOrFail($taskId);
            abort_if(($task->data['pricingStatus'] ?? '') === 'free', 409, 'المهمة معتمدة مجاناً ولا تُصدر لها فاتورة.');
            abort_unless(self::canSeeBillingTask($actor, $task), 403, 'فوترة هذه المهمة غير متاحة لهذا الحساب.');
            abort_unless(self::ready($task), 409, 'أكمل اعتماد تنفيذ المهمة أولاً.');

            $quote = self::quotation($task);
            $existing = self::invoice($task, $quote);
            if ($existing) {
                abort_if($approved && !self::pricedInvoice($task, $existing), 409, self::REVIEW_INVOICE);
                return ['taskId' => (string) $task->id, 'invoice' => self::invoiceSummary($existing), 'created' => false];
            }
            abort_if(in_array($task->status, ['invoiced', 'archived_invoiced'], true), 409, 'هذه المهمة مفوترة مسبقاً.');

            $details = self::billingDetails($task, $quote);
            abort_unless($reviewKey && hash_equals(self::reviewKey($task, $quote, $details), $reviewKey), 409,
                'حدّث القائمة وراجع بيانات الفاتورة الحالية قبل تأكيد البيع.');
            $date = now()->toDateString();
            $id = (string) Str::ulid();
            $data = [
                'number' => 'INV/S-'.$id,
                'customer' => $details['customer'],
                'currency' => $details['currency'],
                'status' => 'مسودة',
                'finance21' => [
                    'status' => 'draft',
                    'currency' => $details['currency'],
                    'date' => $date,
                    'dueDate' => $date,
                    'lines' => $details['lines'],
                    'sourceLabel' => $details['sourceNo'],
                    'taskIds' => [(string) $task->id],
                    'partyId' => $details['customerId'],
                    'createdAt' => now()->toIso8601String(),
                    'createdBy' => $actor->name,
                ],
            ];
            if ($approved) {
                $data['finance21']['pricedTaskId'] = (string) $task->id;
            } elseif ($quote) {
                $data['source'] = $details['sourceNo'];
                $data['finance21']['sourceId'] = (string) $quote->id;
            }

            $transaction = (string) Str::ulid();
            $changes = [CommandContext::run(self::DRAFT_CONTEXT, $id, fn () => Records::change($actor, [
                'resource' => 'invoices', 'action' => 'create', 'id' => $id, 'data' => $data,
            ], $transaction))];
            BusinessRules::afterTransaction($actor, $changes, $transaction);
            DB::table('app_locks')->where('id', 'business')->increment('revision');

            return ['taskId' => (string) $task->id, 'invoice' => self::invoiceSummary(Invoice::findOrFail($id)), 'created' => true];
        }, 3);
    }

    /** The parent's own work and its other children can remain open. Its identity,
     * customer and billing scope are still authoritative for this deliverable. */
    public static function eligibleSubtask(Task $task): bool
    {
        $data = $task->data;
        return $task->parent_id !== null && $task->parent_id === (string) ($data['parentTaskId'] ?? '')
            && in_array($data['pricingStatus'] ?? '', ['approved','free'], true)
            && !$task->quotation_id && $task->parent
            && self::taskCustomerId($task) !== '' && self::taskCustomerId($task) === self::taskCustomerId($task->parent)
            && TaskPricing::independentChild($data, $task->parent);
    }

    private static function ready(Task $task): bool
    {
        $data = $task->data;
        if (($task->parent_id !== null || filled($data['parentTaskId'] ?? null)) && !self::eligibleSubtask($task)) return false;
        if (PersonalTask::matches($data) || !empty($data['customerPackageId']) || !empty($data['deletedAt']) || !empty($data['sharedDistributionChild'])
            || !in_array($data['status'] ?? '', [...self::COMPLETED, 'in_progress'], true)) {
            return false;
        }
        if (!empty($data['sharedDistributionRoot'])) {
            // Team containers can stay open in storage because the execution
            // manager can only read the assigned leaves. Check the real approvals.
            return self::childrenCompleted($task, true);
        }

        $approved = in_array($data['status'] ?? '', self::COMPLETED, true)
            || (($data['status'] ?? '') === 'in_progress' && ($data['employeeState'] ?? '') === 'finished');

        return $approved && self::childrenCompleted($task, false);
    }

    private static function childrenCompleted(Task $task, bool $mustHaveChildren): bool
    {
        $children = $task->children()->get()->reject(fn (Task $child): bool =>
            !empty($child->data['deletedAt']) || Cancellation::cancelled($child->data));
        if ($children->isEmpty()) return !$mustHaveChildren;

        return $children->every(static function (Task $child): bool {
            if (!empty($child->data['sharedTeamContainer'])) return self::childrenCompleted($child, true);

            $freeArchive = ($child->data['status'] ?? '') === 'archived_no_invoice'
                && ($child->data['pricingStatus'] ?? '') === 'free';
            return ($freeArchive || in_array($child->data['status'] ?? '', self::COMPLETED, true))
                && self::childrenCompleted($child, false);
        });
    }

    private static function quotation(Task $task): ?Quotation
    {
        $id = $task->data['salesOrderId'] ?? $task->quotation_id;
        return $id ? Quotation::find((string) $id) : null;
    }

    private const REVIEW_INVOICE = 'توجد فاتورة سابقة مرتبطة بالمهمة أو بأمر البيع. راجعها في المحاسبة قبل إنشاء مسودة أخرى.';

    private static function pricedInvoice(Task $task, Invoice $invoice): bool
    {
        $finance = $invoice->data['finance21'] ?? [];
        return (string) ($finance['pricedTaskId'] ?? '') === (string) $task->id
            && ($task->parent_id === null || (string)($finance['partyId'] ?? '') === self::taskCustomerId($task));
    }

    private static function invoice(Task $task, ?Quotation $quote): ?Invoice
    {
        if (($task->data['pricingStatus'] ?? '') === 'approved') {
            // The protected link and finance status are authoritative, even if a display label changed.
            $signed = Invoice::where('data->finance21->pricedTaskId', (string) $task->id)
                ->where('data->finance21->status', '<>', 'cancelled')->first();
            if ($signed) return $signed;
        }
        $query = Invoice::query()->where(function (Builder $rows) use ($task, $quote): void {
            $rows->whereJsonContains('data->finance21->taskIds', (string) $task->id);
            if (ctype_digit((string) $task->id) && strlen((string) $task->id) < 15) {
                $rows->orWhereJsonContains('data->finance21->taskIds', (int) $task->id);
            }
            if (!empty($task->data['finance21InvoiceId'])) {
                $rows->orWhereKey(Str::after((string) $task->data['finance21InvoiceId'], 'INV:'));
            }
            if ($quote) {
                $rows->orWhere('data->finance21->sourceId', (string) $quote->id)->orWhere('data->source', (string) $quote->id);
                if (!empty($quote->data['number'])) $rows->orWhere('data->source', (string) $quote->data['number']);
            }
        });

        // A historical child link blocks duplicates even if a different party
        // or display status was recorded. Only expose a signed matching invoice.
        if ($task->parent_id !== null) {
            return $query->where(fn (Builder $rows) => $rows->whereNull('data->finance21->status')
                ->orWhere('data->finance21->status', '<>', 'cancelled'))->first();
        }

        $customerId = self::taskCustomerId($task);
        if ($customerId !== '') {
            $query->where(fn (Builder $rows) => $rows->where('customer_id', $customerId)->orWhereNull('customer_id'));
        }

        return $query->where('data->customer', $task->data['customer'] ?? '')
            ->orderBy('created_at')->get()->first(fn (Invoice $invoice): bool =>
                ($invoice->data['finance21']['status'] ?? null) !== 'cancelled'
                && ($invoice->data['status'] ?? null) !== 'ملغاة');
    }

    private static function invoiceSummary(Invoice $invoice): array
    {
        return ['id' => (string) $invoice->id, 'number' => $invoice->data['number'] ?? '',
            'status' => $invoice->data['finance21']['status'] ?? 'legacy'];
    }

    private static function item(Task $task): array
    {
        $data = $task->data;
        $quote = self::quotation($task);
        $invoice = self::invoice($task, $quote);
        $item = ['id' => (string) $task->id, 'taskNo' => $data['taskNo'] ?? $data['number'] ?? '',
            'title' => $data['title'] ?? '', 'customer' => $data['customer'] ?? '', 'sourceNo' => $quote?->data['number'] ?? '',
            'billingState' => 'ready', 'billingMessage' => '', 'invoice' => $invoice ? self::invoiceSummary($invoice) : null,
            'currency' => '', 'lines' => [], 'total' => null];
        if ($task->parent_id !== null) {
            $parent = $task->parent->data;
            $item['parentTaskNo'] = ($parent['taskNo'] ?? '') ?: ($parent['number'] ?? $task->parent_id);
            $item['parentTaskTitle'] = $parent['title'] ?? '';
        }
        if (in_array($data['pricingStatus'] ?? '', ['approved', 'free'], true)) {
            $decision = TaskPricing::decision((string) $task->id);
            $item['pricing'] = $decision;
            if ($invoice && !self::pricedInvoice($task, $invoice)) {
                if ($task->parent_id !== null) $item['invoice'] = null;
                return array_replace($item, ['billingState' => 'needs_details', 'billingMessage' => self::REVIEW_INVOICE]);
            }
            if ($data['pricingStatus'] === 'free') {
                return array_replace($item, ['billingState' => 'free', 'total' => 0,
                    'currency' => $decision['final']['currency'], 'billingMessage' => 'مجانية بقرار المدير التنفيذي']);
            }
        }
        if ($invoice || in_array($task->status, ['invoiced', 'archived_invoiced'], true)) {
            $item['billingState'] = ($item['invoice']['status'] ?? '') === 'posted' || !$invoice ? 'invoiced' : 'draft';
            $item['currency'] = $invoice?->data['currency'] ?? '';
            $item['total'] = $invoice?->data['total'] ?? null;
            return $item;
        }

        try {
            $details = self::billingDetails($task, $quote);
            return array_replace($item, ['currency' => $details['currency'],
                'sourceNo' => $details['sourceNo'], 'lines' => $details['lines'], 'total' => $details['total'],
                'reviewKey' => self::reviewKey($task, $quote, $details)]);
        } catch (HttpExceptionInterface $error) {
            if ($error->getStatusCode() !== 422) throw $error;
            return array_replace($item, ['billingState' => 'needs_details', 'billingMessage' => $error->getMessage()]);
        }
    }

    private static function reviewKey(Task $task, ?Quotation $quote, array $details): string
    {
        return hash('sha256', json_encode([(string) $task->id, $quote?->id, $details], JSON_THROW_ON_ERROR));
    }

    private static function taskCustomerId(Task $task): string
    {
        return (string) ($task->customer_id ?: ($task->data['customerId'] ?? ''));
    }

    private static function serviceLines(array $services): array
    {
        return array_map(fn (array $service): array => [
            'name' => $service['name'] ?? '', 'description' => $service['description'] ?? '',
            'qty' => $service['quantity'] ?? '', 'price' => $service['unitPrice'] ?? '', 'discount' => 0, 'tax' => 0,
        ], $services);
    }

    /** Older standalone work can have service lines instead of an approved price. */
    public static function serviceAmounts(array $services): array
    {
        $groups = [];
        foreach ($services as $service) $groups[$service['currency'] ?? ''][] = $service;
        $amounts = [];
        foreach ($groups as $currency => $rows) {
            try {
                $amounts['services'][$currency] = Money::totals(self::serviceLines($rows), (string) $currency)['total'];
            } catch (HttpExceptionInterface $error) {
                if ($error->getStatusCode() !== 422) throw $error;
                // Incomplete legacy data is not a reliable price.
                return [];
            }
        }
        return $amounts;
    }

    private static function billingDetails(Task $task, ?Quotation $quote): array
    {
        $data = $task->data;
        $customer = trim((string) ($data['customer'] ?? ''));
        abort_if($customer === '', 422, 'حدّد عميلاً للمهمة قبل إعداد الفاتورة.');
        $customerId = self::taskCustomerId($task);
        if ($customerId === '') {
            $matches = Customer::where('data->name', $customer)->limit(2)->pluck('id');
            abort_unless($matches->count() === 1, 422, 'حدّد سجل العميل المطابق للمهمة.');
            $customerId = (string) $matches->first();
        }
        abort_unless((Customer::find($customerId)?->data['name'] ?? '') === $customer, 422,
            'بيانات العميل المرتبط بالمهمة غير متطابقة.');

        if (($data['pricingStatus'] ?? '') === 'approved') {
            $price = TaskPricing::decision((string) $task->id)['final'];
            $sourceNo = ($data['taskNo'] ?? '') ?: ($data['number'] ?? $task->id);
            $currency = $price['currency'];
            $lines = [['name' => ($data['title'] ?? '') ?: $sourceNo, 'description' => (string) $sourceNo,
                'qty' => 1, 'price' => $price['amount'], 'discount' => 0, 'tax' => 0]];
        } elseif ($quote || !empty($data['salesOrderId'])) {
            abort_unless(($quote?->data['status'] ?? '') === 'order', 422, 'اعتمد عرض المبيعات المرتبط بالمهمة أولاً.');
            $quoteCustomerId = (string) ($quote->customer_id ?: ($quote->data['customerId'] ?? ''));
            abort_unless($quoteCustomerId === '' || $quoteCustomerId === $customerId, 422, 'عرض المبيعات مرتبط بسجل عميل آخر.');
            abort_unless(($quote->data['customer'] ?? '') === $customer, 422, 'عميل عرض المبيعات مختلف عن عميل المهمة.');
            $sourceNo = (string) ($quote->data['number'] ?? $quote->id);
            $currency = \App\Support\QuotationAmounts::currency($quote->data);
            $lines = \App\Support\QuotationAmounts::invoiceLines($quote->data, $currency);
        } else {
            $services = $data['taskServices'] ?? [];
            abort_if(!$services, 422, 'أضف الخدمات والأسعار قبل إعداد الفاتورة أو اربط عرض مبيعات معتمداً.');
            $sourceNo = (string) ($data['taskNo'] ?? $data['number'] ?? '');
            $currencies = array_values(array_unique(array_column($services, 'currency')));
            abort_unless(count($currencies) === 1, 422, 'تحتاج الفاتورة إلى عملة واحدة لكل بنودها.');
            $currency = (string) $currencies[0];
            $lines = self::serviceLines($services);
        }

        $totals = Money::totals($lines, $currency);
        $total = $totals['total'] / (10 ** ($currency === 'JOD' ? 3 : 2));
        return ['customer' => $customer, 'customerId' => (string) $customerId, 'sourceNo' => $sourceNo,
            'currency' => $currency, 'lines' => $lines, 'total' => $total];
    }
}
