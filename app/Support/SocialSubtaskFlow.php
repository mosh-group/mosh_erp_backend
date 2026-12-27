<?php

namespace App\Support;

use App\Models\{AuditEvent, Employee, Setting, Task, User, WorkPresence};
use App\Services\R34\CommandContext;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Keep the same task and conversation from intake through publishing. */
final class SocialSubtaskFlow
{
    public const COMMAND = 'social-subtask';
    public const MARKETING = 'التسويق';
    public const PUBLISHING = 'النشر';

    private static function manager(User $actor, string $department): bool
    {
        // manages() alone includes administrators who do not hold this position.
        return $actor->active && !$actor->must_change && $actor->employee_id
            && (DepartmentManagers::workEffective()[$department] ?? '') === (string) $actor->employee_id
            && $actor->employee && BusinessRules::taskEmployeeEligible($actor->employee, $department);
    }

    public static function canCreate(User $actor): bool
    {
        return self::manager($actor, self::MARKETING);
    }

    private static function marketingManager(): Employee
    {
        $id = DepartmentManagers::workEffective()[self::MARKETING] ?? '';
        $manager = $id === '' ? null : User::with('employee')->where('employee_id', $id)->get()
            ->first(fn (User $user) => self::manager($user, self::MARKETING)
                && RecordAccess::taskDepartmentAccess($user, self::MARKETING, 'details') !== 'none');
        abort_unless($manager, 409, 'لا يوجد مدير متاح لقسم التسويق.');
        return $manager->employee;
    }

    public static function starts(User $actor, array $task): bool
    {
        return !empty($task['parentTaskId']) && ($task['department'] ?? '') === self::MARKETING
            && array_key_exists('socialKeyAccountIds', $task)
            && empty($task['sharedDistributionChild']) && self::canCreate($actor);
    }

    // This predicate must not grant the subtask creation permission in RecordAccess.
    public static function socialRoot(array $task): bool
    {
        return ($task['department'] ?? '') === self::MARKETING && empty($task['parentTaskId'])
            && (!empty($task['socialFlow']) || !empty($task['socialMediaTask']) || !empty($task['customerPackageId']))
            && !PersonalTask::matches($task) && empty($task['sharedDistributionChild'])
            && empty($task['sharedDistributionRoot']) && empty($task['sharedTeamContainer'])
            && empty($task['sharedRootTaskId']);
    }

    private static function assignManager(array &$task): void
    {
        $manager = self::marketingManager();
        $task['status'] = 'in_progress';
        $task['employeeState'] = 'new';
        $task['assigneeId'] = (string) $manager->id;
        $task['assignee'] = $manager->data['name'];
        $task['assignmentMode'] = 'direct';
        $task['socialFlow'] = ['stage' => 'distribution', 'keyAccountId' => '', 'keyAccountIds' => []];
    }

    /** Older package items may already be with a Key Account, including submitted work.
     *  Adopt them only when their next handoff succeeds, never on a read. */
    public static function legacyStage(User $actor, array $task): ?string
    {
        if (!empty($task['socialFlow']) || !self::socialRoot($task)
            || ($task['status'] ?? '') !== 'in_progress' || !empty($task['archivedAt']) || !empty($task['deletedAt'])
            || !in_array($task['employeeState'] ?? 'new', ['new', 'received', 'working', 'paused', 'submitted'], true)
            || in_array($task['keyAccountFlow']['status'] ?? '', ['pending','approved'], true)) return null;
        if (empty($task['assigneeId']) && ($task['employeeState'] ?? '') === 'new'
            && self::manager($actor, self::MARKETING)) return 'distribution';
        if (RecordAccess::taskOwn($actor, $task) && self::canReceiveSocialTasks($actor)
            && !self::manager($actor, self::MARKETING)) {
            return 'key_account';
        }
        if (($task['employeeState'] ?? '') !== 'submitted' || !self::manager($actor, self::MARKETING)) return null;
        $ids = Setting::memoizedRead('@marketing-task-recipients', fn () => array_column(self::marketingDirectory()['marketingEmployees'], 'id'));
        return in_array($task['assigneeId'] ?? '', $ids, true) ? 'approval' : null;
    }

    private static function withLegacyFlow(User $actor, array $task): array
    {
        if ($stage = self::legacyStage($actor, $task)) {
            $id = (string) ($task['assigneeId'] ?? '');
            $task['socialFlow'] = ['stage' => $stage, 'keyAccountId' => $id, 'keyAccountIds' => $id === '' ? [] : [$id]];
        } elseif (($task['socialFlow']['stage'] ?? '') === 'key_account'
            && !isset($task['socialFlow']['deliveredProduction']) && ($task['_version'] ?? 0) > 1
            && ($task['socialFlow']['keyAccountIds'] ?? []) === [(string) $actor->employee_id]
            && self::marketingAssignment($actor, $task)) {
            // Old finalizations discarded the producer. Trust only the exact audited
            // delivery into this version, never a prior round or editable history.
            $event = AuditEvent::where('resource', 'tasks')->where('record_id', $task['id'])
                ->orderByDesc('created_at')->orderByDesc('id')->first(['before_data', 'after_data']);
            $before = $event?->before_data;
            $after = $event?->after_data;
            $flow = $before['socialFlow'] ?? [];
            if (($flow['stage'] ?? '') === 'production_approval' && !empty($flow['producerId'])
                && !empty($flow['productionDepartment']) && $flow['productionDepartment'] === ($before['department'] ?? '')
                && ($flow['keyAccountId'] ?? '') === (string) $actor->employee_id
                && ($after['_version'] ?? null) === $task['_version'] && ($after['department'] ?? '') === self::MARKETING
                && ($after['assigneeId'] ?? '') === (string) $actor->employee_id
                && ($after['socialFlow'] ?? null) === $task['socialFlow']) {
                $task['socialFlow']['deliveredProduction'] = self::delivery($flow);
            }
        }
        return $task;
    }

    /** Only a trusted handoff, including older approvals, authorizes the assigned publisher. */
    private static function canReportPublication(User $actor, array $task): bool
    {
        $flow = $task['socialFlow'] ?? [];
        return ($flow['stage'] ?? '') === 'publishing'
            && ($task['department'] ?? '') === self::PUBLISHING
            && ((!empty($flow['approvedBy']) && !empty($flow['approvedAt']))
                || (!empty($flow['packageSentBy']) && CustomerPackages::includesTask($task))
                || (!empty($flow['directSentBy']) && !empty($flow['keyAccountId']) && !CustomerPackages::includesTask($task)))
            && ($flow['publisherId'] ?? '') === (string) $actor->employee_id
            && ($task['assigneeId'] ?? '') === (string) $actor->employee_id
            && PersonalTask::canPublish($actor);
    }

    public static function productionMember(User $actor, array $task): bool
    {
        return ($task['socialFlow']['stage'] ?? '') === 'production'
            && ($task['status'] ?? '') === 'in_progress'
            && in_array((string) $actor->employee_id, $task['socialFlow']['pendingProductionIds'] ?? [], true)
            && $actor->active && !$actor->must_change && $actor->employee
            && BusinessRules::taskEmployeeEligible($actor->employee, $task['department']);
    }

