<?php

namespace App\Support;

use App\Models\{Task, User};
use App\Services\R34\CommandContext;
use Illuminate\Support\Str;

/** One authenticated transfer, with the marketing owner separate from the last sender. */
final class TaskHandoff
{
    private const MARKETING = SocialSubtaskFlow::MARKETING;
    private const PUBLISHING = SocialSubtaskFlow::PUBLISHING;

    private static function normalize(User $actor, array $task): array
    {
        if (empty($task['socialFlow']) && SocialSubtaskFlow::legacyStage($actor,$task) === 'key_account') {
            $id = (string) $actor->employee_id;
            $task['socialFlow'] = ['stage'=>'key_account','keyAccountId'=>$id,'keyAccountIds'=>[$id]];
        }
        return $task;
    }

    public static function available(User $actor, array $task): bool
    {
        if (!$actor->active || $actor->must_change || !$actor->employee_id || !$actor->employee
            || ($task['status'] ?? '') !== 'in_progress' || !empty($task['archivedAt']) || !empty($task['deletedAt'])
            || !in_array($task['employeeState'] ?? 'new', ['new','received','working','paused'], true)
            || ($task['keyAccountFlow']['status'] ?? '') === 'pending'
            || in_array($task['assignmentMode'] ?? '', ['shared','shared_team'], true)
            || ($task['sharedNodeType'] ?? '') === 'team'
            || !RecordAccess::readable($actor, 'tasks', $task, 'details')) return false;

        $task = self::normalize($actor,$task);
        if ($flow = $task['socialFlow'] ?? []) {
            if (!empty($flow['publishingQueue'])) {
                return $task['department'] === self::PUBLISHING && $flow['stage'] === 'production_assignment'
                    && ManagerTaskDistribution::canDistribute($actor, self::PUBLISHING);
            }
            if (count($flow['pendingProductionIds'] ?? []) > 1 || empty($flow['keyAccountId'])
                || !in_array($flow['stage'], ['key_account','production_assignment','production','production_review','requester_review','production_approval','approval'], true)) return false;
            return (bool) array_intersect(['route','assign','send_requester','deliver','finalize','approve','accept'],
                SocialSubtaskFlow::actions($actor, $task));
        }
        if (!BusinessRules::taskEmployeeEligible($actor->employee, $task['department'] ?? '')
            || !ManagerTaskDistribution::ordinary($task) || !empty($task['followUp']['pendingReviews'])
            || !empty($task['followUp']['publishingApproved'])
            || in_array($task['followUp']['stage'] ?? '', ['published','completed'], true)) return false;
        return RecordAccess::canExecuteTaskFromDetails($actor, $task)
            || ((empty($task['assigneeId']) || ManagerTaskDistribution::pending($actor, $task))
                && ManagerTaskDistribution::canDistribute($actor, $task['department']));
    }

    private static function owner(User $actor, array $task): string
    {
        $flow = $task['socialFlow'] ?? $task['followUp'] ?? [];
        if (($flow['stage'] ?? '') === 'key_account') return (string) $actor->employee_id;
        if (!empty($task['socialFlow'])) return $flow['keyAccountId'];
        if ($task['department'] === self::MARKETING && ($task['assigneeId'] ?? '') === (string) $actor->employee_id)
            return (string) $actor->employee_id;
        return $flow['marketingOwner'] ?? (($flow['senderDepartment'] ?? '') === self::MARKETING ? $flow['senderId'] ?? '' : '');
    }

