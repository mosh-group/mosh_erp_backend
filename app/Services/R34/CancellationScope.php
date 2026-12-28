<?php

namespace App\Services\R34;

use App\Models\{Task, User};
use App\Support\{CustomerPackages, R19Store, RecordAccess, TaskQueueTransfer, TaskReadQuery};
use Illuminate\Support\Arr;

/** A preview is advisory. Rebuild the same scope under the business lock before every write. */
final class CancellationScope
{
    private const LINKS = 'روابط المهام الفرعية غير متطابقة. راجع ارتباطها قبل الإلغاء.';
    private const ACCESS = 'تتضمن المهمة فروعاً خارج صلاحياتك. اطلب من المدير العام مراجعة الإلغاء.';
    private const BILLING = 'توجد مهمة مرتبطة بالفوترة أو الأرشيف المحاسبي. لن تُلغى أي مهمة.';
    public const CHANGED = 'تغيّرت المهمة أو مهامها الفرعية. راجع القائمة مجدداً قبل تأكيد الإلغاء.';

    /** @param list<Task> $rows Descendants only, in breadth-first order. */
    private function __construct(
        private readonly string $rootTaskId,
        public readonly array $rows = [],
        public readonly array $children = [],
        public readonly ?string $token = null,
        public readonly ?string $blockedReason = null,
        public readonly ?string $pricingWarning = null,
    ) {}

    private static function protectedTask(Task $row, array $data): bool
    {
        return !empty($data['finance21InvoiceId']) || !empty($data['finance21ExternalInvoice'])
            || in_array($data['pricingStatus'] ?? '', ['approved', 'free'], true)
            || array_intersect([$row->status, $data['status'] ?? ''],
                ['invoiced', 'awaiting_invoice', 'archived', 'archived_invoiced', 'archived_no_invoice']) !== [];
    }

    public static function inspect(User $actor, Task $root, bool $direct): self
    {
        $id = (string) $root->id;
        $rootData = $root->document();
        if ((string) $rootData['id'] !== $id || Cancellation::cancelled(['status' => $root->status])
            || ($root->parent_id && !empty($rootData['parentTaskId']) && (string) $root->parent_id !== (string) $rootData['parentTaskId'])) {
            return new self($id, blockedReason: self::LINKS);
        }
        $query = TaskReadQuery::forDatabase();
        $parents = [$id];
        $seen = [$id => true];
        $rows = $children = $versions = [];
        $admin = $direct && TaskQueueTransfer::canManageStore($actor);
        $blocked = !$admin && self::protectedTask($root, $rootData) ? self::BILLING : null;
        for ($depth = 1; $parents; $depth++) {
            $next = [];
            foreach ($query->childrenOf($parents, forCancellation: true) as $child) {
                $childId = (string) $child->id;
                $data = $child->document();
                $parentId = (string) (($data['parentTaskId'] ?? '') ?: $child->parent_id);
                if (isset($seen[$childId]) || (string) $data['id'] !== $childId
                    || !in_array($parentId, $parents, true)
                    || ($child->parent_id && (string) $child->parent_id !== $parentId)) {
                    return new self($id, blockedReason: self::LINKS);
                }
                $seen[$childId] = true;
                // Walk past earlier cancellations, but never overwrite their reason or history.
                $next[] = $childId;
                if (!empty($data['deletedAt'])) continue;
                $columnCancelled = Cancellation::cancelled(['status' => $child->status]);
                $cancelled = Cancellation::cancelled($data);
                if ($child->status && isset($data['status']) && $cancelled !== $columnCancelled) {
                    return new self($id, blockedReason: self::LINKS);
                }
                if ($cancelled || $columnCancelled) continue;
                $allowed = $direct ? RecordAccess::readable($actor, 'tasks', $data, 'details')
                    : Cancellation::manager($actor, $data);
                if (!$allowed) return new self($id, blockedReason: self::ACCESS);

                if (!$admin && self::protectedTask($child, $data)) $blocked = self::BILLING;
                $rows[] = $child;
                $versions[] = $child->version;
                $children[] = ['id' => $childId, 'parentTaskId' => $parentId, 'depth' => $depth]
                    + Arr::only($data, ['title', 'taskNo', 'number', 'department', 'sharedDepartment',
                        'assignee', 'customer', 'status', 'employeeState', 'returnedForRevision', 'assignmentMode', 'dueDate']);
            }
            $parents = $next;
        }

        // Consent covers this actor, selected root, links, visible details and row versions.
        $consent = [
            (string) $actor->id, $id, $root->version, $root->parent_id, Cancellation::fingerprint($rootData), $children, $versions,
        ];
        $warning = null;
        if ($admin) {
            $review = CancellationFinance::forTask($root, $rows);
            $blocked = $review->blockedReason;
            if (!$blocked && ($review->priced || $review->reversed)) {
                $warning = trim(($review->priced ? 'يرتبط هذا العمل بتسعير أو طلب تسعير. سيُستبعد العمل الملغى من الفوترة ويُحفظ التسعير في السجل. ' : '')
                    .($review->reversed ? CancellationFinance::REVERSED : ''));
                $consent[] = $review->versions;
            }
        } else {
            // Associative keys preserve support for older numeric IDs in invoice taskIds.
            $ids = array_keys(array_fill_keys([$id, ...array_column($children, 'id')], true));
            if (CustomerPackages::hasTaskInvoices($ids, ignoreCancelled: true)) $blocked = self::BILLING;
        }
        $token = ($children || $warning) && !$blocked
            ? hash_hmac('sha256', R19Store::hash($consent), (string) config('app.key')) : null;
        return new self($id, $rows, $children, $token, $blocked, $warning);
    }

    public function preview(User $actor, Task $root): array
    {
        $parentId = ($root->data['parentTaskId'] ?? '') ?: $root->parent_id;
        $parent = $parentId ? Task::find($parentId) : null;
        $visible = $parent && empty($parent->data['deletedAt'])
            && RecordAccess::readable($actor, 'tasks', $parent->document(), 'details');
        return ['rootTaskId' => $this->rootTaskId, 'parentTaskId' => $visible ? (string) $parent->id : null,
            'children' => $this->children,
            'token' => $this->token, 'blockedReason' => $this->blockedReason]
            + ($this->pricingWarning ? ['pricingWarning' => $this->pricingWarning] : []);
    }

    public function matches(?string $token): bool
    {
        return !$this->blockedReason && ($this->token === null ? $token === null
            : $token !== null && hash_equals($this->token, $token));
    }

    public function requireConfirmation(array $input): void
    {
        abort_unless($this->matches($input['cascadeToken'] ?? null), 409, $this->blockedReason ?? self::CHANGED);
        abort_if($this->pricingWarning && ($input['confirmPricing'] ?? false) !== true, 409,
            'راجع الأثر المالي وأكّد الإلغاء قبل المتابعة.');
    }
}
