<?php

namespace App\Support;

use App\Models\{Employee, User};
use App\Services\R34\CommandContext;

/** A named department manager receives ordinary work for distribution, not execution. */
final class ManagerTaskDistribution
{
    public const REVIEW_STAGES = ['distribution', 'production_assignment', 'production_review', 'production_approval', 'approval', 'opinion'];
    public const FOLLOW_UP_MANAGER_STAGES = ['final', 'opinion'];

    /** An open manager queue is addressed to the office, not the named employee
     * at the time of handoff. Never move a personal assignment or rewrite history. */
    public static function resolveQueue(array $task): array
    {
        if (($task['status'] ?? '') !== 'in_progress' || empty($task['assigneeId'])
            || !empty($task['deletedAt']) || !empty($task['archivedAt'])
            || (!in_array($task['socialFlow']['stage'] ?? '', self::REVIEW_STAGES, true)
                && !in_array($task['followUp']['stage'] ?? '', self::FOLLOW_UP_MANAGER_STAGES, true))) return $task;

        $department = $task['department'] ?? '';
        $manager = DepartmentManagers::workEffective()[$department] ?? '';
        if ($manager !== '' && $manager !== $task['assigneeId']) {
            $task['assigneeId'] = $manager;
            $task['assignee'] = self::managerName($manager);
        }
        return $task;
    }

    public static function managerName(string $employee): string
    {
        return \App\Models\Setting::memoizedRead('@work-manager-name:'.$employee,
            fn () => (string) (Employee::find($employee)?->data['name'] ?? ''));
    }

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
            && (DepartmentManagers::workEffective()[$department] ?? '') === (string) $user->employee_id
            && $user->managesWork($department) && empty($user->employee?->data['archivedAt'])
            && $user->allowsWork($module, 'view') && $user->allowsWork($module, 'assign')
            && RecordAccess::taskDepartmentAccess($user, $department, 'list') === 'all'
            && RecordAccess::taskDepartmentAccess($user, $department, 'details') === 'all';
    }

    /** Interpret older direct assignments on read. Never rewrite task history on login. */
    public static function pending(User $user, array $task): bool
    {
        if (!self::legacyQueue($task) || !self::canDistribute($user, $task['department'])) return false;
        // A temporary manager keeps personal assignments. Only legacy rows
        // addressed to the primary manager enter the distribution board.
        $manual = DepartmentManagers::workCoverage()['manual'][$task['department']] ?? null;
        return (string) $task['assigneeId'] === ($manual['managerId'] ?? (string) $user->employee_id);
    }

    public static function awaitingDelegate(array $task): bool
    {
        return self::legacyQueue($task)
            && (DepartmentManagers::workCoverage()['manual'][$task['department']]['managerId'] ?? '') === (string) $task['assigneeId'];
    }

    private static function legacyQueue(array $task): bool
    {
        $employee = (string) ($task['assigneeId'] ?? '');
        if ($employee === '' || ($task['status'] ?? '') !== 'in_progress'
            || !in_array($task['assignmentMode'] ?? '', ['', 'direct', 'manager_assigned', 'manager'], true)
            || !in_array($task['employeeState'] ?? 'new', ['new', 'received'], true)
            || !empty($task['returnedForRevision']) || !self::ordinary($task)) return false;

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
        $manager = (string) (DepartmentManagers::workEffective()[$department] ?? '');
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
        if ($manager !== $assignee
            && (DepartmentManagers::workCoverage()['manual'][$department]['managerId'] ?? '') !== $assignee) return false;
        if ($same && !in_array($old['employeeState'] ?? 'new', ['new', 'received'], true)) return false;
        // Validate the selected employee before clearing the foreign key for the queue.
        $selected = Employee::find($assignee);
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
