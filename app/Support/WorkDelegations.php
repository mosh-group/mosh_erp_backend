<?php

namespace App\Support;

use App\Models\{AuditEvent, Employee, Setting, User};
use Illuminate\Support\{Arr, Str};

/**
 * The small private setting holds at most one current grant per department.
 * Immutable starts, ends and actions live in the existing audit log. Neither
 * expiry nor authorization depends on a browser, a worker or a cleanup job.
 */
final class WorkDelegations
{
    private const KEY = '_work_delegations';
    private const STARTS = 'work-delegations';
    private const ENDS = 'work-delegation-ends';
    public const ACTIONS = 'work-delegation-actions';
    public const REASONS = ['meeting', 'work', 'busy', 'personal', 'other'];

    public static function departments(): array
    {
        // The general task store is not an operating department. Logistics
        // and administrative services share one distribution queue.
        return array_values(array_diff(BusinessRules::departments(), ['المهمات', 'الخدمات الإدارية']));
    }

    private static function available(?Employee $employee, ?User $account): bool
    {
        return $account && $account->active && !$account->must_change
            && DepartmentManagers::eligibleEmployee($employee) && empty($employee->data['deletedAt'])
            && (string)$account->employee_id === (string)$employee->id
            && !DepartmentManagers::onApprovedLeave($employee, now(config('app.timezone')));
    }

    private static function eligible(?Employee $employee, ?User $account, string $department, string $manager): bool
    {
        if (!self::available($employee, $account) || $account->root() || (string)$employee->id === $manager) return false;

        // The HR profile can be newer than the department index after a transfer.
        // Check it again for new grants and on every use of an existing grant.
        $member = $department === SocialSubtaskFlow::MARKETING
            ? SocialDepartments::marketingStaff($employee, $account)
            : $employee->department === $department && ($employee->data['department'] ?? '') === $department;
        return $member && $account->allows(User::departmentApp($department), 'view');
    }

    private static function state(): array
    {
        return Setting::valueOf(self::KEY);
    }

    public static function apply(array $coverage): array
    {
        $state = self::state();
        $now = now()->getTimestamp();
        $coverage['manual'] = [];
        $pending = array_filter($state['active'] ?? [], static fn ($row, $dept) =>
            !empty($state['enabled'][$dept]) && ($coverage['primary'][$dept] ?? '') === $row['managerId']
            && !isset($coverage['acting'][$dept]) && strtotime($row['startsAt']) <= $now
            && $now < strtotime($row['endsAt']), ARRAY_FILTER_USE_BOTH);
        if (!$pending) return $coverage;

        $employees = Employee::whereIn('id', array_merge(array_column($pending, 'managerId'),
            array_column($pending, 'delegateId')))->get(['id','department','data'])->keyBy('id');
        $users = User::with('role')->whereIn('id', array_merge(array_column($pending, 'managerUserId'),
            array_column($pending, 'delegateUserId')))->get(['id','employee_id','department','active','must_change','role_id','is_root','data'])->keyBy('id');
        foreach ($users as $account) {
            $account->setRelation('employee', $employees->get($account->employee_id));
        }
        foreach ($pending as $department => $row) {
            if (!self::available($employees->get($row['managerId']), $users->get($row['managerUserId']))
                || !self::eligible($employees->get($row['delegateId']), $users->get($row['delegateUserId']), $department, $row['managerId'])) continue;
            $coverage['manual'][$department] = $row;
            $coverage['effective'][$department] = $coverage['acting'][$department] = $row['delegateId'];
        }
        return $coverage;
    }

    /** Only participants need a new permissions snapshot. Avoid reloading
     * every open employee screen when an admin configures a department. */
    public static function stamp(User $actor): string
    {
        $work = DepartmentManagers::workCoverage();
        $enabled = self::state()['enabled'] ?? [];
        $terms = $work['manual'];
        if (!$actor->root()) {
            $primary = array_keys($work['primary'], (string)$actor->employee_id, true);
            $enabled = array_intersect_key($enabled, array_flip($primary));
            $terms = array_filter($terms, static fn ($row) => in_array((string)$actor->id,
                [$row['managerUserId'], $row['delegateUserId']], true));
        }
        // All senders need the current routing map, never the private notes.
        return R19Store::hash([$enabled, $work['effective'], array_column($terms, 'id')]);
    }