    /** Production remains shared until each selected member has delivered. */
    public static function inQueue(User $actor, array $task): bool
    {
        $flow = $task['socialFlow'] ?? [];
        if (($flow['stage'] ?? '') === 'production') return self::productionMember($actor, $task);
        if (($flow['stage'] ?? '') === 'approval') {
            return self::socialRoot($task) && ($task['status'] ?? '') === 'in_progress'
                && ($flow['keyAccountId'] ?? '') === (string) $actor->employee_id
                && self::canReceiveSocialTasks($actor);
        }
        return ($flow['stage'] ?? '') === 'key_account' && count($flow['keyAccountIds'] ?? []) > 1
            && ($task['employeeState'] ?? '') === 'new' && ($task['status'] ?? '') === 'in_progress'
            && ($task['department'] ?? '') === self::MARKETING
            && in_array((string) $actor->employee_id, $flow['keyAccountIds'], true)
            && self::canReceiveSocialTasks($actor);
    }

    /** Use the same HR profile as ordinary assignment, including the legacy department projection. */
    private static function marketingStaff(Employee $employee): bool
    {
        if (($employee->data['department'] ?? '') !== self::MARKETING
            || !BusinessRules::taskEmployeeEligible($employee, self::MARKETING)) return false;

        $managers = DepartmentManagers::workCoverage();
        return ($managers['primary'][self::MARKETING] ?? null) !== $employee->id
            && (isset($managers['manual'][self::MARKETING]) || ($managers['effective'][self::MARKETING] ?? null) !== $employee->id)
            && !in_array($employee->id, config('mosh.personal_publishing_accounts', []), true);
    }

    private static function marketingAvailability(Employee $employee, ?User $user): string
    {
        if (!$user || $user->employee_id !== $employee->id) return 'no_linked_account';
        if (!$user->active || $user->must_change) return 'account_unavailable';
        if (isset(config('mosh.personal_publishing_accounts', [])[$user->id])) return 'publishing_account';
        return 'ready';
    }

    /** A return is a personal assignment, even if the current manager also runs other departments. */
    private static function canTakeMarketingRevision(User $user): bool
    {
        return self::manager($user, self::MARKETING)
            && !in_array($user->employee_id, config('mosh.personal_publishing_accounts', []), true)
            && $user->allowsWork('marketing', 'status')
            && RecordAccess::taskDepartmentAccess($user, self::MARKETING, 'details') !== 'none';
    }

    public static function canReceiveSocialTasks(User $user): bool
    {
        return $user->active && !$user->must_change && $user->employee_id && $user->employee
            && (self::marketingStaff($user->employee) || self::canTakeMarketingRevision($user))
            && self::marketingAvailability($user->employee, $user) === 'ready';
    }

    /** A manager's handoff opens only the selected work in My Tasks, even if the section is hidden. */
    public static function marketingAssignment(User $user, array $task): bool
    {
        if (($task['department'] ?? '') !== self::MARKETING || ($task['status'] ?? '') !== 'in_progress'
            || !empty($task['deletedAt']) || !empty($task['archivedAt'])) return false;
        $flow = $task['socialFlow'] ?? [];
        if (!$flow) return RecordAccess::taskOwn($user, $task) && self::legacyStage($user, $task) === 'key_account';
        $stage = $flow['stage'] ?? '';
        if ($stage === 'approval' || ($stage === 'key_account' && count($flow['keyAccountIds'] ?? []) > 1)) {
            return self::inQueue($user, $task);
        }
        return in_array($stage, ['key_account', 'requester_review', 'published'], true)
            && RecordAccess::taskOwn($user, $task)
            && ($flow['keyAccountId'] ?? '') === (string) $user->employee_id
            && self::canReceiveSocialTasks($user);
    }

    /** The old "my tasks" preset saved execution rights under the former department. */
    public static function canExecuteMarketingAssignment(User $user): bool
    {
        if (!self::canReceiveSocialTasks($user)) return false;
        return $user->allowsWork('marketing', 'status')
            || ($user->marketingEmployeePermissions() === null && self::formerMarketingPreset($user));
    }

    /** Recognize the exact historical preset. A custom denial stays a denial. */
    public static function formerMarketingPreset(User $user): bool
    {
        $overrides = $user->data['moduleOverrides'] ?? [];
        $marketing = $overrides['marketing'] ?? [];
        $former = $overrides['social'] ?? [];
        if ($user->taskScope() !== 'mine' || ($former['list'] ?? null) !== false
            || ($marketing['list'] ?? null) !== false || array_filter($marketing)) return false;
        foreach (['view', 'running', 'details', 'status'] as $action) {
            if (($former[$action] ?? null) !== true || ($marketing[$action] ?? null) !== false) return false;
            unset($former[$action]);
        }
        return !array_filter($former);
    }

    public static function publishers(): array
    {
        $users = User::with(['employee', 'role'])->whereKey(array_keys(config('mosh.personal_publishing_accounts', [])))->get();
        $members = [];
        foreach ($users as $user) {
            if (PersonalTask::canPublish($user)
                && RecordAccess::taskDepartmentAccess($user, self::PUBLISHING, 'details') !== 'none') {
                $members[$user->employee_id] = self::person($user->employee);
            }
        }
        return array_values($members);
    }

    /** Managers get availability hints. Publishers only get the names and IDs of valid recipients. */
    public static function marketingDirectory(?array $publishingReturn = null): array
    {
        return Setting::readOnlySnapshot(function () use ($publishingReturn) {
            // A transferred employee's indexed department can lag behind their HR document.
            // The model projects only known legacy employees into the current department.
            $query = Employee::whereIn('data->department', [self::MARKETING, ...SocialDepartments::FORMER]);
            $manager = $publishingReturn !== null ? (DepartmentManagers::workEffective()[self::MARKETING] ?? '') : '';
            if ($manager !== '') $query->orWhere('id', $manager);
            $staff = $query->with(['account' => fn ($relation) => $relation->chaperone('employee')->with('role')])
                ->get()->filter(fn (Employee $person) => self::marketingStaff($person)
                    || ($person->id === $manager && $person->account && self::canTakeMarketingRevision($person->account)));
            $groups = $staff->groupBy(fn (Employee $person) => self::marketingAvailability($person, $person->account));
            $ready = $groups->get('ready', collect());
            if ($publishingReturn !== null && empty($publishingReturn['socialFlow'])) {
                $ready = $ready->filter(fn (Employee $person) => RecordAccess::canExecuteTaskFromDetails(
                    $person->account, array_replace($publishingReturn, [
                        'department' => self::MARKETING, 'assigneeId' => (string) $person->id,
                        'assignmentMode' => 'follow_up', 'employeeState' => 'new',
                    ])));
            }
            $employees = $ready->map(self::person(...))->sortBy('name')->values()->all();
            $availability = collect(['ready', 'publishing_account', 'account_unavailable', 'no_linked_account'])
                ->first(fn ($key) => $groups->has($key)) ?? 'no_staff';
            return [
                'marketingEmployees' => $employees,
                'marketingAvailability' => $availability,
                'keyAccounts' => $employees, // Older open tabs still read this field.
            ];
        });
    }

    /** Limit eligibility checks to the employee's own and managed departments. */
    public static function productionDepartments(User $account): array
    {
        $managed = array_keys(DepartmentManagers::workEffective(), (string) $account->employee_id, true);
        return array_intersect(BusinessRules::departments(), [$account->employee->data['department'] ?? '', ...$managed]);
    }

    private static function routingDepartments(?string $from): array
    {
        // A redirect can go to Marketing for redistribution, never directly to publishing.
        $exclude = $from === null ? [self::MARKETING] : [$from, 'المهمات', 'الخدمات الإدارية'];
        return array_diff(BusinessRules::departments(), [self::PUBLISHING, ...$exclude]);
    }

