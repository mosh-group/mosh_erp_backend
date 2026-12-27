<?php
namespace App\Support;

use App\Models\{AuditEvent, Customer, Employee, Task, User, WorkPresence};
use Illuminate\Support\Facades\DB;

/** Personal, read-only daily activity report. Session timestamps are generated
 * by the server; attendance and its completeness remain separate concepts. */
final class WorkdayReport
{
    public static function forUser(User $actor, string $date): ?array
    {
        if (!$actor->active || !$actor->employee_id) return null;
        $employee = Employee::find((string)$actor->employee_id);
        if (!$employee) return null;
        $eid = (string)$employee->id;
        $name = (string)($employee->data['name'] ?? '');
        $zone = (string)config('app.timezone', 'Asia/Damascus');
        $asOf = now()->getTimestampMs();
        [$start, $end] = self::bounds($date, $zone);
        $allowName = $name !== '' && Employee::where('data->name', $name)->count() === 1;

        // One read transaction prevents a response mixing pre- and post-commit
        // versions of a task and its work-presence transition.
        return DB::transaction(function () use ($employee, $eid, $name, $zone, $date, $asOf, $start, $end, $allowName) {
            $tasks = $customers = [];
            // Personal historic sessions still count after reassignment. Only
            // the employee's own intervals are emitted, never another's data.
            $query = Task::where(function ($q) use ($eid, $name, $allowName) {
                $q->where('employee_id', $eid)->orWhere('data->workTiming->activeWorkerId', $eid)
                    ->orWhereJsonContains('data->socialFlow->pendingProductionIds', $eid);
                self::orHasOwnSessions($q, 'data', $eid, $name, $allowName);
            });
            foreach ($query->cursor() as $row) {
                $d = $row->document();
                $customers[$d['id']] = $row->customer_id ?: ($d['customerId'] ?? '');
                $tasks[] = $d;
            }
            $deleted = AuditEvent::where('resource', 'tasks')->where('action', 'delete')
                ->where(function ($q) use ($eid, $name, $allowName) {
                    $q->where('before_data->assigneeId', $eid)->orWhere('before_data->workTiming->activeWorkerId', $eid)
                        ->orWhereJsonContains('before_data->socialFlow->pendingProductionIds', $eid);
                    self::orHasOwnSessions($q, 'before_data', $eid, $name, $allowName);
                });
            foreach ($deleted->cursor() as $row) {
                $d = $row->before_data;
                if (!is_array($d)) continue;
                $d['_deletedAt'] = $row->created_at->getTimestampMs();
                $customers[$d['id'] ?? ''] ??= $d['customerId'] ?? '';
                $tasks[] = $d;
            }
            $presence = WorkPresence::where('employee_id', $eid)->get()->map(fn($r) => $r->document())->all();
            // Include yesterday's ordering when a running session spans midnight,
            // and the closing event if it happens on the following day.
            $audit = AuditEvent::where('resource', 'work-presence')
                ->where(function ($q) use ($eid) {
                    $q->where('before_data->employeeId', $eid)->orWhere('after_data->employeeId', $eid);
                })
                ->where('created_at', '>=', \Illuminate\Support\Carbon::createFromTimestampMs($start - TaskExecutionClock::MAX_SESSION_MS, $zone)->toDateTimeString())
                ->where('created_at', '<=', \Illuminate\Support\Carbon::createFromTimestampMs($end + TaskExecutionClock::MAX_SESSION_MS, $zone)->toDateTimeString())
                ->orderBy('created_at')->orderBy('id')->get()
                ->map(fn($e) => ['id' => $e->id, 'at' => $e->created_at->getTimestampMs(),
                    'before' => $e->before_data, 'after' => $e->after_data])->all();
            $report = self::assemble(
                ['id' => $eid, 'name' => $name, 'allowName' => $allowName], $date, $zone, $asOf,
                $employee->data['attendanceRecords'] ?? [], $tasks, $presence, $audit,
                WorkdayHistory::since($eid)
            );
            self::fillCustomerNames($report, $customers);
            $report['breakSupported'] = true;
            if ($report['live']) {
                $now = \Illuminate\Support\Carbon::createFromTimestampMs($asOf, $zone)->toImmutable();
                $report['attendanceToday'] = R19HrPresence::selfService($employee, $now);
            }
            return $report;
        });
    }

