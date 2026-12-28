<?php

namespace App\Support;

use App\Models\{Invoice, JournalEntry, Setting, Task, User};
use App\Services\R29\CustomerWork;
use App\Services\R34\Cancellation;
use Illuminate\Support\Facades\Validator;

/** Correct a mistaken assignment from Tasks. Never rename a customer or recreate work. */
trait TaskCustomerCorrection
{
    private const CHANGED_SCOPE = 'تغيّر العمل أو أحد السجلات المرتبطة. أعد فتح تغيير العميل وراجع التفاصيل قبل التأكيد.';
    private const CUSTOMER_CONFLICT = 'توجد بيانات عميل غير متطابقة ضمن المهام. راجع الارتباط قبل التصحيح.';
    private const BILLED = 'تعذّر التحقق من رابط الفاتورة. راجع مرجع الفاتورة في المحاسبة.';
    private const CHECK_INVOICE = 'راجع عميل الفاتورة والمهام المرتبطة بها قبل نقلها.';

    public static function previewCustomerCorrection(User $actor, array $input): array
    {
        abort_unless(TaskQueueTransfer::canManageStore($actor), 403);
        $values = Validator::make($input, [
            'taskId' => 'required|string|max:190', 'customerId' => 'sometimes|required|string|max:190',
        ])->validate();
        [$preview, , , , , $funding] = self::correctionScope($actor, $values['taskId']);
        if (isset($values['customerId'])) {
            $target = self::activeCustomer($values['customerId']);
            abort_unless(CustomerWork::canReadCustomer($actor, $target->document()), 403);
            abort_if((string) $target->id === $preview['customerId'], 422, 'العميل المحدّد هو العميل الحالي.');
            $preview['targetCustomerId'] = (string) $target->id;
            $preview['coverageWarning'] = PublishingPaymentCards::transferFunding($actor, $funding,
                ['customerId' => $preview['customerId'], 'customer' => $preview['customer']],
                ['customerId' => (string) $target->id, 'customer' => $target->data['name']]);
        }
        return $preview;
    }

