<?php

namespace App\Support;

use App\Models\{Employee, Task, User};
use App\Services\R34\CommandContext;
use Illuminate\Database\Eloquent\Builder;

final class KeyAccountTaskFlow
{
    public const COMMAND = 'key-account-flow';
    private const OPEN_STATUSES = ['new', 'in_progress'];

    public static function employee(User $actor): ?Employee
    {
        return AccountAccess::allowedActiveEmployee($actor, config('mosh.key_account_task_accounts', []));
    }

    public static function guard(?array $old, array &$new): void
    {
        $id = (string) $new['id'];
        if (CommandContext::permits(self::COMMAND, $id)) {
            if (($new['department'] ?? '') !== ($old['department'] ?? '')
                || ($new['assigneeId'] ?? '') !== ($old['assigneeId'] ?? '')) {
                unset($new['approvalRoute'], $new['approvalIndex'], $new['reviewState'], $new['managerFinalPending'],
                    $new['followUpFromDepartment'], $new['closedFromDepartment'], $new['closedAt'], $new['closedBy']);
            }
            return;
        }

        abort_if(($new['keyAccountFlow'] ?? null) !== ($old['keyAccountFlow'] ?? null), 403,
            'استخدم نافذة متابعة موافقات العملاء لتسجيل الإرسال أو الموافقة.');

        if (($old['keyAccountFlow']['status'] ?? '') !== 'pending'
            || !self::active($old) || CommandContext::permits('cancel-task', $id)) return;

        foreach (['department', 'assigneeId', 'employeeState', 'status', 'parentTaskId', 'sharedDistributionRoot', 'sharedTeamContainer'] as $field) {
            abort_if(($old[$field] ?? null) !== ($new[$field] ?? null), 409,
                'المهمة بانتظار موافقة العميل. سجّل الموافقة من نافذة المتابعة أولاً.');
        }
    }

    public static function index(User $actor): array
    {
        $employee = self::employee($actor);
        abort_unless($employee, 403, 'متابعة موافقات العملاء متاحة لحسابات الكي أكونت المخصصة.');
        $items = self::openTasks()->where(function (Builder $query) use ($actor, $employee) {
            $query->where('employee_id', (string) $employee->id)
                ->orWhere('data->keyAccountFlow->ownerId', (string) $actor->id);
        })->orderByDesc('updated_at')->orderBy('id')->get()
            ->filter(fn (Task $row) => self::visible($actor, $row->document()));
        $items->filter(fn (Task $row) => $row->customer_id && blank($row->data['customer'] ?? null))
            ->load('customer:id,data');
        $items = $items->map(fn (Task $row) => self::summary($actor, $row))->values();

        return [
            'items' => $items->all(),
            'pendingCount' => $items->where('flowStatus', 'pending')->count(),
            'destinations' => array_map(fn (array $target) => $target['label'], config('mosh.key_account_task_destinations')),
        ];
    }

    public static function pending(User $actor): array
    {
        if (!self::employee($actor)) return ['count' => 0, 'oldest' => null];
        $sent = self::openTasks()->where('data->keyAccountFlow->ownerId', (string) $actor->id)
            ->where('data->keyAccountFlow->ownerEmployeeId', (string) $actor->employee_id)
            ->where('data->keyAccountFlow->status', 'pending')
            ->get(['data'])->map(fn (Task $row) => TaskExecutionClock::epoch($row->data['keyAccountFlow']['sentAt'] ?? null))
            ->filter(fn (?int $value) => $value !== null);
        return ['count' => $sent->count(), 'oldest' => $sent->min()];
    }

