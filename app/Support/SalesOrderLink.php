<?php

namespace App\Support;

use App\Models\{AuditEvent, Customer, Invoice, Quotation, Task, User};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Attach existing work without re-running assignment, timers, chat or approval transitions. */
final class SalesOrderLink
{
    private const STALE = 'تغيّرت المهمة أو أمر البيع أو حالة الفوترة. حدّث القائمة وراجع الاختيار.';

    private static function check(User $actor, Quotation $order): array
    {
        abort_unless(RecordAccess::readable($actor, 'quotations', $order->document(), 'details')
            && $actor->canCreateGeneralTask()
            && ($actor->allows('sales', 'edit') || SalesCustomerScope::canWork($actor, 'edit')), 403);
        $work = SalesOrderWork::summary($actor, $order);
        abort_unless($work['canLink'], 409, self::STALE);
        $customer = Customer::find($order->customer_id);
        abort_unless($customer && empty($customer->data['deletedAt'])
            && ($customer->data['name'] ?? null) === ($order->data['customer'] ?? ''), 409, self::STALE);
        return $work;
    }

    /** A creator may have sent work to another department and lost access to
     * its detail screen. Only return a short reference, never the task document. */
    private static function visible(User $actor, Task $task, array $legacy): bool
    {
        $data = $task->data;
        if (RecordAccess::taskDepartmentAccess($actor, $task->department, 'details') === 'none') return false;
        $creator = $data['creatorId'] ?? null;
        return ($creator ? (string)$creator === (string)$actor->id : isset($legacy[$task->id]))
            || RecordAccess::readable($actor, 'tasks', $task->document(), 'details');
    }

    private static function eligible(Task $row, Quotation $order): bool
    {
        $data = $row->data;
        $allowed = ['new','in_progress','completed','awaiting_invoice','shared_container'];
        return (string)($data['id'] ?? $row->id) === (string)$row->id
            && !$row->quotation_id && empty($data['salesOrderId']) && empty($data['salesOrderNo'])
            && empty($data['customerPackageId']) && empty($data['packageItemType']) && !PersonalTask::matches($data)
            && empty($data['archivedAt']) && empty($data['deletedAt']) && empty($data['finance21InvoiceId'])
            && empty($data['finance21ExternalInvoice']) && ($data['pricingStatus'] ?? null) !== SalesOrderWork::PRICING
            && in_array($data['status'] ?? $row->status, $allowed, true)
            && (!$row->status || in_array($row->status, $allowed, true))
            && (!$row->customer_id || $row->customer_id === $order->customer_id)
            && (blank($data['customerId'] ?? null) || (string)$data['customerId'] === $order->customer_id)
            && (blank($data['customer'] ?? null) || $data['customer'] === $order->data['customer']);
    }

    /** Index live references once, including draft invoices and older numeric IDs. */
    private static function billed(): array
    {
        $ids = [];
        $rows = Invoice::where(fn ($q) => $q->whereNotNull('data->finance21->taskIds')
                ->orWhereNotNull('data->finance21->pricedTaskId'))
            ->select(['data->finance21->taskIds as refs', 'data->finance21->pricedTaskId as priced',
                'data->finance21->status as state', 'data->status as label'])
            ->withCasts(['refs'=>'array'])->cursor();
        foreach ($rows as $invoice) {
            if ($invoice->state === 'cancelled' || (!$invoice->state && $invoice->label === 'ملغاة')) continue;
            foreach ((array)$invoice->refs as $id) if (is_scalar($id)) $ids[(string)$id] = true;
            if (filled($invoice->priced)) $ids[(string)$invoice->priced] = true;
        }
        return $ids;
    }

