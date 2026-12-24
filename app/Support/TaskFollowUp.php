<?php

namespace App\Support;

use App\Models\{AuditEvent, Employee, Task, User};
use App\Services\R34\CommandContext;
use Illuminate\Support\Str;

/** One ordinary task moves between its sender, the executing department and its manager. */
final class TaskFollowUp
{
    public const COMMAND = 'task-follow-up';

    private static function eligible(array $task): bool
    {
        return ($task['status'] ?? '') === 'in_progress' && ManagerTaskDistribution::ordinary($task);
    }

    private static function route(User $sender, string $source, string $destination, ?array $submission = null,
        bool $viaDistribution = false): array
    {
        // Publishing sends corrections back to the submitter, even when a manager approved the handoff.
        $employee = (string) ($submission['assigneeId'] ?? $sender->employee_id);
        return [
            'stage' => 'routed', 'senderId' => $employee,
            'actorName' => $sender->name,
            'senderName' => $submission['assignee'] ?? $sender->employee->data['name'] ?? $sender->name,
            'senderDepartment' => $source, 'productionDepartment' => $destination,
            'previousIds' => [$employee], 'viaDistribution' => $viaDistribution,
            ...($destination === SocialSubtaskFlow::PUBLISHING ? ['publishingApproved' => $submission !== null] : []),
        ];
    }

    /** Direct creation also records a sender (for pre-assignment returns), but
     * only a request sent through a department queue requires two decisions. */
    public static function requiresReview(array $task): bool
    {
        $flow = $task['followUp'] ?? [];
        $stage = $flow['stage'] ?? '';
        if (!in_array($stage, ['routed', 'changes', 'returned'], true) || !self::eligible($task)
            || empty($task['assigneeId']) || ($task['employeeState'] ?? '') === 'finished') return false;
        if ($stage === 'returned') return !empty($flow['needsExecution']);
        if ($stage === 'changes') return true;

        $source = $flow['senderDepartment'] ?? '';
        $department = $task['department'];
        if (empty($flow['senderId']) || $task['assigneeId'] === $flow['senderId']
            || $department !== ($flow['productionDepartment'] ?? '') || $source === $department
            || !in_array($source, BusinessRules::departments(), true)
            || in_array($source, ['المهمات', 'الخدمات الإدارية'], true)
            || self::publishingRoute($flow) || self::publishingHandoff($task)
            || in_array($task['assignmentMode'] ?? '', ['shared', 'shared_team'], true)
            || ($task['sharedNodeType'] ?? '') === 'team') return false;

        // Before the flag was introduced, manager assignment plus a trusted
        // cross-department sender was the evidence of an execution request.
        return $flow['viaDistribution'] ?? in_array($task['assignmentMode'] ?? '',
            ['manager', 'manager_assigned', 'manager_self'], true);
    }

    /** A manager forwarding a queued request is the contact for questions.
     * Once someone accepts the work, the original requester reviews the result. */
    private static function forward(User $actor, array $task, string $destination): array
    {
        $old = $task['followUp'] ?? [];
        $flow = self::route($actor, $task['department'], $destination,
            viaDistribution: RecordAccess::canExecuteTaskFromDetails($actor, $task));
        if (!empty($old['needsExecution'])) $flow['needsExecution'] = true;
        // Keep unfinished reviews on the same task across intermediate department hops.
        $pending = $old['pendingReviews'] ?? [];
        if (($old['stage'] ?? '') === 'review') {
            $pending[] = array_intersect_key($old, array_flip(['stage','senderId','senderName','senderDepartment',
                'productionDepartment','workerId','workerName','submittedAt','viaDistribution','publishingRevision']));
        }
        if ($pending) {
            $flow['pendingReviews'] = $pending;
            $flow['viaDistribution'] = true;
            $flow['needsExecution'] = true;
        }
        $forwardingQueue = ($old['stage'] ?? '') === 'routed' && !empty($old['senderId'])
            && ($old['viaDistribution'] ?? ($task['assignmentMode'] ?? '') === 'manager')
            && (empty($task['assigneeId']) || ManagerTaskDistribution::pending($actor, $task));
        // A queue can come back to an intermediary manager before anyone executes it.
        if ($forwardingQueue || (($old['stage'] ?? '') === 'returned' && !empty($old['reviewRequester']))) {
            $flow['reviewRequester'] = $old['reviewRequester'] ?? array_intersect_key($old,
                ['senderId' => true, 'senderName' => true, 'senderDepartment' => true]);
            $flow['viaDistribution'] = true;
        }
        return $flow;
    }

