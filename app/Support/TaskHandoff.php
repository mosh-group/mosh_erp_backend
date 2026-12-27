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

    /** Old submissions already belong to their requester. Normalize only trusted
     * stored handoffs, without updating a record or starting a timer on read. */
    public static function resolveDelivery(array $task): array
    {
        $owner = $task['assigneeId'] ?? '';
        if (!$owner || ($task['status'] ?? '') !== 'in_progress' || !empty($task['archivedAt'])
            || !empty($task['deletedAt'])) return $task;
        $flow = $task['socialFlow'] ?? $task['followUp'] ?? [];
        if (($flow['stage'] ?? '') === 'requester_review' && ($task['department'] ?? '') === self::MARKETING
            && $owner === ($flow['keyAccountId'] ?? '') && !empty($flow['productionDepartment'])
            && (!empty($flow['producerId']) || !empty($flow['productionIds'])) && empty($flow['pendingProductionIds'])) {
            $task['socialFlow'] = SocialSubtaskFlow::resumeDeliveredWork($flow);
        } elseif (($flow['stage'] ?? '') === 'review' && empty($task['socialFlow'])
            && $owner === ($flow['senderId'] ?? '') && ($task['department'] ?? '') === ($flow['senderDepartment'] ?? '')
            && !empty($flow['workerId']) && !empty($flow['productionDepartment'])) {
            $task['followUp']['stage'] = 'delivered';
            unset($task['followUp']['needsExecution']);
        }
        return $task;
    }

    private static function normalize(User $actor, array $task): array
    {
        if (empty($task['socialFlow']) && SocialSubtaskFlow::legacyStage($actor,$task) === 'key_account') {
            $id = (string) $actor->employee_id;
            $task['socialFlow'] = ['stage'=>'key_account','keyAccountId'=>$id,'keyAccountIds'=>[$id]];
        }
        return $task;
    }

    public static function isOpinion(array $task): bool
    {
        return ($task['socialFlow']['stage'] ?? $task['followUp']['stage'] ?? '') === 'opinion';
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

        if (self::isOpinion($task)) {
            return ManagerTaskDistribution::canDistribute($actor, $task['department'])
                && ($task['assigneeId'] ?? '') === (string) $actor->employee_id;
        }
        $task = self::normalize($actor,$task);
        if (($task['socialFlow']['stage'] ?? $task['followUp']['stage'] ?? '') === 'published') {
            // Only the Marketing recipient who can close the task may send it on instead.
            if (($task['employeeState'] ?? '') !== 'new' || ($task['department'] ?? '') !== self::MARKETING
                || ($task['assigneeId'] ?? '') !== (string) $actor->employee_id) return false;
            return !empty($task['socialFlow'])
                ? in_array('complete', SocialSubtaskFlow::actions($actor, $task), true)
                : in_array('confirm_published', TaskFollowUp::actions($actor, $task), true);
        }
        if ($flow = $task['socialFlow'] ?? []) {
            if (($flow['stage'] ?? '') === 'publishing') {
                return in_array('publish', SocialSubtaskFlow::actions($actor, $task), true);
            }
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
            || ($task['followUp']['stage'] ?? '') === 'completed') return false;
        if (TaskFollowUp::publishingRoute($task['followUp'] ?? [])) {
            return in_array('publish', TaskFollowUp::actions($actor, $task), true);
        }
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

    private static function teams(User $actor, array $task, bool $social, bool $reopening = false, bool $opinion = false): array
    {
        $publishable = $social || (empty($task['parentTaskId']) && !BusinessRules::legacyAccountingPackage($task));
        $self = (string) $actor->employee_id;
        $managers = $social ? SocialSubtaskFlow::productionManagers(null, '') :
            array_intersect_key(DepartmentManagers::workEffective(), array_flip(TaskQueueTransfer::destinations()));
        $teams = [];
        foreach ($managers as $dept => $manager) {
            // One manager can also receive work for a different department they manage.
            if ($dept !== self::PUBLISHING && ($manager !== $self || ($opinion && $dept !== $task['department']))) {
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
                || in_array($dept, ['المهمات','الخدمات الإدارية'], true)
                || ($dept === self::PUBLISHING && ($social || !$publishable))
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
        if ($social) {
            // Social tasks still use the designated publishing accounts, with or without a package.
            foreach (SocialSubtaskFlow::publishers() as $p) {
                if ($p['id'] !== $self) $teams[self::PUBLISHING]['employees'][] = ['id'=>$p['id'],'name'=>$p['name']];
            }
        }
        if ($publishable && (!$social || isset($teams[self::PUBLISHING]))
            && $task['department'] !== self::PUBLISHING && TaskQueueTransfer::destinations(self::PUBLISHING)) {
            $manager = DepartmentManagers::workEffective()[self::PUBLISHING];
            $teams[self::PUBLISHING]['managerId'] = $manager;
            $teams[self::PUBLISHING]['manager'] = ManagerTaskDistribution::managerName($manager);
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
        $flow = $task['socialFlow'] ?? $task['followUp'] ?? [];
        $source = TaskOpinion::source($task);
        $teams = TaskOpinion::publishing($source) ? [] : self::teams($actor, $source, $social, opinion: self::isOpinion($task));
        TaskOpinion::recipients($actor, $task, $source, $teams);
        $from = $flow['opinionFrom'] ?? $flow['handoffFrom'] ?? null;
        if (!$from && !empty($flow['senderId']) && !empty($flow['senderDepartment']) && ($flow['stage'] ?? '') !== 'published') {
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
        $owner = CustomerPackages::marketingOwner($task);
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
            return self::saveReopenedPackage($actor, $row, $department, $employee, $recipient['name'], $owner, $input['reason'], $tx);
        });
        return self::assignmentResult($actor, $result);
    }

    /** The marketing manager receives the same task and can then distribute it. */
    public static function requestPackageRevision(User $actor, string $id, array $input): array
    {
        $result = R19Store::commit($actor, 'package-revision:'.$id, $input, function (string $tx) use ($actor, $id, $input) {
            abort_unless(CustomerPackages::canManageRevisions($actor), 403, 'طلب التعديل من الباقة متاح لمدير التسويق فقط.');
            $row = Task::whereKey($id)->lockForUpdate()->firstOrFail();
            $task = $row->document();
            abort_if($row->parent_id || (int) $input['version'] !== $row->version, 409, 'تغيّرت المهمة. حدّث القائمة قبل طلب التعديل.');
            abort_unless(CustomerPackages::publishedForRevision($task), 409, 'اختر مهمة باقة منشورة ومنتهية.');
            CustomerPackages::requireReopenable($task);
            $employee = (string) $actor->employee_id;
            return self::saveReopenedPackage($actor, $row, self::MARKETING, $employee,
                $actor->employee->data['name'] ?? $actor->name, $employee, $input['reason'], $tx);
        });
        return self::assignmentResult($actor, $result);
    }

    private static function saveReopenedPackage(User $actor, Task $row, string $department, string $employee,
        string $name, string $owner, string $reason, string $tx): array
    {
        $task = $row->document();
        $reason = trim($reason);
        // Start a fresh assignment on this same package slot, without copying an old approval or charging publication again.
        $source = array_replace($task, ['socialFlow'=>['keyAccountId'=>$owner]]);
        $event = [
            'type'=>'package_task_reopened', 'actorId'=>(string) $actor->id, 'reason'=>$reason,
            'fromDepartment'=>$task['department'], 'toDepartment'=>$department, 'toEmployeeId'=>$employee,
            'marketingEmployeeId'=>$owner, 'previousMarketingEmployeeId'=>CustomerPackages::marketingOwner($task),
            'previousCompletion'=>array_intersect_key($task, array_flip(['completedBy','completedAt','followUpFromDepartment'])),
            'previousPublication'=>array_intersect_key($task['socialFlow'] ?? $task['followUp'] ?? [],
                array_flip(['publishedBy','publisherId','publisherName','publishedAt','spentAmount','currency','previousPublications'])),
            'text'=>'أعاد فتح المهمة للتعديل وأسندها إلى '.$name.' — '.$department."\n".$reason,
        ];
        $patch = self::patch($actor, $source, $department, $employee, $name, $reason, $event);
        $patch['status'] = 'in_progress';
        return CommandContext::run(TaskQueueTransfer::REOPEN_PACKAGE, (string) $row->id,
            fn () => self::saveAssignment($actor, $row, $patch, $tx));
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
                // Preserve the actual marketing contact when a manager acts on their behalf.
                $owner = $task['socialFlow']['keyAccountId'] ?? null;
                if ($owner === null && $task['department'] === self::MARKETING
                    && !empty($task['assigneeId']) && !ManagerTaskDistribution::pending($actor, $task)) {
                    $owner = (string) $task['assigneeId'];
                }
                $patch = self::patch($actor, $task, $department, '', '', '', owner: $owner);
                $text = 'حوّل المهمة إلى مدير قسم '.$department.' للتوزيع';
                // A manager moving work is not the employee who requested it.
                if (!empty($task['socialFlow'])) {
                    $patch['socialFlow'] += array_intersect_key($task['socialFlow'], ['revisionNote'=>true]);
                } elseif ($department !== self::PUBLISHING) {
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
            if (empty($task['socialFlow'])) {
                $documents = [$task];
                TaskFollowUp::hydrateLegacy($actor, $documents, true);
                $task = $documents[0];
            }
            $dept = $input['department'];
            $team = self::options($actor,$task,$row->version)['teams'][$dept] ?? null;
            $target = $input['employeeId'] ?? '';
            $person = collect($team['employees'] ?? [])->first(fn ($p) => $p['id'] === $target);
            abort_unless($team && ($target === '' ? isset($team['manager']) : $person),
                422,'اختر موظفاً متاحاً من القسم المحدد أو مدير القسم.');
            $note = trim($input['note'] ?? '');
            if ($target === '' && !empty($team['opinion'])) {
                $patch = TaskOpinion::request($actor, $task, $team, $note);
            } elseif (self::isOpinion($task) && $dept === $task['department'] && $person) {
                $patch = TaskOpinion::assign($actor, $task, $person, $note);
            } else {
                $source = TaskOpinion::source($task);
                $owner = self::isOpinion($task) && $source['department'] === self::MARKETING
                    ? $source['assigneeId'] : null;
                $patch = self::patch($actor, $source, $dept, $target, $person['name'] ?? '', $note, owner: $owner);
            }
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

    private static function patch(User $actor,array $task,string $dept,string $target,string $name,string $note,
        ?array $event = null, ?string $owner = null): array
    {
        $from = ['id'=>(string) $actor->employee_id,'name'=>$actor->name,'department'=>$task['department']];
        $owner ??= self::owner($actor,$task);
        $social = !empty($task['socialFlow']);
        $queue = $target === '';
        $managers = DepartmentManagers::workEffective();
        $source = $task['socialFlow'] ?? $task['followUp'] ?? [];
        $distributing = $dept === $task['department'] && !$queue
            && (empty($task['assigneeId']) || ManagerTaskDistribution::pending($actor,$task)
                || in_array($source['stage'] ?? '', ['distribution','production_assignment'],true));
        $contact = $distributing ? ($source['handoffFrom'] ?? $from) : $from;
        if ($distributing && !isset($source['handoffFrom'])) {
            $sender = $source['senderId'] ?? $source['keyAccountId'] ?? '';
            if ($sender !== '') $contact = ['id'=>$sender, 'name'=>ManagerTaskDistribution::managerName($sender),
                'department'=>$source['senderDepartment'] ?? self::MARKETING];
        }
        $patch = ['employeeState'=>'new','reviewManager'=>'','returnedForRevision'=>false];
        if ($dept === self::PUBLISHING && $task['department'] !== self::PUBLISHING) {
            BusinessRules::requireTaskChildrenFinished($task);
        }
        $recipient = $queue ? $managers[$dept] : $target;
        $text = 'حوّل المهمة إلى '.($queue ? 'مدير قسم '.$dept.' للتوزيع' : $name.' — '.$dept);
        if (!$event && !$queue && $dept === self::PUBLISHING
            && $dept === $task['department'] && TaskOpinion::publishing($task)) {
            // A change of publisher must keep the original approval and the Marketing recipient.
            if ($social) {
                $patch['socialFlow'] = ['publisherId'=>$target, 'handoffFrom'=>$from, 'handoffNote'=>$note] + $source;
            } else {
                $patch['followUp'] = ['handoffFrom'=>$from, 'note'=>$note, 'actorName'=>$from['name']] + $source;
            }
        } elseif ($social) {
            if ($queue) {
                $target = $recipient;
                $name = ManagerTaskDistribution::managerName($target);
            }
            if ($dept === self::MARKETING && !$queue) $owner = $target;
            $flow = ['keyAccountId'=>$owner,'keyAccountIds'=>[$owner],'handoffFrom'=>$contact,'handoffNote'=>$note];
            if ($dept === self::PUBLISHING) {
                $flow += $queue ? ['stage'=>'production_assignment','productionDepartment'=>$dept,'publishingQueue'=>true]
                    : ['stage'=>'publishing','publisherId'=>$target];
                if (!$queue) $flow[CustomerPackages::includesTask($task) ? 'packageSentBy' : 'directSentBy'] = (string) $actor->id;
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
            $sender = $contact;
            if ($dept === self::PUBLISHING) {
                // Keep the actual sender in handoffFrom. The marketing contact alone confirms publication.
                $owner = $owner ?: ($managers[self::MARKETING] ?? '');
                $contacts = array_column(SocialSubtaskFlow::marketingDirectory($task)['marketingEmployees'], 'name', 'id');
                abort_unless(isset($contacts[$owner]), 422,
                    'لا يوجد مسؤول تسويق متاح لتأكيد النشر. حوّل المهمة أولاً إلى موظف التسويق المسؤول.');
                $sender = ['id'=>$owner, 'name'=>$contacts[$owner], 'department'=>self::MARKETING];
            }
            $patch['followUp'] = ['stage'=>'routed','senderId'=>$sender['id'],'senderName'=>$sender['name'],
                ...($dept === self::PUBLISHING ? ['publishingDirect'=>true] : []),
                'senderDepartment'=>$sender['department'],'productionDepartment'=>$dept,'viaDistribution'=>false,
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
