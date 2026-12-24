<?php

namespace App\Support;

use App\Models\{Setting, Task, User};
use App\Services\R34\CommandContext;

/** Atomic handoffs of ordinary work to an unassigned department queue. */
final class TaskQueueTransfer
{
    public const FROM_STORE = 'admin-task-transfer';
    public const REOPEN_PACKAGE = 'reopen-package-task';
    public const APPROVE_PUBLISHING = 'approve-publishing';
    public const EVENTS = [
        'admin_task_transfer' => self::FROM_STORE,
        'package_task_reopened' => self::REOPEN_PACKAGE,
        'manager_task_routed' => ManagerTaskRouting::COMMAND,
        'marketing_publishing_approval' => self::APPROVE_PUBLISHING,
    ];

    private static function authorized(User $actor, string $command): bool
    {
        if (!$actor->active || $actor->must_change) return false;
        return match ($command) {
            self::FROM_STORE => $actor->root() && $actor->username === 'mosh_admin',
            self::APPROVE_PUBLISHING => ($actor->root() || SocialSubtaskFlow::canCreate($actor))
                && $actor->allowsWork('marketing', 'view') && $actor->allowsWork('marketing', 'details')
                && $actor->allowsWork('marketing', 'approve'),
            default => false,
        };
    }

    private static function ordinary(array $task): bool
    {
        $timing = $task['workTiming'] ?? [];
        return ManagerTaskDistribution::ordinaryWork($task) && empty($task['parentTaskId'])
            && !in_array($task['assignmentMode'] ?? '', ['shared', 'shared_team'], true)
            && ($task['sharedNodeType'] ?? '') !== 'team'
            && empty($timing['activeStartedAt']) && empty($timing['active_started_at'])
            && empty($timing['activeSession']) && empty($timing['active_session']);
    }

    public static function inStore(array $task): bool
    {
        return ($task['department'] ?? '') === 'المهمات' && self::ordinary($task)
            && empty($task['assigneeId']) && empty($task['assignee'])
            && in_array($task['employeeState'] ?? 'new', ['new', 'finished'], true);
    }

    public static function canSendFromStore(User $actor, array $task): bool
    {
        return self::authorized($actor, self::FROM_STORE) && self::inStore($task);
    }

    public static function canManageStore(User $actor): bool
    {
        return self::authorized($actor, self::FROM_STORE);
    }

    private static function submittedForApproval(array $task): bool
    {
        return ($task['department'] ?? '') === SocialSubtaskFlow::MARKETING
            && ($task['status'] ?? '') === 'in_progress' && ($task['employeeState'] ?? '') === 'submitted'
            && !empty($task['assigneeId']) && self::ordinary($task)
            && !in_array($task['followUp']['stage'] ?? '', ['changes', 'review', 'final'], true);
    }

    /** A delivery to the acting manager can be decided without a second self-submission. */
    public static function managerDelivery(User $actor, array $task): bool
    {
        $flow = $task['followUp'] ?? [];
        return ($flow['stage'] ?? '') === 'delivered' && empty($flow['revisionClosed'])
            && empty($flow['pendingReviews']) && empty($flow['needsExecution'])
            && ($task['department'] ?? '') === SocialSubtaskFlow::MARKETING
            && ($flow['senderDepartment'] ?? '') === $task['department']
            && ($flow['senderId'] ?? '') === (string) $actor->employee_id
            && ($task['assigneeId'] ?? '') === $flow['senderId']
            && ($task['status'] ?? '') === 'in_progress'
            && in_array($task['employeeState'] ?? '', ['new','received','paused'], true)
            && self::ordinary($task) && SocialSubtaskFlow::canCreate($actor)
            && self::authorized($actor, self::APPROVE_PUBLISHING)
            && !BusinessRules::legacyAccountingPackage($task);
    }

    public static function canApproveForPublishing(User $actor, array $task): bool
    {
        return self::submittedForApproval($task) && self::authorized($actor, self::APPROVE_PUBLISHING)
            && RecordAccess::readable($actor, 'tasks', $task, 'details');
    }

    /** A recommendation belongs to one submission. It never authorizes or determines the manager's decision. */
    public static function observeApprovalIntent(User $actor, ?array $before, array &$task): void
    {
        $intent = $task['marketingApprovalIntent'] ?? null;
        if ($intent === 'publish' && CommandContext::permits(TaskFollowUp::COMMAND, (string) $task['id'])
            && self::submittedForApproval($task)) return;
        $prior = $before['marketingApprovalIntent'] ?? null;
        $sameWorker = ($before['assigneeId'] ?? '') === ($task['assigneeId'] ?? '')
            && ($before['department'] ?? '') === ($task['department'] ?? '');
        if ($intent === $prior) {
            // Full forms and chat can echo an existing recommendation. A new review must never inherit it.
            if ($prior === null || !$sameWorker || ($before['employeeState'] ?? '') !== 'submitted'
                || !self::submittedForApproval($task)) {
                unset($task['marketingApprovalIntent']);
            }
            return;
        }

        BusinessRules::need(in_array($intent, ['publish', 'finish'], true), 'اختر اعتماد النشر أو اعتماد الإنجاز.');
        abort_unless($sameWorker && ($before['assigneeId'] ?? '') === (string) $actor->employee_id
            && in_array($before['employeeState'] ?? '', ['working', 'paused'], true)
            && ($before['status'] ?? '') === 'in_progress' && ManagerTaskDistribution::ordinaryWork($before)
            && empty($before['parentTaskId']) && self::submittedForApproval($task)
            && !TaskFollowUp::requiresReview($task), 403, 'يحدّد موظف التسويق نوع الاعتماد عند تسليم مهمته فقط.');

        // A limited employee view may not include the siblings that identify an older accounting package.
        if (BusinessRules::legacyAccountingPackage($task)) unset($task['marketingApprovalIntent']);
    }