    /** Resolve the current HR manager again at each handoff. */
    public static function productionManagers(?string $target = null, ?string $from = null): array
    {
        return Setting::readOnlySnapshot(function () use ($target, $from) {
            $departments = self::routingDepartments($from);
            if ($target !== null) $departments = array_intersect($departments, [$target]);
            $ids = array_intersect_key(DepartmentManagers::workEffective(), array_flip($departments));
            $accounts = User::with(['employee', 'role'])->whereIn('employee_id', array_values($ids))
                ->where('active', true)->where('must_change', false)->get()->groupBy('employee_id');
            $available = [];
            foreach ($ids as $department => $id) {
                foreach ($accounts->get($id, []) as $user) {
                    if (self::manager($user, $department)
                        && RecordAccess::taskDepartmentAccess($user, $department, 'details') !== 'none') {
                        $available[$department] = $id;
                        break;
                    }
                }
            }
            return $available;
        });
    }

    private static function productionManagerId(string $department): string
    {
        // Previous releases allowed Marketing to request work within its own department.
        if ($department === self::MARKETING) return (string) self::marketingManager()->id;
        $id = self::productionManagers($department)[$department] ?? null;
        abort_unless($id, 409, 'لا يوجد مدير متاح لقسم '.$department.' حالياً.');
        return $id;
    }

    /** Only the receiving manager can choose a worker from this department. */
    private static function productionEmployees(string $department, ?string $only = null): array
    {
        return Setting::readOnlySnapshot(function () use ($department, $only) {
            $coverage = DepartmentManagers::workCoverage();
            // The acting employee may keep working on this assignment and approve it.
            $manager = $coverage['manual'][$department]['managerId'] ?? $coverage['effective'][$department] ?? null;
            $accounts = User::with(['employee', 'role'])->where('active', true)->where('must_change', false)
                ->when($only !== null, fn ($query) => $query->where('employee_id', $only))
                ->whereHas('employee', fn ($query) => SocialDepartments::staffIn($query, $department))->get();
            $people = [];
            foreach ($accounts as $account) {
                $person = $account->employee;
                if (!$person || $person->id === $manager || ($person->data['department'] ?? '') !== $department
                    || !BusinessRules::taskEmployeeEligible($person, $department)
                    || RecordAccess::taskDepartmentAccess($account, $department, 'details') === 'none') continue;
                $people[$person->id] = self::person($person);
            }
            return $people;
        });
    }

    private static function selectedProductionNames(string $department, array $ids): array
    {
        $names = array_column(self::productionEmployees($department), 'name', 'id');
        abort_if(!$ids || count($ids) > count($names) || array_diff($ids, array_keys($names)),
            422, 'اختر موظفاً أو أكثر من قائمة الموظفين المتاحين في القسم المحدد.');
        return array_map(fn (string $id) => $names[$id], $ids);
    }

    /** Revisions reopen only the selected contributions, retaining the original team for later rounds. */
    private static function assignProduction(array &$flow, array $ids): void
    {
        $flow['stage'] = 'production';
        unset($flow['pendingProductionIds'], $flow['producerId']);
        if (count($ids) > 1) $flow['pendingProductionIds'] = $ids;
        else $flow['producerId'] = $ids[0];
    }

    /** The assigned worker has finished. Preserve the original contributors for later revisions.
     *  Also used to display pre-existing requester reviews as delivered without writing on read. */
    public static function resumeDeliveredWork(array $flow): array
    {
        $id = $flow['keyAccountId'];
        return ['stage' => 'key_account', 'keyAccountId' => $id, 'keyAccountIds' => [$id],
            'deliveredProduction' => self::delivery($flow)] + array_intersect_key($flow, ['handoffNote' => true]);
    }

    /** Keep the last delivered assignment separate from an active production team. */
    private static function delivery(array $flow): array
    {
        return array_intersect_key($flow, array_flip([
            'productionDepartment', 'producerId', 'productionIds', 'directProduction', 'assignedBy',
        ]));
    }

    /** Recheck the original recipients when submitting, even if the dialog was already open. */
    private static function revisionRecipients(array $flow): array
    {
        $department = $flow['productionDepartment'];
        if (count($flow['productionIds'] ?? []) > 1) {
            return array_intersect_key(self::productionEmployees($department), array_flip($flow['productionIds']));
        }
        $id = $flow['producerId'] ?? '';
        if ($id === '') return [];
        $people = self::productionEmployees($department, $id);
        // Older direct assignments may have named the manager as the worker.
        if (!$people && (self::productionManagers($department)[$department] ?? null) === $id) {
            $people[$id] = self::person(Employee::findOrFail($id));
        }
        return $people;
    }

    private static function requesterId(array $flow): string
    {
        $id = (string) ($flow['keyAccountId'] ?? '');
        $available = $id !== '' && User::with(['employee', 'role'])->where('employee_id', $id)
            ->get()->contains(self::canReceiveSocialTasks(...));
        abort_unless($available, 409, 'موظف التسويق الذي طلب التنفيذ غير متاح حالياً. راجع مسؤول القسم.');
        return $id;
    }

    /** Re-read the same directory on submit, including transfers since the dialog opened. */
    private static function selectedNames(mixed $ids, ?array $publishingReturn = null): array
    {
        $names = array_column(self::marketingDirectory($publishingReturn)['marketingEmployees'], 'name', 'id');
        abort_unless(is_array($ids) && count($ids) <= count($names),
            422, 'اختر موظفاً أو أكثر من قائمة موظفي التسويق المتاحين.');
        Validator::make(['ids' => $ids], ['ids' => 'required|array|list|min:1', 'ids.*' => 'required|string|distinct:strict'])->validate();
        abort_if(array_diff($ids, array_keys($names)), 422, 'اختر موظفاً أو أكثر من قائمة موظفي التسويق المتاحين.');
        return array_map(fn (string $id) => $names[$id], $ids);
    }

    private static function person(Employee $employee): array
    {
        return ['id' => (string) $employee->id, 'name' => (string) $employee->data['name']];
    }

