<?php

namespace App\Support;

use App\Models\{Invoice, Quotation, Setting, Task, User};
use Illuminate\Support\Facades\DB;

/** One sales order can fund several independent deliverables. Only the order
 * carries amounts. A root represents one deliverable including its descendants. */
final class SalesOrderWork
{
    public const PRICING = 'sales_order';

    private static function key(string $id): string
    {
        return '_sales_work_'.hash('sha256', $id);
    }

    /** Serialize with task writes, client confirmations and accounting drafts. */
    public static function lockedActor(User $actor): User
    {
        $lock = DB::table('app_locks')->where('id','business');
        abort_unless(DB::connection()->getDriverName() === 'sqlite'
            ? $lock->increment('revision', 0) : $lock->lockForUpdate()->first(), 503);
        $user = $actor->fresh();
        abort_unless($user && $user->active && !$user->must_change && $user->auth_version === $actor->auth_version
            && $user->employee_id === $actor->employee_id, 403);
        return $user;
    }

    public static function choose(User $actor, array $input): array
    {
        return DB::transaction(function () use ($actor, $input) {
            $user = self::lockedActor($actor);
            $id = $input['id'];
            $order = Quotation::lockForUpdate()->findOrFail($id);
            abort_unless(RecordAccess::readable($user, 'quotations', $order->document(), 'details')
                && ($user->allows('sales','edit') || SalesCustomerScope::canWork($user,'edit')), 403);
            $before = self::summary($user, $order);
            abort_unless($before['canMarkNoWork'] && $before['version'] === $input['version']
                && $before['withoutTasks'] !== $input['withoutTasks'], 409, 'تغيّرت حالة الأمر. حدّث بياناته وراجع مهامه.');
            $choice = ['orderId'=>$id, 'withoutTasks'=>$input['withoutTasks'], 'by'=>(string)$user->id,
                'at'=>now()->toIso8601String()];
            R19Store::put(self::key($id), $choice, $input['version']);
            Audit::record($user, 'sales', 'quotations', $id, $choice['withoutTasks'] ? 'without_tasks' : 'require_tasks',
                ['withoutTasks'=>$before['withoutTasks']], $choice);
            DB::table('app_locks')->where('id','business')->increment('revision');
            return self::summary($user, $order);
        }, 3);
    }

    public static function withoutTasks(string $id): bool
    {
        return (Setting::valueOf(self::key($id))['withoutTasks'] ?? false) === true;
    }

    public static function managed(array $quote): bool
    {
        return ($quote['status'] ?? '') === 'order' && ($quote['salesReview']['state'] ?? '') === 'approved';
    }

    public static function inherit(Task $parent, array &$task): void
    {
        $id = (string) ($parent->quotation_id ?: ($parent->data['salesOrderId'] ?? ''));
        abort_if(filled($task['salesOrderId'] ?? null) && $task['salesOrderId'] !== $id, 422,
            'أمر بيع المهمة الفرعية يختلف عن المهمة الأم.');
        if (!$id) return;
        $task['salesOrderId'] = $id;
        $task['salesOrderNo'] = $parent->data['salesOrderNo'] ?? '';
        foreach (['customerId', 'customer'] as $field) {
            $value = $field === 'customerId' ? $parent->customer_id : ($parent->data['customer'] ?? '');
            if (blank($value)) continue;
            abort_if(filled($task[$field] ?? null) && (string)$task[$field] !== (string)$value, 422,
                'عميل المهمة الفرعية يختلف عن أمر البيع.');
            $task[$field] = $value;
        }
    }