    /** A configured employee alone does not guarantee anyone can open the queue. */
    public static function destinations(?string $only = null): array
    {
        $queues = Setting::readOnlySnapshot(fn () => Setting::memoizedRead('@task-receiving-queues', function () {
            // Administration needs a named recipient, and administrative services is a logistics alias.
            $departments = array_diff(BusinessRules::departments(), ['المهمات', 'الإدارة', 'الخدمات الإدارية']);
            $managers = array_filter(array_intersect_key(DepartmentManagers::workEffective(), array_flip($departments)));
            if (!$managers) return [];
            $departments = array_intersect($departments, array_keys($managers));
            $users = User::with(['employee', 'role'])->where('active', true)
                ->whereIn('employee_id', array_unique(array_values($managers)))->get()->groupBy('employee_id');
            return array_values(array_filter($departments, static fn (string $department) =>
                $users->get($managers[$department])?->contains(static fn (User $manager) =>
                    ManagerTaskDistribution::canDistribute($manager, $department))));
        }));
        return $only === null ? $queues : array_values(array_intersect($queues, [$only]));
    }

    private static function sendFromStore(array $task, array $input): array
    {
        abort_unless(self::inStore($task), 409, 'الإرسال متاح للمهمات العادية المفتوحة في «المهمات» فقط.');
        $department = $input['department'];
        abort_unless(self::destinations($department), 422, 'اختر قسماً له مدير يملك صلاحية توزيع المهام.');
        $reason = trim($input['reason']);
        return ['type' => 'admin_task_transfer', 'toDepartment' => $department, 'reason' => $reason,
            'text' => "أُرسلت المهمة من «المهمات» إلى «{$department}» للتوزيع. السبب: {$reason}"];
    }

    private static function approvePublishing(User $actor, array $task): array
    {
        abort_unless(self::submittedForApproval($task) || self::managerDelivery($actor, $task), 409, 'المهمة ليست بانتظار اعتماد التسويق للنشر.');
        abort_if(BusinessRules::legacyAccountingPackage($task), 409, 'الاعتماد للنشر متاح للمهمة العادية فقط.');
        BusinessRules::requireTaskChildrenFinished($task);
        abort_unless(self::destinations(SocialSubtaskFlow::PUBLISHING), 409,
            'لا يوجد مدير متاح لتوزيع مهام النشر. بقيت المهمة بانتظار الاعتماد في التسويق.');
        return ['type' => 'marketing_publishing_approval', 'toDepartment' => SocialSubtaskFlow::PUBLISHING,
            'fromEmployeeId' => (string) $task['assigneeId'],
            'text' => 'اعتمد مدير التسويق العمل وأرسل المهمة إلى قسم النشر للتوزيع.'];
    }

    public static function perform(User $actor, string $id, string $command, array $input): array
    {
        abort_unless(self::authorized($actor, $command), 403);
        $result = R19Store::commit($actor, $command.':'.$id, $input,
            function (string $tx) use ($actor, $id, $command, $input) {
                abort_unless(self::authorized($actor, $command), 403);
                $row = Task::whereKey($id)->lockForUpdate()->firstOrFail();
                $task = $row->document();
                abort_unless(RecordAccess::readable($actor, 'tasks', $task, 'details'), 404);
                abort_unless((int) $input['version'] === $row->version, 409, 'تغيّرت المهمة. حدّثها قبل الإرسال.');
                $event = match ($command) {
                    self::FROM_STORE => self::sendFromStore($task, $input),
                    self::APPROVE_PUBLISHING => self::approvePublishing($actor, $task),
                };
                $event += ['actorId' => (string) $actor->id, 'fromDepartment' => $task['department']];
                $patch = ['department' => $event['toDepartment'], 'status' => 'in_progress',
                    'assigneeId' => '', 'assignee' => '', 'history' => [...($task['history'] ?? []), $event]];
                $change = CommandContext::run($command, $id, fn () => Records::change($actor, [
                    'resource' => 'tasks', 'id' => $id, 'action' => 'update',
                    'version' => $row->version, 'data' => $patch,
                ], $tx));
                $changes = [$change];
                BusinessRules::afterTransaction($actor, $changes, $tx);
                return ['id' => $id];
            });
        abort_unless(self::authorized($actor, $command), 403);
        $task = Task::findOrFail($id)->document();
        return $result + ['task' => RecordAccess::readable($actor, 'tasks', $task, 'details')
            ? RecordAccess::document($actor, 'tasks', $task) : null];
    }
}
