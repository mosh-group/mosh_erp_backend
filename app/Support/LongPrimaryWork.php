<?php

namespace App\Support;

use App\Models\{AuditEvent, WorkPresence};
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Review stretches of primary work. No attendance or accounting totals are used. */
final class LongPrimaryWork
{
    public const LIMIT_MS = 8 * 60 * 60 * 1000;

    /** The caller scopes employees and authorizes any task details it displays.
     * Date filters describe the instant the clock crosses the limit, [since, until).
     * The inbox also needs older stretches that are still running. */
    public static function periods(array $employeeIds, int $asOf, ?int $since = null, ?int $until = null,
        bool $includeOpen = false): array
    {
        $scope = array_fill_keys(array_filter(array_map('strval', $employeeIds), 'strlen'), true);
        if (!$scope) return [];

        return DB::transaction(function () use ($scope, $asOf, $since, $until, $includeOpen) {
            $floor = max(0, ($since ?? 0) - self::LIMIT_MS - 1);
            $orderFloor = max(0, $floor - TaskExecutionClock::MAX_SESSION_MS);
            $tasks = $presence = $audit = $gaps = [];
            foreach (WorkPresence::whereIn('employee_id', array_keys($scope))->cursor() as $row) {
                $p = $row->document();
                $presence[$row->employee_id][] = $p;
                if (!empty($p['directWork'])) {
                    $start = TaskExecutionClock::epoch($p['directWorkAt'] ?? null);
                    $orderFloor = min($orderFloor, $start ?? $orderFloor);
                    if ($includeOpen) $floor = min($floor, $start ?? $floor);
                }
            }

            // Read live clocks first. When a clock predates the inbox window,
            // replay earlier interruptions too, so its start and receipt ID stay stable.
            $live = self::clocks()->where(fn ($q) => $q->where('status', 'in_progress')->orWhereNull('status'))
                ->where(function ($q) use ($scope) {
                    $q->where('data->employeeState', 'working')->where(function ($q) use ($scope) {
                        $q->whereIn('employee_id', array_keys($scope))
                            ->orWhereIn('data->assigneeId', array_keys($scope))
                            ->orWhereIn('data->workTiming->activeWorkerId', array_keys($scope));
                    })->orWhere(fn ($q) => $q->where('data->socialFlow->stage', 'production')
                        ->whereNotNull('data->socialFlow->productionTimers'));
                });
            foreach ($live->cursor() as $row) {
                $task = self::document($row);
                $active = TaskExecutionClock::activeShares($task);
                $w = $task['workTiming'];
                if ($task['employeeState'] === 'working' && ($task['status'] ?? 'in_progress') === 'in_progress') {
                    $worker = ($w['activeWorkerId'] ?? '') ?: $task['assigneeId'];
                    $active[$worker] ??= TaskExecutionClock::epoch($w['activeStartedAt'] ?? $w['active_started_at'] ?? null);
                }
                foreach (array_intersect_key($active, $scope) as $id => $start) {
                    $tasks[$id][$task['id']] = $task;
                    $orderFloor = min($orderFloor, $start ?? $orderFloor);
                    if ($includeOpen) $floor = min($floor, $start ?? $floor);
                }
            }

            // Do not restrict closed sessions by the current assignee. A handoff
            // changes the owner of the task but never the worker of a session.
            $from = Carbon::createFromTimestampMs($floor, config('app.timezone'));
            $history = self::clocks()->where('updated_at', '>=', $from)
                ->where(fn ($q) => $q->whereJsonLength('data->workTiming->sessions', '>', 0)
                    ->orWhereJsonLength('data->workTiming->unmeasuredSessions', '>', 0));
            foreach ($history->cursor() as $row) {
                self::addHistory($tasks, $gaps, $scope, self::document($row), $floor);
            }
            $deleted = AuditEvent::where('resource', 'tasks')->where('action', 'delete')->where('created_at', '>=', $from);
            foreach ($deleted->cursor() as $row) {
                if (!is_array($row->before_data)) continue;
                self::addHistory($tasks, $gaps, $scope, ['id'=>$row->record_id, '_deletedAt'=>$row->created_at->getTimestampMs()]
                    + $row->before_data, $floor);
            }

            if ($gaps) self::reviewOverlong($tasks, $gaps, $from);

            // Reorders can precede the date range. Include the ordering of
            // overlapping clocks as well as the event closing a direct task.
            $events = AuditEvent::where('resource', 'work-presence')
                ->where('created_at', '>=', Carbon::createFromTimestampMs($orderFloor, config('app.timezone')))
                ->where(fn ($q) => $q->whereIn('after_data->employeeId', array_keys($scope))
                    ->orWhereIn('before_data->employeeId', array_keys($scope)))
                ->orderBy('created_at')->orderBy('id');
            foreach ($events->cursor() as $event) {
                $id = $event->after_data['employeeId'] ?? $event->before_data['employeeId'] ?? '';
                $audit[$id][] = ['id'=>$event->id, 'at'=>$event->created_at->getTimestampMs(),
                    'before'=>$event->before_data, 'after'=>$event->after_data];
            }

            $periods = [];
            foreach (array_keys($scope) as $id) {
                if (!isset($tasks[$id]) && !isset($audit[$id]) && !isset($presence[$id])) continue;
                $projection = WorkdayReport::project(['id'=>(string) $id], $tasks[$id] ?? [],
                    $presence[$id] ?? [], $audit[$id] ?? [], $asOf);
                $rows = $projection['activities'];
                $end = 0;
                foreach ($rows as $i => $row) {
                    // Legacy clocks can overlap without an unambiguous primary.
                    // Never allege a continuous stretch across such a conflict.
                    $overlap = $end > $row['startAt'] || ($rows[$i + 1]['startAt'] ?? PHP_INT_MAX) < $row['endAt'];
                    $end = max($end, $row['endAt']);
                    $crossed = $row['startAt'] + self::LIMIT_MS + 1;
                    if ($overlap || $crossed > $row['endAt'] || $crossed >= ($until ?? PHP_INT_MAX)
                        || ($crossed < ($since ?? 0) && !($includeOpen && $row['open']))) continue;
                    if ($row['kind'] !== 'task' && empty($row['directWorkTitle'])) continue;
                    $periods[] = ['employeeId'=>(string) $id, 'taskId'=>$row['taskId'] ?? '',
                        'title'=>$row['taskTitle'] ?? $row['directWorkTitle'], 'startAt'=>$row['startAt'],
                        'endAt'=>$row['endAt'], 'open'=>$row['open']];
                }
            }
            return $periods;
        });
    }

