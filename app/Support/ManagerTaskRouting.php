<?php

namespace App\Support;

use App\Models\{Employee, Setting, Task, User};

/** Managers choose an executor locally, or a receiving office across departments. */
final class ManagerTaskRouting
{
    public const COMMAND = 'manager-task-routing';
    private const MARKETING = SocialSubtaskFlow::MARKETING;
    private const PUBLISHING = SocialSubtaskFlow::PUBLISHING;
    private const ACTIVE = ['new', 'received', 'working', 'paused'];

    public static function available(User $actor, array $task): bool
    {
        return self::open($task) && self::authorized($actor, $task);
    }

    private static function authorized(User $actor, array $task): bool
    {
        return ManagerTaskDistribution::canDistribute($actor, $task['department'] ?? '')
            && RecordAccess::readable($actor, 'tasks', $task, 'details');
    }

    private static function open(array $task): bool
    {
        if (!in_array($task['status'] ?? '', ['new', 'in_progress'], true)
            || !in_array($task['employeeState'] ?? 'new', self::ACTIVE, true)
            || !empty($task['archivedAt']) || !empty($task['deletedAt'])
            || !empty($task['managerFinalPending']) || !empty($task['sharedDistributionRoot'])
            || !empty($task['sharedTeamContainer']) || !empty($task['sharedRootTaskId'])
            || in_array($task['assignmentMode'] ?? '', ['shared', 'shared_team'], true)
            || ($task['sharedNodeType'] ?? '') === 'team'
            || in_array($task['keyAccountFlow']['status'] ?? '', ['pending','approved'], true)
            || PersonalTask::matches($task)) return false;

        $flow = $task['socialFlow'] ?? [];
        if (!$flow) {
            if (SocialSubtaskFlow::socialRoot($task)) return true;
            return ManagerTaskDistribution::ordinary($task)
                && in_array($task['followUp']['stage'] ?? '', ['', 'routed', 'changes'], true);
        }
        // A shared production team has independent timers and deliveries for each member.
        if (!empty($flow['pendingProductionIds']) || count($flow['productionIds'] ?? []) > 1
            || count($flow['keyAccountIds'] ?? []) > 1 || !empty($flow['publishedAt'])) return false;
        return match ($flow['stage'] ?? '') {
            'distribution', 'key_account' => $task['department'] === self::MARKETING,
            'production_assignment', 'production' => !empty($flow['keyAccountId'])
                && ($task['department'] !== self::PUBLISHING || !empty($flow['publishingQueue']))
                && ($flow['productionDepartment'] ?? $task['department']) === $task['department'],
            'publishing' => $task['department'] === self::PUBLISHING,
            default => false,
        };
    }

    public static function source(User $actor, Task $row): array
    {
        $task = $row->document();
        abort_unless(self::authorized($actor, $task), 403);
        abort_unless(self::open($task), 409, 'تغيير المسؤول متاح أثناء توزيع المهمة وتنفيذها فقط.');
        if (empty($task['socialFlow']) && SocialSubtaskFlow::socialRoot($task)) {
            $id = (string) ($task['assigneeId'] ?? '');
            $task['socialFlow'] = ['stage'=>$id === '' ? 'distribution' : 'key_account',
                'keyAccountId'=>$id, 'keyAccountIds'=>$id === '' ? [] : [$id]];
        } elseif (empty($task['socialFlow'])) {
            $documents = [$task];
            TaskFollowUp::hydrateLegacy($actor, $documents, true);
            $task = $documents[0];
        }
        return $task;
    }

