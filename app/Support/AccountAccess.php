<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class AccountAccess
{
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
            $users->whereHas('employee', fn (Builder $employees) => $employees->where('department', $department))
                ->orWhere(function (Builder $users) use ($department) {
                    $users->where('department', $department)
                        ->whereDoesntHave('employee', fn (Builder $employees) => $employees->whereNotNull('department'));
                });
        });
    }
}