    /** Called even for generic batch writes and admins. Only the initial recipients are client input. */
    public static function guard(User $actor, ?array $old, array &$task): void
    {
        $id = (string) $task['id'];
        if (CommandContext::permits(self::COMMAND, $id)
            || (CommandContext::permits(KeyAccountTaskFlow::COMMAND, $id)
                && ($task['socialFlow']['stage'] ?? '') === 'key_account'
                && ($task['keyAccountFlow']['status'] ?? '') === 'approved'
                && ($old['keyAccountFlow']['status'] ?? '') === 'pending')) {
            unset($task['approvalRoute'], $task['approvalIndex'], $task['reviewState'], $task['managerFinalPending']);
            return;
        }
        abort_if(($task['socialFlow'] ?? null) !== ($old['socialFlow'] ?? null), 403, 'مسار النشر يُحدّث من إجراءات المهمة حصراً.');
        // Ordinary marketing work stays on its usual path. Only an explicit social
        // service or a package item uses the manager / Key Account / publisher flow.
        $department = $task['department'] ?? '';
        if (!$old || $department !== ($old['department'] ?? '')) {
            abort_if(in_array($department, SocialDepartments::FORMER, true),
                422, 'انتقل فريق السوشال ميديا إلى التسويق. حدّث الصفحة ثم اختر القسم.');
            abort_if($department === self::PUBLISHING && (!empty($task['customerPackageId']) || ($old && self::socialRoot($old))),
                403, 'استخدم «تحويل المهمة» لإرسالها لقسم النشر أو لموظف النشر.');
            // A generic transfer would drop the requester on older tasks with no socialFlow.
            abort_if($old && self::socialRoot($old) && in_array($old['status'] ?? '', ['new', 'in_progress'], true),
                403, 'استخدم «تحويل المهمة» لاختيار القسم والمستلم.');
        }
        if ($old) {
            abort_if(($task['socialMediaTask'] ?? false) !== ($old['socialMediaTask'] ?? false),
                403, 'نوع مهمة السوشال ميديا يُحدَّد عند الإنشاء فقط.');
        } elseif (array_key_exists('socialMediaTask', $task)) {
            abort_unless(is_bool($task['socialMediaTask']) && (!$task['socialMediaTask'] || self::socialRoot($task)),
                422, 'أنشئ خدمة السوشال ميديا من قسم التسويق.');
        }
        if (!$old && self::starts($actor, $task)) {
            self::start($actor, $task);
            return;
        }
        abort_if(array_key_exists('socialKeyAccountIds', $task), 403, 'اختيار موظفي التسويق من هذا الحقل متاح عند إنشاء المهمة الفرعية فقط.');
        if (!$old && self::socialRoot($task) && in_array($task['status'] ?? 'in_progress', ['in_progress','new'], true)) {
            self::assignManager($task);
            return;
        }
        if (empty($old['socialFlow']) || CommandContext::permits('cancel-task', $id)
            || CommandContext::permits('restore-task', $id)) return;

        $flow = $old['socialFlow'];
        $stage = $flow['stage'];
        if ($stage === 'completed') {
            // Later billing is still governed by the ordinary accounting permissions.
            abort_unless(in_array($task['status'] ?? '', TaskExecutionClock::APPROVED_STATUSES, true)
                && ($task['employeeState'] ?? '') === 'finished', 409, 'المهمة منتهية.');
            return;
        }
        if (!empty($flow['pendingProductionIds'])) {
            abort_unless(($task['assigneeId'] ?? '') === $old['assigneeId'] && ($task['employeeState'] ?? '') === 'new',
                409, 'كل موظف يسلّم حصته من مسار المهمة الفرعية.');
        }
        foreach (['parentTaskId', 'department', 'assignmentMode', 'sharedDistributionRoot', 'sharedDistributionChild', 'sharedTeamContainer',
            'sharedRootTaskId', 'sharedNodeType', 'archivedAt', 'customer', 'customerId', 'salesOrderId', 'salesOrderNo'] as $field) {
            abort_if(($old[$field] ?? null) !== ($task[$field] ?? null), 403, 'استخدم مسار المهمة الفرعية للتحويل.');
        }
        abort_if(($task['assigneeId'] ?? '') !== ($old['assigneeId'] ?? ''), 403, 'لا يمكن تجاوز مسار إسناد المهمة.');
        $state = $task['employeeState'] ?? 'new';
        if (in_array($stage, ['publishing', 'published'], true)) {
            $approved = ['title', 'description', 'notes', 'assignmentMode', 'taskNo', 'number', 'completedBy', 'completedAt'];
            if (!CommandContext::permits('chat', $id)) $approved[] = 'attachments';
            foreach ($approved as $field) {
                abort_if(($old[$field] ?? null) !== ($task[$field] ?? null), 403, 'لا يمكن تغيير المحتوى بعد إرساله للنشر.');
            }
            abort_unless(($task['status'] ?? '') === ($old['status'] ?? '')
                && ($stage === 'published' ? $state === 'new' : in_array($state, ['new','received','working','paused'], true)),
                409, 'استخدم «تم النشر» لتسجيل التمويل أو «إرجاع للتعديل». الإنهاء النهائي لموظف التسويق.');
            return;
        }
        abort_unless(($task['status'] ?? '') === 'in_progress'
            && in_array($state, ['new', 'received', 'working', 'paused'], true), 409,
            'استخدم الإجراء المتاح في المهمة للتحويل أو التسليم.');
        if ($stage === 'distribution') {
            abort_unless($state === 'new', 409, 'وزّع المهمة على موظفي التسويق أولاً.');
        } elseif ($stage === 'requester_review') {
            // Incomplete legacy records that could not safely be projected as delivered.
            abort_unless($state === ($old['employeeState'] ?? 'new'), 409, 'تحقّق من بيانات تسليم المهمة.');
        } elseif (in_array($stage, ['production_assignment', 'production_review', 'production_approval', 'approval'], true)) {
            abort_unless($state === 'new', 409, 'استخدم إجراء التوزيع أو المراجعة المتاح في المهمة.');
        } elseif ($stage === 'key_account' && count($flow['keyAccountIds']) > 1) {
            abort_unless($state === 'new', 409, 'تولَّ المهمة أولاً قبل بدء التنفيذ.');
        }
    }

    private static function start(User $actor, array &$task): void
    {
        abort_unless(is_string($task['parentTaskId']) || is_int($task['parentTaskId']), 422);
        $row = Task::find((string) $task['parentTaskId']);
        $parent = $row?->document();
        abort_unless($parent && RecordAccess::readable($actor, 'tasks', $parent, 'details'), 403);
        abort_unless(empty($parent['parentTaskId']) && !PersonalTask::matches($parent)
            && in_array($parent['status'] ?? '', ['in_progress', 'new'], true)
            && empty($parent['deletedAt']) && empty($parent['archivedAt']), 422, 'اختر مهمة رئيسية مفتوحة.');
        // Inherit the parent's customer and order even if the caller only supplied the display name.
        $inherited = [
            'customerId' => $row->customer_id ?: ($parent['customerId'] ?? null),
            'customer' => $parent['customer'] ?? $row->customer?->data['name'] ?? null,
            'salesOrderId' => $row->quotation_id ?: ($parent['salesOrderId'] ?? null),
            'salesOrderNo' => $parent['salesOrderNo'] ?? null,
        ];
        foreach ($inherited as $field => $value) {
            $provided = $task[$field] ?? '';
            abort_unless((is_string($provided) || is_int($provided)) && ($provided === '' || (string) $provided === (string) $value),
                422, 'يجب أن يتطابق العميل وأمر المبيعات مع المهمة الرئيسية.');
            if (filled($value)) $task[$field] = $value;
        }
        abort_unless(($task['status'] ?? 'in_progress') === 'in_progress' && ($task['employeeState'] ?? 'new') === 'new'
            && empty($task['completedAt']) && empty($task['closedAt']) && empty($task['sharedDistributionRoot'])
            && empty($task['sharedTeamContainer']) && empty($task['sharedRootTaskId']) && empty($task['archivedAt']),
            422, 'أنشئ مهمة فرعية واحدة لفريق التسويق.');
        $assignee = (string) ($task['assigneeId'] ?? '');
        $ids = array_key_exists('socialKeyAccountIds', $task)
            ? $task['socialKeyAccountIds'] : ($assignee === '' ? [] : [$assignee]);
        unset($task['socialKeyAccountIds']);
        $task['status'] = 'in_progress';
        $task['employeeState'] = 'new';
        $task['assignmentMode'] = 'direct';
        if ($ids === [] && $assignee === '') {
            self::assignManager($task);
            return;
        }
        self::selectedNames($ids);
        abort_unless($ids[0] === $assignee, 422, 'اختر موظفاً أو أكثر من قائمة موظفي التسويق المتاحين.');
        $task['socialFlow'] = ['stage' => 'key_account', 'keyAccountId' => $ids[0], 'keyAccountIds' => $ids];
    }

    /** Applies only before distribution, including older unassigned production queues. */
    private static function assignmentActions(User $actor, array $task): array
    {
        if (!self::manager($actor, $task['department']) || !empty($task['socialFlow']['publishingQueue'])) return [];
        $flow = $task['socialFlow'];
        $marketing = $flow['stage'] === 'distribution';
        $actions = [$marketing ? 'distribute' : 'assign'];
        if (empty($flow['keyAccountId']) || ($marketing && empty($flow['senderId']))
            || !empty($flow['producerId']) || !empty($flow['pendingProductionIds']) || !empty($flow['directProduction'])
            || ($flow['productionDepartment'] ?? $task['department']) !== $task['department']) return $actions;
        if (($flow['senderId'] ?? $flow['keyAccountId']) !== (string) $actor->employee_id) $actions[] = 'return_for_info';
        $actions[] = 'reroute';
        return $actions;
    }