    private static function teams(User $actor, array $task, bool $social, bool $reopening = false): array
    {
        $package = $social && CustomerPackages::includesTask($task);
        $self = (string) $actor->employee_id;
        $managers = $social ? SocialSubtaskFlow::productionManagers(null, '') :
            array_intersect_key(DepartmentManagers::workEffective(), array_flip(TaskQueueTransfer::destinations()));
        $teams = [];
        foreach ($managers as $dept => $manager) {
            if ($dept !== self::PUBLISHING && $manager !== $self) {
                $teams[$dept]['managerId'] = $manager;
                $teams[$dept]['manager'] = ManagerTaskDistribution::managerName($manager);
            }
        }
        // Only expose the name and ID of active employees who can actually open this assignment.
        $accounts = User::with(['employee','role'])->where('active', true)->where('must_change', false)
            ->whereNotNull('employee_id')->where('employee_id','!=',$self)->get();
        foreach ($accounts as $user) {
            $person = $user->employee;
            $dept = $person?->data['department'] ?? '';
            $id = (string) $user->employee_id;
            if (!$person || ($managers[$dept] ?? '') === $id
                || !in_array($dept, BusinessRules::departments(), true)
                || in_array($dept, ['المهمات','الخدمات الإدارية',self::PUBLISHING], true)
                || !BusinessRules::taskEmployeeEligible($person, $dept)) continue;
            $candidate = array_replace($task, ['department'=>$dept,'assigneeId'=>$id,'assignee'=>$person->data['name'],
                'employeeState'=>'new','assignmentMode'=>'follow_up']);
            if ($social) {
                if ($dept === self::MARKETING && !SocialSubtaskFlow::canReceiveSocialTasks($user)) continue;
                if (RecordAccess::taskDepartmentAccess($user, $dept, 'details') === 'none' && $dept !== self::MARKETING) continue;
                if ($reopening && ($dept === self::MARKETING ? !SocialSubtaskFlow::canExecuteMarketingAssignment($user)
                    : !$user->allowsWork(User::departmentApp($dept), 'status'))) continue;
            } elseif (PurchaseExecutiveReview::isRouted($candidate) || !RecordAccess::canExecuteTaskFromDetails($user, $candidate)) continue;
            $teams[$dept]['employees'][$id] = ['id'=>$id,'name'=>$person->data['name']];
        }
        if ($package) {
            foreach (SocialSubtaskFlow::publishers() as $p) {
                if ($p['id'] !== $self) $teams[self::PUBLISHING]['employees'][] = ['id'=>$p['id'],'name'=>$p['name']];
            }
            $publisherManager = DepartmentManagers::workEffective()[self::PUBLISHING] ?? '';
            if ($publisherManager && $publisherManager !== $self && isset($teams[self::PUBLISHING])
                && TaskQueueTransfer::destinations(self::PUBLISHING)) {
                $teams[self::PUBLISHING]['managerId'] = $publisherManager;
                $teams[self::PUBLISHING]['manager'] = ManagerTaskDistribution::managerName($publisherManager);
            }
        } elseif (isset($managers[self::MARKETING]) && ($social || (empty($task['parentTaskId']) && !BusinessRules::legacyAccountingPackage($task)))) {
            $teams[self::PUBLISHING] = ['approval'=>true];
        }
        foreach ($teams as &$team) $team['employees'] = array_values($team['employees'] ?? []);
        unset($team);
        return $teams;
    }

    public static function options(User $actor, array $task, int $version): array
    {
        $task = self::normalize($actor,$task);
        abort_unless(self::available($actor, $task), 403);
        $social = !empty($task['socialFlow']);
        $teams = self::teams($actor, $task, $social);
        $flow = $task['socialFlow'] ?? $task['followUp'] ?? [];
        $from = $flow['handoffFrom'] ?? null;
        if (!$from && !empty($flow['senderId']) && !empty($flow['senderDepartment'])) {
            $from = ['id'=>$flow['senderId'],'department'=>$flow['senderDepartment'],
                'name'=>$flow['senderName'] ?? ManagerTaskDistribution::managerName($flow['senderId'])];
        }
        if (!$from && $social && !empty($flow['keyAccountId']) && $task['department'] !== self::MARKETING) {
            $from = ['id'=>$flow['keyAccountId'],'department'=>self::MARKETING,
                'name'=>ManagerTaskDistribution::managerName($flow['keyAccountId'])];
        }
        return ['id'=>$task['id'],'version'=>$version,'teams'=>$teams,'sender'=>$from];
    }

    public static function packageReopenOptions(User $actor, string $id): array
    {
        abort_unless(TaskQueueTransfer::canManageStore($actor), 403);
        return self::reopenChoices($actor, Task::findOrFail($id));
    }

    private static function reopenChoices(User $actor, Task $row): array
    {
        $task = $row->document();
        abort_unless(RecordAccess::readable($actor, 'tasks', $task, 'details'), 404);
        abort_if($row->parent_id, 409, 'اختر مهمة الباقة الرئيسية.');
        CustomerPackages::requireReopenable($task);
        $teams = [];
        foreach (self::teams($actor, $task, true, true) as $dept => $team) {
            if ($team['employees']) $teams[$dept] = $team['employees'];
        }
        $owner = $task['socialFlow']['keyAccountId'] ?? $task['followUp']['marketingOwner']
            ?? $task['keyAccountFlow']['ownerEmployeeId'] ?? '';
        $marketing = $teams[self::MARKETING] ?? [];
        abort_unless($marketing, 409, 'لا يوجد موظف تسويق متاح لمتابعة التعديل حالياً.');
        return ['id'=>(string) $row->id, 'version'=>$row->version, 'teams'=>$teams,
            'marketingEmployeeId'=>in_array($owner, array_column($marketing, 'id'), true) ? $owner : ''];
    }

