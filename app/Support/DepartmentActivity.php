<?php

namespace App\Support;

use App\Models\{Employee, Setting, User, WorkPresence};
use Illuminate\Support\Facades\DB;

/** A live projection of running assignments. Reading it never starts or repairs a clock. */
final class DepartmentActivity
{
    public static function rows(User $viewer, string $department): array
    {
        return Setting::readOnlySnapshot(fn () => DB::transaction(function () use ($viewer, $department) {
            $module = User::departmentApp($department);
            abort_unless($viewer->active && !$viewer->must_change && ($viewer->root() || (
                $viewer->managesWork($department)
                && (in_array($viewer->taskScope(), ['department', 'all'], true)
                    || in_array($department, DepartmentManagers::workActingDepartments($viewer), true))
                && ($module !== 'marketing' || !$viewer->marketingTasksOnly())
                && $viewer->allowsWork($module, 'view') && $viewer->allowsWork($module, 'running')
                && $viewer->allowsWork($module, 'list') && $viewer->allowsWork($module, 'details')
                && ($viewer->allowsWork($module, 'assign') || $viewer->allowsWork($module, 'approve'))
            )), 403);

            $now = now()->getTimestampMs();
            $clocks = self::taskClocks($viewer, $module);
            $direct = WorkPresence::where('data->mode', 'active')->where('data->directWork', true)
                ->orderByDesc('updated_at')->get(['employee_id', 'data']);
            foreach ($direct as $presence) {
                $data = $presence->data;
                $id = (string) ($presence->employee_id ?: ($data['employeeId'] ?? ''));
                if ($id === '' || !empty($data['noWork']) || !empty($data['deletedAt']) || !empty($data['archivedAt'])
                    || (isset($data['employeeId']) && (string) $data['employeeId'] !== $id)) continue;
                $clocks[$id]['direct'] ??= [
                    'kind'=>'direct', 'title'=>trim((string) ($data['directWorkTitle'] ?? '')) ?: 'مهمة جانبية',
                    'startedAt'=>TaskExecutionClock::epoch($data['directWorkAt'] ?? null),
                    'priorMs'=>$data['directWorkElapsedMs'] ?? 0, 'local'=>false,
                ];
            }

            // Only active workers need a profile lookup. The HR department can be newer
            // than the index on the employee record, and presence has no department.
            $rows = [];
            $people = Employee::whereIn('id', array_keys($clocks))->orderBy('id')->get(['id','department','data']);
            foreach ($people as $person) {
                $profile = $person->data;
                if (!DepartmentManagers::eligibleEmployee($person) || !empty($profile['deletedAt'])) continue;
                $home = (string) (($profile['department'] ?? '') ?: $person->department);
                $member = !in_array($home, SocialDepartments::FORMER, true) && User::departmentApp($home) === $module;
                foreach ($clocks[$person->id] as $clock) {
                    if (!$member && !$clock['local']) continue;
                    $start = $clock['startedAt'];
                    if ($start > $now) $start = null;
                    $rows[] = [
                        'employeeId'=>(string) $person->id, 'employeeName'=>(string) ($profile['name'] ?? ''),
                        'kind'=>$clock['kind'], 'taskId'=>$clock['taskId'] ?? null, 'title'=>$clock['title'],
                        'taskNo'=>$clock['taskNo'] ?? '', 'customer'=>$clock['customer'] ?? '', 'dueDate'=>$clock['dueDate'] ?? '',
                        'startedAt'=>$start, 'elapsedMs'=>$start === null ? null : $now - $start + max(0, (int) $clock['priorMs']),
                    ];
                }
            }
            return $rows;
        }));
    }

    /** Project only identification and timing fields, never task chat, files or billing. */
    private static function taskClocks(User $viewer, string $module): array
    {
        $tasks = DB::table('tasks')->select([
            'id', 'department as indexedDepartment', 'employee_id', 'status as indexedStatus',
            'data->department as department', 'data->status as status', 'data->origin as origin',
            'data->employeeState as employeeState', 'data->assigneeId as assigneeId', 'data->employeeId as employeeId',
            'data->archivedAt as archivedAt', 'data->deletedAt as deletedAt', 'data->title as title',
            'data->taskNo as taskNo', 'data->number as number', 'data->customer as customer', 'data->dueDate as dueDate',
            'data->workTiming->activeWorkerId as worker', 'data->workTiming->activeStartedAt as startedAt',
            'data->workTiming->active_started_at as legacyStart', 'data->workTiming->totalMs as totalMs',
            'data->socialFlow->stage as stage', 'data->socialFlow->productionTimers as timers',
            'data->socialFlow->pendingProductionIds as pending',
        ])->where(fn ($q) => $q->where('status', 'in_progress')->orWhereNull('status'))
            ->where(fn ($q) => $q->where('data->employeeState', 'working')
                ->orWhere(fn ($teams) => $teams->where('data->socialFlow->stage', 'production')
                    ->whereNotNull('data->socialFlow->productionTimers')));

        $clocks = $permissions = [];
        foreach ($tasks->cursor() as $row) {
            // MySQL returns the string "null" for explicit JSON nulls.
            $task = array_map(fn ($v) => $v === 'null' ? null : $v, (array) $row);
            $task['status'] ??= $task['indexedStatus'];
            if ($task['status'] !== 'in_progress' || !empty($task['archivedAt']) || !empty($task['deletedAt'])) continue;
            $owner = (string) (($task['assigneeId'] ?: $task['employee_id']) ?: $task['employeeId']);
            $dept = (string) SocialDepartments::task($task['department'] ?? $task['indexedDepartment'], $owner);
            $permissions[$dept] ??= $dept !== '' && RecordAccess::taskDepartmentAccess($viewer, $dept, 'list') === 'all'
                && RecordAccess::taskDepartmentAccess($viewer, $dept, 'details') === 'all';
            $visible = $permissions[$dept] && !PersonalTask::matches($task);
            $local = $visible && User::departmentApp($dept) === $module;
            $task['socialFlow'] = [
                'stage'=>$task['stage'], 'pendingProductionIds'=>json_decode($task['pending'] ?? '', true) ?? [],
                'productionTimers'=>json_decode($task['timers'] ?? '', true) ?? [],
            ];
            // While a team is in production, each member's clock takes
            // precedence over any lingering state of the nominal assignee.
            $team = $task['stage'] === 'production' && !empty($task['socialFlow']['pendingProductionIds']);
            $running = $team ? TaskExecutionClock::activeShares($task) : [];
            $worker = (string) ($task['worker'] ?: $owner);
            if (!$team && $task['employeeState'] === 'working' && $worker !== '') {
                $running[$worker] = TaskExecutionClock::epoch($task['startedAt'] ?? $task['legacyStart']);
            }
            foreach ($running as $id => $start) {
                $prior = $team ? ($task['socialFlow']['productionTimers'][$id]['totalMs'] ?? 0) : $task['totalMs'];
                $clocks[$id]['task:'.$row->id] = ['startedAt'=>$start, 'local'=>$local] + ($visible ? [
                    'kind'=>$team ? 'shared' : 'task', 'taskId'=>(string) $row->id, 'priorMs'=>$prior,
                    'title'=>(string) ($task['title'] ?: 'مهمة قيد العمل'), 'taskNo'=>(string) ($task['taskNo'] ?: $task['number']),
                    'customer'=>(string) $task['customer'], 'dueDate'=>(string) $task['dueDate'],
                ] : ['kind'=>'restricted', 'title'=>'مهمة قيد العمل', 'priorMs'=>0]);
            }
        }
        return $clocks;
    }
}