    public static function guard(User $actor, ?array $old, array &$task): void
    {
        $id = $task['salesOrderId'] ?? '';
        if ($old) {
            abort_if(($old['salesOrderId'] ?? '') !== $id, 409, 'لا يمكن تبديل أمر البيع المرتبط بالمهمة.');
            if (!$id) return;
            foreach (['parentTaskId', 'salesOrderNo'] as $key) {
                abort_if(($old[$key] ?? '') !== ($task[$key] ?? ''), 409, 'لا يمكن نقل مهمة إلى أمر بيع آخر.');
            }
            // Reading, discussing or attaching a file must not re-query billing.
            $keys = array_flip(['status','employeeState','deletedAt','finance21InvoiceId','finance21ExternalInvoice','returnedForRevision','sharedDistributionRoot','sharedTeamContainer']);
            if (array_intersect_key($task, $keys) === array_intersect_key($old, $keys)) return;
        }
        if (!$id) return;
        abort_if(!empty($task['customerPackageId']) || PersonalTask::matches($task), 422,
            'لا تجمع بين أمر بيع وباقة أو مهمة شخصية.');
        $order = Quotation::findOrFail($id);
        $quote = $order->data;
        if (!$old && empty($task['parentTaskId'])) {
            abort_unless(RecordAccess::readable($actor, 'quotations', $order->document(), 'details'), 403);
            $task['salesOrderNo'] = $quote['number'] ?? '';
            $task['origin'] = 'أمر مبيعات';
        }
        if (!self::managed($quote)) return; // Outstanding legacy jobs keep their original pricing and billing flow.
        if (!$old) {
            if (empty($task['parentTaskId'])) {
                abort_unless($actor->canCreateGeneralTask()
                    && ($actor->allows('sales','edit') || SalesCustomerScope::canWork($actor,'edit')), 403);
            }
            abort_if(self::withoutTasks((string)$id), 409, 'الأمر محدّد بدون مهام. أعد تفعيل إنشاء المهام من أمر البيع أولاً.');
            abort_unless(($task['status'] ?? 'in_progress') === 'in_progress'
                || (($task['status'] ?? '') === 'shared_container' && !empty($task['sharedTeamContainer'])), 422);
            abort_if(!empty($task['deletedAt']), 422);
            $task['pricingStatus'] = self::PRICING;
        }
        $billed = Invoice::where('quotation_id', (string)$order->id)
            ->where('data->finance21->status', '!=', 'cancelled')->first(['id','data->finance21->status as state']);
        if (($task['status'] ?? '') === 'archived_invoiced') {
            abort_unless($billed && $billed->state === 'posted'
                && ($task['finance21InvoiceId'] ?? '') === 'INV:'.$billed->id && empty($task['finance21ExternalInvoice']),
                409, 'اربط الفاتورة المرحّلة لأمر البيع.');
            return;
        }
        abort_if($billed, 409, 'لأمر البيع فاتورة قائمة. راجع المحاسبة قبل تغيير المهام.');
        abort_if(in_array($task['status'] ?? '', ['invoiced','archived_no_invoice'], true)
            || !empty($task['finance21InvoiceId']) || !empty($task['finance21ExternalInvoice']), 409,
            'تُفوتر المهام مع أمر البيع فقط.');
    }

    public static function summary(User $actor, Quotation $order): array
    {
        $item = self::collect([$order])[$order->id];
        $edit = !$item['invoice'] && !isset($item['reason'])
            && ($actor->allows('sales','edit') || SalesCustomerScope::canWork($actor,'edit'));
        $item['canCreate'] = $edit && !$item['withoutTasks'] && $actor->canCreateGeneralTask()
            && (self::managed($order->data) || !$item['count']);
        $item['canLink'] = $item['canCreate'] && self::managed($order->data) && filled($order->customer_id);
        $item['canMarkNoWork'] = $edit && !$item['count'] && self::managed($order->data);
        unset($item['invoice'], $item['versions']);
        return $item;
    }