    public static function reopenPackage(User $actor, string $id, array $input): array
    {
        abort_unless(TaskQueueTransfer::canManageStore($actor), 403);
        $command = TaskQueueTransfer::REOPEN_PACKAGE;
        $result = R19Store::commit($actor, $command.':'.$id, $input, function (string $tx) use ($actor,$id,$input,$command) {
            abort_unless(TaskQueueTransfer::canManageStore($actor), 403);
            $row = Task::whereKey($id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $input['version'] === $row->version, 409, 'تغيّرت المهمة. حدّث القائمة قبل إعادة فتحها.');
            $choices = self::reopenChoices($actor, $row);
            $department = $input['department'];
            $employee = $input['employeeId'];
            $recipient = collect($choices['teams'][$department] ?? [])->first(fn ($p) => $p['id'] === $employee);
            abort_unless($recipient, 422, 'اختر موظفاً متاحاً في القسم المحدد.');
            $contact = $input['marketingEmployeeId'] ?? '';
            abort_if($contact !== '' && ($department === self::MARKETING || $choices['marketingEmployeeId'] !== ''),
                409, 'تغيّرت خيارات المتابعة. أعد فتح المهمة من القائمة.');
            $owner = $department === self::MARKETING ? $employee : ($choices['marketingEmployeeId'] ?: $contact);
            abort_unless(in_array($owner, array_column($choices['teams'][self::MARKETING], 'id'), true),
                422, 'اختر موظف التسويق المسؤول عن متابعة التعديل.');
            $task = $row->document();
            $reason = trim($input['reason']);
            // Start a fresh assignment on this same package slot, without copying an old approval or charging publication again.
            $source = array_replace($task, ['socialFlow'=>['keyAccountId'=>$owner]]);
            $event = [
                'type'=>'package_task_reopened', 'actorId'=>(string) $actor->id, 'reason'=>$reason,
                'fromDepartment'=>$task['department'], 'toDepartment'=>$department, 'toEmployeeId'=>$employee,
                'marketingEmployeeId'=>$owner,
                'previousCompletion'=>array_intersect_key($task, array_flip(['completedBy','completedAt','followUpFromDepartment'])),
                'previousPublication'=>array_intersect_key($task['socialFlow'] ?? $task['followUp'] ?? [],
                    array_flip(['publishedBy','publisherId','publisherName','publishedAt','spentAmount','currency'])),
                'text'=>'أعاد فتح المهمة للتعديل وأسندها إلى '.$recipient['name'].' — '.$department."\n".$reason,
            ];
            $patch = self::patch($actor, $source, $department, $employee, $recipient['name'], $reason, false, $event);
            $patch['status'] = 'in_progress';
            return CommandContext::run($command, $id, fn () => self::saveAssignment($actor, $row, $patch, $tx));
        });
        return self::assignmentResult($actor, $result);
    }

