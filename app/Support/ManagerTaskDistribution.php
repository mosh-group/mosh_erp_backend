<?php

namespace App\Support;

use App\Models\{Employee, User};
use App\Services\R34\CommandContext;

/** A named department manager receives ordinary work for distribution, not execution. */
final class ManagerTaskDistribution
{
    public static function ordinary(array $task): bool
    {
        $department = $task['department'] ?? '';
        return !in_array($department, ['', 'المهمات', 'الخدمات الإدارية'], true)
            && self::ordinaryWork($task);
    }

    /** Also used before work leaves the central task store for a department. */
    public static function ordinaryWork(array $task): bool
    {
        return in_array($task['status'] ?? 'in_progress', ['new', 'in_progress'], true)
            && empty($task['deletedAt']) && empty($task['archivedAt'])
            && empty($task['sharedDistributionRoot']) && empty($task['sharedDistributionChild'])
            && empty($task['sharedTeamContainer']) && empty($task['sharedRootTaskId'])
            && empty($task['customerPackageId']) && empty($task['socialFlow']) && empty($task['socialMediaTask'])
            && !in_array($task['keyAccountFlow']['status'] ?? '', ['pending', 'approved'], true)
            && !PersonalTask::matches($task) && !PurchaseExecutiveReview::isRouted($task);
    }

    public static function canDistribute(User $user, string $department): bool
    {
        $module = User::departmentApp($department);
        return $user->active && !$user->must_change && $user->employee_id
            && (DepartmentManagers::effective()[$department] ?? '') === (string) $user->employee_id
            && $user->manages($department) && empty($user->employee?->data['archivedAt'])
            && $user->allows($module, 'view') && $user->allows($module, 'assign')
            && RecordAccess::taskDepartmentAccess($user, $department, 'list') === 'all'
            && RecordAccess::taskDepartmentAccess($user, $department, 'details') === 'all';
    }

    /** Interpret older direct assignments on read. Never rewrite task history on login. */
    public static function pending(User $user, array $task): bool
    {
        $employee = (string) $user->employee_id;
        if ($employee === '' || ($task['assigneeId'] ?? '') !== $employee
            || ($task['status'] ?? '') !== 'in_progress'
            || !in_array($task['assignmentMode'] ?? '', ['', 'direct', 'manager_assigned', 'manager'], true)
            || !in_array($task['employeeState'] ?? 'new', ['new', 'received'], true)
            || !empty($task['returnedForRevision']) || !self::ordinary($task)
            || !self::canDistribute($user, $task['department'])) return false;

        // A previous employee may already have worked on this task before the handoff.
        $timing = $task['workTiming'] ?? [];
        if (!empty($timing['activeStartedAt']) || !empty($timing['active_started_at'])
            || !empty($timing['activeSession']) || !empty($timing['active_session'])
            || (empty($timing['sessions']) && (!empty($timing['totalMs']) || !empty($timing['total_ms'])
                || !empty($timing['totalSeconds']) || !empty($timing['total_seconds'])))) return false;
        foreach (['sessions', 'unmeasuredSessions'] as $key) {
            foreach ($timing[$key] ?? [] as $session) {
                if (empty($session['workerId']) || (string) $session['workerId'] === $employee) return false;
            }
        }
        foreach ($task['history'] ?? [] as $entry) {
            if (($entry['type'] ?? '') === 'admin_task_takeover' && ($entry['toEmployeeId'] ?? '') === $employee) return false;
        }
        return true;
    }

    /** Returns true only for an explicit self-selection on an existing distribution row. */
    public static function route(User $actor, ?array $old, array &$task): bool
    {
        $id = (string) $task['id'];
        if (CommandContext::permits('cancel-task', $id) || CommandContext::permits('restore-task', $id)
            || CommandContext::permits(TaskFollowUp::COMMAND, $id)
            || CommandContext::permits(SocialSubtaskFlow::COMMAND, $id)) return false;

        $department = $task['department'] ?? '';
        $assignee = (string) ($task['assigneeId'] ?? '');
        $mode = $task['assignmentMode'] ?? '';
        $same = $old && ($old['department'] ?? '') === $department && ($old['assigneeId'] ?? '') === $assignee;
        if ($same && ($old['assignmentMode'] ?? '') === $mode) {
            if (in_array($task['employeeState'] ?? '', ['received', 'working'], true)
                && ($old['employeeState'] ?? 'new') !== $task['employeeState'] && self::pending($actor, $old)) {
                abort(409, 'وزّع المهمة من لوحة القسم أو اختر تنفيذها بنفسك أولاً.');
            }
            return false;
        }
        if ($assignee === '' || !self::ordinary($task)) return false;
        $manager = (string) (DepartmentManagers::effective()[$department] ?? '');
        if ($mode === 'manager_self') {
            abort_unless($manager === $assignee && self::canDistribute($actor, $department), 403,
                'مدير القسم وحده يختار تنفيذ المهمة بنفسه.');
            abort_unless($old && ($old['department'] ?? '') === $department
                && ($old['status'] ?? '') === 'in_progress' && self::ordinary($old)
                && ($task['employeeState'] ?? 'new') === 'new'
                && ((empty($old['assigneeId']) && empty($old['assignee']) && ($old['employeeState'] ?? 'new') === 'new')
                    || self::pending($actor, $old)), 422, 'اختر تنفيذ المهمة بنفسك من قائمة توزيع القسم.');
            return true;
        }
        if ($manager !== $assignee) return false;
        if ($same && !in_array($old['employeeState'] ?? 'new', ['new', 'received'], true)) return false;
        // Validate the selected employee before clearing the foreign key for the queue.
        $selected = Employee::find($manager);
        BusinessRules::need($selected && BusinessRules::taskEmployeeEligible($selected, $department),
            'الموظف غير متاح للتكليف في قسم المهمة.');
        $task['status'] = 'in_progress';
        self::queue($task);
        return false;
    }

    public static function queue(array &$task): void
    {
        $task['assignee'] = $task['assigneeId'] = $task['reviewManager'] = '';
        $task['assignmentMode'] = 'manager';
        $task['employeeState'] = 'new';
        $task['returnedForRevision'] = false;
        unset($task['approvalRoute'], $task['approvalIndex'], $task['reviewState'], $task['managerFinalPending']);
    }
}