    public static function perform(User $actor, string $id, array $input): array
    {
        abort_unless(self::employee($actor), 403);
        R19Store::commit($actor, self::COMMAND.':'.$id, $input, function (string $transaction) use ($actor, $id, $input) {
            abort_unless(self::employee($actor->unsetRelation('employee')), 403);
            $row = Task::findOrFail($id);
            $task = $row->document();
            abort_unless(self::visible($actor, $task), 404, 'المهمة غير متاحة لهذا الحساب.');
            abort_unless((int) $input['version'] === $row->version, 409, 'تم تعديل المهمة. حدّث القائمة قبل إعادة المحاولة.');
            $command = $input['command'];
            abort_unless(in_array($command, self::actions($actor, $task), true), 409,
                'الإجراء غير متاح في المرحلة الحالية للمهمة.');

            $flow = $task['keyAccountFlow'] ?? [
                'ownerId' => (string) $actor->id,
                'ownerEmployeeId' => (string) $actor->employee_id,
                'status' => 'tracking',
            ];
            $now = now()->toIso8601String();
            if ($command === 'send') {
                $flow['status'] = 'pending';
                $flow['sentAt'] = $now;
                $patch = ($task['employeeState'] ?? '') === 'working' ? ['employeeState' => 'paused'] : [];
                $history = 'سُجّل إرسال المهمة إلى العميل بانتظار الموافقة.';
            } elseif ($command === 'approve' && SocialSubtaskFlow::socialRoot($task)) {
                $patch = SocialSubtaskFlow::clientApproved($actor, $task);
                $flow['destination'] = 'social_manager';
                $flow['status'] = 'approved';
                $flow['approvedAt'] = $now;
                $history = 'سُجّلت موافقة العميل وأُرسلت المهمة لمدير السوشال ميديا لاعتماد النشر.';
            } else {
                $destination = $command === 'approve' ? 'publishing' : $input['destination'];
                $target = config('mosh.key_account_task_destinations.'.$destination);
                $patch = self::assignment($target, $task);
                $flow['destination'] = $destination;
                $history = 'حُوّلت المهمة إلى '.$target['label'].'.';
                if ($command === 'approve') {
                    $flow['status'] = 'approved';
                    $flow['approvedAt'] = $now;
                    $history = 'سُجّلت موافقة العميل وحُوّلت المهمة إلى '.$target['label'].'.';
                }
            }
            $patch['keyAccountFlow'] = $flow;
            $patch['history'] = [...($task['history'] ?? []), ['text' => $history]];
            $operation = [
                'resource' => 'tasks', 'id' => $id, 'action' => 'update',
                'version' => $row->version, 'data' => $patch,
            ];
            $change = CommandContext::run(self::COMMAND, $id, fn () => Records::change($actor, $operation, $transaction));
            $changes = [$change];
            BusinessRules::afterTransaction($actor, $changes, $transaction);
            return ['id' => $id];
        });

        abort_unless(self::employee($actor), 403);
        $row = Task::findOrFail($id);
        abort_unless(self::tracked($actor, $row->document()), 404);
        return self::summary($actor, $row);
    }

    private static function openTasks(): Builder
    {
        return Task::whereIn('status', self::OPEN_STATUSES)
            ->where(fn (Builder $query) => $query->whereNull('data->deletedAt')->orWhere('data->deletedAt', ''))
            ->where(fn (Builder $query) => $query->whereNull('data->archivedAt')->orWhere('data->archivedAt', ''));
    }

    private static function active(?array $task): bool
    {
        return in_array($task['status'] ?? '', self::OPEN_STATUSES, true)
            && empty($task['deletedAt']) && empty($task['archivedAt']);
    }

    private static function tracked(User $actor, array $task): bool
    {
        return ($task['keyAccountFlow']['ownerId'] ?? null) === (string) $actor->id
            && ($task['keyAccountFlow']['ownerEmployeeId'] ?? null) === (string) $actor->employee_id;
    }

    private static function assigned(User $actor, array $task): bool
    {
        return (string) ($task['assigneeId'] ?? '') === (string) $actor->employee_id
            && $actor->allows(RecordAccess::module('tasks', $task), 'details');
    }

