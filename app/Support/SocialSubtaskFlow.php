<?php

namespace App\Support;

use App\Models\{Employee, Task, User};
use App\Services\R34\CommandContext;
use Illuminate\Support\Facades\Validator;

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
            && (DepartmentManagers::effective()[$department] ?? '') === (string) $actor->employee_id
            && $actor->employee && BusinessRules::taskEmployeeEligible($actor->employee, $department);
    }

    public static function canCreate(User $actor): bool
    {
        return self::manager($actor, self::MARKETING);
    }

    private static function marketingManager(): Employee
    {
        $id = DepartmentManagers::effective()[self::MARKETING] ?? '';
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
        if (RecordAccess::taskOwn($actor, $task) && (KeyAccountTaskFlow::employee($actor)?->data['department'] ?? '') === self::MARKETING) {
            return 'key_account';
        }
        return ($task['employeeState'] ?? '') === 'submitted' && self::manager($actor, self::MARKETING)
            && in_array($task['assigneeId'] ?? '', config('mosh.key_account_task_accounts', []), true) ? 'approval' : null;
    }

    private static function withLegacyFlow(User $actor, array $task): array
    {
        if ($stage = self::legacyStage($actor, $task)) {
            $id = (string) ($task['assigneeId'] ?? '');
            $task['socialFlow'] = ['stage' => $stage, 'keyAccountId' => $id, 'keyAccountIds' => $id === '' ? [] : [$id]];
        }
        return $task;
    }

    /** The manager already approved this exact assignment before it reached the publisher. */
    public static function canFinishPublishing(User $actor, array $task): bool
    {
        $flow = $task['socialFlow'] ?? [];
        return ($flow['stage'] ?? '') === 'publishing'
            && ($task['department'] ?? '') === self::PUBLISHING
            && !empty($flow['approvedBy']) && !empty($flow['approvedAt'])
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

    /** Keep the marketing roster separate from the two publishing accounts. */
    public static function canReceiveSocialTasks(User $user): bool
    {
        $employee = KeyAccountTaskFlow::employee($user);
        if (!$employee || ($employee->data['department'] ?? '') !== self::MARKETING) return false;

        $managers = DepartmentManagers::coverage();
        $publishers = config('mosh.personal_publishing_accounts', []);
        return ($managers['primary'][self::MARKETING] ?? null) !== $user->employee_id
            && ($managers['effective'][self::MARKETING] ?? null) !== $user->employee_id
            && !isset($publishers[$user->id]) && !in_array($user->employee_id, $publishers, true)
            && RecordAccess::taskDepartmentAccess($user, self::MARKETING, 'details') !== 'none';
    }

    private static function publishers(): array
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

    public static function keyAccounts(): array
    {
        return User::with(['employee', 'role'])->whereKey(array_keys(config('mosh.key_account_task_accounts', [])))
            ->get()->filter(self::canReceiveSocialTasks(...))->map(fn (User $user) => self::person($user->employee))
            ->values()->all();
    }

    /** Limit eligibility checks to the employee's own and managed departments. */
    public static function productionDepartments(User $account): array
    {
        $managed = array_keys(DepartmentManagers::effective(), (string) $account->employee_id, true);
        return array_intersect(BusinessRules::departments(), [$account->employee->data['department'] ?? '', ...$managed]);
    }

    /** Offer the same active, reachable employees that the handoff will accept. */
    private static function productionDirectory(?string $target = null): array
    {
        $departments = $target === null ? array_diff(BusinessRules::departments(), [self::PUBLISHING]) : [$target];
        $managers = array_intersect_key(DepartmentManagers::effective(), array_flip($departments));
        $candidates = $departments;
        if (in_array(self::MARKETING, $departments, true)) $candidates = [...$candidates, ...SocialDepartments::FORMER];
        $accounts = User::with(['employee', 'role'])->where('active', true)->where('must_change', false)
            ->whereHas('employee', fn ($query) => $query->where(fn ($people) => $people
                ->whereIn('data->department', $candidates)->orWhereIn('id', array_values($managers))))->get();
        $directory = array_fill_keys($departments, []);
        foreach ($accounts as $account) {
            foreach (self::productionDepartments($account) as $department) {
                if (!isset($directory[$department])) continue;
                if (BusinessRules::taskEmployeeEligible($account->employee, $department)
                    && RecordAccess::taskDepartmentAccess($account, $department, 'details') !== 'none') {
                    $directory[$department][$account->employee_id] = self::person($account->employee);
                }
            }
        }
        return $directory;
    }

    /** Both the creator and the social manager select from the same eligible team. */
    private static function selectedNames(mixed $ids): array
    {
        $names = array_column(self::keyAccounts(), 'name', 'id');
        abort_unless(is_array($ids) && count($ids) <= count($names),
            422, 'اختر موظفي كي أكاونت متاحين من القائمة.');
        Validator::make(['ids' => $ids], ['ids' => 'required|array|list|min:1', 'ids.*' => 'required|string|distinct:strict'])->validate();
        abort_if(array_diff($ids, array_keys($names)), 422, 'اختر موظفي كي أكاونت متاحين من القائمة.');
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
                && ($task['socialFlow']['stage'] ?? '') === 'approval'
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
            abort_if($department === self::PUBLISHING && !empty($task['customerPackageId']),
                403, 'تُنشر مهام الباقة بعد اعتماد مدير التسويق فقط.');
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
        abort_if(array_key_exists('socialKeyAccountIds', $task), 403, 'اختيار الكي أكاونت متاح عند إنشاء المهمة الفرعية فقط.');
        if (!$old && self::socialRoot($task) && in_array($task['status'] ?? 'in_progress', ['in_progress','new'], true)) {
            self::assignManager($task);
            return;
        }
        if (empty($old['socialFlow']) || CommandContext::permits('cancel-task', $id)
            || CommandContext::permits('restore-task', $id)) return;

        $flow = $old['socialFlow'];
        $stage = $flow['stage'];
        if (!empty($flow['pendingProductionIds'])) {
            abort_unless(($task['assigneeId'] ?? '') === $old['assigneeId'] && ($task['employeeState'] ?? '') === 'new',
                409, 'كل موظف يسلّم حصته من مسار المهمة الفرعية.');
        }
        foreach (['parentTaskId', 'department', 'sharedDistributionRoot', 'sharedDistributionChild', 'sharedTeamContainer',
            'sharedRootTaskId', 'sharedNodeType', 'archivedAt', 'customer', 'customerId', 'salesOrderId', 'salesOrderNo'] as $field) {
            abort_if(($old[$field] ?? null) !== ($task[$field] ?? null), 403, 'استخدم مسار المهمة الفرعية للتحويل.');
        }
        if (($task['assigneeId'] ?? '') !== ($old['assigneeId'] ?? '')) {
            abort_unless($stage === 'production' && self::manager($actor, $old['department'])
                && ($task['employeeState'] ?? '') === 'new', 403, 'لا يمكن تجاوز مسار إسناد المهمة.');
        }
        $state = $task['employeeState'] ?? 'new';
        if ($stage === 'publishing') {
            $approved = ['title', 'description', 'notes', 'assignmentMode', 'taskNo', 'number'];
            if (!CommandContext::permits('chat', $id)) $approved[] = 'attachments';
            foreach ($approved as $field) {
                abort_if(($old[$field] ?? null) !== ($task[$field] ?? null), 403, 'لا يمكن تغيير المحتوى بعد اعتماد النشر.');
            }
            // Only the publisher's ordinary submit transition can complete execution.
            abort_unless(($task['status'] ?? '') === ($old['status'] ?? ''), 409, 'يلزم تسليم مهمة النشر قبل إنهائها.');
            return;
        }
        abort_unless(($task['status'] ?? '') === 'in_progress'
            && in_array($state, ['new', 'received', 'working', 'paused'], true), 409,
            'أعد المهمة إلى الكي أكاونت ثم أرسلها إلى مدير التسويق للاعتماد قبل النشر.');
        if ($stage === 'distribution') {
            abort_unless($state === 'new', 409, 'وزّع المهمة على فريق الكي أكاونت أولاً.');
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
            422, 'أنشئ مهمة فرعية واحدة للكي أكاونت.');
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
        abort_unless($ids[0] === $assignee, 422, 'اختر موظفي كي أكاونت متاحين من القائمة.');
        $task['socialFlow'] = ['stage' => 'key_account', 'keyAccountId' => $ids[0], 'keyAccountIds' => $ids];
    }

    private static function actions(User $actor, array $task): array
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
            'production' => !empty($task['socialFlow']['pendingProductionIds'])
                ? (self::productionMember($actor, $task)
                    ? [count($task['socialFlow']['pendingProductionIds']) > 1 ? 'deliver' : 'return'] : [])
                : ($assigned || self::manager($actor, $task['department']) ? ['return'] : []),
            'approval' => self::manager($actor, self::MARKETING) ? ['return', 'approve']
                : (self::inQueue($actor, $task) ? ['route'] : []),
            default => [],
        };
        if (in_array($task['socialFlow']['stage'], ['distribution', 'key_account'], true)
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
        if (array_intersect(['return', 'distribute'], $actions)) $data['keyAccounts'] = self::keyAccounts();
        if (in_array('approve', $actions, true)) $data['publishers'] = self::publishers();
        if (in_array('route', $actions, true)) {
            $directory = self::productionDirectory();
            $walid = config('mosh.key_account_task_destinations.design.employeeId');
            $data['walid'] = isset($directory['التصميم'][$walid])
                ? $directory['التصميم'][$walid] + ['department' => 'التصميم'] : null;
            foreach ($directory as $department => $employees) {
                $data['departments'][] = ['name' => $department, 'employees' => array_values($employees)];
            }
        }
        return $data;
    }

    public static function perform(User $actor, string $id, array $input): array
    {
        $result = R19Store::commit($actor, self::COMMAND.':'.$id, $input, function (string $tx) use ($actor, $id, $input) {
            $row = Task::findOrFail($id);
            $task = self::withLegacyFlow($actor, $row->document());
            $actions = self::actions($actor, $task);
            abort_unless($row->version === (int) $input['version'], 409, 'تغيّرت المهمة. حدّث القائمة ثم أعد المحاولة.');
            abort_unless(in_array($input['command'], $actions, true), 403, 'هذا الإجراء غير متاح لك في هذه المرحلة.');
            $patch = self::handoff($actor, $task, $input);
            $changes = [CommandContext::run(self::COMMAND, $id, fn () => Records::change($actor, [
                'resource' => 'tasks', 'id' => $id, 'action' => 'update', 'version' => $row->version, 'data' => $patch,
            ], $tx))];
            BusinessRules::afterTransaction($actor, $changes, $tx);
            return ['id' => $id];
        });

        // A handoff can remove the sender's access. Recheck even on idempotent retries.
        $task = Task::findOrFail($id)->document();
        return $result + ['task' => RecordAccess::readable($actor, 'tasks', $task, 'details')
            ? RecordAccess::document($actor, 'tasks', $task) : null];
    }

    /** Client confirmation is not permission to publish. Reuse the manager review step. */
    public static function clientApproved(User $actor, array $task): array
    {
        abort_unless(self::canReceiveSocialTasks($actor) && empty($task['parentTaskId'])
            && ($task['keyAccountFlow']['ownerId'] ?? '') === (string) $actor->id
            && ($task['keyAccountFlow']['ownerEmployeeId'] ?? '') === (string) $actor->employee_id
            && ($task['keyAccountFlow']['status'] ?? '') === 'pending'
            && ($task['socialFlow']['stage'] ?? 'key_account') === 'key_account', 409);
        $task['socialFlow'] = ['stage' => 'key_account'];
        return self::handoff($actor, $task, ['command' => 'review']);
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
            case 'distribute':
                $ids = $input['employeeIds'];
                $recipients = implode('، ', self::selectedNames($ids));
                $id = $ids[0];
                $flow = ['stage' => 'key_account', 'keyAccountId' => $id, 'keyAccountIds' => $ids];
                $text = 'وزّع مدير التسويق المهمة على فريق الكي أكاونت';
                break;
            case 'claim':
                $id = $flow['keyAccountId'];
                $text = 'استلم المهمة من فريق الكي أكاونت';
                break;
            case 'route':
                $department = $input['department'];
                abort_unless($department !== self::PUBLISHING && in_array($department, BusinessRules::departments(), true), 422, 'اختر قسم تنفيذ صحيحاً.');
                $ids = $input['employeeIds'] ?? ($id === '' ? [] : [$id]);
                if ($ids) {
                    $members = self::productionDirectory($department)[$department];
                    abort_if(array_diff($ids, array_keys($members)), 422, 'اختر موظفين متاحين من نفس قسم التنفيذ.');
                    $id = $ids[0];
                    if (count($ids) > 1) {
                        $flow['pendingProductionIds'] = $ids;
                        $recipients = implode('، ', array_map(fn ($key) => $members[$key]['name'], $ids));
                    }
                }
                $flow['stage'] = 'production';
                $text = 'حُوّلت للتنفيذ في قسم '.$department;
                break;
            case 'deliver':
                $department = $task['department'];
                $flow['pendingProductionIds'] = array_values(array_diff($flow['pendingProductionIds'], [(string) $actor->employee_id]));
                $id = $flow['pendingProductionIds'][0];
                $text = 'سلّم '.$actor->employee->data['name'].' حصته في قسم '.$department;
                $recipients = 'المتبقي '.count($flow['pendingProductionIds']);
                break;
            case 'return':
                $ids = $input['employeeIds'] ?? ($id === '' ? [] : [$id]);
                $recipients = implode('، ', self::selectedNames($ids));
                $id = $ids[0];
                $flow = ['stage' => 'key_account', 'keyAccountId' => $id, 'keyAccountIds' => $ids];
                $text = !empty($task['socialFlow']['pendingProductionIds'])
                    ? 'سلّم '.$actor->employee->data['name'].' آخر حصة وأُعيدت إلى الكي أكاونت'
                    : 'أُعيدت إلى الكي أكاونت';
                break;
            case 'review':
                $id = (string) self::marketingManager()->id;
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
        }
        $name = '';
        if ($id !== '') {
            $employee = Employee::find($id);
            abort_unless($employee && BusinessRules::taskEmployeeEligible($employee, $department),
                422, 'اختر موظفاً متاحاً في القسم المحدد.');
            $name = $employee->data['name'];
        }
        $note = trim($input['note'] ?? '');
        if ($command === 'route' && (($task['employeeState'] ?? '') === 'submitted' || $task['socialFlow']['stage'] === 'approval')) {
            $text = 'سُحب طلب المراجعة السابق و'.$text;
        }
        $history = $text.' — '.($recipients ?? ($name ?: 'مدير القسم')).($note !== '' ? "\n".$note : '');
        return [
            'department' => $department, 'assigneeId' => $id, 'assignee' => $name,
            'assignmentMode' => $id === '' ? 'manager' : 'direct',
            'employeeState' => $command === 'claim' ? 'received' : 'new',
            'returnedForRevision' => false, 'reviewManager' => '', 'socialFlow' => $flow,
            'history' => [...($task['history'] ?? []), ['text' => $history]],
        ];
    }
}