    /** Older tasks have no sender field. Only trust the latest recorded department
     * transfer by the previous assignee, never names or client-provided history. */
    public static function hydrateLegacy(User $viewer, array &$documents, bool $forWrite = false): void
    {
        if (!$forWrite && !$viewer->employee_id) return;
        $ids = $managed = [];
        foreach ($documents as $index => $task) {
            if (($task['followUp']['stage'] ?? '') === 'routed' && !self::publishingRoute($task['followUp'])
                && self::publishingHandoff($task)) {
                $documents[$index]['followUp']['publishingApproved'] = true;
            }
            if (isset($task['followUp']) || empty($task['id']) || !self::eligible($task)) continue;
            if ($forWrite || RecordAccess::taskOwn($viewer, $task)
                || ($managed[$task['department']] ??= $viewer->managesWork($task['department']))) {
                $ids[$task['id']] = $index;
            }
        }
        if (!$ids) return;
        $moves = AuditEvent::where('resource', 'tasks')->whereIn('record_id', array_keys($ids))
            ->whereColumn('before_data->department', '<>', 'after_data->department')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->get(['record_id', 'actor_id', 'before_data->assigneeId as sender',
                'before_data->department as source', 'after_data->department as destination',
                'after_data->assigneeId as recipient'])
            ->unique('record_id');
        if ($moves->isEmpty()) return;
        $senders = User::with('employee')->whereKey($moves->pluck('actor_id')->all())->where('active', true)->get()->keyBy('id');
        foreach ($moves as $move) {
            $sender = $senders->get($move->actor_id);
            $index = $ids[$move->record_id];
            if (!$sender?->employee || !$move->sender || $move->sender !== (string) $sender->employee_id
                || !is_string($move->source) || $move->source === ''
                || $documents[$index]['department'] !== $move->destination
                || !BusinessRules::taskEmployeeEligible($sender->employee, $move->source)) continue;
            $documents[$index]['followUp'] = self::route($sender, $move->source, $move->destination,
                viaDistribution: empty($move->recipient));
        }
    }

