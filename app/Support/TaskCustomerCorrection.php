<?php

namespace App\Support;

use App\Models\{Invoice, Task, User};
use App\Services\R29\CustomerWork;
use App\Services\R34\Cancellation;
use Illuminate\Support\Facades\{DB, Validator};

/** Correct a mistaken assignment from Tasks. Never rename a customer or recreate work. */
trait TaskCustomerCorrection
{
    private const CHANGED_SCOPE = 'تغيّرت المهمة أو الباقة. أعد فتح تغيير العميل لمراجعة العدد والعميل قبل التأكيد.';
    private const CUSTOMER_CONFLICT = 'توجد بيانات عميل غير متطابقة ضمن المهام. راجع الارتباط قبل التصحيح.';
    private const FUNDED = 'يوجد تمويل مسجّل. راجع حركة التمويل مع المحاسبة قبل تغيير العميل.';
    private const BILLED = 'يوجد ارتباط بالتسعير أو الفوترة. راجع المستند المرتبط قبل تغيير العميل.';

    public static function previewCustomerCorrection(User $actor, array $input): array
    {
        abort_unless(TaskQueueTransfer::canManageStore($actor), 403);
        $values = Validator::make($input, ['taskId' => 'required|string|max:190'])->validate();
        return self::correctionScope($actor, $values['taskId'])[0];
    }

    public static function correctCustomer(User $actor, array $input): array
    {
        abort_unless(TaskQueueTransfer::canManageStore($actor), 403);
        $values = Validator::make($input, [
            'taskId' => 'required|string|max:190', 'customerId' => 'required|string|max:190',
            'customerName' => 'sometimes|required|string|max:500',
            'previewKey' => 'required|string|size:64', 'requestId' => 'required|string',
        ])->validate();

        return R19Store::commit($actor, 'tasks:correct-customer', $values, function (string $tx) use ($actor, $values) {
            // R19Store has acquired the business lock and reloaded the account.
            abort_unless(TaskQueueTransfer::canManageStore($actor), 403);
            [$preview, $package, $versions] = self::correctionScope($actor, $values['taskId']);
            abort_unless(hash_equals($preview['previewKey'], $values['previewKey']), 409, self::CHANGED_SCOPE);
            $target = self::activeCustomer($values['customerId']);
            abort_unless(CustomerWork::canReadCustomer($actor, $target->document()), 403);
            abort_if((string) $target->id === $preview['customerId'], 422, 'العميل المحدّد هو العميل الحالي.');
            $name = $target->data['name'];
            abort_if(isset($values['customerName']) && $values['customerName'] !== $name, 409,
                'تغيّر اسم العميل المختار. حدّث قائمة العملاء قبل التأكيد.');
            $before = ['customerId' => $preview['customerId'], 'customer' => $preview['customer']];
            $after = ['customerId' => (string) $target->id, 'customer' => $name];
            if ($package) {
                $package['customerId'] = (string) $target->id;
                R19Store::put(self::PREFIX.$package['id'], $package, $package['_version']);
                Audit::record($actor, 'sales', 'customer-packages', $package['id'], 'correct-customer', $before, $after, $tx);
            }
            // Patch only the identity fields. Do not rebuild projected tasks or trigger a workflow transition.
            foreach ($versions as $id => $version) {
                $changed = DB::update(
                    "UPDATE tasks SET customer_id = ?, data = json_set(data, '$.customerId', ?, '$.customer', ?),
                        version = version + 1, updated_at = ? WHERE id = ? AND version = ?",
                    [$after['customerId'], $after['customerId'], $name, now(), (string) $id, $version]
                );
                abort_unless($changed === 1, 409, self::CHANGED_SCOPE);
                Audit::record($actor, 'tasks', 'tasks', (string) $id, 'correct-customer', $before, $after, $tx);
            }
            return $after + array_intersect_key($preview, array_flip(['taskId', 'packageId', 'roots', 'branches']));
        });
    }