    private static function productionActions(User $actor, array $task, bool $assigned): array
    {
        $flow = $task['socialFlow'];
        if (!empty($flow['directProduction'])) {
            $managerAction = self::manager($actor, $task['department']) ? [] : ['send_manager'];
            if (!empty($flow['pendingProductionIds'])) {
                if (!self::productionMember($actor, $task)) return [];
                // Only the final contributor can hand the whole task to the department manager.
                return count($flow['pendingProductionIds']) === 1 ? ['deliver', ...$managerAction] : ['deliver'];
            }
            return $assigned && ($flow['producerId'] ?? '') === (string) $actor->employee_id
                ? ['send_requester', ...$managerAction] : [];
        }
        // Keep earlier shared assignments intact until the last contributor submits the work.
        if (!empty($flow['pendingProductionIds'])) {
            if (!self::productionMember($actor, $task)) return [];
            if (count($flow['pendingProductionIds']) > 1) return ['deliver'];
        } elseif (empty($task['assigneeId'])) {
            return self::assignmentActions($actor, $task);
        } elseif (!$assigned || ($flow['producerId'] ?? $task['assigneeId']) !== (string) $actor->employee_id) {
            return [];
        }
        return self::manager($actor, $task['department']) ? ['send_requester'] : ['send_requester', 'send_manager'];
    }

    /** A team member must claim the Marketing task before using a previous assignment. */
    private static function transferEmployees(User $actor, array $task, array $managers): array
    {
        $flow = $task['socialFlow'];
        if (!in_array($flow['stage'], ['key_account', 'requester_review'], true) || ($flow['keyAccountIds'] ?? []) !== [(string) $actor->employee_id]
            || ($task['keyAccountFlow']['status'] ?? '') === 'approved'
            || !self::marketingAssignment($actor, $task)) return [];
        return array_values(array_filter(TaskExecutionRoster::employees($task),
            fn ($person) => isset($managers[$person['department']])));
    }

    public static function actions(User $actor, array $task): array
    {
        abort_unless($actor->active && !$actor->must_change && !empty($task['socialFlow'])
            && RecordAccess::readable($actor, 'tasks', $task, 'details'), 404);
        if (($task['status'] ?? '') !== 'in_progress' || !empty($task['archivedAt']) || !empty($task['deletedAt'])) return [];
        if (($task['keyAccountFlow']['status'] ?? '') === 'pending') return [];
        $assigned = RecordAccess::taskOwn($actor, $task) && $actor->employee
            && BusinessRules::taskEmployeeEligible($actor->employee, $task['department']);
        $actions = match ($task['socialFlow']['stage']) {
            'key_account' => self::inQueue($actor, $task) ? ['claim', 'route', 'review']
                : ($assigned && self::canReceiveSocialTasks($actor) ? ['route', 'review'] : []),
            'production_assignment' => self::assignmentActions($actor, $task),
            'production' => self::productionActions($actor, $task, $assigned),
            'production_review' => self::manager($actor, $task['department'])
                ? ['send_requester', !empty($task['socialFlow']['directProduction']) ? 'assign' : 'revise'] : [],
            'production_approval' => self::manager($actor, $task['department']) ? ['finalize', 'revise'] : [],
            'approval' => self::manager($actor, self::MARKETING) ? ['return', 'approve']
                : (self::inQueue($actor, $task) ? ['route'] : []),
            'publishing' => self::canReportPublication($actor, $task) ? ['publish', 'publish_transfer', 'publish_return'] : [],
            'published' => $assigned && self::marketingAssignment($actor, $task)
                && !empty($task['socialFlow']['publishedAt']) ? ['complete'] : [],
            default => [],
        };
        if ($task['socialFlow']['stage'] === 'distribution' && $task['department'] === self::MARKETING
            && ($task['employeeState'] ?? '') === 'new') return self::assignmentActions($actor, $task);
        $flow = $task['socialFlow'];
        if ($flow['stage'] === 'production' && !empty($flow['keyAccountId'])
            && $flow['keyAccountId'] !== (string) $actor->employee_id
            && count($flow['pendingProductionIds'] ?? []) <= 1
            && in_array($task['employeeState'] ?? 'new', ['new', 'received', 'working', 'paused'], true)
            && array_intersect(['deliver', 'send_requester'], $actions)) {
            $actions[] = 'request_info';
        }
        if (self::productionMember($actor, $task)) {
            $actions[] = match ($flow['productionTimers'][(string) $actor->employee_id]['state'] ?? null) {
                'working' => 'pause_share',
                'paused' => 'resume_share',
                default => 'start_share',
            };
        }
        if ($flow['stage'] === 'key_account' && !empty($flow['needsExecution'])) {
            $actions = array_values(array_diff($actions, ['review']));
        }
        if ($flow['stage'] === 'key_account' && !empty($flow['deliveredProduction']['productionDepartment'])
            && $assigned && ($flow['keyAccountIds'] ?? []) === [(string) $actor->employee_id]
            && in_array($task['employeeState'] ?? '', ['new', 'received', 'working', 'paused'], true)
            && ($task['keyAccountFlow']['status'] ?? '') !== 'approved' && self::marketingAssignment($actor, $task)) {
            $actions[] = 'revise';
        }
        if ($task['socialFlow']['stage'] === 'key_account'
            && ($task['employeeState'] ?? '') === 'new' && self::manager($actor, self::MARKETING)) {
            $actions[] = 'distribute';
        }
        return $actions;
    }

    public static function options(User $actor, array $task): array
    {
        $task = self::withLegacyFlow($actor, $task);
        $actions = self::actions($actor, $task);
        $data = ['id' => (string) $task['id'], 'version' => $task['_version'], 'actions' => $actions]
            + $task['socialFlow'];
        $data['packageTask'] = CustomerPackages::includesTask($task);
        if (array_intersect(['return', 'distribute'], $actions)) $data = array_replace($data, self::marketingDirectory());
        if (in_array('approve', $actions, true)) $data['publishers'] = self::publishers();
        if (in_array('publish_transfer', $actions, true)) {
            $data['publishers'] = array_values(array_filter(self::publishers(),
                fn (array $person) => $person['id'] !== (string) $actor->employee_id));
        }
        if (in_array('publish_return', $actions, true)) {
            $data['marketingEmployees'] = self::marketingDirectory($task)['marketingEmployees'];
            $data['requesterName'] = array_column($data['marketingEmployees'], 'name', 'id')[$data['keyAccountId'] ?? ''] ?? '';
        }
        if (array_intersect(['publish', 'complete'], $actions)) {
            $budget = CustomerPackages::publishingBudget($task);
            if ($budget) {
                $data['packageBudget'] = $budget;
                $data['currency'] = $budget['currency'];
            }
        }
        if (array_intersect(['route', 'reroute'], $actions)) {
            $from = in_array('reroute', $actions, true) ? $task['department'] : null;
            $data['departments'] = [];
            $managers = self::productionManagers(from: $from);
            if ($from === null) {
                $employees = self::transferEmployees($actor, $task, $managers);
                if ($employees) $data['transferEmployees'] = $employees;
            }
            $people = Employee::whereKey(array_values($managers))->get()->keyBy('id');
            foreach (self::routingDepartments($from) as $name) {
                $manager = $people->get($managers[$name] ?? '');
                if ($from !== null && !$manager) continue;
                $data['departments'][] = ['name' => $name, 'employees' => [],
                    'manager' => $manager ? self::person($manager) : null];
            }
        }
        if (in_array('assign', $actions, true)) {
            $data['employees'] = array_values(self::productionEmployees($task['department']));
            $data['canAssignTeam'] = true;
        }
        if (in_array('revise', $actions, true)) {
            $delivered = $data['stage'] === 'key_account';
            if ($delivered) $data += $data['deliveredProduction'];
            $team = count($data['productionIds'] ?? []) > 1;
            if ($delivered || $team) {
                $people = self::revisionRecipients($data);
                if ($delivered && !$people) $data['reassignRevision'] = true;
                elseif ($team) $data['revisionEmployees'] = array_values($people);
            }
        }
        if (array_intersect($actions, ['assign', 'reroute', 'request_info', 'send_manager', 'send_requester', 'revise', 'finalize'])) {
            if ($data['stage'] !== 'distribution') $data['productionDepartment'] ??= $task['department'];
            $requester = $data['keyAccountId'] ?? '';
            $sender = $data['senderId'] ?? $requester;
            $producer = $data['producerId'] ?? ($data['stage'] === 'production' ? $task['assigneeId'] ?? '' : '');
            $names = Employee::whereKey([$requester, $producer, $sender])->get(['id', 'data'])->pluck('data.name', 'id');
            $data['requesterName'] = $names->get($requester, '');
            if (in_array('return_for_info', $actions, true)) $data['senderName'] = $names->get($sender, '');
            $data['producerName'] = $names->get($producer, '');
        }
        return $data;
    }