    /** Runs for every write including batch updates and privileged accounts. */
    public static function observe(User $actor, ?array $old, array &$task, bool $takeover): void
    {
        $id = (string) $task['id'];
        if (CommandContext::permits(TaskQueueTransfer::REOPEN_PACKAGE, $id)) {
            // The command preserves the completed publication receipt in history before starting a new social flow.
            unset($task['followUp']);
            return;
        }
        if (CommandContext::permits(self::COMMAND, $id)) {
            unset($task['approvalRoute'], $task['approvalIndex'], $task['reviewState'], $task['managerFinalPending']);
            return;
        }
        if (CommandContext::permits('cancel-task', $id) || CommandContext::permits('restore-task', $id)) return;
        if (!$old) {
            // A direct creation in a different department is itself a handoff.
            // Only the authenticated employee's actual department is authoritative.
            if (!ManagerTaskDistribution::ordinary($task) || !$actor->employee) return;
            $source = $actor->employee->data['department'] ?? '';
            $destination = $task['department'];
            if ($source !== $destination && in_array($source, BusinessRules::departments(), true)
                && in_array($destination, BusinessRules::departments(), true)
                && !in_array($source, ['المهمات', 'الخدمات الإدارية'], true)
                && BusinessRules::taskEmployeeEligible($actor->employee, $source)) {
                $task['followUp'] = self::route($actor, $source, $destination);
            }
            return;
        }
        $source = $old['department'] ?? '';
        $destination = $task['department'];
        $previous = (string) ($old['assigneeId'] ?? '');
        $next = (string) ($task['assigneeId'] ?? '');
        // A manager or bulk write must observe the same trusted legacy route
        // the worker sees, even if the actor is not the current assignee.
        if (!isset($old['followUp']) && self::eligible($old)
            && ($previous !== $next || $source !== $destination || !self::eligible($task)
                || ($old['employeeState'] ?? '') !== ($task['employeeState'] ?? ''))) {
            $legacy = [$old];
            self::hydrateLegacy($actor, $legacy, true);
            if (isset($legacy[0]['followUp'])) $task['followUp'] = $old['followUp'] = $legacy[0]['followUp'];
        }
        $stage = $old['followUp']['stage'] ?? '';
        // A queue with no assignee cannot use a generic edit to lose the suspended review.
        if (!empty($old['followUp']['pendingReviews'])) {
            abort_unless(self::eligible($task) && !$takeover && $source === $destination
                && ($old['parentTaskId'] ?? null) === ($task['parentTaskId'] ?? null)
                && !in_array($task['employeeState'] ?? '', ['submitted','finished'], true)
                && !in_array($task['assignmentMode'] ?? '', ['shared','shared_team'], true)
                && ($task['sharedNodeType'] ?? '') !== 'team',
                409, 'أكمل طلب الاستكمال أولاً لتعود المهمة إلى المراجعة الأصلية.');
        }
        if ($stage === 'completed' && !empty($old['followUp']['publishedAt'])) {
            // Pricing and invoicing must keep the original publication receipt.
            abort_unless(in_array($task['status'] ?? '', TaskExecutionClock::APPROVED_STATUSES, true)
                && ($task['employeeState'] ?? '') === 'finished', 409, 'تم تأكيد نشر المهمة وإنهاؤها.');
            return;
        }
        if ($stage === 'published' || self::publishingHandoff($old)) {
            self::guardPublication($old, $task, $takeover);
            // Older approvals predate the flag. Keep the decision from the stored record
            // even if a generic form appends history during a later assignment.
            if ($stage === 'routed' && !self::publishingRoute($old['followUp'])) {
                $task['followUp']['publishingApproved'] = $old['followUp']['publishingApproved'] = true;
            }
        }
        $approvalCommand = CommandContext::permits(TaskQueueTransfer::APPROVE_PUBLISHING, $id);
        // Direct publishing already passed through the authenticated handoff
        // command above. Editing the department alone cannot report a publication.
        abort_if(!$approvalCommand && self::eligible($old) && $old['department'] !== $task['department']
            && $task['department'] === SocialSubtaskFlow::PUBLISHING, 409,
            'استخدم «تحويل المهمة» لإرسالها إلى قسم النشر.');
        if ($stage === 'routed' && self::requiresReview($old)) {
            $state = $task['employeeState'] ?? 'new';
            abort_unless(self::eligible($task) && !$takeover && $source === $destination
                && ($old['parentTaskId'] ?? null) === ($task['parentTaskId'] ?? null)
                && !in_array($task['assignmentMode'] ?? '', ['shared', 'shared_team'], true)
                && ($task['sharedNodeType'] ?? '') !== 'team'
                && $next !== $old['followUp']['senderId']
                && ($previous === $next || $state === 'new')
                && $state !== 'finished' && ($state !== 'submitted' || ($old['employeeState'] ?? '') === 'submitted'),
                409, 'أرسل العمل إلى طالب المهمة للمراجعة أولاً، ثم يعتمده مدير القسم للتسليم.');
            // Keep the requirement across a different assignment mode or executor.
            $task['followUp']['viaDistribution'] = $old['followUp']['viaDistribution'] = true;
        }
        $incomplete = $stage === 'returned' && self::requiresReview($old);
        if (($incomplete || in_array($stage, ['review', 'final', 'changes'], true)) && self::eligible($old)) {
            abort_unless(self::eligible($task), 409, 'أكمل مسار المراجعة أولاً.');
            abort_if($incomplete && $takeover, 409, 'أكمل المعلومات وحوّل المهمة للتنفيذ أولاً.');
            $fields = ['department', 'assigneeId', 'assignmentMode', 'parentTaskId', 'keyAccountFlow'];
            if ($stage !== 'changes' && !$incomplete) $fields[] = 'employeeState';
            foreach ($fields as $field) {
                abort_if(($task[$field] ?? null) !== ($old[$field] ?? null), 409,
                    'أكمل المراجعة من إجراءات المتابعة الخاصة بهذه المهمة.');
            }
            abort_if(($stage === 'changes' || $incomplete) && in_array($task['employeeState'] ?? '', ['submitted', 'finished'], true),
                409, $incomplete ? 'أكمل المعلومات وحوّل المهمة للتنفيذ أولاً.' : 'أعد إرسال التعديل إلى المرسل للمراجعة أولاً.');
        }
        if (!ManagerTaskDistribution::ordinary($task) || $takeover) {
            unset($task['followUp']);
            return;
        }
        // A later return by the requester's own manager is a new review cycle.
        // Do not reopen the previous department's delivery on that return.
        if ($stage === 'delivered' && (($task['employeeState'] ?? '') === 'submitted'
            || ($old['employeeState'] ?? '') === 'submitted')) {
            $task['followUp']['revisionClosed'] = true;
        }
        if ($source === $destination && $previous === $next) return;
        if ($source === $destination && $next !== '' && !empty($old['followUp']['handoffFrom'])
            && ManagerTaskDistribution::canDistribute($actor, $source)) {
            $old['followUp']['assignedByName'] = $actor->name;
            $old['followUp']['assignedById'] = (string) $actor->employee_id;
        }
        $flow = $old['followUp'] ?? [];
        $seen = $flow['previousIds'] ?? [];
        if ($previous !== '') $seen[] = $previous;
        if ($approvalCommand) {
            $flow = self::route($actor, $source, $destination, $old);
        } elseif ($source !== $destination) {
            // The logged-in employee who actually sent it can differ from its creator.
            $flow = ManagerTaskDistribution::ordinary($old) && $actor->employee
                && BusinessRules::taskEmployeeEligible($actor->employee, $source)
                ? ($next === '' ? self::forward($actor, $old, $destination) : self::route($actor, $source, $destination))
                : [];
        } elseif ($next !== '' && !empty($flow['reviewRequester'])) {
            $flow = array_replace($flow, $flow['reviewRequester']);
            unset($flow['reviewRequester']);
        }
        // A new ordinary assignment invalidates old return-specific UI and actions.
        if (in_array($flow['stage'] ?? '', ['returned', 'delivered'], true)) $flow = [];
        if (!$approvalCommand && !empty($old['followUp']['publishingRevision'])) $flow['publishingRevision'] = true;
        $seen = array_values(array_unique([...$seen, ...($flow['previousIds'] ?? [])]));
        if (!$seen && !$flow) return;
        $flow['stage'] ??= 'routed';
        $flow['previousIds'] = $seen;
        $flow['repeat'] = $next !== '' && in_array($next, $seen, true);
        if ($flow['repeat']) $flow['actorName'] = $actor->name;
        $task['followUp'] = $flow;
    }