    public static function routeAsManager(User $actor, string $id, array $input): array
    {
        $command = ManagerTaskRouting::COMMAND;
        $result = R19Store::commit($actor, $command.':'.$id, $input, function (string $tx) use ($actor,$id,$input,$command) {
            $row = Task::whereKey($id)->lockForUpdate()->firstOrFail();
            $task = ManagerTaskRouting::source($actor, $row);
            abort_unless((int) $input['version'] === $row->version, 409, 'تغيّرت المهمة. افتحها من جديد.');
            $employee = $input['employeeId'] ?? '';
            $department = $input['department'] ?? $task['department'];
            if ($employee !== '') {
                $person = ManagerTaskRouting::employees($actor, $task, $employee)[$employee] ?? null;
                abort_unless($person, 422, 'اختر موظفاً آخر متاحاً في قسم المهمة.');
                $patch = ManagerTaskRouting::assign($actor, $task, $person);
                $text = 'أسند المهمة إلى '.$person['name'].' — '.$department;
            } else {
                $target = ManagerTaskRouting::departments($task, $department)[$department] ?? null;
                abort_unless($target, 422, 'اختر قسماً آخر له مدير متاح للتوزيع.');
                if ($department === self::PUBLISHING && !$target['approval']) BusinessRules::requireTaskChildrenFinished($task);
                // Preserve the actual marketing contact when a manager acts on their behalf.
                $owner = $task['socialFlow']['keyAccountId'] ?? null;
                if ($owner === null && $task['department'] === self::MARKETING
                    && !empty($task['assigneeId']) && !ManagerTaskDistribution::pending($actor, $task)) {
                    $owner = (string) $task['assigneeId'];
                }
                $patch = self::patch($actor, $task, $department, '', '', '', $target['approval'], owner: $owner);
                $text = $target['approval'] ? 'أرسل المهمة لاعتماد النشر لدى مدير التسويق'
                    : 'حوّل المهمة إلى مدير قسم '.$department.' للتوزيع';
                // A manager moving work is not the employee who requested it.
                if (!empty($task['socialFlow'])) {
                    $patch['socialFlow'] += array_intersect_key($task['socialFlow'], ['revisionNote'=>true]);
                } elseif (!$target['approval']) {
                    $flow = $task['followUp'] ?? [];
                    if ($reviewer = ManagerTaskRouting::reviewer($task)) {
                        $patch['followUp']['reviewRequester'] = $reviewer;
                        $patch['followUp']['viaDistribution'] = true;
                    }
                    $patch['followUp'] += array_intersect_key($flow, ['needsExecution'=>true, 'publishingRevision'=>true]);
                }
            }
            $patch['status'] = 'in_progress';
            $patch['history'] = [...($task['history'] ?? []), [
                'type'=>'manager_task_routed', 'actorId'=>(string) $actor->id,
                'fromDepartment'=>$task['department'], 'toDepartment'=>$patch['department'] ?? $department,
                'fromEmployeeId'=>$task['assigneeId'] ?? '', 'toEmployeeId'=>$patch['assigneeId'],
                'text'=>$text,
            ]];
            return CommandContext::run($command, $id, fn () => self::saveAssignment($actor, $row, $patch, $tx));
        });
        return self::assignmentResult($actor, $result);
    }

    public static function perform(User $actor, string $id, array $input): array
    {
        $result = R19Store::commit($actor, 'handoff:'.$id, $input, function (string $tx) use ($actor,$id,$input) {
            $row = Task::whereKey($id)->lockForUpdate()->firstOrFail();
            $task = self::normalize($actor,$row->document());
            abort_unless(RecordAccess::readable($actor,'tasks',$task,'details'),404);
            abort_unless((int) $input['version'] === $row->version,409,'تغيّرت المهمة. حدّث القائمة.');
            $dept = $input['department'];
            $team = self::options($actor,$task,$row->version)['teams'][$dept] ?? null;
            $target = $input['employeeId'] ?? '';
            $person = collect($team['employees'] ?? [])->first(fn ($p) => $p['id'] === $target);
            abort_unless($team && ($target === '' ? isset($team['manager']) || !empty($team['approval']) : $person),
                422,'اختر موظفاً متاحاً من القسم المحدد أو مدير القسم.');
            $patch = self::patch($actor,$task,$dept,$target,$person['name'] ?? '',trim($input['note'] ?? ''),!empty($team['approval']));
            return self::saveAssignment($actor, $row, $patch, $tx);
        });
        return self::assignmentResult($actor, $result);
    }

    private static function saveAssignment(User $actor, Task $row, array $patch, string $tx): array
    {
        $id = (string) $row->id;
        $cmd = isset($patch['socialFlow']) ? SocialSubtaskFlow::COMMAND : TaskFollowUp::COMMAND;
        $changes = [CommandContext::run($cmd,$id,fn () => Records::change($actor, [
            'resource'=>'tasks','id'=>$id,'action'=>'update','version'=>$row->version,'data'=>$patch,
        ],$tx))];
        BusinessRules::afterTransaction($actor,$changes,$tx);
        return ['id'=>$id];
    }

    private static function assignmentResult(User $actor, array $result): array
    {
        $task = Task::findOrFail($result['id'])->document();
        return $result + ['task'=>RecordAccess::readable($actor,'tasks',$task,'details') ? RecordAccess::document($actor,'tasks',$task) : null];
    }