    private static function visible(User $actor, array $task): bool
    {
        if (!self::active($task)) return false;
        if (self::tracked($actor, $task)) return true;
        return empty($task['keyAccountFlow']) && self::assigned($actor, $task) && self::handoffTask($task);
    }

    private static function handoffTask(array $task): bool
    {
        if (!empty($task['socialFlow'])) {
            // Only a single assigned owner can start client tracking, after any team claim.
            return SocialSubtaskFlow::socialRoot($task) && $task['socialFlow']['stage'] === 'key_account'
                && count($task['socialFlow']['keyAccountIds'] ?? []) === 1;
        }
        return !PersonalTask::matches($task) && empty($task['parentTaskId'])
            && empty($task['sharedDistributionRoot']) && empty($task['sharedTeamContainer'])
            && empty($task['sharedDistributionChild']) && ($task['department'] ?? '') !== 'المحاسبة';
    }

    private static function actions(User $actor, array $task): array
    {
        if (!self::visible($actor, $task) || !self::handoffTask($task)) return [];
        $status = $task['keyAccountFlow']['status'] ?? '';
        if ($status === 'approved') return [];
        if ($status === 'pending') return ['approve'];

        $state = $task['employeeState'] ?? 'new';
        $assigned = self::assigned($actor, $task) && in_array($state, ['new', 'received', 'working', 'paused'], true);
        // Production and publishing of social items go through the social handoff, never the legacy route.
        if (SocialSubtaskFlow::socialRoot($task)) return $assigned ? ['send'] : [];
        $followUp = self::tracked($actor, $task) && ($task['department'] ?? '') === 'المهمات'
            && $state === 'finished' && empty($task['assigneeId']);
        return ($assigned || $followUp) ? ['route', 'send'] : [];
    }

    private static function assignment(array $target, array $task): array
    {
        $department = $target['department'];
        $id = $target['employeeId'] ?? '';
        $employee = $id !== '' ? Employee::find($id) : null;
        if ($id !== '') {
            abort_unless($employee && R19HrAccess::activeEmployee($employee) && empty($employee->data['archivedAt'])
                && empty($employee->data['deletedAt']) && ($employee->data['department'] ?? '') === $department,
                409, 'الموظف المحدد غير متاح حالياً في القسم المستهدف.');
        }
        abort_if(($task['department'] ?? '') === $department && ($task['assigneeId'] ?? '') === $id, 409,
            'المهمة موجودة بالفعل عند هذه الجهة.');

        return [
            'department' => $department, 'assigneeId' => $id, 'assignee' => $employee?->data['name'] ?? '',
            'assignmentMode' => $id !== '' ? 'direct' : 'manager', 'employeeState' => 'new', 'status' => 'in_progress',
            'reviewManager' => '', 'returnedForRevision' => false,
        ];
    }

    private static function summary(User $actor, Task $row): array
    {
        $task = $row->document();
        $flow = $task['keyAccountFlow'] ?? [];
        $customer = trim((string) ($task['customer'] ?? ''));
        return [
            'id' => (string) $task['id'], 'version' => $task['_version'],
            'number' => (string) (($task['taskNo'] ?? '') ?: (($task['number'] ?? '') ?: $task['id'])),
            'title' => $task['title'] ?? '',
            'customerId' => (string) ($row->customer_id ?: ($task['customerId'] ?? '')),
            'customer' => $customer === '' ? trim((string) ($row->customer?->data['name'] ?? '')) : $customer,
            'department' => $task['department'] ?? '', 'assignee' => $task['assignee'] ?? '',
            'socialReview' => ($flow['status'] ?? '') === 'approved'
                ? ($flow['destination'] ?? '') === 'social_manager' : SocialSubtaskFlow::socialRoot($task),
            'flowStatus' => $flow['status'] ?? '', 'sentAt' => $flow['sentAt'] ?? null,
            'approvedAt' => $flow['approvedAt'] ?? null, 'actions' => self::actions($actor, $task),
        ];
    }
}