    /** Fetch narrow projections, not task attachments, chat or private pricing.
     * Each breadth-first level is batched, including children created before
     * salesOrderId was consistently propagated. */
    public static function collect(array $orders): array
    {
        if (!$orders) return [];
        $items = $byNumber = [];
        foreach ($orders as $order) {
            $id = (string)$order->id;
            $number = (string)($order->data['number'] ?? $id);
            $items[$id] = compact('id', 'number') + ['tasks'=>[], 'invoice'=>null, 'versions'=>[],
                'version'=>0,'withoutTasks'=>false];
            $byNumber[$number] = $id;
        }
        $ids = array_map('strval', array_keys($items));
        foreach (Setting::whereIn('id', array_map(self::key(...), $ids))->get() as $setting) {
            $id = $setting->value['orderId'];
            $items[$id]['withoutTasks'] = $setting->value['withoutTasks'] === true;
            $items[$id]['version'] = $setting->version;
        }
        $nodes = $children = $roots = $owners = [];
        $fields = ['id','parent_id','version','status','department','customer_id','data->title as title',
            'data->taskNo as taskNo','data->number as taskNumber','data->employeeState as execution',
            'data->sharedDistributionRoot as shared','data->sharedTeamContainer as team','data->returnedForRevision as returned',
            'data->deletedAt as deleted','data->status as workStatus','data->customer as customerName',
            'data->salesOrderId as orderRef','quotation_id','data->closedFromDepartment as closedFrom',
            'data->followUpFromDepartment as followedFrom'];
        foreach (array_chunk($ids, 400) as $chunk) {
            $rows = Task::whereNull('parent_id')->where(fn ($q) => $q->whereIn('quotation_id', $chunk)
                ->orWhereIn('data->salesOrderId', $chunk))->get($fields);
            foreach ($rows as $node) {
                if (!self::live($node)) continue;
                $owner = $node->quotation_id ?: $node->orderRef;
                if (!isset($items[$owner])) continue;
                $owners[$node->id] = $owner;
                $roots[$owner][] = $node->id;
                $nodes[$node->id] = $node;
            }
        }
        $next = array_keys($nodes);
        while ($next) {
            $batch = $next;
            $next = [];
            foreach (array_chunk($batch, 400) as $chunk) {
                foreach (Task::whereIn('parent_id', $chunk)->get($fields) as $node) {
                    if (isset($nodes[$node->id]) || !self::live($node)) continue;
                    $owner = $owners[$node->parent_id];
                    $owners[$node->id] = $owner;
                    $items[$owner]['versions']['child:'.$node->id] = $node->version;
                    $nodes[$node->id] = $node;
                    $children[$node->parent_id][] = $node->id;
                    $next[] = $node->id;
                }
            }
        }
        // Children were loaded after their parent. Resolve leaves first.
        $done = [];
        foreach (array_reverse($nodes, true) as $key => $node) {
            $sub = $children[$key] ?? [];
            $container = filter_var($node->shared, FILTER_VALIDATE_BOOLEAN) || filter_var($node->team, FILTER_VALIDATE_BOOLEAN);
            $done[$key] = self::finished([
                'status'=>$node->workStatus ?? $node->status, 'employeeState'=>$node->execution,
                'returnedForRevision'=>filter_var($node->returned, FILTER_VALIDATE_BOOLEAN),
            ], $container, $sub, $done);
        }
        foreach ($orders as $order) {
            $id = (string)$order->id;
            foreach ($roots[$id] ?? [] as $key) {
                $node = $nodes[$key];
                if (($node->customer_id && $node->customer_id !== $order->customer_id)
                    || ($node->customerName && $node->customerName !== ($order->data['customer'] ?? ''))) {
                    $items[$id]['reason'] = 'راجع ارتباط العميل بمهام أمر البيع.';
                    continue;
                }
                $items[$id]['tasks'][] = ['id'=>(string)$key,'taskNo'=>$node->taskNo ?: ($node->taskNumber ?: (string)$key),
                    'title'=>$node->title ?? '', 'department'=>$node->closedFrom ?: ($node->followedFrom ?: $node->department),
                    'done'=>$done[$key]];
                $items[$id]['versions'][$key] = $node->version;
            }
        }
        $invoices = Invoice::where(fn ($q) => $q->whereNotNull('quotation_id')
            ->orWhereNotNull('data->finance21->sourceId')->orWhereNotNull('data->source'));
        if (count($ids) <= 100) {
            $invoices->where(fn ($q) => $q->whereIn('quotation_id', $ids)->orWhereIn('data->finance21->sourceId', $ids)
                ->orWhereIn('data->source', array_merge($ids, array_keys($byNumber))));
        }
        foreach ($invoices->get(['id','quotation_id','data->source as source','data->number as number',
            'data->finance21->sourceId as ref','data->finance21->status as state','data->status as label']) as $row) {
            $id = $row->quotation_id ?: ($row->ref ?: ($byNumber[$row->source] ?? $row->source));
            if (!isset($items[$id])) continue;
            if ($row->state === 'cancelled' || (!$row->state && $row->label === 'ملغاة')) {
                // A stale confirmation from before a cancellation must not issue its replacement.
                $items[$id]['versions']['cancelled:'.$row->id] = true;
                continue;
            }
            $items[$id]['invoice'] = ['id'=>(string)$row->id,'number'=>$row->number ?: $row->id,'status'=>$row->state ?: 'posted'];
        }
        foreach ($items as &$item) {
            $item['count'] = count($item['tasks']);
            $item['completed'] = count(array_filter(array_column($item['tasks'], 'done')));
            $item['stage'] = match (true) {
                !!$item['invoice'] => $item['invoice']['status'] === 'posted' ? 'invoiced' : 'draft',
                isset($item['reason']) => 'review',
                !$item['count'] => $item['withoutTasks'] ? 'ready' : 'waiting',
                $item['completed'] === $item['count'] => 'ready',
                default => 'in_progress',
            };
        }
        unset($item);
        return $items;
    }

    public static function finished(array $task, bool $container, array $children, array $done): bool
    {
        if ($container ? !$children : !TaskExecutionClock::approvedExecution($task)) return false;
        foreach ($children as $child) if (empty($done[$child])) return false;
        return true;
    }

    private static function live(Task $row): bool
    {
        return !$row->deleted && !in_array($row->workStatus ?? $row->status, ['cancelled','canceled'], true);
    }
}
