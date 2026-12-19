<?php

namespace App\Support;

use App\Models\{Employee, Task, User};
use App\Services\R34\CommandContext;
use Illuminate\Support\Facades\Validator;

/** A single child moves between teams. Only the server can advance its publishing approval. */
final class SocialSubtaskFlow
{
    public const COMMAND = 'social-subtask';
    private const SOCIAL = 'السوشال ميديا';
    private const PRODUCTION = ['التصميم', 'المونتاج', 'التصوير'];

    private static function manager(User $actor, string $department): bool
    {
        // manages() alone includes administrators who do not hold this position.
        return $actor->active && !$actor->must_change && $actor->employee_id
            && (DepartmentManagers::effective()[$department] ?? '') === (string) $actor->employee_id
            && $actor->employee && BusinessRules::taskEmployeeEligible($actor->employee, $department);
    }

    public static function canCreate(User $actor): bool
    {
        return self::manager($actor, 'التسويق');
    }

    private static function socialManager(): Employee
    {
        $id = DepartmentManagers::effective()[self::SOCIAL] ?? '';
        $manager = $id === '' ? null : User::with('employee')->where('employee_id', $id)->get()
            ->first(fn (User $user) => self::manager($user, self::SOCIAL)
                && RecordAccess::taskDepartmentAccess($user, self::SOCIAL, 'details') !== 'none');
        abort_unless($manager, 409, 'لا يوجد مدير متاح لقسم السوشال ميديا.');
        return $manager->employee;
    }

    public static function starts(User $actor, array $task): bool
    {
        return !empty($task['parentTaskId']) && ($task['department'] ?? '') === self::SOCIAL
            && empty($task['sharedDistributionChild']) && self::canCreate($actor);
    }

    /** The manager already approved this exact assignment before it reached the publisher. */
    public static function canFinishPublishing(User $actor, array $task): bool
    {
        $flow = $task['socialFlow'] ?? [];
        return ($flow['stage'] ?? '') === 'publishing' && !empty($task['parentTaskId'])
            && ($task['department'] ?? '') === self::SOCIAL
            && !empty($flow['approvedBy']) && !empty($flow['approvedAt'])
            && ($flow['publisherId'] ?? '') === (string) $actor->employee_id
            && ($task['assigneeId'] ?? '') === (string) $actor->employee_id
            && PersonalTask::canPublish($actor);
    }

    /** Selected employees share visibility only until the first claim or handoff. */
    public static function inQueue(User $actor, array $task): bool
    {
        $flow = $task['socialFlow'] ?? [];
        return ($flow['stage'] ?? '') === 'key_account' && count($flow['keyAccountIds'] ?? []) > 1
            && ($task['employeeState'] ?? '') === 'new' && ($task['status'] ?? '') === 'in_progress'
            && ($task['department'] ?? '') === self::SOCIAL
            && in_array((string) $actor->employee_id, $flow['keyAccountIds'], true)
            && (KeyAccountTaskFlow::employee($actor)?->data['department'] ?? '') === self::SOCIAL;
    }

    private static function members(string $config): array
    {
        $accounts = config('mosh.'.$config, []);
        $members = [];
        foreach (User::with('employee')->whereKey(array_keys($accounts))->get() as $user) {
            $employee = AccountAccess::allowedActiveEmployee($user, $accounts);
            if ($employee && ($employee->data['department'] ?? '') === self::SOCIAL
                && RecordAccess::taskDepartmentAccess($user, self::SOCIAL, 'details') !== 'none') {
                $members[$employee->id] = self::person($employee);
            }
        }
        return array_values($members);
    }

    public static function keyAccounts(): array
    {
        return self::members('key_account_task_accounts');
    }