    /** Some older tasks only contain a customer ID. Resolve names for this day's
     * own intervals in batches, without returning customer records or IDs. */
    private static function fillCustomerNames(array &$report, array $customers): void
    {
        $missing = [];
        foreach (['activities', 'backgroundActivities'] as $field) {
            foreach ($report[$field] as $index => $row) {
                if ($row['kind'] !== 'task' || $row['customer'] !== '') continue;
                $id = $customers[$row['taskId']] ?? '';
                if (is_scalar($id) && (string) $id !== '') $missing[(string) $id][] = [$field, $index];
            }
        }
        foreach (array_chunk(array_keys($missing), 400) as $ids) {
            foreach (Customer::whereKey($ids)->get(['id', 'data->name as customerName']) as $customer) {
                foreach ($missing[$customer->id] as [$field, $index]) {
                    $report[$field][$index]['customer'] = trim((string) $customer->customerName);
                }
            }
        }
    }

    /** Only the three display fields of an employee's own work survive a handoff.
     * Prefer their first recorded completion following the session, before later edits. */
    private static function taskLabel(array $task, string $employeeId, ?int $end): array
    {
        $snapshot = [];
        if ($end !== null) {
            $timing = $task['workTiming'] ?? [];
            $entries = $timing['approvedExecutions'] ?? [];
            if (!is_array($entries)) $entries = [];
            $entries[] = $timing['confirmedExecution'] ?? null;
            $closest = PHP_INT_MAX;
            foreach ($entries as $entry) {
                if (!is_array($entry) || ($entry['employeeId'] ?? null) !== $employeeId) continue;
                $at = TaskExecutionClock::epoch($entry['completedAt'] ?? null);
                if ($at !== null && $at >= $end && $at < $closest) {
                    $snapshot = $entry;
                    $closest = $at;
                }
            }
        }
        $text = static fn ($v) => is_string($v) || is_int($v) ? trim((string) $v) : '';
        return [
            'taskTitle' => $text($snapshot['title'] ?? '') ?: $text($task['title'] ?? '') ?: 'مهمة',
            'taskNo' => $text($snapshot['taskNo'] ?? '') ?: $text($task['taskNo'] ?? '') ?: $text($task['number'] ?? ''),
            'customer' => $text($snapshot['customer'] ?? '') ?: $text($task['customer'] ?? ''),
        ];
    }

    /** Pure assembly is deliberately separated for deterministic regression tests. */
    public static function assemble(array $employee, string $date, string $zone, int $asOf,
        array $attendance, array $tasks, array $presence, array $audit, ?int $trackingSince = null): array
    {
        [$dayStart, $dayEnd] = self::bounds($date, $zone);
        $cutoff = min($dayEnd, $asOf);
        $projection = self::project($employee, $tasks, $presence, $audit, $asOf, [$dayStart, $dayEnd]);
        $issues = $projection['issues'];
        // The original clocks can span midnight. A role change may produce a
        // whole slice outside the selected day even if the clock overlaps it.
        foreach (['activities', 'backgroundActivities'] as $field) {
            $projection[$field] = array_values(array_filter($projection[$field],
                static fn ($row) => $row['startAt'] < $dayEnd && ($row['endAt'] > $dayStart
                    || ($row['open'] && $row['endAt'] === $dayStart))));
        }
        if ($asOf >= $dayEnd) $projection['workSlots'] = [];
        $coverage = [];
        $live = $asOf >= $dayStart && $asOf < $dayEnd;
        $workdayWindows = [];
        if (!$issues && $trackingSince !== null && $trackingSince <= $cutoff) {
            $from = max($trackingSince, $dayStart);
            $coverage[] = ['startAt' => $from, 'endAt' => $cutoff, 'open' => $live];
            $workdayWindows = self::workdayWindows((string)$employee['id'], $presence, $audit, $from, $cutoff, $asOf, $live);
        }
        return [
            'version' => 'workday-r8', 'employeeId' => (string)$employee['id'], 'date' => $date,
            'timeZone' => $zone, 'asOf' => $asOf, 'live' => $live,
            'complete' => !$issues && $trackingSince !== null && $trackingSince <= $dayStart,
            'activityAvailable' => true, 'historyPartial' => $trackingSince === null || $trackingSince > $dayStart || (bool)$issues,
            'trackingSince' => $trackingSince, 'attendance' => array_values($attendance),
            'coverage' => $coverage, 'workdayWindows' => $workdayWindows, 'issues' => $issues,
        ] + $projection;
    }