    public static function options(User $actor, Task $row): array
    {
        return Setting::readOnlySnapshot(function () use ($actor, $row) {
            $task = self::source($actor, $row);
            $people = self::employees($actor, $task);
            $counts = Task::whereRaw(SocialDepartments::taskColumn().' = ?', [$task['department']])
                ->whereIn('employee_id', array_keys($people))
                ->whereIn('status', ['new', 'in_progress'])
                ->where(fn ($query) => $query->whereNull('data->deletedAt')->orWhere('data->deletedAt', ''))
                ->where(fn ($query) => $query->whereNull('data->archivedAt')->orWhere('data->archivedAt', ''))
                ->where(fn ($query) => $query->whereIn('data->employeeState', self::ACTIVE)->orWhereNull('data->employeeState'))
                ->groupBy('employee_id')->selectRaw('employee_id, count(*) as workload')->pluck('workload', 'employee_id');
            foreach ($people as $id => $person) $people[$id]['activeCount'] = (int) ($counts[$id] ?? 0);
            $queues = self::departments($task);
            $names = Employee::whereKey(array_column($queues, 'managerId'))->get(['id', 'data->name as name'])->pluck('name', 'id');
            $departments = [];
            foreach ($queues as $name => $queue) {
                $departments[] = ['name'=>$name, 'manager'=>$names[$queue['managerId']] ?? '', 'approval'=>$queue['approval']];
            }
            return ['id'=>(string) $row->id, 'version'=>$row->version, 'employees'=>array_values($people),
                'departments'=>$departments];
        });
    }

    /** A queued request still needs the original reviewer even before a worker is selected. */
    public static function reviewer(array $task): ?array
    {
        $flow = $task['followUp'] ?? [];
        if (!empty($flow['reviewRequester'])) return $flow['reviewRequester'];
        if (empty($flow['senderId']) || !empty($flow['publishingApproved'])) return null;
        $queue = ($flow['stage'] ?? '') === 'routed'
            && ($flow['viaDistribution'] ?? ($task['assignmentMode'] ?? '') === 'manager')
            && ($flow['senderDepartment'] ?? '') !== $task['department'];
        return $queue || TaskFollowUp::requiresReview($task)
            ? array_intersect_key($flow, ['senderId'=>true, 'senderName'=>true, 'senderDepartment'=>true]) : null;
    }

    public static function employees(User $actor, array $task, ?string $only = null): array
    {
        $department = $task['department'];
        $flow = $task['socialFlow'] ?? [];
        $exclude = [(string) $actor->employee_id, (string) ($task['assigneeId'] ?? ''),
            DepartmentManagers::workCoverage()['manual'][$department]['managerId'] ?? '',
            self::reviewer($task)['senderId'] ?? ''];
        $publishing = $flow && $department === self::PUBLISHING;
        $publishers = $publishing ? array_column(SocialSubtaskFlow::publishers(), 'id') : [];
        $accounts = User::with(['employee', 'role'])->where('active', true)->where('must_change', false)
            ->whereNotIn('employee_id', $exclude)
            ->when($only !== null, fn ($query) => $query->where('employee_id', $only))
            ->whereHas('employee', fn ($query) => SocialDepartments::staffIn($query, $department))->get();
        $people = [];
        foreach ($accounts as $account) {
            $person = $account->employee;
            $id = (string) $account->employee_id;
            if (!$person || ($person->data['department'] ?? '') !== $department
                || !BusinessRules::taskEmployeeEligible($person, $department)
                || ($publishing && !in_array($id, $publishers, true))) continue;
            $candidate = array_replace($task, ['assigneeId'=>$id, 'employeeState'=>'new', 'assignmentMode'=>'manager_assigned']);
            if (in_array($flow['stage'] ?? '', ['distribution', 'key_account'], true)) {
                if (!SocialSubtaskFlow::canExecuteMarketingAssignment($account)) continue;
                $candidate['socialFlow'] = ['stage'=>'key_account', 'keyAccountId'=>$id, 'keyAccountIds'=>[$id]];
            }
            if (PurchaseExecutiveReview::isRouted($candidate) || !RecordAccess::canExecuteTaskFromDetails($account, $candidate)) continue;
            $people[$id] = ['id'=>$id, 'name'=>$person->data['name']];
        }
        return $people;
    }

