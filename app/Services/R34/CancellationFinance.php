<?php

namespace App\Services\R34;

use App\Models\{Invoice, Task};
use App\Support\{CustomerPackages, TaskPricing};

/** Admin-only review. Pricing can be retained. Invoices and funding must be resolved separately. */
final readonly class CancellationFinance
{
    private const BILLING = 'يرتبط العمل بفاتورة أو مسودة أو أرشيف محاسبي. راجع المحاسبة قبل الإلغاء أو الاستعادة.';
    public const REVERSED = 'عُكس التمويل بالكامل. ستبقى الحركات الأصلية والعكسية محفوظة في سجل البطاقة.';
    private const LINKS = 'تغيّر ارتباط المهمة بالمهمة الأم أو الباقة. راجع الارتباط قبل المتابعة.';

    private function __construct(
        public ?string $blockedReason = null,
        public bool $priced = false,
        public array $versions = [],
        public bool $reversed = false,
    ) {}

    /** A subtask may be covered by a parent's invoice even without a finance reference on the subtask. */
    public static function forTask(Task $root, array $descendants): self
    {
        $tasks = [$root, ...$descendants];
        $seen = array_fill_keys(array_map(fn (Task $row) => $row->id, $tasks), true);
        while ($parentId = ($root->data['parentTaskId'] ?? '') ?: $root->parent_id) {
            if (isset($seen[$parentId]) || ($root->parent_id && $root->parent_id !== $parentId)
                || !empty($root->data['customerPackageId'])) return new self(self::LINKS);
            $root = Task::find($parentId);
            if (!$root) return new self(self::LINKS);
            $seen[$parentId] = true;
            $tasks[] = $root;
        }
        $packageId = $root->data['customerPackageId'] ?? null;
        $package = $packageId ? CustomerPackages::cancellationAgreement($packageId) : null;
        if ($packageId && !$package) return new self(self::LINKS);
        return self::review($tasks, $package);
    }

    /** @param Task[] $tasks Full task rows, including active descendants. */
    public static function review(array $tasks, ?array $package): self
    {
        $priced = isset($package['pricing']);
        $versions = $orders = $numbers = [];
        foreach ($tasks as $task) {
            $data = $task->data;
            if (!empty($data['customerPackageId']) && $data['customerPackageId'] !== ($package['id'] ?? null)) {
                return new self(self::LINKS);
            }
            if (!empty($data['finance21InvoiceId']) || !empty($data['finance21ExternalInvoice'])
                || array_intersect([$task->status, $data['status'] ?? ''], ['invoiced', 'archived_invoiced', 'archived', 'archived_no_invoice'])
                || (!empty($data['archivedAt']) && !Cancellation::cancelled($data))) return new self(self::BILLING);
            $versions[(string) $task->id] = $task->version;
            if ($task->quotation_id) $orders[] = $task->quotation_id;
            if (!empty($data['salesOrderId'])) $orders[] = $data['salesOrderId'];
            if (!empty($data['salesOrderNo'])) $numbers[] = $data['salesOrderNo'];
            if (in_array($data['pricingStatus'] ?? '', ['approved', 'free', 'pending'], true)
                || ($data['status'] ?? '') === 'awaiting_invoice') $priced = true;
        }
        $ids = array_keys($versions);
        [$blocked, $reversed] = CancellationFunding::inspect($tasks, $package);
        if ($blocked) return new self($blocked);
        if (CustomerPackages::hasTaskInvoices($ids, ignoreCancelled: true)) return new self(self::BILLING);
        // Legacy documents can link only through the approved task, agreement or sales order.
        $links = ['data->finance21->customerPackageId' => $package ? [$package['id']] : [],
            'data->finance21->pricedTaskId' => array_map('strval', $ids), 'quotation_id' => $orders,
            'data->finance21->sourceId' => $orders, 'data->source' => [...$orders, ...$numbers]];
        foreach ($links as $field => $values) {
            foreach (array_chunk(array_unique($values), 400) as $batch) {
                if (Invoice::whereIn($field, $batch)->where(fn ($q) => $q->whereNull('data->finance21->status')
                    ->orWhere('data->finance21->status', '!=', 'cancelled'))->exists()) return new self(self::BILLING);
            }
        }
        $prices = TaskPricing::versions($ids);
        return new self(null, $priced || $prices || $orders || $numbers,
            [$package['_version'] ?? null, $versions, $prices, $reversed], (bool) $reversed);
    }
}