    public static function destinations(array $task): array
    {
        $excluded = [$task['department'], SocialSubtaskFlow::PUBLISHING];
        $flow = $task['followUp'] ?? [];
        if (($flow['stage'] ?? '') === 'review' || !empty($flow['pendingReviews'])) {
            $excluded = array_merge($excluded, array_column($flow['pendingReviews'] ?? [], 'productionDepartment'));
            if (($flow['stage'] ?? '') === 'review') $excluded[] = $flow['productionDepartment'] ?? '';
        }
        return array_values(array_diff(TaskQueueTransfer::destinations(), $excluded));
    }

    /** Called only when reroute is allowed. A department queue must still go to its manager. */
    public static function transferEmployees(array $task, ?array $candidates = null): array
    {
        $flow = $task['followUp'] ?? [];
        if (!in_array($flow['stage'] ?? '', ['returned', 'delivered', 'review'], true)
            || empty($flow['senderId']) || ($task['assigneeId'] ?? '') !== $flow['senderId']
            || ($flow['senderDepartment'] ?? '') !== $task['department']
            || !empty($flow['reviewRequester']) || !empty($flow['revisionClosed'])
            || !empty($task['returnedForRevision']) || self::publishingRoute($flow)
            || in_array($task['pricingStatus'] ?? '', ['pending', 'approved', 'free'], true)
            || in_array($task['assignmentMode'] ?? '', ['shared', 'shared_team'], true)
            || ($task['sharedNodeType'] ?? '') === 'team') return [];
        $destinations = self::destinations($task);
        return array_values(array_filter($candidates ?? TaskExecutionRoster::employees($task), fn ($employee) =>
            $employee['id'] !== $flow['senderId'] && in_array($employee['department'], $destinations, true)));
    }

    /** Both flags are written by server commands. A direct transfer is not a manager approval. */
    public static function publishingRoute(array $flow): bool
    {
        return ($flow['publishingDirect'] ?? false) === true || ($flow['publishingApproved'] ?? false) === true;
    }

    /** Only a trusted publication route carries a Marketing submitter for completion. */
    private static function publishingHandoff(array $task): bool
    {
        $flow = $task['followUp'] ?? [];
        if (($flow['stage'] ?? '') !== 'routed' || $task['department'] !== SocialSubtaskFlow::PUBLISHING
            || ($flow['productionDepartment'] ?? '') !== SocialSubtaskFlow::PUBLISHING
            || ($flow['senderDepartment'] ?? '') !== SocialSubtaskFlow::MARKETING
            || empty($flow['senderId']) || !empty($task['parentTaskId'])
            || in_array($task['assignmentMode'] ?? '', ['shared', 'shared_team'], true)
            || ($task['sharedNodeType'] ?? '') === 'team') return false;
        if (isset($flow['publishingDirect']) || isset($flow['publishingApproved'])) return self::publishingRoute($flow);
        // Older handoffs predate the flag. Records protects approval events from client writes.
        foreach (array_reverse($task['history'] ?? []) as $event) {
            if (($event['type'] ?? '') === 'admin_task_transfer'
                || (($event['type'] ?? '') === 'task_follow_up'
                    && in_array($event['command'] ?? '', ['reroute', 'return_sender', 'publish_return'], true))) return false;
            if (($event['type'] ?? '') !== 'marketing_publishing_approval') continue;
            return ($event['fromEmployeeId'] ?? '') === $flow['senderId']
                && ($event['fromDepartment'] ?? '') === SocialSubtaskFlow::MARKETING
                && ($event['toDepartment'] ?? '') === SocialSubtaskFlow::PUBLISHING;
        }
        return false;
    }

    /** Keep normal clock controls and same-department assignment until the publisher reports. */
    private static function guardPublication(array $before, array $after, bool $takeover): void
    {
        $published = $before['followUp']['stage'] === 'published';
        $state = $after['employeeState'] ?? 'new';
        $allowedStates = $published ? ['new'] : ['new', 'received', 'working', 'paused'];
        if (!$published && ($before['employeeState'] ?? '') === 'submitted') $allowedStates[] = 'submitted';
        abort_unless(!$takeover && self::eligible($after) && $before['department'] === $after['department']
            && in_array($state, $allowedStates, true)
            && !in_array($after['assignmentMode'] ?? '', ['shared', 'shared_team'], true)
            && ($after['sharedNodeType'] ?? '') !== 'team', 409,
            $published ? 'تأكيد الإنهاء متاح لموظف التسويق الذي أرسل المهمة فقط.'
                : 'استخدم «تم النشر» لتسجيل التمويل أو أعد المهمة للتعديل.');
        $locked = ['title', 'description', 'notes', 'taskNo', 'number', 'customerId', 'customer', 'salesOrderId',
            'salesOrderNo', 'parentTaskId', 'completedAt', 'completedBy', 'returnedForRevision'];
        if ($published) $locked = [...$locked, 'assigneeId', 'assignee', 'assignmentMode'];
        if (!CommandContext::permits('chat', (string) $before['id'])) $locked[] = 'attachments';
        foreach ($locked as $field) {
            abort_if(($before[$field] ?? null) !== ($after[$field] ?? null), 409, 'لا يمكن تغيير بيانات المهمة بعد إرسالها للنشر.');
        }
    }

