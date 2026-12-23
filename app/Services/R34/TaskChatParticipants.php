<?php

namespace App\Services\R34;

use App\Models\{AuditEvent, Setting, Task, User};
use App\Support\{DepartmentManagers, PurchaseExecutiveReview, R19HrAccess, RecordAccess};

final class TaskChatParticipants
{
    /**
     * Snapshot the conversation audience at send time. Access alone is not membership.
     *
     * @return list<string>
     */
    public static function ids(Task $task, User $sender): array
    {
        return Setting::readOnlySnapshot(function () use ($task, $sender) {
            $data = $task->document();
            $flow = $data['socialFlow'] ?? [];
            $assignee = array_key_exists('assigneeId', $data) ? $data['assigneeId'] : ($data['employeeId'] ?? $task->employee_id);
            $employees = [$assignee, $flow['keyAccountId'] ?? null];
            $accounts = [$data['creatorId'] ?? AuditEvent::where('resource', 'tasks')->where('record_id', $task->id)
                ->where('action', 'create')->latest()->value('actor_id')];

            foreach ($data['workChat'] ?? [] as $message) {
                if (empty($message['system']) && empty($message['deletedAt'])) $accounts[] = $message['byId'] ?? null;
            }
            if (($data['keyAccountFlow']['status'] ?? '') === 'pending') $accounts[] = $data['keyAccountFlow']['ownerId'] ?? null;
            if (($flow['stage'] ?? '') === 'key_account') {
                $employees = array_merge($employees, $flow['keyAccountIds'] ?? []);
            } elseif (($flow['stage'] ?? '') === 'production') {
                $employees = array_merge($employees, $flow['pendingProductionIds'] ?? []);
                $accounts[] = $flow['assignedBy'] ?? null;
            }
            $waitingAssignment = blank($assignee) && blank($data['assignee'] ?? null)
                && ($data['employeeState'] ?? 'new') === 'new';
            if (PurchaseExecutiveReview::isPending($data)) {
                $accounts[] = PurchaseExecutiveReview::recipient()?->id;
            } elseif (($data['status'] ?? '') === 'in_progress'
                && ($waitingAssignment || ($data['employeeState'] ?? '') === 'submitted')) {
                $employees[] = DepartmentManagers::workEffective()[$data['department'] ?? ''] ?? null;
            }

            $validId = static fn ($id) => (is_string($id) || is_int($id)) && filled($id);
            $accounts = array_unique(array_filter($accounts, $validId));
            $employees = array_unique(array_filter($employees, $validId));
            return User::with(['role', 'employee'])->where('active', true)->where('must_change', false)
                ->whereKeyNot($sender->id)
                ->where(fn ($query) => $query->whereIn('id', $accounts)->orWhereIn('employee_id', $employees))
                ->get(['id', 'employee_id', 'role_id', 'department', 'active', 'must_change', 'is_root', 'locked_until', 'data'])
                ->filter(function (User $user) use ($data) {
                    if ($user->locked_until?->isFuture()) return false;
                    $employee = $user->employee;
                    if ($user->employee_id && (!$employee || !R19HrAccess::activeEmployee($employee)
                        || !empty($employee->data['archivedAt']) || !empty($employee->data['deletedAt']))) return false;
                    return RecordAccess::readable($user, 'tasks', $data, 'details');
                })->values()->modelKeys();
        });
    }
}
