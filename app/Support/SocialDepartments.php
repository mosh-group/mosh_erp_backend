<?php

namespace App\Support;

use App\Models\{Employee, User};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Read the former Social Media records without moving rows or writing on sign-in. */
final class SocialDepartments
{
    public const FORMER = ['السوشال ميديا', 'السوشل ميديا', 'قسم السوشال ميديا'];

    public static function employee(?string $department, ?string $employeeId, ?string $userId = null): ?string
    {
        if (!in_array($department, self::FORMER, true)) return $department;
        foreach (self::rosters() as $target => $accounts) {
            if ($userId !== null) {
                if (isset($accounts[$userId]) && ($employeeId === null || $accounts[$userId] === $employeeId)) return $target;
            } elseif ($employeeId !== null && in_array($employeeId, $accounts, true)) {
                return $target;
            }
        }
        // Never turn unrelated staff into Key Accounts or publishers.
        return $department;
    }

    /** HR owns the department. The login and directory index may still carry
     * an older assignment. This check is also used while resolving delegation,
     * so it must not depend on the current work manager. */
    public static function marketingStaff(Employee $employee, User $user): bool
    {
        $publishers = config('mosh.personal_publishing_accounts', []);
        return $user->active && !$user->must_change && (string)$user->employee_id === (string)$employee->id
            && DepartmentManagers::eligibleEmployee($employee) && empty($employee->data['deletedAt'])
            && ($employee->data['department'] ?? '') === SocialSubtaskFlow::MARKETING
            && !isset($publishers[$user->id]) && !in_array($employee->id, $publishers, true);
    }

    private static function rosters(): array
    {
        return [
            SocialSubtaskFlow::PUBLISHING => config('mosh.personal_publishing_accounts', []),
            SocialSubtaskFlow::MARKETING => config('mosh.key_account_task_accounts', []),
        ];
    }

    public static function staffIn(Builder $query, string $department, bool $users = false): Builder
    {
        $rosters = self::rosters();
        $ids = $rosters[$department] ?? [];
        $column = $users ? 'users.id' : 'employees.id';
        if (in_array($department, self::FORMER, true)) {
            $mapped = array_merge(...array_values($rosters));
            return $query->where('department', $department)
                ->whereNotIn($column, $users ? array_keys($mapped) : array_values($mapped));
        }
        if (!$ids) return $query->where('department', $department);
        return $query->where(fn ($q) => $q->where('department', $department)
            ->orWhere(fn ($old) => $old->whereIn('department', self::FORMER)
                ->whereIn($column, $users ? array_keys($ids) : array_values($ids))));
    }

    public static function task(?string $department, ?string $owner): ?string
    {
        if (!in_array($department, self::FORMER, true)) return $department;
        return in_array($owner, config('mosh.personal_publishing_accounts', []), true)
            ? SocialSubtaskFlow::PUBLISHING : SocialSubtaskFlow::MARKETING;
    }

    /** A tab opened before deployment can still submit the old department label.
     * Translate before permission checks and never override a current department. */
    public static function normalizeCreation(array &$task): void
    {
        if (!in_array($task['department'] ?? null, self::FORMER, true)
            || PersonalTask::matches($task) || !empty($task['sharedDistributionRoot'])
            || !empty($task['sharedDistributionChild']) || !empty($task['sharedRootTaskId'])
            || !empty($task['sharedTeamContainer'])) return;

        $task['department'] = SocialSubtaskFlow::MARKETING;
        if (empty($task['parentTaskId'])) $task['socialMediaTask'] = true;
        else $task['socialKeyAccountIds'] ??= empty($task['assigneeId']) ? [] : [$task['assigneeId']];
    }

    /** Same mapping in SQL before department permissions, counts, filters and pagination. */
    public static function taskColumn(string $department = 'department', string $owner = 'employee_id'): string
    {
        $quote = static fn (string $value): string => DB::connection()->escape($value);
        $old = implode(', ', array_map($quote, self::FORMER));
        $ids = array_map($quote, array_values(config('mosh.personal_publishing_accounts', [])));
        $publishing = $quote(SocialSubtaskFlow::PUBLISHING);
        $marketing = $quote(SocialSubtaskFlow::MARKETING);
        $target = $ids ? "(CASE WHEN $owner IN (".implode(', ', $ids).") THEN $publishing ELSE $marketing END)" : $marketing;
        return "(CASE WHEN $department IN ($old) THEN $target ELSE $department END)";
    }
}