    public static function correctCustomer(User $actor, array $input): array
    {
        abort_unless(TaskQueueTransfer::canManageStore($actor), 403);
        $values = Validator::make($input, [
            'taskId' => 'required|string|max:190', 'customerId' => 'required|string|max:190',
            'customerName' => 'sometimes|required|string|max:500',
            'confirmDrafts' => 'sometimes|boolean:strict',
            'confirmFinancial' => 'sometimes|boolean:strict', 'confirmReserved' => 'sometimes|boolean:strict',
            'reason' => 'sometimes|required|string|min:3|max:500',
            'previewKey' => 'required|string|size:64', 'requestId' => 'required|string',
        ])->validate();

        return R19Store::commit($actor, 'tasks:correct-customer', $values, function (string $tx) use ($actor, $values) {
            // R19Store has acquired the business lock and reloaded the account.
            abort_unless(TaskQueueTransfer::canManageStore($actor), 403);
            [$preview, $package, $versions, $drafts, $issued, $funding, $references] = self::correctionScope($actor, $values['taskId']);
            abort_unless(hash_equals($preview['previewKey'], $values['previewKey']), 409, self::CHANGED_SCOPE);
            abort_if($drafts && ($values['confirmDrafts'] ?? false) !== true, 409,
                'أكّد نقل مسودات الفواتير المرتبطة إلى العميل الجديد أولاً.');
            $reason = trim($values['reason'] ?? '');
            if ($issued || $preview['fundingCount']) {
                abort_unless(($values['confirmFinancial'] ?? false) === true, 409, 'راجع الحركات المالية وأكّد نقلها إلى العميل الجديد.');
                abort_unless(mb_strlen(preg_replace('/[\p{C}\s]/u', '', $reason)) >= 3, 422, 'اكتب سبب تصحيح الحركات المالية.');
            }
            $target = self::activeCustomer($values['customerId']);
            abort_unless(CustomerWork::canReadCustomer($actor, $target->document()), 403);
            abort_if((string) $target->id === $preview['customerId'], 422, 'العميل المحدّد هو العميل الحالي.');
            $name = $target->data['name'];
            abort_if(isset($values['customerName']) && $values['customerName'] !== $name, 409,
                'تغيّر اسم العميل المختار. حدّث قائمة العملاء قبل التأكيد.');
            $before = ['customerId' => $preview['customerId'], 'customer' => $preview['customer']];
            $after = ['customerId' => (string) $target->id, 'customer' => $name];
            PublishingPaymentCards::transferFunding($actor, $funding, $before, $after, $tx, $reason, $values['confirmReserved'] ?? false);
            $cancelled = $issued ? InvoiceCustomerCorrection::cancel($actor, $tx, $issued, $reason) : [];
            if ($package) {
                $package['customerId'] = (string) $target->id;
                R19Store::put(self::PREFIX.$package['id'], $package, $package['_version']);
                Audit::record($actor, 'sales', 'customer-packages', $package['id'], 'correct-customer', $before, $after, $tx, $reason);
            }
            // Patch only the identity fields. Do not rebuild projected tasks or trigger a workflow transition.
            foreach ($versions as $id => $version) {
                $refBefore = $refAfter = [];
                $fields = ['customer_id' => $after['customerId'], 'data->customerId' => $after['customerId'],
                    'data->customer' => $name, 'version' => $version + 1];
                if (isset($references[$id])) {
                    $sourceId = $references[$id];
                    abort_unless(isset($cancelled[$sourceId]['replacementId']), 409, self::BILLED);
                    $refBefore['finance21InvoiceId'] = 'INV:'.$sourceId;
                    $fields['data->finance21InvoiceId'] = $refAfter['finance21InvoiceId'] = 'INV:'.$cancelled[$sourceId]['replacementId'];
                }
                $changed = Task::whereKey((string) $id)->where('version', $version)->update($fields);
                abort_unless($changed === 1, 409, self::CHANGED_SCOPE);
                Audit::record($actor, 'tasks', 'tasks', (string) $id, 'correct-customer', $before + $refBefore, $after + $refAfter, $tx, $reason);
            }
            foreach ($drafts as $id => $version) {
                $changed = Invoice::whereKey((string) $id)->where('version', $version)
                    ->where('data->finance21->status', 'draft')->update([
                        'customer_id' => $after['customerId'], 'data->customer' => $name,
                        'data->finance21->partyId' => $after['customerId'], 'data->finance21->party' => $name,
                        'version' => $version + 1,
                    ]);
                abort_unless($changed === 1, 409, self::CHANGED_SCOPE);
                Audit::record($actor, 'accounting', 'invoices', (string) $id, 'correct-customer', $before, $after, $tx, $reason);
            }
            if ($issued) InvoiceCustomerCorrection::replace($actor, $tx, $cancelled, $after, $reason);
            return $after + array_intersect_key($preview, array_flip(['taskId', 'packageId', 'roots', 'branches',
                'draftCount', 'invoiceCount', 'fundingCount', 'paymentCount']));
        });
    }