    /** Explicit workday starts and ends are a fallback for employees without
     * punches. Breaks keep the same startedAt. Never bridge two shifts or
     * treat a login, task assignment or scheduled shift as a start. */
    private static function workdayWindows(string $eid, array $presence, array $audit, int $from,
        int $cutoff, int $asOf, bool $live): array
    {
        $windows = [];
        $add = static function (array $row, ?int $end, bool $open) use (&$windows, $eid, $from, $cutoff, $asOf, $live) {
            if ((string)($row['employeeId'] ?? '') !== $eid || !in_array($row['mode'] ?? '', ['active', 'break'], true)) return;
            $start = TaskExecutionClock::epoch($row['startedAt'] ?? null);
            if ($start === null || $end === null || $start > $end || $end > $asOf
                || $end - $start > TaskExecutionClock::MAX_SESSION_MS || $start > $cutoff) return;
            $startAt = max($from, $start);
            $endAt = min($cutoff, $end);
            $open = $open && $live;
            if ($startAt < $endAt || ($open && $startAt === $endAt)) {
                $windows[] = compact('startAt', 'endAt', 'open');
            }
        };
        foreach ($audit as $event) {
            $after = $event['after'] ?? [];
            if (($after['mode'] ?? '') === 'off' && (string)($after['employeeId'] ?? '') === $eid
                && is_array($event['before'] ?? null)) {
                $add($event['before'], TaskExecutionClock::epoch($after['endedAt'] ?? null), false);
            }
        }
        $current = array_filter($presence, static fn ($row) => is_array($row)
            && (string)($row['employeeId'] ?? '') === $eid && in_array($row['mode'] ?? '', ['active', 'break'], true));
        if (count($current) > 1) return [];
        if ($current) $add(reset($current), $asOf, true);
        return $windows;
    }