    public static function publishReturnOptions(User $actor, array $task): array
    {
        abort_unless(in_array('publish_return', self::actions($actor, $task), true), 404);
        return ['id' => (string) $task['id'], 'version' => $task['_version'],
            'senderId' => $task['followUp']['senderId'],
            'marketingEmployees' => SocialSubtaskFlow::marketingDirectory($task)['marketingEmployees']];
    }

    public static function actions(User $actor, array $task): array
    {
        $flow = $task['followUp'] ?? [];
        $employee = (string) $actor->employee_id;
        if (!$actor->active || $actor->must_change || !$employee
            || !self::eligible($task) || !$actor->employee
            || !BusinessRules::taskEmployeeEligible($actor->employee, $task['department'])
            || !RecordAccess::readable($actor, 'tasks', $task, 'details')) return [];
        $stage = $flow['stage'] ?? '';
        $state = $task['employeeState'] ?? 'new';
        $production = $task['department'] === ($flow['productionDepartment'] ?? '');
        // Every department manager can redirect an incoming item before assignment.
        // A return still requires an actual, trusted sender.
        if (in_array($stage, ['', 'routed'], true)
            && ((empty($task['assigneeId']) && empty($task['assignee']) && $state === 'new')
                || ManagerTaskDistribution::pending($actor, $task))
            && ManagerTaskDistribution::canDistribute($actor, $task['department'])) {
            $actions = [];
            if ($production && !empty($flow['senderId']) && $employee !== $flow['senderId']) $actions[] = 'return_sender';
            if (self::destinations($task)) $actions[] = 'reroute';
            return $actions;
        }
        if (empty($flow['senderId'])) return [];
        if (!RecordAccess::taskOwn($actor, $task)) return [];
        if ($production && $stage === 'final') {
            if (!ManagerTaskDistribution::canDistribute($actor, $task['department'])) return [];
            return !empty($flow['workerId']) && $employee !== $flow['workerId']
                ? ['deliver', 'request_changes'] : ['deliver'];
        }
        if (!RecordAccess::canChangeTaskState($actor, $task)) return [];
        if ($stage === 'published' && $employee === $flow['senderId'] && $state === 'new'
            && $task['department'] === SocialSubtaskFlow::MARKETING
            && ($flow['senderDepartment'] ?? '') === SocialSubtaskFlow::MARKETING
            && ($flow['productionDepartment'] ?? '') === SocialSubtaskFlow::PUBLISHING
            && !empty($flow['publishedBy']) && !empty($flow['publisherId'])) return ['confirm_published'];
        if (self::publishingHandoff($task) && !ManagerTaskDistribution::pending($actor, $task)
            && in_array($state, ['new', 'received', 'working', 'paused', 'submitted'], true)) {
            return ['publish', 'publish_return'];
        }
        if ($employee === $flow['senderId'] && $task['department'] === $flow['senderDepartment']) {
            if ($stage === 'review') return self::destinations($task)
                ? ['request_changes', 'supplement', 'approve_review'] : ['request_changes', 'approve_review'];
            if (in_array($stage, ['returned', 'delivered'], true)
                && in_array($state, ['new', 'received', 'working', 'paused'], true)) {
                $actions = [];
                if ($stage === 'delivered' && !$production && !empty($flow['workerId'])
                    && $flow['workerId'] !== $employee && empty($flow['revisionClosed'])
                    && !self::publishingRoute($flow) && empty($task['returnedForRevision'])
                    && !in_array($task['pricingStatus'] ?? '', ['pending', 'approved', 'free'], true)
                    && !in_array($task['assignmentMode'] ?? '', ['shared', 'shared_team'], true)
                    && in_array($flow['productionDepartment'] ?? '', BusinessRules::departments(), true)
                    && !in_array($flow['productionDepartment'], ['المهمات', 'الخدمات الإدارية', SocialSubtaskFlow::PUBLISHING], true)) {
                    $actions[] = 'request_changes';
                }
                if (TaskQueueTransfer::managerDelivery($actor, $task)) {
                    $actions[] = 'reroute';
                    $actions[] = 'manager_publish';
                    $actions[] = 'manager_finish';
                } elseif (self::destinations($task)) $actions[] = 'reroute';
                return $actions;
            }
        }
        if ($production && $employee !== $flow['senderId']
            && (in_array($state, ['new', 'received', 'working', 'paused'], true)
                || ($stage === 'routed' && $state === 'submitted' && self::requiresReview($task)))
            && ($stage === 'routed' || ($stage === 'changes' && $flow['workerId'] === $employee))
            && !ManagerTaskDistribution::pending($actor, $task)) {
            $actions = $state === 'new' ? [] : ['request_review'];
            if ($state !== 'submitted' && $task['department'] !== SocialSubtaskFlow::PUBLISHING
                && !empty($task['assigneeId']) && !empty($flow['senderDepartment'])
                && $flow['senderDepartment'] !== $task['department']
                && !in_array($task['assignmentMode'] ?? '', ['shared', 'shared_team'], true)
                && ($task['sharedNodeType'] ?? '') !== 'team') $actions[] = 'request_info';
            return $actions;
        }
        return [];
    }