    /** Both the creator and the social manager select from the same eligible team. */
    private static function selectedNames(mixed $ids): array
    {
        abort_unless(is_array($ids) && count($ids) <= count(config('mosh.key_account_task_accounts', [])),
            422, 'اختر موظفي كي أكاونت متاحين من القائمة.');
        Validator::make(['ids' => $ids], ['ids' => 'required|array|list|min:1', 'ids.*' => 'required|string|distinct:strict'])->validate();
        $names = array_column(self::keyAccounts(), 'name', 'id');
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
        if (CommandContext::permits(self::COMMAND, $id)) {
            unset($task['approvalRoute'], $task['approvalIndex'], $task['reviewState'], $task['managerFinalPending']);
            return;
        }
        abort_if(($task['socialFlow'] ?? null) !== ($old['socialFlow'] ?? null), 403, 'مسار النشر يُحدّث من إجراءات المهمة حصراً.');
        if (!$old && self::starts($actor, $task)) {
            self::start($actor, $task);
            return;
        }
        abort_if(array_key_exists('socialKeyAccountIds', $task), 403, 'اختيار الكي أكاونت متاح عند إنشاء المهمة الفرعية فقط.');
        if (empty($old['socialFlow']) || CommandContext::permits('cancel-task', $id)
            || CommandContext::permits('restore-task', $id)) return;

        $flow = $old['socialFlow'];
        $stage = $flow['stage'];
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
            // Only the ordinary submit transition can close this child, after its clock stops.
            abort_unless(($task['status'] ?? '') === ($old['status'] ?? ''), 409, 'يلزم تسليم مهمة النشر قبل إنهائها.');
            return;
        }
        abort_unless(($task['status'] ?? '') === 'in_progress'
            && in_array($state, ['new', 'received', 'working', 'paused'], true), 409,
            'أعد المهمة إلى الكي أكاونت ثم أرسلها إلى مدير السوشال ميديا للاعتماد قبل النشر.');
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
            $manager = self::socialManager();
            $task['assigneeId'] = (string) $manager->id;
            $task['assignee'] = $manager->data['name'];
            $task['socialFlow'] = ['stage' => 'distribution', 'keyAccountId' => '', 'keyAccountIds' => []];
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
        $assigned = RecordAccess::taskOwn($actor, $task) && $actor->employee
            && BusinessRules::taskEmployeeEligible($actor->employee, $task['department']);
        $actions = match ($task['socialFlow']['stage']) {
            'key_account' => self::inQueue($actor, $task) ? ['claim', 'route', 'review']
                : ($assigned && KeyAccountTaskFlow::employee($actor) ? ['route', 'review'] : []),
            'production' => $assigned || self::manager($actor, $task['department']) ? ['return'] : [],
            'approval' => self::manager($actor, self::SOCIAL) ? ['return', 'approve'] : [],
            default => [],
        };
        if (in_array($task['socialFlow']['stage'], ['distribution', 'key_account'], true)
            && ($task['employeeState'] ?? '') === 'new' && self::manager($actor, self::SOCIAL)) {
            $actions[] = 'distribute';
        }
        return $actions;
    }

    public static function options(User $actor, array $task): array
    {
        $actions = self::actions($actor, $task);
        $data = ['id' => (string) $task['id'], 'version' => $task['_version'], 'actions' => $actions]
            + $task['socialFlow'];
        if (array_intersect(['return', 'distribute'], $actions)) $data['keyAccounts'] = self::keyAccounts();
        if (in_array('approve', $actions, true)) $data['publishers'] = self::members('personal_publishing_accounts');
        if (in_array('route', $actions, true)) {
            $managers = DepartmentManagers::effective();
            $people = Employee::whereIn('data->department', self::PRODUCTION)
                ->orWhereIn('id', array_values(array_intersect_key($managers, array_flip(self::PRODUCTION))))
                ->get(['id', 'data']);
            $walid = config('mosh.key_account_task_destinations.design.employeeId');
            $data['walid'] = null;
            foreach (self::PRODUCTION as $department) {
                $employees = [];
                foreach ($people as $person) {
                    if (!BusinessRules::taskEmployeeEligible($person, $department)) continue;
                    $employees[] = self::person($person);
                    if ($person->id === $walid && $department === 'التصميم') {
                        $data['walid'] = self::person($person) + ['department' => $department];
                    }
                }
                $data['departments'][] = ['name' => $department, 'employees' => $employees];
            }
        }
        return $data;
    }

    public static function perform(User $actor, string $id, array $input): array
    {
        $result = R19Store::commit($actor, self::COMMAND.':'.$id, $input, function (string $tx) use ($actor, $id, $input) {
            $row = Task::findOrFail($id);
            $task = $row->document();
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

    private static function handoff(User $actor, array $task, array $input): array
    {
        $command = $input['command'];
        $id = $input['employeeId'] ?? '';
        $department = self::SOCIAL;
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
                $text = 'وزّع مدير السوشال ميديا المهمة على فريق الكي أكاونت';
                break;
            case 'claim':
                $id = $flow['keyAccountId'];
                $text = 'استلم المهمة من فريق الكي أكاونت';
                break;
            case 'route':
                $department = $input['department'];
                abort_unless(in_array($department, self::PRODUCTION, true), 422, 'اختر التصميم أو التصوير أو المونتاج.');
                $flow['stage'] = 'production';
                $text = 'حُوّلت للتنفيذ في قسم '.$department;
                break;
            case 'return':
                abort_unless(in_array($id, array_column(self::keyAccounts(), 'id'), true), 422, 'اختر موظف كي أكاونت متاحاً.');
                $flow = ['stage' => 'key_account', 'keyAccountId' => $id, 'keyAccountIds' => [$id]];
                $text = 'أُعيدت إلى الكي أكاونت';
                break;
            case 'review':
                $id = (string) self::socialManager()->id;
                $flow['stage'] = 'approval';
                $text = 'أُرسلت إلى مدير السوشال ميديا لاعتماد النشر';
                break;
            case 'approve':
                abort_unless(in_array($id, array_column(self::members('personal_publishing_accounts'), 'id'), true),
                    422, 'اختر موظف نشر متاحاً من القائمة.');
                $flow['stage'] = 'publishing';
                $flow['approvedAt'] = now()->toIso8601String();
                $flow['approvedBy'] = (string) $actor->id;
                $flow['publisherId'] = $id;
                $text = 'اعتمد مدير السوشال ميديا المهمة وأرسلها للنشر';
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