    private static function patch(User $actor,array $task,string $dept,string $target,string $name,string $note,bool $approval,
        ?array $event = null, ?string $owner = null): array
    {
        $from = ['id'=>(string) $actor->employee_id,'name'=>$actor->name,'department'=>$task['department']];
        $owner ??= self::owner($actor,$task);
        $social = !empty($task['socialFlow']);
        $queue = $target === '' && !$approval;
        $managers = DepartmentManagers::workEffective();
        $source = $task['socialFlow'] ?? $task['followUp'] ?? [];
        $distributing = $dept === $task['department'] && !$approval && !$queue
            && (empty($task['assigneeId']) || ManagerTaskDistribution::pending($actor,$task)
                || in_array($source['stage'] ?? '', ['distribution','production_assignment'],true));
        $contact = $distributing ? ($source['handoffFrom'] ?? $from) : $from;
        if ($distributing && !isset($source['handoffFrom'])) {
            $sender = $source['senderId'] ?? $source['keyAccountId'] ?? '';
            if ($sender !== '') $contact = ['id'=>$sender, 'name'=>ManagerTaskDistribution::managerName($sender),
                'department'=>$source['senderDepartment'] ?? self::MARKETING];
        }
        $patch = ['employeeState'=>'new','reviewManager'=>'','returnedForRevision'=>false];
        if ($approval) {
            BusinessRules::requireTaskChildrenFinished($task);
            $dept = self::MARKETING;
            $target = $managers[$dept];
            if (!$social) {
                $available = array_column(SocialSubtaskFlow::marketingDirectory($task)['marketingEmployees'],'id');
                if (in_array($owner,$available,true)) $target = $owner;
                $patch['employeeState'] = 'submitted';
                $patch['marketingApprovalIntent'] = 'publish';
                $patch['reviewManager'] = ManagerTaskDistribution::managerName($managers[$dept]);
            }
            $name = ManagerTaskDistribution::managerName($target);
        }
        $recipient = $queue ? $managers[$dept] : $target;
        $text = $approval ? 'أرسل المهمة لاعتماد النشر لدى مدير التسويق' :
            'حوّل المهمة إلى '.($queue ? 'مدير قسم '.$dept.' للتوزيع' : $name.' — '.$dept);
        if ($social) {
            if ($queue) {
                $target = $recipient;
                $name = ManagerTaskDistribution::managerName($target);
            }
            if ($dept === self::MARKETING && !$approval && !$queue) $owner = $target;
            $flow = ['keyAccountId'=>$owner,'keyAccountIds'=>[$owner],'handoffFrom'=>$contact,'handoffNote'=>$note];
            if ($approval) $flow['stage'] = 'approval';
            elseif ($dept === self::PUBLISHING) {
                $flow += $queue ? ['stage'=>'production_assignment','productionDepartment'=>$dept,'publishingQueue'=>true]
                    : ['stage'=>'publishing','publisherId'=>$target,'packageSentBy'=>(string) $actor->id];
            } elseif ($dept === self::MARKETING) {
                $flow['stage'] = $queue ? 'distribution' : 'key_account';
            } else {
                $flow += ['stage'=>$queue ? 'production_assignment' : 'production','productionDepartment'=>$dept];
                if (!$queue) $flow += ['producerId'=>$target,'productionIds'=>[$target],'directProduction'=>true];
            }
            if ($queue) $flow += ['senderId'=>$from['id'],'senderDepartment'=>$from['department']];
            $patch['socialFlow'] = $flow;
        } else {
            $seen = array_unique([...($task['followUp']['previousIds'] ?? []), $from['id']]);
            $patch['followUp'] = ['stage'=>'routed','senderId'=>$contact['id'],'senderName'=>$contact['name'],
                'senderDepartment'=>$contact['department'],'productionDepartment'=>$dept,'viaDistribution'=>false,
                'handoffFrom'=>$contact,'marketingOwner'=>$owner,'note'=>$note,'actorName'=>$from['name'],
                'previousIds'=>array_values($seen),'repeat'=>in_array($recipient,$seen,true)];
        }
        if ($distributing) {
            if (!$social && ($reviewer = ManagerTaskRouting::reviewer($task))) {
                $patch['followUp'] = $reviewer + $patch['followUp'];
                $patch['followUp']['viaDistribution'] = true;
            }
            $patch[$social ? 'socialFlow' : 'followUp'] += ['assignedById'=>$from['id'],'assignedByName'=>$from['name']];
        }
        $patch += ['department'=>$dept,'assigneeId'=>$target,'assignee'=>$name,
            'assignmentMode'=>$social ? 'direct' : ($queue ? 'manager' : 'follow_up'),
            'history'=>[...($task['history'] ?? []),$event ?? ['type'=>$social ? 'social_handoff' : 'task_follow_up',
                'command'=>'handoff','fromEmployeeId'=>$from['id'],'toEmployeeId'=>$recipient,
                'text'=>$text.($note !== '' ? "\n".$note : '')]]];
        if ($note !== '') $patch['workChat'] = [...($task['workChat'] ?? []),
            ['id'=>'MSG/'.Str::ulid(),'kind'=>'text','text'=>$note]];
        return $patch;
    }
}