    /** Project timing fields in SQL to avoid fetching task chats and attachments. */
    private static function clocks(): \Illuminate\Database\Query\Builder
    {
        return DB::table('tasks')->select(['id', 'employee_id', 'data->title as title',
            'data->assigneeId as assigneeId', 'data->employeeState as employeeState', 'data->status as status',
            'data->archivedAt as archivedAt', 'data->deletedAt as deletedAt',
            'data->workTiming as workTiming', 'data->socialFlow as socialFlow']);
    }

    private static function document(object $row): array
    {
        $task = (array) $row;
        // MySQL JSON_UNQUOTE can return the literal string "null" for an
        // explicit JSON null, whereas SQLite returns SQL NULL.
        foreach (['assigneeId','status','archivedAt','deletedAt'] as $key) {
            if ($task[$key] === 'null') $task[$key] = null;
        }
        $task['assigneeId'] ??= $row->employee_id ?? '';
        // Archives can retain stale employeeState values. Keep measured sessions only.
        if (!empty($task['deletedAt']) || !empty($task['archivedAt'])) $task['employeeState'] = null;
        foreach (['workTiming','socialFlow'] as $key) {
            $data = json_decode($task[$key] ?? '', true);
            $task[$key] = is_array($data) ? $data : [];
        }
        return $task;
    }

    private static function addHistory(array &$tasks, array &$gaps, array $scope, array $task, int $floor): void
    {
        $timing = $task['workTiming'] ?? [];
        foreach ($timing['sessions'] ?? [] as $session) {
            $id = $session['workerId'] ?? $session['employeeId'] ?? '';
            if (isset($scope[$id]) && TaskExecutionClock::epoch($session['endAt'] ?? null) >= $floor) {
                $tasks[$id][$task['id']] = $task;
            }
        }
        foreach ($timing['unmeasuredSessions'] ?? [] as $gap) {
            $worker = $gap['workerId'] ?? '';
            $start = TaskExecutionClock::epoch($gap['originalTiming']['activeStartedAt'] ?? null);
            $end = TaskExecutionClock::epoch($gap['recordedAt'] ?? null);
            if (isset($scope[$worker], $gap['taskVersion'], $gap['id']) && $start !== null && $end >= $floor
                && $end - $start > TaskExecutionClock::MAX_SESSION_MS) {
                $tasks[$worker][$task['id']] = $task;
                $gaps[$task['id']][$gap['taskVersion']][$worker] = [
                    'id'=>$gap['id'], 'workerId'=>$worker, 'startAt'=>$start, 'endAt'=>$end,
                ];
            }
        }
        if (isset($task['_deletedAt'])) {
            $owners = TaskExecutionClock::activeShares($task);
            $owners[($timing['activeWorkerId'] ?? '') ?: ($task['assigneeId'] ?? '')] = true;
            foreach (array_intersect_key($owners, $scope) as $id => $_) $tasks[$id][$task['id']] ??= $task;
        }
    }

    /** The accounting clock sets aside >24h sessions. For review only, retain
     * the server timestamps if the exact closing audit confirms the worker,
     * the old slot and the transition. Never turn a missing start into time. */
    private static function reviewOverlong(array &$tasks, array $gaps, Carbon $from): void
    {
        $events = AuditEvent::where('resource', 'tasks')->whereIn('record_id', array_keys($gaps))
            ->where('created_at', '>=', $from)->whereNotNull('after_data->workTiming->unmeasuredSessions');
        foreach ($events->cursor() as $row) {
            $before = $row->before_data;
            $after = $row->after_data;
            $id = $row->record_id;
            foreach ($gaps[$id][$before['_version'] ?? ''] ?? [] as $worker => $session) {
                if (!in_array($session['id'], array_column($after['workTiming']['unmeasuredSessions'], 'id'), true)) continue;
                if (isset(TaskExecutionClock::activeShares($before)[$worker])) {
                    $clock = $before['socialFlow']['productionTimers'][$worker];
                    $next = TaskExecutionClock::activeShares($after)[$worker] ?? null;
                } else {
                    $clock = $before['workTiming'] ?? [];
                    $owner = ($clock['activeWorkerId'] ?? '') ?: ($before['assigneeId'] ?? '');
                    if ((string) $worker !== (string) $owner || ($before['employeeState'] ?? '') !== 'working') continue;
                    $next = TaskExecutionClock::epoch($after['workTiming']['activeStartedAt'] ?? null);
                }
                $start = TaskExecutionClock::epoch($clock['activeStartedAt'] ?? null);
                if ($start !== $session['startAt'] || $next === $start) continue;
                $tasks[$worker][$id]['workTiming']['sessions'][] = $session + ['slot'=>$clock['activeSlot'] ?? null];
            }
        }
    }
}
