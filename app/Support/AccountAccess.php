<?php

namespace App\Support;

use App\Models\{Employee, User};
use Illuminate\Database\Eloquent\Builder;

final class AccountAccess
{
    public static function allowedActiveEmployee(User $account, array $accounts): ?Employee
    {
        $allowedId = $accounts[(string) $account->id] ?? null;
        if (!$account->active || $account->must_change || $allowedId === null
            || $allowedId !== (string) $account->employee_id) {
            return null;
        }

        $employee = $account->employee;
        return $employee && R19HrAccess::activeEmployee($employee) && empty($employee->data['archivedAt'])
            && empty($employee->data['deletedAt']) ? $employee : null;
    }

    public static function coversAllDepartments(User $actor): bool
    {
        return $actor->root() || ($actor->role?->data['scope'] ?? null) === 'all';
    }

    public static function department(User $account): string
    {
        return $account->employee?->department ?? $account->department ?? '';
    }

    public static function coversDepartment(User $actor, string $department): bool
    {
        return self::coversAllDepartments($actor)
            || ($department !== '' && $department === self::department($actor));
    }

    public static function canCreateEmployeesAcrossDepartments(User $actor): bool
    {
        return $actor->globalPermission('manageUsers') && User::departmentApp(self::department($actor)) === 'hr';
    }

    public static function canViewCompanyDirectory(User $actor): bool
    {
        return (string) $actor->id === config('hr_leave.manager_user_id')
            && HrLeavePolicy::isManager((string) $actor->employee_id)
            && !$actor->must_change
            && self::canCreateEmployeesAcrossDepartments($actor);
    }

    /** @return Builder<User> */
    public static function directoryUsers(User $actor): Builder
    {
        return (self::canViewCompanyDirectory($actor) ? User::query() : self::visibleUsers($actor))
            ->with(['employee', 'role']);
    }

    public static function directoryDocument(User $actor, User $target): array
    {
        $manageable = self::canManageTarget($actor, $target);
        $canManageUsers = $manageable && $actor->globalPermission('manageUsers');
        $edit = $canManageUsers && self::withinPermissionCeiling($actor, $target->role?->data ?? []);
        $isOtherAccount = (string) $target->id !== (string) $actor->id && !$target->root();
        $document = !$manageable && self::canViewCompanyDirectory($actor) ? [
            'id' => $target->id,
            'name' => $target->name,
            'username' => $target->username,
            'roleId' => $target->role_id,
            'employeeId' => $target->employee_id ?? '',
            'department' => self::department($target),
            'active' => $target->active,
            'isRoot' => $target->root(),
            'lastLogin' => $target->last_login?->toIso8601String() ?? '',
        ] : $target->document();
        $document['employeeName'] = (string) ($target->employee?->data['name'] ?? '');
        $document['accountActions'] = [
            'edit' => $edit,
            'permissions' => $manageable && !$target->root() && $actor->globalPermission('managePermissions'),
            'toggle' => $edit && $isOtherAccount,
            'delete' => $canManageUsers && $isOtherAccount,
        ];

        return $document;
    }

    public static function canManageTarget(User $actor, User $target): bool
    {
        if ($actor->root()) {
            return true;
        }
        if ($target->root() || !self::coversDepartment($actor, self::department($target))
            || ($target->taskScope() === 'all' && $actor->taskScope() !== 'all')) {
            return false;
        }

        $role = $target->role?->data ?? [];
        $role['globals'] = array_replace($role['globals'] ?? [], $target->data['globalOverrides'] ?? []);
        $role['modules'] = array_replace_recursive($role['modules'] ?? [], $target->data['moduleOverrides'] ?? []);

        return self::withinPermissionCeiling($actor, $role);
    }

    public static function withinPermissionCeiling(User $actor, array $data): bool
    {
        if ($actor->root()) {
            return true;
        }
        if (($data['scope'] ?? '') === 'all' && ($actor->role?->data['scope'] ?? '') !== 'all') {
            return false;
        }
        $department = User::departmentApp($actor->department);
        foreach ($data['scopeActions'] ?? [] as $action => $yes) {
            if ($yes && !$actor->allows($department, $action)) return false;
        }
        foreach ($data['globals'] ?? [] as $key => $yes) {
            // Retired grants on existing accounts and roles cannot raise their permission ceiling.
            if (!$yes || $key === 'personalTaskCreate') continue;
            // Existing account and role grants for linked tasks keep their original ceiling.
            if ($key === 'createTasks' ? !$actor->legacyTaskCreationGrant() : !$actor->globalPermission($key)) return false;
        }
        foreach ($data['modules'] ?? [] as $module => $actions) {
            foreach ($actions as $action => $yes) {
                if ($yes && !$actor->allows($module, $action)) return false;
            }
        }

        return true;
    }

    /** @return Builder<User> */
    public static function visibleUsers(User $actor): Builder
    {
        $users = User::query();
        if (self::coversAllDepartments($actor)) {
            return $users;
        }
        $department = self::department($actor);
        if ($department === '') {
            return $users->whereKey($actor->id);
        }

        return $users->where('is_root', false)->where(function (Builder $users) use ($department) {
            $users->whereHas('employee', fn (Builder $employees) => SocialDepartments::staffIn($employees, $department))
                ->orWhere(function (Builder $users) use ($department) {
                    SocialDepartments::staffIn($users, $department, true)
                        ->whereDoesntHave('employee', fn (Builder $employees) => $employees->whereNotNull('department'));
                });
        });
    }
}

