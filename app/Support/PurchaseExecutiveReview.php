<?php

namespace App\Support;

use App\Models\{Setting, User};
use App\Services\R34\Hierarchy;

final class PurchaseExecutiveReview
{
    public const DEPARTMENT = 'المشتريات';
    public const ASSIGNEE_ID = 'EMP/00495';

    public static function isRouted(array $task): bool
    {
        return ($task['department'] ?? '') === self::DEPARTMENT
            && (string) ($task['assigneeId'] ?? '') === self::ASSIGNEE_ID;
    }

    public static function isPending(array $task): bool
    {
        return self::isRouted($task) && ($task['status'] ?? '') === 'in_progress'
            && ($task['employeeState'] ?? '') === 'submitted' && empty($task['deletedAt']);
    }

    public static function recipient(): ?User
    {
        return Setting::memoizedRead('@purchase-executive-review', function () {
            $id = (string) Hierarchy::get()['executiveId'];
            if ($id === '' || $id === self::ASSIGNEE_ID) return null;
            $account = Hierarchy::userFor($id);
            $employee = $account?->employee;
            return $account && !$account->must_change && $employee && empty($employee->data['archivedAt'])
                && R19HrAccess::activeEmployee($employee) && $account->allows('purchases', 'view') ? $account : null;
        });
    }

    public static function name(): string
    {
        return self::recipient()?->name ?? '';
    }

    public static function isReviewer(User $actor): bool
    {
        if (!$actor->active || $actor->must_change || !$actor->employee_id
            || (string) $actor->employee_id !== (string) Hierarchy::get()['executiveId']) return false;
        return self::recipient()?->is($actor) === true;
    }

    public static function permissions(User $actor): array
    {
        $reviewer = self::isReviewer($actor);
        $submitter = $actor->active && !$actor->must_change && (string) $actor->employee_id === self::ASSIGNEE_ID;
        return [
            'purchaseExecutiveReviewer' => $reviewer,
            'purchaseExecutiveSubmitter' => $submitter,
            'purchaseExecutiveReviewName' => $submitter || $reviewer ? self::name() : '',
        ];
    }

    public static function canReview(User $actor, array $task): bool
    {
        return $actor->active && !$actor->must_change && self::isPending($task)
            && ($actor->root() || self::isReviewer($actor));
    }

    public static function changesReview(array $before, array $after): bool
    {
        foreach (['department', 'assigneeId', 'assignmentMode', 'status', 'employeeState', 'returnedForRevision', 'deletedAt'] as $key) {
            if (($before[$key] ?? null) !== ($after[$key] ?? null)) return true;
        }
        return false;
    }

    public static function isReturn(array $after): bool
    {
        return self::isRouted($after) && ($after['status'] ?? '') === 'in_progress'
            && ($after['employeeState'] ?? '') === 'paused' && ($after['returnedForRevision'] ?? false) === true;
    }

    public static function isApproval(array $before, array $after): bool
    {
        if (($after['employeeState'] ?? '') !== 'finished'
            || (string) ($after['assigneeId'] ?? '') !== self::ASSIGNEE_ID) return false;
        if (($after['status'] ?? '') === 'completed') {
            return self::isRouted($after) && (!empty($before['parentTaskId']) || PersonalTask::matches($before));
        }
        return ($after['status'] ?? '') === 'awaiting_invoice' && ($after['department'] ?? '') === 'المحاسبة'
            && empty($before['parentTaskId']);
    }

    public static function canWriteDecision(User $actor, array $before, array $after, array $changed): bool
    {
        if (!self::canReview($actor, $before)) return false;
        if (self::isReturn($after)) {
            return !array_diff($changed, ['assignee', 'employeeState', 'returnedForRevision', 'reviewManager', 'workChat', 'attachments'])
                && (!in_array('attachments', $changed, true) || $actor->allows('purchases', 'attachments'));
        }
        return self::isApproval($before, $after) && !array_diff($changed, [
            'assignee', 'department', 'status', 'employeeState', 'reviewManager', 'returnedForRevision', 'closedFromDepartment',
            'closedAt', 'closedBy', 'completedAt', 'completedBy', 'workTiming',
        ]);
    }
}