    public static function marketingRecipients(User $actor, array $task): array
    {
        if (!ManagerTaskDistribution::canDistribute($actor, SocialSubtaskFlow::MARKETING)
            || !TaskQueueTransfer::managerDelivery($actor, $task)) return [];
        $people = [];
        foreach (SocialSubtaskFlow::marketingDirectory($task)['marketingEmployees'] as $person) {
            if ($person['id'] !== (string) $actor->employee_id) {
                $people[] = ['id'=>$person['id'], 'name'=>$person['name'], 'department'=>SocialSubtaskFlow::MARKETING];
            }
        }
        return $people;
    }

    public static function perform(User $actor, string $id, array $input): array
    {
        $result = R19Store::commit($actor, self::COMMAND.':'.$id, $input,
            function (string $tx) use ($actor, $id, $input) {
                $row = Task::whereKey($id)->lockForUpdate()->firstOrFail();
                $documents = [$row->document()];
                abort_unless(RecordAccess::readable($actor, 'tasks', $documents[0], 'details'), 404);
                abort_unless((int) $input['version'] === $row->version, 409, 'تغيّرت المهمة. حدّثها قبل إعادة المحاولة.');
                self::hydrateLegacy($actor, $documents);
                $task = $documents[0];
                abort_unless(in_array($input['command'], self::actions($actor, $task), true), 403,
                    'هذا الإجراء غير متاح لك في المرحلة الحالية.');
                $patch = self::transition($actor, $task, $input);
                $change = CommandContext::run(self::COMMAND, $id, fn () => Records::change($actor, [
                    'resource' => 'tasks', 'id' => $id, 'action' => 'update',
                    'version' => $row->version, 'data' => $patch,
                ], $tx));
                $changes = [$change];
                BusinessRules::afterTransaction($actor, $changes, $tx);
                return ['id' => $id, 'stage' => $patch['followUp']['stage']];
            });
        $task = Task::findOrFail($id)->document();
        return $result + ['task' => RecordAccess::readable($actor, 'tasks', $task, 'details')
            ? RecordAccess::document($actor, 'tasks', $task) : null];
    }

    /** Resolve the current employee and account together. A department queue
     * has no assigned employee, but still needs an available manager. */
    private static function assignment(array $task, string $department, string $target, bool $manager): ?array
    {
        $recipient = $target ?: (DepartmentManagers::workEffective()[$department] ?? '');
        $person = $recipient ? Employee::find($recipient) : null;
        if (!$person || !BusinessRules::taskEmployeeEligible($person, $department)) return null;
        $patch = [
            'department' => $department, 'assigneeId' => $target,
            'assignee' => $target ? $person->data['name'] : '',
            'assignmentMode' => $target ? 'follow_up' : 'manager',
            'employeeState' => 'new', 'reviewManager' => '', 'returnedForRevision' => false,
        ];
        abort_if(PurchaseExecutiveReview::isRouted($patch), 409, 'هذه المهمة لها مسار اعتماد خاص.');
        $available = User::with(['employee', 'role'])->where('employee_id', $recipient)
            ->where('active', true)->where('must_change', false)->get()
            ->contains(fn (User $user) => $manager
                ? ManagerTaskDistribution::canDistribute($user, $department)
                : RecordAccess::canExecuteTaskFromDetails($user, array_replace($task, $patch)));
        return $available ? [$recipient, $person, $patch] : null;
    }