    /** Replay the same raw sessions and role changes for both reports. Only a
     * daily time ledger excludes clocks past its 24-hour accounting limit.
     * Reviewing a forgotten clock never books or repairs its elapsed time. */
    public static function project(array $employee, array $tasks, array $presence, array $audit,
        int $asOf, ?array $day = null): array
    {
        $daily = $day !== null;
        [$dayStart, $dayEnd] = $day ?? [0, PHP_INT_MAX];
        $cutoff = min($dayEnd, $asOf);
        $activities = []; $issues = []; $seen = [];
        $add = function (array $r, ?array $task = null) use (&$activities, &$issues, &$seen, $dayStart, $dayEnd, $cutoff, $asOf, $daily, $employee): void {
            $a = TaskExecutionClock::epoch($r['startAt'] ?? null);
            $b = TaskExecutionClock::epoch($r['endAt'] ?? null);
            $open = ($r['open'] ?? false) === true;
            if ($open) $b = $asOf;
            if ($a === null || $b === null || $b < $a || $a > $asOf || $b > $asOf + 2000
                || ($daily && $b - $a > TaskExecutionClock::MAX_SESSION_MS)) {
                $issues[] = 'توجد جلسة بتوقيت ناقص أو متعارض أو تجاوزت ٢٤ ساعة؛ لم نخمن مدتها.';
                return;
            }
            // Keep a just-started live clock even during its first millisecond.
            if (!($open && $asOf >= $dayStart && $asOf < $dayEnd)
                && ($b <= $dayStart || $a >= $cutoff || $a === $b)) return;
            // Same session can appear in the live task and a delete/restore audit.
            $key = implode('|', [$r['kind'], $r['taskId'] ?? '', $a, $b]);
            if (isset($seen[$key])) return;
            $seen[$key] = true;
            $r['startAt'] = $a; $r['endAt'] = min($b, $asOf); $r['open'] = $open;
            if ($task !== null) {
                $r += $daily ? self::taskLabel($task, (string) $employee['id'], $open ? null : $b)
                    : ['taskTitle' => $task['title'] ?? 'مهمة'];
            }
            $activities[] = $r;
        };
        foreach ($tasks as $t) {
            if (!is_array($t)) continue;
            $w = is_array($t['workTiming'] ?? null) ? $t['workTiming'] : [];
            foreach ($w['sessions'] ?? [] as $index => $s) {
                if (!is_array($s) || !self::owns($s, $employee)) continue;
                $add(['id' => 'task:'.($t['id'] ?? '').':'.($s['id'] ?? $index), 'kind' => 'task',
                    'taskId' => (string)($t['id'] ?? ''),
                    'startAt' => $s['startAt'] ?? null, 'endAt' => $s['endAt'] ?? null, 'slot' => $s['slot'] ?? null], $t);
            }
            $shares = TaskExecutionClock::activeShares($t);
            if (array_key_exists($employee['id'], $shares)) {
                $add(['id' => 'task:'.($t['id'] ?? '').':share', 'kind' => 'task',
                    'taskId' => (string)($t['id'] ?? ''),
                    'startAt' => $shares[$employee['id']], 'endAt' => $t['_deletedAt'] ?? $asOf,
                    'slot' => $t['socialFlow']['productionTimers'][$employee['id']]['activeSlot'] ?? null,
                    'open' => !isset($t['_deletedAt'])], $t);
            } elseif (($t['employeeState'] ?? '') === 'working' && ($t['status'] ?? 'in_progress') === 'in_progress'
                && self::owns(['workerId' => ($w['activeWorkerId'] ?? '') ?: ($t['assigneeId'] ?? ''),
                    'worker' => ($w['activeWorker'] ?? '') ?: ($t['assignee'] ?? '')], $employee)) {
                $add(['id' => 'task:'.($t['id'] ?? '').':active', 'kind' => 'task',
                    'taskId' => (string)($t['id'] ?? ''),
                    'startAt' => $w['activeStartedAt'] ?? $w['active_started_at'] ?? null,
                    'slot' => $w['activeSlot'] ?? null,
                    'endAt' => $t['_deletedAt'] ?? $asOf, 'open' => !isset($t['_deletedAt'])], $t);
            }
            foreach ($w['unmeasuredSessions'] ?? [] as $gap) {
                $at = TaskExecutionClock::epoch($gap['recordedAt'] ?? null);
                if ($at !== null && $at >= $dayStart && $at < $cutoff
                    && (string)($gap['workerId'] ?? '') === (string)$employee['id']) {
                    $issues[] = 'توجد فترة تنفيذ قديمة غير مقاسة محفوظة للمراجعة، ولم تدخل في مجموع اليوم.';
                }
            }
        }
        // Ending the day while on break supplies a note for the last work
        // interval. Attach it there without manufacturing a new direct session.
        $finishedOnBreak = [];
        foreach ($audit as $event) {
            $details = $event['after']['directWorkDetails'] ?? null;
            if (!$details || !is_array($event['before'] ?? null)) continue;
            $before = $event['before'];
            if ((string) ($before['employeeId'] ?? '') === (string) $employee['id'] && DirectWork::held($before)) {
                $finishedOnBreak[$before['id']][$before['breakAt']] = $details;
            }
        }
        $orders = [];
        foreach ($audit as $event) {
            if (!is_array($event)) continue;
            $before = is_array($event['before'] ?? null) ? $event['before'] : [];
            $after = is_array($event['after'] ?? null) ? $event['after'] : [];
            if ((string) ($after['employeeId'] ?? '') === (string) $employee['id'] && isset($after['workOrder'])) {
                $orders[] = $event;
            }
            if ((string)($before['employeeId'] ?? '') !== (string)$employee['id']) continue;
            $kind = self::kind($before); $next = self::kind($after);
            if ($kind === null) continue;
            $field = self::startField($kind);
            if ($kind === $next && ($before[$field] ?? null) === ($after[$field] ?? null)) continue;
            $closed = ['id' => 'presence:'.($event['id'] ?? '').':closed', 'kind' => $kind,
                'startAt' => $before[$field] ?? null,
                'endAt' => TaskExecutionClock::epoch($after['updatedAt'] ?? null) ?? ($event['at'] ?? null)];
            if (DirectWork::held($before) && $next === 'direct') {
                $closed['endAt'] = $after['directWorkAt'];
            }
            if ($kind === 'direct') {
                $closed['id'] = self::directId($before);
                if (isset($before['directWorkTitle'])) {
                    $closed['directWorkTitle'] = $before['directWorkTitle'];
                    $closed['slot'] = 'back';
                }
                $details = $after['directWorkDetails'] ?? [];
                if (DirectWork::held($after)) {
                    $closed['endAt'] = $after['breakAt'];
                    $details = $finishedOnBreak[$after['id']][$after['breakAt']] ?? [];
                }
                $closed += array_intersect_key($details, array_flip(['description','assignedBy','billable']));
                if (isset($before['directWorkTitle'])) $closed += ['description'=>$before['directWorkTitle']];
            }
            $add($closed);
        }
        $currentCount = 0;
        foreach ($presence as $p) {
            if (!is_array($p) || (string)($p['employeeId'] ?? '') !== (string)$employee['id']) continue;
            $kind = self::kind($p);
            if (!$kind) continue;
            $currentCount++;
            $live = ['id' => $kind === 'direct' ? self::directId($p) : 'presence:'.($p['id'] ?? '').':open', 'kind' => $kind,
                'startAt' => $p[self::startField($kind)] ?? null,
                'endAt' => $asOf, 'open' => true];
            if ($kind === 'direct' && isset($p['directWorkTitle'])) {
                $live += ['directWorkTitle'=>$p['directWorkTitle'], 'description'=>$p['directWorkTitle'], 'slot'=>'back'];
            }
            $add($live);
        }
        if ($currentCount > 1) $issues[] = 'يوجد أكثر من سجل حالة نشطة لهذا الموظف؛ يلزم مراجعته.';
        $issues = array_values(array_unique($issues));
        $projection = WorkSlots::project($activities, $orders, $asOf);
        return $projection + ['issues' => $issues];
    }

