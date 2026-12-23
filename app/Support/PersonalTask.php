<?php

namespace App\Support;

use App\Models\{Employee, User};

final class PersonalTask
{
    public const ORIGIN = 'personal-task';
    public const PUBLISHING = 'publishing';
    public const CREATION_DISABLED = 'أُلغي خيار «مهمة لنفسي». يمكنك متابعة مهامك السابقة من «مهامي».';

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

    public static function publishingEmployee(User $actor): ?Employee
    {
        return AccountAccess::allowedActiveEmployee($actor, config('mosh.personal_publishing_accounts', []));
    }

    public static function canPublish(User $actor): bool
    {
        $employee = self::publishingEmployee($actor);
        return $employee && ($employee->data['department'] ?? '') === SocialSubtaskFlow::PUBLISHING;
    }

    public static function guard(User $actor, ?array $before, array &$after): void
    {
        $wasPersonal = self::matches($before ?? []);
        $isPersonal = self::matches($after);
        if (!$wasPersonal && !$isPersonal) {
            abort_if(isset($after['personalTaskKind']), 403, 'نوع المهمة الشخصية يُحدد عند إنشاء مهمة لنفسك.');
            return;
        }

        // Historical tasks still support execution and review. A new task cannot take this origin.
        abort_unless($wasPersonal, 403, self::CREATION_DISABLED);

        $editable = ['assignee', 'title', 'description', 'dueDate', 'dueRule', 'notes',
            'status', 'employeeState', 'reviewManager', 'returnedForRevision', 'workChat', 'workTiming', 'attachments',
            'cancellation', 'archivedAt', 'archivedBy', 'history', 'completedAt', 'completedBy',
            'createdAt', 'createdBy', 'updatedAt', 'updatedBy', '_version'];
        foreach (array_diff(array_keys($after), $editable) as $field) {
            abort_if(($after[$field] ?? null) !== ($before[$field] ?? null), 403,
                'هوية المهمة الشخصية وتكليفها ثابتان، وهي مستقلة عن المبيعات والفوترة.');
        }
        abort_unless($isPersonal && in_array($after['status'] ?? '', ['in_progress', 'completed', 'cancelled'], true),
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
        $manager = (string) (DepartmentManagers::workEffective()[$department] ?? '');
        return $manager !== '' && $manager === (string) $actor->employee_id
            && $actor->allowsWork(User::departmentApp($department), 'approve') && ($task['employeeState'] ?? '') === 'submitted';
    }
}