    /** The selection is server-derived, never a client-supplied list of task IDs. */
    private static function correctionScope(User $actor, string $id): array
    {
        $task = Task::findOrFail($id);
        abort_unless(RecordAccess::readable($actor, 'tasks', $task->document(), 'details'), 403);
        abort_if($task->parent_id || !empty($task->data['parentTaskId']) || !empty($task->data['sharedRootTaskId']),
            409, 'افتح المهمة الرئيسية من قسم المهمات لتغيير العميل.');
        $packageId = ($task->data['customerPackageId'] ?? '') ?: null;
        $package = $packageId ? self::find($packageId) : null;
        $source = CustomerWork::taskCustomer($task);
        abort_unless($source && CustomerWork::canReadCustomer($actor, $source->document()), 409, self::CUSTOMER_CONFLICT);
        $customerId = (string) $source->id;
        $customer = $source->data['name'];
        if ($package) {
            abort_unless((string) $package['customerId'] === $customerId, 409, self::CUSTOMER_CONFLICT);
            $level = Task::where('data->customerPackageId', $packageId)->get();
        } else {
            $level = [$task];
        }
        $query = TaskReadQuery::forDatabase();
        $seen = $versions = $parents = $references = $receipts = $spending = [];
        $roots = 0;
        $priced = !empty($package['pricing']);
        $pendingPrice = false;
        // Include legacy parentTaskId links. Preserve cancelled/deleted records in their original history.
        while (count($level)) {
            $next = [];
            foreach ($level as $row) {
                $key = (string) $row->id;
                $data = $row->data;
                $parent = (string) (($data['parentTaskId'] ?? '') ?: $row->parent_id);
                abort_if(isset($seen[$key]) || (string) ($data['id'] ?? $key) !== $key
                    || ($row->parent_id && (string) $row->parent_id !== $parent)
                    || ($parents ? !isset($parents[$parent]) : $parent !== '')
                    || ($parents && !empty($data['customerPackageId'])), 409, 'راجع ارتباط المهام الفرعية قبل تغيير العميل.');
                $seen[$key] = $next[$key] = true;
                if (!empty($data['deletedAt']) || Cancellation::cancelled($data)
                    || Cancellation::cancelled(['status' => $row->status])) continue;
                abort_unless(RecordAccess::readable($actor, 'tasks', $row->document(), 'details'), 403);
                abort_if(PersonalTask::matches($data) || !empty($data['archivedAt']), 409, 'لا يمكن نقل مهمة شخصية أو مؤرشفة.');
                abort_if(($row->customer_id && (string) $row->customer_id !== $customerId)
                    || (filled($data['customerId'] ?? null) && (string) $data['customerId'] !== $customerId)
                    || (filled($data['customer'] ?? null) && $data['customer'] !== $customer), 409, self::CUSTOMER_CONFLICT);
                self::guardCustomerDocuments($row, $data);
                if (!empty($data['finance21InvoiceId'])) {
                    $ref = (string) $data['finance21InvoiceId'];
                    abort_unless(str_starts_with($ref, 'INV:'), 409, self::BILLED);
                    $references[$key] = substr($ref, 4);
                }
                if (PublishingPaymentCards::hasRecordedSpend($data)) $receipts[$key] = true;
                $spending[$key] = array_intersect_key($data, array_flip(['id', 'socialFlow', 'followUp', 'pendingPublication', 'history']));
                $pendingPrice = $pendingPrice || ($data['pricingStatus'] ?? '') === 'pending';
                $priced = $priced || in_array($data['pricingStatus'] ?? '', ['approved', 'free'], true);
                if (!$parents) $roots++;
                $versions[$key] = $row->version;
            }
            $parents = $next;
            $level = $query->childrenOf(array_map('strval', array_keys($next)), forCancellation: true);
        }
        abort_unless(isset($versions[$id]), 409, 'المهمة ملغاة أو محذوفة.');
        $ids = array_keys($versions);
        $funding = PublishingPaymentCards::fundingForCorrection($ids, ['customerId' => $customerId, 'customer' => $customer]);
        $fundingCount = 0;
        foreach ($funding as $group) {
            $fundingCount += count($group['entries']);
            foreach ($group['entries'] as $entry) unset($receipts[$entry['taskId']]);
        }
        // Pre-card publications follow the task or package. Never create another debit for them.
        $fundingCount += count($receipts);
        if (!$fundingCount && (float) ($package['spentAmount'] ?? 0) > 0) $fundingCount = 1;
        // Breadth-first traversal records all live roots before any descendant.
        [$drafts, $issued, $amounts] = self::correctionInvoices($versions, $packageId, $roots, $customerId, $customer);
        foreach ($references as $ref) abort_unless(isset($issued[$ref]), 409, self::BILLED);
        $priceVersions = TaskPricing::versions($ids);
        // A package is priced once. Its budget is not the customer price.
        if (!$drafts && !$issued) {
            if (isset($package['pricing']['customerTotal'])) {
                $currency = $package['currency'];
                $amounts['price'][$currency] = Money::minor($package['pricing']['customerTotal'], $currency);
            } elseif (!$package && isset($priceVersions[$id])) {
                $amounts = TaskPricing::correctionPrice($actor, $id);
            } elseif (!$package && !isset($task->data['pricingStatus']) && !empty($task->data['taskServices'])) {
                $amounts = \App\Services\R34\SalesTaskBilling::serviceAmounts($task->data['taskServices']);
            }
        }
        foreach ($amounts as $kind => $byCurrency) {
            ksort($byCurrency);
            foreach ($byCurrency as $currency => $minor) {
                $scale = $currency === 'JOD' ? 3 : 2;
                $byCurrency[$currency] = bcdiv((string) $minor, (string) (10 ** $scale), $scale);
            }
            $amounts[$kind] = $byCurrency;
        }
        if ($fundingCount) $amounts['funding'] = PublishingPaymentCards::transferFundingAmounts($funding, $spending, $package);
        $preview = [
            'taskId' => $id, 'version' => $task->version, 'customerId' => $customerId, 'customer' => $customer,
            'packageId' => $packageId, 'packageNumber' => $package['number'] ?? null, 'packageName' => $package['name'] ?? null,
            'roots' => $roots, 'branches' => count($versions) - $roots, 'draftCount' => count($drafts),
            'invoiceCount' => count($issued), 'fundingCount' => $fundingCount,
            'paymentCount' => array_sum(array_map(fn ($invoice) => count($invoice['payments']), $issued)),
        ];
        if ($amounts) $preview['financialAmounts'] = $amounts;
        if ($pendingPrice || $priced || $priceVersions) {
            $preview['pricingWarning'] = $pendingPrice
                ? 'المهمة قيد التسعير. تغيير العميل سيُبقيها في قائمة التسعير.'
                : 'يوجد تسعير مرتبط بهذا العمل. تغيير العميل لن يغيّر السعر.';
        }
        $preview['previewKey'] = R19Store::hash([$actor->id, $preview, $package['_version'] ?? null,
            $versions, $drafts, $priceVersions, $issued, $funding]);
        return [$preview, $package, $versions, $drafts, $issued, $funding, $references];
    }