    public static function summary(User $actor, ?array $work = null): array
    {
        $work ??= DepartmentManagers::workCoverage();
        $state = self::state();
        $departments = [];
        $me = (string)$actor->employee_id;
        $admin = $actor->root();
        $names = $admin ? Employee::whereIn('id', array_values($work['primary']))->get(['id','data'])->keyBy('id') : null;
        foreach (self::departments() as $dept) {
            $primary = (string)($work['primary'][$dept] ?? '');
            $isManager = $me !== '' && $primary === $me;
            $active = $work['manual'][$dept] ?? null;
            $enabled = !empty($state['enabled'][$dept]);
            if (!$admin && !($isManager && ($enabled || !empty($state['history'][$dept])))
                && ($active['delegateUserId'] ?? null) !== (string)$actor->id) continue;
            $departments[] = [
                'department'=>$dept, 'enabled'=>$enabled, 'managerId'=>$primary, 'isManager'=>$isManager,
                'managerName'=>$active['managerName'] ?? ($isManager ? $actor->name : ($names?->get($primary)?->data['name'] ?? '')),
                'active'=>$active ? Arr::except($active, $admin || $isManager
                    ? ['managerUserId','delegateUserId']
                    : ['managerUserId','delegateUserId','reason','details']) : null,
            ];
        }
        return ['admin'=>$admin, 'serverTime'=>now()->toIso8601String(), 'stamp'=>self::stamp($actor), 'departments'=>$departments];
    }

    private static function employees(string $department, string $manager): array
    {
        $accounts = User::where('active', true)->whereHas('employee', fn ($query) =>
            $department === SocialSubtaskFlow::MARKETING
                ? $query->whereIn('data->department', [$department, ...SocialDepartments::FORMER])
                : SocialDepartments::staffIn($query, $department))
            ->with(['employee:id,department,data', 'role'])
            ->orderBy('name')->get()->groupBy('employee_id');
        $result = [];
        foreach ($accounts as $group) {
            $user = $group->first();
            if ($group->count() !== 1 || !self::eligible($user->employee, $user, $department, $manager)) continue;
            $result[] = ['id'=>(string)$user->employee_id, 'name'=>$user->name];
        }
        return $result;
    }

    public static function listing(User $actor, ?string $dept, int $page = 1): array
    {
        abort_unless($actor->active && !$actor->must_change, 403);
        $work = DepartmentManagers::workCoverage();
        $result = self::summary($actor, $work);
        if (!$dept) return $result;
        $info = collect($result['departments'])->firstWhere('department', $dept);
        abort_unless($info && ($info['isManager'] || $actor->root()), 403);
        $canStart = $info['isManager'] && $info['enabled'] && !$info['active']
            && self::available($actor->employee, $actor);
        $result['employees'] = $canStart ? self::employees($dept, $info['managerId']) : [];

        $query = AuditEvent::where('resource', self::STARTS)->where('record_id', $dept);
        $result['pages'] = max(1, (int)ceil($query->count() / 10));
        $result['page'] = min($result['pages'], max(1, $page));
        $starts = $query->orderByDesc('created_at')->orderByDesc('id')->forPage($result['page'], 10)->get()->pluck('after_data');
        $events = AuditEvent::whereIn('resource', [self::ACTIONS, self::ENDS])
            ->whereIn('record_id', $starts->pluck('id'))->orderByDesc('created_at')->orderByDesc('id')
            ->get(['record_id','resource','after_data'])->groupBy('record_id');
        $result['history'] = [];
        foreach ($starts as $start) {
            $records = $events->get($start['id'], collect());
            $end = $records->firstWhere('resource', self::ENDS)?->after_data;
            $expired = strtotime($start['endsAt']) <= now()->getTimestamp();
            $status = $end['status'] ?? ($expired ? 'expired' : (($info['active']['id'] ?? '') === $start['id'] ? 'active' : 'invalid'));
            $result['history'][] = Arr::except($start, ['managerUserId','delegateUserId']) + [
                'status'=>$status, 'endedAt'=>$end['endedAt'] ?? ($expired ? $start['endsAt'] : null),
                'endedBy'=>$end['endedBy'] ?? null,
                'actions'=>$records->where('resource', self::ACTIONS)->pluck('after_data')->values()->all(),
            ];
        }
        return $result;
    }