    /** Reuse the worker's own share command inside the board's atomic break. */
    public static function breakShare(User $actor, array $task, bool $pause, string $slot): ?array
    {
        $command = $pause ? 'pause_share' : 'resume_share';
        if (!in_array($command, self::actions($actor, $task), true)) return null;
        $input = ['command'=>$command];
        if (!$pause) $input['slot'] = $slot;
        return self::handoff($actor, $task, $input);
    }

    public static function perform(User $actor, string $id, array $input): array
    {
        $result = R19Store::commit($actor, self::COMMAND.':'.$id, $input, function (string $tx) use ($actor, $id, $input) {
            $row = Task::findOrFail($id);
            $task = self::withLegacyFlow($actor, $row->document());
            $actions = self::actions($actor, $task);
            abort_unless($row->version === (int) $input['version'], 409, 'تغيّرت المهمة. حدّث القائمة ثم أعد المحاولة.');
            abort_unless(in_array($input['command'], $actions, true), 403, 'هذا الإجراء غير متاح لك في هذه المرحلة.');
            if ($input['command'] === 'publish') {
                $input = array_replace($input, CustomerPackages::recordPublication($actor, $task, $input, $tx));
                PublishingPaymentCards::recordFunding($actor, $task, $input, $tx);
            }
            $patch = self::handoff($actor, $task, $input);
            $changes = [CommandContext::run(self::COMMAND, $id, fn () => Records::change($actor, [
                'resource' => 'tasks', 'id' => $id, 'action' => 'update', 'version' => $row->version, 'data' => $patch,
            ], $tx))];
            if (isset($input['workOrder'])) {
                // The share, promotion and any return from a break commit together.
                $presence = WorkPresence::where('employee_id', $actor->employee_id)
                    ->whereIn('data->mode', ['active','break'])->first() ?? WorkPresence::find('id:'.$actor->employee_id);
                if (isset($input['presenceVersion'])) {
                    abort_unless((int) $input['presenceVersion'] === $presence?->version, 409, 'تغيّرت حالة العمل. حدّث اللوحة.');
                }
                $changes[] = Records::change($actor, [
                    'resource'=>'work-presence', 'id'=>$presence?->id ?? 'id:'.$actor->employee_id,
                    'action'=>$presence ? 'update' : 'create', 'version'=>$presence?->version,
                    'data'=>['mode'=>'active', 'noWork'=>false, 'workOrder'=>$input['workOrder']],
                ], $tx);
            }
            BusinessRules::afterTransaction($actor, $changes, $tx);
            return ['id' => $id] + (isset($input['workOrder']) ? ['presenceId' => $changes[1]['id']] : []);
        });

        // A handoff can remove the sender's access. Recheck even on idempotent retries.
        $task = Task::findOrFail($id)->document();
        if (isset($result['presenceId'])) {
            $presence = WorkPresence::where('employee_id', $actor->employee_id)->find($result['presenceId']);
            $result['presence'] = $presence ? RecordAccess::document($actor, 'work-presence', $presence->document()) : null;
            unset($result['presenceId']);
        }
        return $result + ['task' => RecordAccess::readable($actor, 'tasks', $task, 'details')
            ? RecordAccess::document($actor, 'tasks', $task) : null];
    }

    /** The client response and the owner's choice of publisher are separate actions. */
    public static function clientApproved(User $actor, array $task): array
    {
        abort_unless(self::canReceiveSocialTasks($actor) && empty($task['parentTaskId'])
            && ($task['keyAccountFlow']['ownerId'] ?? '') === (string) $actor->id
            && ($task['keyAccountFlow']['ownerEmployeeId'] ?? '') === (string) $actor->employee_id
            && ($task['keyAccountFlow']['status'] ?? '') === 'pending'
            && ($task['socialFlow']['stage'] ?? 'key_account') === 'key_account', 409);
        $owner = (string) $actor->employee_id;
        $state = $task['employeeState'] ?? 'new';
        return [
            'department' => self::MARKETING, 'status' => 'in_progress', 'assignmentMode' => 'direct',
            'assigneeId' => $owner, 'assignee' => $actor->employee->data['name'],
            'employeeState' => in_array($state, ['received', 'paused'], true) ? $state : 'new',
            'socialFlow' => ['stage' => 'key_account', 'keyAccountId' => $owner, 'keyAccountIds' => [$owner]]
                + ($task['socialFlow'] ?? []),
        ];
    }