    /** Only drafts can be edited in place. Posted invoices need compensating entries. */
    private static function correctionInvoices(array $versions, ?string $packageId, int $roots, string $customerId, string $customer): array
    {
        $drafts = $issued = $billedTasks = $amounts = [];
        $rootIds = array_slice(array_keys($versions), 0, $roots);
        foreach (array_chunk(array_keys($versions), 100) as $index => $ids) {
            $query = self::invoicesReferencingTasks($ids)
                ->orWhereIn('data->finance21->pricedTaskId', array_map('strval', $ids));
            if ($index === 0 && $packageId) $query->orWhere('data->finance21->customerPackageId', $packageId);
            foreach ($query->get() as $invoice) {
                $data = $invoice->data;
                $doc = $data['finance21'];
                $status = $doc['status'] ?? null;
                if ($status === 'cancelled' || isset($drafts[$invoice->id]) || isset($issued[$invoice->id])) continue;
                abort_if($status === 'review', 409, 'الفاتورة قيد المراجعة. أعدها إلى مسودة قبل تغيير العميل.');
                $linked = $doc['taskIds'] ?? [];
                abort_unless(in_array($status, ['draft', 'posted'], true) && ($doc['kind'] ?? null) === 'customer'
                    && !$invoice->quotation_id && empty($data['source']) && empty($doc['sourceId']) && empty($doc['opening22'])
                    && (string) $invoice->customer_id === $customerId && (string) ($doc['partyId'] ?? '') === $customerId
                    && ($data['customer'] ?? null) === $customer && ($doc['party'] ?? null) === $customer
                    && ($doc['customerPackageId'] ?? null) === $packageId
                    && (!isset($doc['pricedTaskId']) || (!$packageId && $linked === [$doc['pricedTaskId']]))
                    && is_array($linked) && array_is_list($linked) && $linked, 409, self::CHECK_INVOICE);
                foreach ($linked as $key) {
                    abort_unless((is_string($key) || is_int($key)) && isset($versions[$key]) && !isset($billedTasks[$key]),
                        409, self::CHECK_INVOICE);
                    $billedTasks[$key] = (string) $invoice->id;
                }
                abort_if($packageId && (count($linked) !== $roots || array_diff($rootIds, $linked)), 409, self::CHECK_INVOICE);
                FinanceRules::lockDate($doc['date'] ?? '');
                $currency = $doc['currency'] ?? '';
                abort_unless(in_array($currency, explode(',', self::CURRENCIES), true)
                    && is_int($doc['total'] ?? null) && $doc['total'] > 0, 409, self::CHECK_INVOICE);
                $amounts[$status][$currency] = bcadd($amounts[$status][$currency] ?? '0', (string) $doc['total'], 0);
                if ($status === 'posted') {
                    $issued[$invoice->id] = InvoiceCustomerCorrection::preview($invoice, $customerId, $customer);
                    $paid = $issued[$invoice->id]['paidMinor'];
                    $amounts['paid'][$currency] = bcadd($amounts['paid'][$currency] ?? '0', (string) $paid, 0);
                    $amounts['remaining'][$currency] = bcsub($amounts['posted'][$currency], $amounts['paid'][$currency], 0);
                    continue;
                }
                abort_if(!empty($doc['postedAt']) || !empty(Setting::valueOf('finance-links')['INV:'.$invoice->id])
                    || JournalEntry::where('data->key', 'DOC:INV:'.$invoice->id)->exists(), 409,
                    'راجع ربط المسودة بدفتر الحسابات قبل تغيير العميل.');
                $drafts[$invoice->id] = $invoice->version;
            }
        }
        // Legacy tasks may point into a document even if the document omits them.
        foreach (array_chunk(array_keys($drafts + $issued), 400) as $chunk) {
            $refs = array_map(fn ($id) => 'INV:'.$id, $chunk);
            foreach (Task::whereIn('data->finance21InvoiceId', $refs)->get(['id', 'data->finance21InvoiceId as ref']) as $task) {
                abort_unless(isset($billedTasks[$task->id]) && $task->ref === 'INV:'.$billedTasks[$task->id], 409, self::CHECK_INVOICE);
            }
        }
        return [$drafts, $issued, $amounts];
    }

    private static function guardCustomerDocuments(Task $row, array $data): void
    {
        abort_if($row->quotation_id || !empty($data['salesOrderId']) || !empty($data['salesOrderNo']),
            409, 'المهمة مرتبطة بأمر مبيعات. راجع العميل في أمر المبيعات أولاً.');
        abort_if(!empty($data['finance21ExternalInvoice']), 409, 'الفاتورة خارج موش. صحّح مرجعها الخارجي أولاً.');
        abort_if(empty($data['finance21InvoiceId']) && in_array('invoiced', [$row->status, $data['status'] ?? ''], true), 409, self::BILLED);
        abort_if(array_intersect([$row->status, $data['status'] ?? ''], ['archived', 'archived_no_invoice', 'archived_invoiced']),
            409, 'لا يمكن نقل مهمة مؤرشفة.');
    }
}