    private static function close(array &$state, string $dept, User $actor, string $tx, string $status): void
    {
        $row = $state['active'][$dept] ?? null;
        if (!$row) return;
        unset($state['active'][$dept]);
        if (strtotime($row['endsAt']) <= now()->getTimestamp()) return;
        Audit::record($actor, 'tasks', self::ENDS, $row['id'], $status, null, [
            'department'=>$dept, 'status'=>$status, 'endedBy'=>$actor->name, 'endedAt'=>now()->toIso8601String(),
        ], $tx);
    }

    public static function managerChanged(User $actor, string $dept, string $tx): void
    {
        $state = R19Store::get(self::KEY);
        if (!isset($state['active'][$dept])) return;
        self::close($state, $dept, $actor, $tx, 'invalid');
        R19Store::put(self::KEY, $state, $state['_version']);
    }

    public static function change(User $actor, array $input): void
    {
        R19Store::commit($actor, 'work-delegations', $input, function ($tx) use ($actor, $input) {
            $dept = $input['department'];
            $state = R19Store::get(self::KEY) ?? ['_version'=>0];
            $coverage = DepartmentManagers::workCoverage();
            $primary = $coverage['primary'][$dept] ?? '';
            $manager = $primary !== '' && $primary === (string)$actor->employee_id && self::available($actor->employee, $actor);
            $current = $coverage['manual'][$dept] ?? null;
            switch ($input['action']) {
                case 'configure':
                    abort_unless($actor->root(), 403);
                    $enabled = (bool)$input['enabled'];
                    if (!$enabled) self::close($state, $dept, $actor, $tx, 'disabled');
                    $state['enabled'][$dept] = $enabled;
                    Audit::record($actor, 'tasks', 'work-delegation-policy', $dept, 'configure', null, ['enabled'=>$enabled], $tx);
                    break;
                case 'start':
                    abort_unless($manager && !empty($state['enabled'][$dept]), 403, 'التفويض متاح لمدير القسم الأساسي فقط عند تفعيله من الإدارة.');
                    abort_if($current, 409, 'يوجد تفويض سارٍ. استعد إدارة العمل أولاً.');
                    $id = $input['delegateId'];
                    $candidates = User::where('employee_id', $id)->where('active', true)->with(['employee','role'])->get();
                    $user = $candidates->first();
                    abort_unless($candidates->count() === 1 && self::eligible($user->employee, $user, $dept, $primary),
                        422, 'اختر موظفاً متاحاً من القسم نفسه لديه حساب نشط.');
                    self::close($state, $dept, $actor, $tx, 'invalid');
                    $now = now();
                    $row = [
                        'id'=>(string)Str::ulid(), 'department'=>$dept,
                        'managerId'=>$primary, 'managerName'=>$actor->name, 'managerUserId'=>(string)$actor->id,
                        'delegateId'=>$id, 'delegateName'=>$user->name, 'delegateUserId'=>(string)$user->id,
                        'startsAt'=>$now->toIso8601String(), 'endsAt'=>$now->copy()->addHours((int)$input['hours'])->toIso8601String(),
                        'hours'=>(int)$input['hours'], 'reason'=>$input['reason'], 'details'=>trim($input['details'] ?? ''),
                    ];
                    $state['active'][$dept] = $row;
                    $state['history'][$dept] = true;
                    Audit::record($actor, 'tasks', self::STARTS, $dept, 'start', null, $row, $tx);
                    break;
                case 'revoke':
                    abort_unless($actor->root() || ($primary !== '' && $primary === (string)$actor->employee_id), 403);
                    abort_unless(($state['active'][$dept]['id'] ?? '') === $input['id'], 409, 'تغيّر التفويض. حدّث القائمة.');
                    self::close($state, $dept, $actor, $tx, 'revoked');
                    break;
            }
            R19Store::put(self::KEY, $state, $state['_version']);
            return ['department'=>$dept];
        });
    }
}