    public static function bounds(string $date, string $zone): array
    {
        $tz = new \DateTimeZone($zone);
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $tz);
        if (!$d || $d->format('Y-m-d') !== $date) throw new \InvalidArgumentException('Invalid workday date');
        return [$d->getTimestamp() * 1000, $d->modify('+1 day')->getTimestamp() * 1000];
    }

    /** SQLite JSON array containment compares whole objects; session objects
     * contain more than workerId. Use field matching, with bound values. */
    private static function orHasOwnSessions($q, string $column, string $eid, string $name, bool $allowName): void
    {
        if (!in_array($column, ['data', 'before_data'], true)) throw new \InvalidArgumentException('Invalid session column');
        if (DB::connection()->getDriverName() === 'sqlite') {
            $object = "CASE WHEN wd_session.type = 'object' THEN wd_session.value ELSE '{}' END";
            $tests = ["json_extract($object, '$.workerId') = ?", "json_extract($object, '$.employeeId') = ?"];
            $bindings = [$eid, $eid];
            if ($allowName) {
                $tests[] = "json_extract($object, '$.worker') = ?";
                $tests[] = "json_extract($object, '$.employeeName') = ?";
                $bindings[] = $name; $bindings[] = $name;
            }
            $q->orWhereRaw("EXISTS (SELECT 1 FROM json_each($column, '$.workTiming.sessions') AS wd_session WHERE (".implode(' OR ', $tests).'))', $bindings);
            return;
        }
        $q->orWhereJsonContains($column.'->workTiming->sessions', ['workerId' => $eid])
            ->orWhereJsonContains($column.'->workTiming->sessions', ['employeeId' => $eid]);
        if ($allowName) $q->orWhereJsonContains($column.'->workTiming->sessions', ['worker' => $name])
            ->orWhereJsonContains($column.'->workTiming->sessions', ['employeeName' => $name]);
    }

    private static function kind(array $p): ?string
    {
        if (($p['mode'] ?? '') === 'break') return 'break';
        if (($p['mode'] ?? '') !== 'active') return null;
        if (!empty($p['directWork'])) return 'direct';
        return !empty($p['noWork']) ? 'no_work' : null;
    }

    private static function startField(string $kind): string
    {
        return match ($kind) {
            'break' => 'breakAt',
            'direct' => 'directWorkAt',
            'no_work' => 'noWorkAt',
        };
    }

    private static function directId(array $presence): string
    {
        return 'direct:'.($presence['id'] ?? '').':'.($presence['directWorkAt'] ?? '');
    }

    private static function owns(array $session, array $employee): bool
    {
        $id = trim((string)($session['workerId'] ?? $session['employeeId'] ?? ''));
        if ($id !== '') return $id === (string)$employee['id'];
        return !empty($employee['allowName']) && trim((string)($employee['name'] ?? '')) !== ''
            && trim((string)($session['worker'] ?? $session['employeeName'] ?? '')) === trim((string)$employee['name']);
    }
}
