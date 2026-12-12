<?php

namespace App\Support;

use App\Models\{Employee, Task, User};
use App\Services\R34\CommandContext;

final class PersonalTask
{
    public const ORIGIN = 'personal-task';
    public const PUBLISHING = 'publishing';
    private const CREATE = 'create-personal-task';

    public static function matches(array $task): bool
    {
        return ($task['origin'] ?? null) === self::ORIGIN;
    }

    public static function ownedBy(User $actor, array $task): bool
    {
        return $actor->active && !$actor->must_change && $actor->employee_id
            && self::matches($task) && (string) ($task['creatorId'] ?? '') === (string) $actor->id
            && (string) ($task['assigneeId'] ?? '') === (string) $actor->employee_id;
    }

    public static function creating(User $actor, array $task): bool
    {
        return self::ownedBy($actor, $task) && CommandContext::permits(self::CREATE, (string) $task['id']);
    }

    public static function publishingEmployee(User $actor): ?Employee
    {
        return AccountAccess::allowedActiveEmployee($actor, config('mosh.personal_publishing_accounts', []));
    }

    public static function canPublish(User $actor): bool
    {
        $employee = self::publishingEmployee($actor);
        return $employee && User::departmentApp((string) ($employee->data['department'] ?? '')) === 'social';
    }

    public static function create(User $actor, array $input): array
    {
        abort_unless($actor->globalPermission('personalTaskCreate'), 403, 'لا تملك صلاحية إنشاء مهمة لنفسك.');
        $kind = $input['personalTaskKind'] ?? 'general';
        if ($kind === self::PUBLISHING) {
            abort_unless(self::canPublish($actor), 403, 'مهمة النشر الشخصية متاحة لحسابات النشر المخصصة.');
        }

        $receipt = R19Store::commit($actor, self::CREATE, $input, function (string $transaction) use ($actor, $input, $kind) {
            $employee = $actor->employee()->lockForUpdate()->first();
            $department = (string) ($employee?->data['department'] ?? '');
            abort_unless($employee && R19HrAccess::activeEmployee($employee) && empty($employee->data['archivedAt'])
                && empty($employee->data['deletedAt'])
                && $department !== '', 403, 'اربط الحساب بملف موظف نشط ومُحدد القسم أولاً.');
            abort_if($kind === self::PUBLISHING && User::departmentApp($department) !== 'social', 403,
                'مهمة النشر الشخصية متاحة لموظفي قسم السوشال ميديا.');

            $id = (string) TaskIdReservations::reserve($actor, 1)['first'];
            $operation = [
                'resource' => 'tasks', 'id' => $id, 'action' => 'create',
                'data' => [
                    'title' => $input['title'],
                    'description' => $input['description'] ?? '',
                    'dueDate' => $input['dueDate'] ?? '',
                    'department' => $department,
                    'number' => $id,
                    'taskNo' => $id,
                    'origin' => self::ORIGIN,
                    'personalTaskKind' => $kind,
                    'assigneeId' => (string) $employee->id,
                    'assignee' => $employee->data['name'],
                    'assignmentMode' => 'direct',
                    'status' => 'in_progress',
                    'employeeState' => 'new',
                ],
            ];
            $change = CommandContext::run(self::CREATE, $id, fn () => Records::change($actor, $operation, $transaction));
            $changes = [$change];
            BusinessRules::afterTransaction($actor, $changes, $transaction);
            return ['id' => $id];
        });

        $task = Task::findOrFail($receipt['id'])->document();
        abort_unless(self::ownedBy($actor, $task) && empty($task['deletedAt']), 404);
        return RecordAccess::document($actor, 'tasks', $task);
    }

    public static function guard(User $actor, ?array $before, array &$after): void
    {
        $wasPersonal = self::matches($before ?? []);
        $isPersonal = self::matches($after);
        if (!$wasPersonal && !$isPersonal) {
            abort_if(isset($after['personalTaskKind']), 403, 'نوع المهمة الشخصية يُحدد عند إنشاء مهمة لنفسك.');
            return;
        }

        if ($before === null) {
            abort_unless(self::creating($actor, $after), 403, 'أنشئ المهمة الشخصية من «مهامي».');
            return;
        }

        $editable = ['assignee', 'title', 'description', 'dueDate', 'dueRule', 'notes',
            'status', 'employeeState', 'reviewManager', 'returnedForRevision', 'workChat', 'workTiming', 'attachments',
            'cancellation', 'archivedAt', 'archivedBy', 'history', 'completedAt', 'completedBy',
            'createdAt', 'createdBy', 'updatedAt', 'updatedBy', '_version'];
        foreach (array_diff(array_keys($after), $editable) as $field) {
            abort_if(($after[$field] ?? null) !== ($before[$field] ?? null), 403,
                'هوية المهمة الشخصية وتكليفها ثابتان، وهي مستقلة عن المبيعات والفوترة.');
        }
        abort_unless($wasPersonal && $isPersonal && in_array($after['status'] ?? '', ['in_progress', 'completed', 'cancelled'], true),
            403, 'حالة المهمة الشخصية غير صالحة.');

        $approved = ($before['status'] ?? '') !== 'completed' && ($after['status'] ?? '') === 'completed';
        if ($approved) {
            abort_unless(self::canReview($actor, $before) && ($after['employeeState'] ?? '') === 'finished',
                403, 'إنهاء المهمة الشخصية بعد تسليمها متاح لمدير القسم المكلف بالاعتماد.');
            $after['completedAt'] = now()->toIso8601String();
            $after['completedBy'] = $actor->name;
            $after['reviewManager'] = '';
            $after['returnedForRevision'] = false;
        } else {
            if (($before['employeeState'] ?? '') === 'submitted' && ($after['employeeState'] ?? '') === 'paused') {
                abort_unless(self::canReview($actor, $before), 403, 'إعادة المهمة الشخصية للتعديل متاحة لمدير القسم المكلف بالاعتماد.');
            }
            abort_if(($after['employeeState'] ?? '') === 'finished' && ($before['employeeState'] ?? '') !== 'finished',
                403, 'اعتمد المهمة الشخصية بحالة مكتملة.');
            foreach (['completedAt', 'completedBy'] as $field) {
                if (array_key_exists($field, $before)) $after[$field] = $before[$field];
                else unset($after[$field]);
            }
        }
    }

    private static function canReview(User $actor, array $task): bool
    {
        $department = (string) ($task['department'] ?? '');
        $manager = (string) (DepartmentManagers::effective()[$department] ?? '');
        return $manager !== '' && $manager === (string) $actor->employee_id
            && $actor->allows(User::departmentApp($department), 'approve') && ($task['employeeState'] ?? '') === 'submitted';
    }
}