    /** Retain the current handoff, review, revision and any existing publication authorization. */
    public static function assign(User $actor, array $task, array $person): array
    {
        $id = $person['id'];
        $patch = ['assigneeId'=>$id, 'assignee'=>$person['name'], 'employeeState'=>'new', 'reviewManager'=>''];
        $assigned = ['assignedById'=>(string) $actor->employee_id, 'assignedByName'=>$actor->name];
        if ($flow = $task['socialFlow'] ?? []) {
            if ($task['department'] === self::PUBLISHING) {
                if (!empty($flow['publishingQueue'])) {
                    $flow['packageSentBy'] = (string) $actor->id;
                    unset($flow['publishingQueue'], $flow['productionDepartment']);
                }
                $flow['stage'] = 'publishing';
                $flow['publisherId'] = $id;
            } elseif (in_array($flow['stage'], ['distribution', 'key_account'], true)) {
                $flow['stage'] = 'key_account';
                $flow['keyAccountId'] = $id;
                $flow['keyAccountIds'] = [$id];
            } else {
                if ($flow['stage'] === 'production_assignment' || empty($task['assigneeId'])) $flow['directProduction'] = true;
                $flow['stage'] = 'production';
                $flow['productionDepartment'] = $task['department'];
                $flow['producerId'] = $id;
                $flow['productionIds'] = [$id];
                $flow['assignedBy'] = (string) $actor->id;
            }
            unset($flow['senderId'], $flow['senderDepartment']);
            return $patch + ['assignmentMode'=>'direct', 'socialFlow'=>$assigned + $flow];
        }

        $flow = $task['followUp'] ?? [];
        if (!empty($flow['reviewRequester'])) {
            $flow = array_replace($flow, $flow['reviewRequester']);
            unset($flow['reviewRequester']);
        }
        if (($flow['stage'] ?? '') === 'changes') {
            $flow['workerId'] = $id;
            $flow['workerName'] = $person['name'];
        }
        $flow['stage'] ??= 'routed';
        $flow['previousIds'] = array_values(array_unique(array_filter([...($flow['previousIds'] ?? []), $task['assigneeId'] ?? ''])));
        $flow['repeat'] = in_array($id, $flow['previousIds'], true);
        $flow['actorName'] = $actor->name;
        return $patch + ['assignmentMode'=>'manager_assigned', 'followUp'=>$assigned + $flow];
    }

    public static function departments(array $task, ?string $only = null): array
    {
        $flow = $task['socialFlow'] ?? [];
        $follow = $task['followUp'] ?? [];
        // Published work and protected corrections use the existing return/review commands.
        if (!empty($follow['publishingApproved']) || !empty($follow['pendingReviews'])
            || ($follow['stage'] ?? '') === 'changes'
            || ($flow && (empty($flow['keyAccountId']) || $task['department'] === self::PUBLISHING))) return [];
        $managers = DepartmentManagers::workEffective();
        $targets = TaskQueueTransfer::destinations();
        $result = [];
        foreach ($targets as $name) {
            if ($name === $task['department'] || $name === self::PUBLISHING || ($only !== null && $name !== $only)) continue;
            $result[$name] = ['managerId'=>$managers[$name], 'approval'=>false];
        }
        if (($only !== null && $only !== self::PUBLISHING) || $task['department'] === self::PUBLISHING
            || !in_array(self::PUBLISHING, $targets, true) || self::reviewer($task)
            || !empty($follow['needsExecution']) || !empty($flow['needsExecution'])) return $result;
        $package = $flow && CustomerPackages::includesTask($task);
        if ($package && !SocialSubtaskFlow::publishers()) return $result;
        if (!$package && !in_array(self::MARKETING, $targets, true)) return $result;
        if (!$flow && (!empty($task['parentTaskId']) || BusinessRules::legacyAccountingPackage($task))) return $result;
        $manager = $managers[$package ? self::PUBLISHING : self::MARKETING];
        $result[self::PUBLISHING] = ['managerId'=>$manager, 'approval'=>!$package];
        return $result;
    }
}