    private static function handoff(User $actor, array $task, array $input): array
    {
        $command = $input['command'];
        $id = $input['employeeId'] ?? '';
        $department = self::MARKETING;
        $flow = $task['socialFlow'];
        if ($flow['stage'] === 'key_account' && $command !== 'distribute') {
            $flow['keyAccountId'] = (string) $actor->employee_id;
            $flow['keyAccountIds'] = [$flow['keyAccountId']];
        }
        switch ($command) {
            case 'start_share':
            case 'resume_share':
            case 'pause_share':
                // The command can change only its caller's state. The clock supplies all times.
                if (isset($input['slot']) || isset($input['workOrder'])) {
                    $flow['productionTimers'][(string) $actor->employee_id]['_slot'] =
                        $input['slot'] ?? ($input['workOrder'][0] === $task['id'] ? 'focus' : 'back');
                }
                $flow['productionTimers'][(string) $actor->employee_id]['state'] =
                    $command === 'pause_share' ? 'paused' : 'working';
                return ['socialFlow' => $flow];
            case 'distribute':
                $ids = $input['employeeIds'];
                $recipients = implode('، ', self::selectedNames($ids));
                $id = $ids[0];
                $flow = ['stage' => 'key_account', 'keyAccountId' => $id, 'keyAccountIds' => $ids];
                $text = 'وزّع مدير التسويق المهمة على موظفي القسم';
                break;
            case 'claim':
                $id = $flow['keyAccountId'];
                $text = 'استلم المهمة من فريق التسويق';
                break;
            case 'route':
                $department = $input['department'];
                $managers = self::productionManagers($department);
                abort_unless(isset($managers[$department]), 422, 'لا يوجد مدير متاح لاستلام المهمة في القسم المحدد. راجع تعيين مدير القسم وحالة حسابه.');
                $requester = self::requesterId($flow);
                $flow = ['stage' => 'production_assignment', 'keyAccountId' => $requester, 'keyAccountIds' => [$requester],
                    'productionDepartment' => $department];
                if ($id !== '') {
                    $employees = self::transferEmployees($actor, $task, $managers);
                    abort_unless(in_array($id, array_column($employees, 'id'), true), 422,
                        'اختر منفّذاً سبق أن عيّنه مدير هذا القسم على نفس المهمة، أو حوّلها للقسم للتوزيع.');
                    $flow['directProduction'] = true;
                    $flow['productionIds'] = [$id];
                    self::assignProduction($flow, [$id]);
                    $text = 'أُعيدت مباشرةً إلى منفّذ سابق في قسم '.$department.' لاستكمال العمل';
                } else {
                    $id = $managers[$department];
                    $text = 'حُوّلت إلى مدير قسم '.$department.' لتوزيعها';
                }
                break;
            case 'request_info':
                $id = self::requesterId($flow);
                $flow = ['stage' => 'key_account', 'keyAccountId' => $id, 'keyAccountIds' => [$id],
                    'returnedForInfo' => true, 'needsExecution' => true];
                $text = 'طلب المنفّذ في قسم '.$task['department'].' استكمال المعلومات من طالب التنفيذ';
                break;
            case 'return_for_info':
            case 'reroute':
                $return = $command === 'return_for_info';
                // The first sender is the requester. Later manager-to-manager hops must
                // not replace the original recipient of the finished work.
                if ($return && empty($flow['senderId'])) {
                    $id = self::requesterId($flow);
                    $flow = ['stage' => 'key_account', 'keyAccountId' => $id, 'keyAccountIds' => [$id]];
                } else {
                    $department = $return ? $flow['senderDepartment'] : $input['department'];
                    if ($return) {
                        $id = self::productionManagerId($department);
                        abort_unless($id === $flow['senderId'], 409,
                            'تغيّر مدير القسم المرسل. اختر تحويل المهمة لقسمه لتصل إلى المدير الحالي.');
                    } else {
                        $id = self::productionManagers($department, $task['department'])[$department] ?? '';
                        abort_if($id === '', 422, 'اختر قسماً آخر له مدير متاح للتوزيع.');
                    }
                    $flow = [
                        'stage' => $department === self::MARKETING ? 'distribution' : 'production_assignment',
                        'keyAccountId' => $flow['keyAccountId'], 'keyAccountIds' => [$flow['keyAccountId']],
                        'senderId' => (string) $actor->employee_id, 'senderDepartment' => $task['department'],
                    ];
                    if ($department !== self::MARKETING) $flow['productionDepartment'] = $department;
                }
                if ($return) $flow['returnedForInfo'] = true;
                $text = $return ? 'أعاد مدير قسم '.$task['department'].' المهمة للمرسل لاستكمال المعلومات قبل التوزيع'
                    : 'حوّل مدير قسم '.$task['department'].' المهمة لمدير قسم '.$department.' للتوزيع';
                break;
            case 'assign':
                $department = $task['department'];
                $reassigning = $flow['stage'] === 'production_review' && !empty($flow['directProduction']);
                if (array_key_exists('employeeIds', $input) || $reassigning) {
                    $ids = $input['employeeIds'] ?? [$id];
                    $recipients = implode('، ', self::selectedProductionNames($department, $ids));
                    $requester = self::requesterId($flow);
                    $id = $ids[0];
                    $flow = ['keyAccountId' => $requester, 'keyAccountIds' => [$requester],
                        'productionDepartment' => $department, 'directProduction' => true, 'productionIds' => $ids,
                        'assignedBy' => (string) $actor->id] + array_intersect_key($flow, ['revisionNote' => true]);
                    self::assignProduction($flow, $ids);
                    $text = ($reassigning ? 'أعاد مدير قسم ' : 'وزّع مدير قسم ').$department.
                        ($reassigning ? ' توزيع المهمة على المنفّذين' : ' المهمة على المنفّذين');
                    break;
                }
                abort_unless(isset(self::productionEmployees($department, $id)[$id]),
                    422, 'اختر موظفاً متاحاً من قسم '.$department.'.');
                unset($flow['senderId'], $flow['senderDepartment'], $flow['returnedForInfo']);
                $flow['stage'] = 'production';
                $flow['productionDepartment'] = $department;
                $flow['producerId'] = $id;
                $text = 'أسند مدير قسم '.$department.' المهمة للتنفيذ';
                break;
            case 'deliver':
                // Older teams stored only their pending members. Save them before the first delivery.
                $flow['productionIds'] ??= $flow['pendingProductionIds'];
                $flow['pendingProductionIds'] = array_values(array_diff($flow['pendingProductionIds'], [(string) $actor->employee_id]));
                if ($flow['pendingProductionIds']) {
                    $department = $task['department'];
                    $id = $flow['pendingProductionIds'][0];
                    $text = 'سلّم '.$actor->employee->data['name'].' حصته في قسم '.$department;
                    $recipients = 'المتبقي '.count($flow['pendingProductionIds']);
                    break;
                }
                // The last contribution goes to the requester, just like a single worker's delivery.
                // Fall through.
            case 'send_manager':
            case 'send_requester':
                $flow['productionDepartment'] ??= $task['department'];
                if ($flow['stage'] === 'production') {
                    $flow['producerId'] = (string) $actor->employee_id;
                    unset($flow['pendingProductionIds'], $flow['revisionNote']);
                }
                if ($command === 'send_manager') {
                    $department = $flow['productionDepartment'];
                    $id = self::productionManagerId($department);
                    $flow['stage'] = 'production_review';
                    $text = 'أُرسلت إلى مدير قسم '.$department.' لإبداء الرأي';
                } else {
                    $id = self::requesterId($flow);
                    $flow = self::resumeDeliveredWork($flow);
                    $text = $command === 'deliver'
                        ? 'اكتمل تسليم حصص الفريق وسُلّم العمل لموظف التسويق صاحب الطلب'
                        : 'سُلّم العمل لموظف التسويق صاحب الطلب';
                }
                break;
            case 'revise':
                $delivered = $flow['stage'] === 'key_account';
                if ($delivered) {
                    $flow += self::delivery($flow['deliveredProduction']);
                    unset($flow['deliveredProduction']);
                }
                $department = $flow['productionDepartment'];
                $people = self::revisionRecipients($flow);
                if ($delivered && !$people) {
                    abort_if(isset($input['employeeIds']), 422, 'تغيّر توفر المنفّذين. حدّث المهمة لإعادة توزيع التعديل.');
                    $id = self::productionManagerId($department);
                    $flow = ['stage' => 'production_assignment', 'keyAccountId' => $flow['keyAccountId'],
                        'keyAccountIds' => $flow['keyAccountIds'], 'productionDepartment' => $department,
                        'revisionNote' => trim($input['note'])];
                    $text = 'أُعيدت لمدير قسم '.$department.' لتوزيع التعديل لتعذّر إسناده إلى المنفّذين السابقين';
                    break;
                }
                if (count($flow['productionIds'] ?? []) > 1) {
                    $ids = $input['employeeIds'] ?? [];
                    abort_if(!$ids || array_diff($ids, array_keys($people)), 422,
                        'اختر من يحتاج تعديلاً من منفّذي هذه المهمة فقط.');
                    $recipients = implode('، ', array_map(fn ($id) => $people[$id]['name'], $ids));
                    $id = $ids[0];
                } else {
                    $id = $flow['producerId'];
                    $ids = [$id];
                    abort_if(isset($input['employeeIds']) && $input['employeeIds'] !== $ids, 422,
                        'يُعاد التعديل إلى المنفّذ الأصلي فقط.');
                    abort_unless(isset($people[$id]), 409, 'الموظف المنفّذ غير متاح حالياً في قسم '.$department.'.');
                }
                self::assignProduction($flow, $ids);
                $flow['revisionNote'] = trim($input['note']);
                $text = count($ids) > 1 ? 'أُعيدت إلى المنفّذين للتعديل' : 'أُعيدت إلى المنفّذ للتعديل';
                break;
            case 'finalize': // Only older tasks already awaiting the production manager can use this command.
                $id = self::requesterId($flow);
                $text = 'اعتمد مدير قسم '.$flow['productionDepartment'].' العمل وسلّمه رسمياً لموظف التسويق';
                $flow = self::resumeDeliveredWork($flow);
                break;
            case 'return':
                $ids = $input['employeeIds'] ?? ($id === '' ? [] : [$id]);
                $recipients = implode('، ', self::selectedNames($ids));
                $id = $ids[0];
                $flow = ['stage' => 'key_account', 'keyAccountId' => $id, 'keyAccountIds' => $ids];
                $text = 'أُعيدت إلى فريق التسويق';
                break;
            case 'review':
                $id = (string) self::marketingManager()->id;
                unset($flow['returnedForInfo'], $flow['deliveredProduction']);
                $flow['stage'] = 'approval';
                $text = 'أُرسلت إلى مدير التسويق لاعتماد النشر';
                break;
            case 'approve':
                $department = self::PUBLISHING;
                abort_unless(in_array($id, array_column(self::publishers(), 'id'), true),
                    422, 'اختر موظف نشر متاحاً من القائمة.');
                $flow['stage'] = 'publishing';
                $flow['approvedAt'] = now()->toIso8601String();
                $flow['approvedBy'] = (string) $actor->id;
                $flow['publisherId'] = $id;
                $text = 'اعتمد مدير التسويق المهمة وأرسلها للنشر';
                break;
            case 'publish_transfer':
                $department = self::PUBLISHING;
                abort_unless($id !== (string) $actor->employee_id
                    && in_array($id, array_column(self::publishers(), 'id'), true),
                    422, 'اختر موظف نشر آخر متاحاً من القائمة.');
                $flow['publisherId'] = $id;
                $text = 'حوّل موظف النشر المهمة إلى زميل في قسم النشر';
                break;
            case 'publish_return':
                // Old clients and the default choice both return to the actual submitter.
                if ($id === '') $id = self::requesterId($flow);
                else self::selectedNames([$id], $task);
                // Clear prior publisher credentials. The revised asset needs its own handoff.
                $flow = ['stage' => 'key_account', 'keyAccountId' => $id, 'keyAccountIds' => [$id]];
                $text = 'أعاد قسم النشر المهمة لموظف التسويق للتعديل';
                break;
            case 'publish':
                $id = self::requesterId($flow);
                $flow['stage'] = 'published';
                $flow['publishedAt'] = now()->toIso8601String();
                $flow['publishedBy'] = (string) $actor->id;
                $flow['publisherName'] = (string) $actor->employee->data['name'];
                $flow['spentAmount'] = $input['spentAmount'];
                $flow['currency'] = $input['currency'];
                $text = 'تم النشر بتمويل '.$flow['spentAmount'].' '.$flow['currency'].' وأُعيدت المهمة لتأكيد الإنهاء';
                break;
            case 'complete':
                $flow['stage'] = 'completed';
                $flow['completedBy'] = (string) $actor->id;
                $flow['completedAt'] = now()->toIso8601String();
                return [
                    'status' => 'completed', 'employeeState' => 'finished', 'socialFlow' => $flow,
                    'completedAt' => $flow['completedAt'], 'completedBy' => $actor->name,
                    'history' => [...($task['history'] ?? []), ['text' => 'أكّد موظف التسويق النشر وأنهى المهمة.']],
                ];
        }
        // A queue redirect or another question must not turn unfinished work into a publication approval.
        if (!empty($task['socialFlow']['needsExecution']) && empty($flow['deliveredProduction'])) {
            $flow['needsExecution'] = true;
        }
        $name = '';
        if ($id !== '') {
            $employee = Employee::find($id);
            abort_unless($employee && BusinessRules::taskEmployeeEligible($employee, $department),
                422, 'اختر موظفاً متاحاً في القسم المحدد.');
            $name = $employee->data['name'];
        }
        $note = trim($input['note'] ?? '');
        if ($command !== 'claim') unset($flow['handoffNote']);
        if ($note !== '' && !in_array($command, ['claim', 'revise', 'deliver', 'approve'], true)) {
            $flow['handoffNote'] = $note;
        }
        if ($command === 'route' && (($task['employeeState'] ?? '') === 'submitted' || $task['socialFlow']['stage'] === 'approval')) {
            $text = 'سُحب طلب المراجعة السابق و'.$text;
        }
        $history = $text.' — '.($recipients ?? ($name ?: 'مدير القسم')).($note !== '' ? "\n".$note : '');
        if ($command === 'route' || $command === 'reroute') {
            $flow['handoffFrom'] = ['id'=>(string) $actor->employee_id,'name'=>$actor->name,'department'=>$task['department']];
        } elseif (!in_array($command, ['assign','distribute','claim'], true)) {
            unset($flow['handoffFrom'], $flow['assignedByName'], $flow['assignedById']);
        }
        if (in_array($command, ['assign','distribute'], true)) {
            $flow['assignedByName'] = $actor->name;
            if ($command === 'assign' && !isset($task['socialFlow']['handoffFrom'])) {
                $origin = $task['socialFlow']['senderId'] ?? $flow['keyAccountId'] ?? '';
                if ($origin !== '') $flow['handoffFrom'] = ['id'=>$origin,'name'=>ManagerTaskDistribution::managerName($origin),
                    'department'=>$task['socialFlow']['senderDepartment'] ?? self::MARKETING];
            }
            $flow['assignedById'] = (string) $actor->employee_id;
            if (isset($task['socialFlow']['handoffFrom'])) $flow['handoffFrom'] = $task['socialFlow']['handoffFrom'];
        }
        $patch = [
            'department' => $department, 'assigneeId' => $id, 'assignee' => $name,
            'assignmentMode' => $id === '' ? 'manager' : 'direct',
            // Claiming a shared confirmation selects its recipient without starting a new work phase.
            'employeeState' => $command === 'claim' && empty($task['pendingPublication']) ? 'received' : 'new',
            'returnedForRevision' => false, 'reviewManager' => '', 'socialFlow' => $flow,
            'history' => [...($task['history'] ?? []), ['text' => $history]],
        ];
        if ((in_array($command, ['return_for_info', 'request_info', 'reroute'], true)
            || ($command === 'route' && !empty($task['socialFlow']['deliveredProduction']))) && $note !== '') {
            $chat = $task['workChat'] ?? [];
            $last = end($chat);
            if (($last['byId'] ?? '') !== (string) $actor->id || !empty($last['deletedAt'])
                || !empty($last['system']) || trim((string) ($last['text'] ?? '')) !== $note) {
                $patch['workChat'] = [...$chat, ['id' => 'MSG/'.Str::ulid(), 'kind' => 'text', 'text' => $note]];
            }
        }
        return $patch;
    }
}
