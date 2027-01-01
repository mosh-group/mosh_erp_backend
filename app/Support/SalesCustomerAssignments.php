<?php

namespace App\Support;

use App\Models\{Customer, Employee, Setting, User};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Private many-to-many links. Neither customer fields nor display names grant access. */
final class SalesCustomerAssignments
{
    private const SALES = 'المبيعات';
    private const CUSTOMER = 'sales-assignment:';
    private const EMPLOYEE = 'sales-portfolio:';

    private static function eligible(?Employee $employee): bool
    {
        return DepartmentManagers::eligibleEmployee($employee) && empty($employee->data['deletedAt']);
    }

    public static function canManage(User $user): bool
    {
        if (!$user->active || $user->must_change) return false;
        if ($user->root() || $user->role_id === 'role_admin') return true;
        $employee = $user->employee;
        if (!self::eligible($employee)) return false;
        return ($employee->data['department'] ?? $employee->department) === 'الإدارة'
            || (DepartmentManagers::normalize(Setting::valueOf('department-managers'))[self::SALES] ?? null) === (string) $employee->id;
    }

    public static function restricted(User $user): bool
    {
        if ($user->active && !$user->must_change && ($user->root() || $user->role_id === 'role_admin')) return false;
        // A missing HR link must never turn a Sales login into unrestricted access.
        $employee = $user->employee;
        return ($employee?->data['department'] ?? $employee?->department ?? $user->department) === self::SALES
            && !self::canManage($user);
    }

    private static function assignee(User $user): bool
    {
        return $user->active && !$user->must_change && self::eligible($user->employee) && self::restricted($user);
    }

    private static function employeeKey(string $id): string
    {
        return self::EMPLOYEE.hash('sha256', $id);
    }

    private static function salesDepartment(Builder $query): void
    {
        $query->where('data->department', self::SALES)->orWhere('department', self::SALES);
    }

    /** Polling reads only an indexed version. A bootstrap that already loaded the
     * IDs reports the version of that same snapshot, even during reassignment. */
    private static function scopeVersion(string $key, ?int $knownVersion = null): int
    {
        return Setting::memoizedRead('@version:'.$key,
            fn () => $knownVersion ?? Setting::whereKey($key)->value('version') ?? 0);
    }

    public static function revision(User $user): string
    {
        // Idle polling should not hydrate personnel files for the other departments.
        // Check the HR record by primary key in case the login department is stale.
        if (!$user->relationLoaded('employee') && $user->department !== self::SALES
            && (!$user->employee_id || !Employee::whereKey($user->employee_id)->where(self::salesDepartment(...))->exists())) return '';
        if (!self::restricted($user)) return '';
        if (!$user->active || $user->must_change || !self::eligible($user->employee)) return 'unavailable';
        $key = self::employeeKey((string) $user->employee_id);
        return hash('sha256', $key.':'.self::scopeVersion($key));
    }

    /** @return list<string> */
    public static function ids(User $user): array
    {
        if (!self::assignee($user)) return [];
        $key = self::employeeKey((string) $user->employee_id);
        return Setting::memoizedRead($key, function () use ($key) {
            $row = R19Store::get($key);
            self::scopeVersion($key, $row['_version'] ?? 0);
            return $row['customerIds'] ?? [];
        });
    }

    private static function roster(): array
    {
        return Setting::readOnlySnapshot(function () {
            $accounts = User::where('active', true)->where('must_change', false)
                ->whereHas('employee', self::salesDepartment(...))
                ->with('employee:id,department,data')->orderBy('employee_id')->get();
            $employees = [];
            foreach ($accounts as $account) {
                if (!self::assignee($account)) continue;
                $employees[$account->employee_id] = ['id' => (string) $account->employee_id,
                    'name' => (string) ($account->employee->data['name'] ?? $account->name)];
            }
            return array_values($employees);
        });
    }

    public static function listing(User $user): array
    {
        abort_unless(self::canManage($user), 403);
        $employees = self::roster();
        $assignments = [];
        foreach (Setting::where('id', 'like', self::CUSTOMER.'%')->orderBy('id')->get() as $row) {
            $assignments[] = [
                'customerId' => $row->value['customerId'],
                // A suspended employee cannot read the customer. Keep the link
                // visible to the manager so it can be revoked before reactivation.
                'employeeIds' => $row->value['employeeIds'],
                'version' => $row->version,
            ];
        }
        return compact('employees', 'assignments');
    }

    /** Update only changed employees under the same business lock as the customer.
     * Keep empty rows so an old form cannot restore a revoked assignment. */
    private static function syncEmployees(string $customerId, array $before, array $after): void
    {
        $added = array_diff($after, $before);
        foreach (array_merge($added, array_diff($before, $after)) as $employeeId) {
            $key = self::employeeKey($employeeId);
            $row = R19Store::get($key);
            $ids = array_values(array_diff($row['customerIds'] ?? [], [$customerId]));
            if (in_array($employeeId, $added, true)) $ids[] = $customerId;
            sort($ids, SORT_STRING);
            R19Store::put($key, ['customerIds' => $ids], $row['_version'] ?? 0);
        }
    }

    public static function forget(Customer $customer): void
    {
        $key = self::CUSTOMER.hash('sha256', (string) $customer->id);
        $row = R19Store::get($key);
        if (!$row) return;
        self::syncEmployees((string) $customer->id, $row['employeeIds'], []);
        Setting::whereKey($key)->delete();
    }

    public static function save(User $actor, array $input): array
    {
        return DB::transaction(function () use ($actor, $input) {
            $lock = DB::table('app_locks')->where('id', 'business');
            // SQLite ignores FOR UPDATE. Acquire its writer lock without advancing the revision.
            $locked = DB::connection()->getDriverName() === 'sqlite'
                ? $lock->increment('revision', 0) : $lock->lockForUpdate()->first();
            abort_unless($locked, 503);
            $user = $actor->fresh();
            abort_unless($user && $user->auth_version === $actor->auth_version
                && $user->employee_id === $actor->employee_id && self::canManage($user), 403);
            $customer = Customer::whereNull('data->deletedAt')->lockForUpdate()->findOrFail($input['customerId']);
            $customerId = (string) $customer->id;
            $key = self::CUSTOMER.hash('sha256', $customerId);
            $row = R19Store::get($key);
            $version = $row['_version'] ?? 0;
            abort_unless($input['version'] === $version, 409, 'تغيّر إسناد العميل. حدّث القائمة قبل الحفظ.');
            $employeeIds = $input['employeeIds'];
            sort($employeeIds, SORT_STRING);
            $before = ['customerId' => $customerId, 'employeeIds' => $row['employeeIds'] ?? [], 'version' => $version];
            $archived = !empty($customer->data['archivedAt']) || !($customer->data['active'] ?? true);
            abort_if($archived && array_diff($employeeIds, $before['employeeIds']),
                422, 'يمكن إلغاء إسناد العميل المؤرشف فقط.');
            abort_if($employeeIds && array_diff($employeeIds, array_column(self::roster(), 'id')),
                422, 'اختر موظفين نشطين من قائمة المبيعات.');
            if ($before['employeeIds'] === $employeeIds) return $before;

            $lock->increment('revision');
            $assignment = compact('customerId', 'employeeIds');
            $saved = R19Store::put($key, $assignment, $version);
            self::syncEmployees($customerId, $before['employeeIds'], $employeeIds);
            $after = $assignment + ['version' => $saved['_version']];
            Audit::record($user, 'sales', 'customer-assignments', $customerId, 'assign', $before, $after);
            return $after;
        }, 3);
    }
}