    private static function transition(User $actor, array $task, array $input): array
    {
        $command = $input['command'];
        $flow = $task['followUp'] ?? [];
        $revision = $command === 'request_changes' && ($flow['stage'] ?? '') === 'delivered';
        $note = trim($input['note'] ?? '');
        $chat = $task['workChat'] ?? [];
        $last = end($chat);
        $comment = ($last['byId'] ?? '') === (string) $actor->id && empty($last['deletedAt'])
            && empty($last['system']) ? trim((string) ($last['text'] ?? '')) : '';
        if ($revision) {
            // Count handles a comment posted in the same second as delivery.
            // For older deliveries accept only a provably newer comment.
            $afterDelivery = isset($flow['deliveredChatCount']) ? count($chat) > $flow['deliveredChatCount']
                : TaskExecutionClock::epoch($last['time'] ?? $last['createdAt'] ?? null)
                    > (TaskExecutionClock::epoch($flow['at'] ?? null) ?? PHP_INT_MAX);
            if (!$afterDelivery || ($last['kind'] ?? 'text') !== 'text'
                || str_starts_with((string) ($last['id'] ?? ''), 'MR49/')) $comment = '';
            if ($note === '') $note = mb_substr($comment, 0, 2000);
            abort_unless(preg_match('/[\p{L}\p{N}]/u', $note), 422, 'اكتب التعديل المطلوب أو أضف تعليقاً بعد التسليم.');
            unset($flow['deliveredChatCount']);
        }
        $department = $flow['senderDepartment'] ?? '';
        $target = $flow['senderId'] ?? '';
        $seen = [...($flow['previousIds'] ?? []), (string) $actor->employee_id];
        switch ($command) {
            case 'publish':
                BusinessRules::requireTaskChildrenFinished($task);
                $flow['stage'] = 'published';
                $flow['publishedAt'] = now()->toIso8601String();
                $flow['publishedBy'] = (string) $actor->id;
                $flow['publisherId'] = (string) $actor->employee_id;
                $flow['publisherName'] = $actor->employee->data['name'] ?? $actor->name;
                $flow['spentAmount'] = CustomerPackages::decimalAmount($input['spentAmount']);
                $flow['currency'] = $input['currency'];
                $text = 'تم النشر بتمويل '.$flow['spentAmount'].' '.$flow['currency'].' وأُعيدت المهمة لتأكيد الإنهاء';
                break;
            case 'manager_finish':
                BusinessRules::requireTaskChildrenFinished($task);
                $flow['stage'] = 'completed';
                $flow['completedBy'] = (string) $actor->id;
                $flow['completedAt'] = now()->toIso8601String();
                return [
                    'status'=>'completed', 'employeeState'=>'finished', 'followUp'=>$flow,
                    'completedAt'=>$flow['completedAt'], 'completedBy'=>$actor->name,
                    'history'=>[...($task['history'] ?? []), [
                        'type'=>'task_follow_up', 'command'=>$command, 'fromEmployeeId'=>(string) $actor->employee_id,
                        'text'=>'اعتمد مدير التسويق المهمة وأنهاها دون نشر.',
                    ]],
                ];
            case 'confirm_published':
                $flow['stage'] = 'completed';
                $flow['completedBy'] = (string) $actor->id;
                $flow['completedAt'] = now()->toIso8601String();
                $flow['actorName'] = $actor->name;
                $flow['at'] = $flow['completedAt'];
                return [
                    'status' => 'completed', 'employeeState' => 'finished', 'followUp' => $flow,
                    'completedAt' => $flow['completedAt'], 'completedBy' => $actor->name,
                    'history' => [...($task['history'] ?? []), [
                        'type' => 'task_follow_up', 'command' => $command, 'fromEmployeeId' => (string) $actor->employee_id,
                        'text' => 'أكّد موظف التسويق النشر وأنهى المهمة.',
                    ]],
                ];
            case 'publish_return':
                $target = $input['employeeId'] ?? $target;
                $names = array_column(SocialSubtaskFlow::marketingDirectory($task)['marketingEmployees'], 'name', 'id');
                abort_unless(isset($names[$target]), 422, 'اختر موظفاً متاحاً من قسم التسويق.');
                $flow['stage'] = 'returned';
                $flow['publishingRevision'] = true;
                unset($flow['publishingApproved'], $flow['publishingDirect']);
                $flow['senderId'] = $target;
                $flow['senderName'] = $names[$target];
                $flow['marketingOwner'] = $target;
                $text = 'أعاد قسم النشر المهمة لموظف التسويق للتعديل';
                break;
            case 'return_sender':
                if (self::publishingHandoff($task)) {
                    $flow['publishingRevision'] = true;
                    unset($flow['publishingApproved'], $flow['publishingDirect']);
                }
                $flow['stage'] = 'returned';
                $text = 'أُعيدت المهمة للمرسل للمتابعة';
                break;
            case 'request_info':
                $flow['stage'] = 'returned';
                $flow['returnedForInfo'] = true;
                $flow['needsExecution'] = true;
                $text = 'أعاد المنفّذ المهمة لطالب التنفيذ لاستكمال المعلومات';
                break;
            case 'supplement':
            case 'reroute':
                $department = $input['department'];
                if ($department === SocialSubtaskFlow::MARKETING && $task['department'] === $department) {
                    $target = $input['employeeId'] ?? '';
                    $people = self::marketingRecipients($actor, $task);
                    abort_unless($command === 'reroute' && in_array($target, array_column($people, 'id'), true),
                        422, 'اختر موظفاً متاحاً من قسم التسويق.');
                    $flow['senderId'] = $target;
                    $flow['senderName'] = array_column($people, 'name', 'id')[$target];
                    $text = 'أعاد مدير التسويق توزيع المهمة على موظف التسويق';
                    break;
                }
                abort_unless(in_array($department, self::destinations($task), true), 422, 'اختر قسماً متاحاً للتوزيع.');
                $target = $input['employeeId'] ?? '';
                $flow = self::forward($actor, $task, $department);
                if (!empty($task['followUp']['publishingRevision'])) $flow['publishingRevision'] = true;
                if ($target !== '') {
                    $people = self::transferEmployees($task);
                    abort_unless(collect($people)->contains(fn ($person) =>
                        $person['id'] === $target && $person['department'] === $department),
                        422, 'اختر موظفاً متاحاً سبق أن أسند له مدير القسم هذه المهمة.');
                    $flow['viaDistribution'] = true;
                    $seen[] = $target;
                    $text = 'حُوّلت المهمة مباشرة إلى منفّذ سابق في قسم '.$department;
                } else {
                    $text = 'حُوّلت المهمة لتوزيع قسم '.$department;
                }
                break;
            case 'request_review':
                unset($flow['needsExecution']);
                $flow['stage'] = 'review';
                $flow['workerId'] = (string) $actor->employee_id;
                $flow['workerName'] = $actor->employee->data['name'] ?? $actor->name;
                $flow['submittedAt'] = now()->toIso8601String();
                $text = 'أُرسل العمل للمراجعة';
                break;
            case 'request_changes':
                $department = $flow['productionDepartment'];
                $target = $flow['workerId'];
                $flow['stage'] = 'changes';
                $text = 'طُلب تعديل العمل من المنفّذ';
                break;
            case 'approve_review':
                $department = $flow['productionDepartment'];
                $target = DepartmentManagers::workEffective()[$department] ?? '';
                $flow['stage'] = 'final';
                $text = 'تمت الموافقة وأُرسل العمل لمدير القسم للاعتماد النهائي والتسليم';
                break;
            case 'deliver':
                $flow['stage'] = 'delivered';
                $text = 'اعتمد مدير القسم العمل وسلّمه للمرسل';
                break;
        }
        $manager = $command === 'approve_review' || (in_array($command, ['reroute','supplement'], true) && $target === '');
        $assignment = self::assignment($task, $department, $target, $manager);
        if ($revision && !$assignment) {
            $target = '';
            $assignment = self::assignment($task, $department, $target, true);
            abort_unless($assignment, 409, 'المنفّذ السابق غير متاح ولا يوجد مدير متاح لإعادة التوزيع.');
            $flow['stage'] = 'routed';
            $flow['viaDistribution'] = true;
            unset($flow['workerId'], $flow['workerName'], $flow['submittedAt']);
            $text = 'طُلب تعديل بعد التسليم وأُرسل لمدير القسم لإعادة التوزيع لتعذّر إسناده للمنفّذ السابق';
        }
        abort_unless($assignment, 409, match ($command) {
            'request_review' => 'حساب طالب المهمة غير متاح للمراجعة. راجع الإدارة لتحديث صلاحياته أو تفعيله.',
            'publish' => 'حساب موظف التسويق الذي أرسل المهمة غير متاح. راجع الإدارة قبل تسجيل النشر.',
            default => 'لا يوجد حساب متاح للمستلم بصلاحيات متابعة هذه المهمة.',
        });
        [$recipient, $person, $patch] = $assignment;
        if ($note !== '' && $comment !== $note) {
            $patch['workChat'] = [...$chat, ['id' => 'MSG/'.Str::ulid(), 'kind' => 'text', 'text' => $note]];
        }
        if ($note === '' && in_array($command, ['return_sender', 'request_changes'], true)) {
            $note = mb_substr($comment, 0, 2000);
        }
        if (!empty($flow['pendingReviews']) && in_array($command, ['deliver','return_sender'], true)
            && $recipient === $flow['pendingReviews'][array_key_last($flow['pendingReviews'])]['senderId']) {
            $pending = $flow['pendingReviews'];
            $flow = array_pop($pending);
            if ($pending) $flow['pendingReviews'] = $pending;
            $text .= ' واستؤنفت مراجعة عمل قسم '.$flow['productionDepartment'];
        } elseif ($command === 'deliver') {
            $flow['deliveredChatCount'] = count($patch['workChat'] ?? $chat);
        }
        $flow['actorName'] = $actor->name;
        $flow['note'] = $note;
        $flow['at'] = now()->toIso8601String();
        $flow['previousIds'] = array_values(array_unique($seen));
        $flow['repeat'] = $target !== '' && in_array($target, $seen, true);
        unset($flow['handoffFrom'], $flow['assignedByName'], $flow['assignedById']);
        $patch['followUp'] = $flow;
        $patch['history'] = [...($task['history'] ?? []), [
            'type' => 'task_follow_up', 'command' => $command, 'fromEmployeeId' => (string) $actor->employee_id,
            'toEmployeeId' => $recipient, 'text' => $text.' — '.$person->data['name'].($note !== '' ? "\n".$note : ''),
        ]];
        return $patch;
    }
}