    /** Load the same family for preview and confirmation. Read descendants in
     * batches and reject a mixed, already billed or previously linked family. */
    private static function families(User $actor, Quotation $order, ?string $only = null): \Generator
    {
        $roots = Task::whereNull('parent_id')->whereNull('quotation_id')
            ->where(fn ($q) => $q->where('customer_id', $order->customer_id)
                ->orWhere(fn ($q) => $q->whereNull('customer_id')->where('data->customerId', $order->customer_id)));
        if ($only !== null) $roots->whereKey($only)->lockForUpdate();
        $billed = null;
        $reader = TaskReadQuery::forDatabase();
        foreach ($roots->orderByDesc('created_at')->orderBy('id')->lazy(80)->chunk(80) as $batch) {
            $batch = $batch->filter(fn ($row) => empty($row->data['parentTaskId']) && empty($row->data['sharedRootTaskId'])
                && empty($row->data['sharedDistributionChild']) && self::eligible($row, $order))->all();
            if (!$batch) continue;
            $legacyIds = [];
            foreach ($batch as $row) if (empty($row->data['creatorId'])) $legacyIds[] = $row->id;
            $legacy = $legacyIds ? array_fill_keys(AuditEvent::where('actor_id', $actor->id)
                ->where('resource','tasks')->where('action','create')->whereIn('record_id', $legacyIds)
                ->pluck('record_id')->all(), true) : [];
            $trees = $owners = $children = $invalid = [];
            foreach ($batch as $root) {
                $id = $root->id;
                if (!self::visible($actor, $root, $legacy)) continue;
                $billed ??= self::billed();
                if (isset($billed[$id])) continue;
                $trees[$id] = [$id => $root];
                $owners[$id] = $id;
            }
            $parents = array_keys($trees);
            while ($parents) {
                $next = [];
                foreach ($reader->childrenOf(array_map('strval', $parents), forCancellation: true) as $row) {
                    $data = $row->data;
                    $parent = $row->parent_id ?: ($data['parentTaskId'] ?? '');
                    $owner = $owners[$parent] ?? null;
                    if ($owner === null || isset($invalid[$owner])) continue;
                    if (isset($billed[$row->id]) || !empty($data['finance21InvoiceId']) || !empty($data['finance21ExternalInvoice'])
                        || in_array($data['pricingStatus'] ?? '', ['approved','free'], true)
                        || (filled($data['parentTaskId'] ?? null) && (string)$data['parentTaskId'] !== $parent)) {
                        $invalid[$owner] = true;
                        continue;
                    }
                    if (!empty($data['deletedAt']) || in_array($data['status'] ?? $row->status, ['cancelled','canceled'], true)) continue;
                    if (isset($owners[$row->id]) || !self::eligible($row, $order)) {
                        $invalid[$owner] = true;
                        continue;
                    }
                    $owners[$row->id] = $owner;
                    $trees[$owner][$row->id] = $row;
                    $children[$parent][] = $row->id;
                    $next[] = $row->id;
                }
                $parents = $next;
            }
            foreach ($trees as $id => $tree) {
                if (isset($invalid[$id])) continue;
                $done = $versions = [];
                foreach (array_reverse($tree, true) as $key => $node) {
                    $data = $node->data;
                    $versions[$key] = $node->version;
                    $done[$key] = SalesOrderWork::finished($data + ['status'=>$node->status],
                        !empty($data['sharedDistributionRoot']) || !empty($data['sharedTeamContainer']), $children[$key] ?? [], $done);
                }
                yield [$tree[$id], $tree, $versions, $done[$id]];
            }
        }
    }

    private static function key(Quotation $order, array $work, Task $task, array $versions): string
    {
        ksort($versions);
        return R19Store::hash([$order->id, $order->version, $work['version'], $task->id, $versions]);
    }

    public static function candidates(User $actor, string $id): array
    {
        $order = Quotation::findOrFail($id);
        $work = self::check($actor, $order);
        $items = [];
        foreach (self::families($actor, $order) as [$task, $tree, $versions, $done]) {
            $data = $task->data;
            $items[] = ['id'=>$task->id, 'taskNo'=>$data['taskNo'] ?? $data['number'] ?? $task->id,
                'title'=>$data['title'] ?? '', 'done'=>$done, 'children'=>count($tree)-1,
                'department'=>$data['closedFromDepartment'] ?? $data['followUpFromDepartment'] ?? $task->department ?? '',
                'reviewKey'=>self::key($order, $work, $task, $versions)];
        }
        return $items;
    }

    public static function attach(User $actor, array $input): array
    {
        return DB::transaction(function () use ($actor, $input) {
            $user = SalesOrderWork::lockedActor($actor);
            $order = Quotation::lockForUpdate()->findOrFail($input['id']);
            $work = self::check($user, $order);
            $family = self::families($user, $order, $input['taskId'])->current();
            abort_unless($family, 409, self::STALE);
            [$root, $tree, $versions] = $family;
            abort_unless(hash_equals(self::key($order, $work, $root, $versions), $input['reviewKey']), 409, self::STALE);

            $tx = (string)Str::ulid();
            $at = now()->toIso8601String();
            $link = ['salesOrderId'=>$order->id, 'salesOrderNo'=>$work['number'], 'pricingStatus'=>SalesOrderWork::PRICING];
            foreach ($tree as $row) {
                $before = $row->data;
                $history = $before['history'] ?? [];
                $history[] = ['text'=>'رُبطت المهمة بأمر البيع '.$work['number'].' للفوترة ضمن الأمر.', 'time'=>$at, 'by'=>$user->name];
                $fields = ['quotation_id'=>$order->id, 'version'=>$row->version + 1,
                    'data->updatedAt'=>$at, 'data->updatedBy'=>$user->name, 'data->history'=>$history];
                foreach ($link as $field => $value) $fields['data->'.$field] = $value;
                if (!$row->parent_id && !empty($before['parentTaskId'])) $fields['parent_id'] = $before['parentTaskId'];
                abort_unless(Task::whereKey($row->id)->where('version', $row->version)->update($fields) === 1, 409, self::STALE);
                Audit::record($user, 'tasks', 'tasks', $row->id, 'link-sales-order',
                    array_intersect_key($before, $link), $link, $tx);
            }
            Audit::record($user, 'sales', 'quotations', $order->id, 'link-task', null,
                ['taskId'=>$root->id,'children'=>count($tree)-1], $tx);
            DB::table('app_locks')->where('id','business')->increment('revision');
            return SalesOrderWork::summary($user, $order);
        }, 3);
    }
}