    /** The selection is server-derived, never a client-supplied list of task IDs. */
    private static function correctionScope(User $actor, string $id): array
    {
        $task = Task::findOrFail($id);
        abort_unless(RecordAccess::readable($actor, 'tasks', $task->document(), 'details'), 403);
        abort_if($task->parent_id || !empty($task->data['parentTaskId']) || !empty($task->data['sharedRootTaskId']),
            409, 'افتح المهمة الرئيسية من قسم المهمات لتغيير العميل.');
        $packageId = $task->data['customerPackageId'] ?? null;
        $package = $packageId ? self::find($packageId) : null;
        $source = CustomerWork::taskCustomer($task);
        abort_unless($source && CustomerWork::canReadCustomer($actor, $source->document()), 409, self::CUSTOMER_CONFLICT);
        $customerId = (string) $source->id;
        $customer = $source->data['name'];
        if ($package) {
            abort_unless((string) $package['customerId'] === $customerId, 409, self::CUSTOMER_CONFLICT);
            abort_if(!empty($package['finishedAt']), 409, 'لا يمكن تغيير عميل باقة منتهية.');
            abort_if((float) ($package['spentAmount'] ?? 0) > 0, 409, self::FUNDED);
            abort_if(self::invoices([$packageId]), 409, self::BILLED);
            $level = Task::where('data->customerPackageId', $packageId)->get();
        } else {
            $level = [$task];
        }
        $query = TaskReadQuery::forDatabase();
        $seen = $versions = $parents = [];
        $roots = 0;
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
                if (!$parents) $roots++;
                $versions[$key] = $row->version;
            }
            $parents = $next;
            $level = $query->childrenOf(array_map('strval', array_keys($next)), forCancellation: true);
        }
        abort_unless(isset($versions[$id]), 409, 'المهمة ملغاة أو محذوفة.');
        $ids = array_keys($versions);
        abort_if(self::hasTaskInvoices($ids, ignoreCancelled: true), 409, self::BILLED);
        foreach (array_chunk($ids, 400) as $chunk) {
            abort_if(Invoice::whereIn('data->finance21->pricedTaskId', array_map('strval', $chunk))
                ->where(fn ($q) => $q->whereNull('data->finance21->status')->orWhere('data->finance21->status', '!=', 'cancelled'))
                ->exists(), 409, self::BILLED);
        }
        abort_if(PublishingPaymentCards::hasTaskFunding($ids), 409, self::FUNDED);
        $preview = [
            'taskId' => $id, 'version' => $task->version, 'customerId' => $customerId, 'customer' => $customer,
            'packageId' => $packageId, 'packageNumber' => $package['number'] ?? null, 'packageName' => $package['name'] ?? null,
            'roots' => $roots, 'branches' => count($versions) - $roots,
        ];
        $preview['previewKey'] = R19Store::hash([$actor->id, $preview, $package['_version'] ?? null, $versions]);
        return [$preview, $package, $versions];
    }

    private static function guardCustomerDocuments(Task $row, array $data): void
    {
        abort_if($row->quotation_id || !empty($data['salesOrderId']) || !empty($data['salesOrderNo']),
            409, 'المهمة مرتبطة بأمر مبيعات. راجع العميل في أمر المبيعات أولاً.');
        abort_if(!empty($data['finance21InvoiceId']) || !empty($data['finance21ExternalInvoice'])
            || in_array($data['pricingStatus'] ?? '', ['pending', 'approved', 'free'], true)
            || array_intersect([$row->status, $data['status'] ?? ''], [
                'invoiced', 'awaiting_invoice', 'archived', 'archived_invoiced', 'archived_no_invoice',
            ]), 409, self::BILLED);
        $receipts = [$data['socialFlow'] ?? [], $data['followUp'] ?? [], $data['pendingPublication'] ?? []];
        foreach ($data['history'] ?? [] as $event) {
            if (isset($event['previousPublication'])) $receipts[] = $event['previousPublication'];
        }
        while ($receipts) {
            $receipt = array_pop($receipts);
            abort_if((float) ($receipt['spentAmount'] ?? 0) > 0, 409, self::FUNDED);
            foreach ($receipt['previousPublications'] ?? [] as $older) $receipts[] = $older;
        }
    }
}
