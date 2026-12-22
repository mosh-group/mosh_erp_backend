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

    private static function route(User $sender, string $source, string $destination, ?array $submission = null): array
    {
        // Publishing sends corrections back to the submitter, even when a manager approved the handoff.
        $employee = (string) ($submission['assigneeId'] ?? $sender->employee_id);
        return [
            'stage' => 'routed', 'senderId' => $employee,
            'actorName' => $sender->name,
            'senderName' => $submission['assignee'] ?? $sender->employee->data['name'] ?? $sender->name,
            'senderDepartment' => $source, 'productionDepartment' => $destination,
            'previousIds' => [$employee],
            ...($destination === SocialSubtaskFlow::PUBLISHING ? ['publishingApproved' => $submission !== null] : []),
        ];
    }

    /** Older tasks have no sender field. Only trust the latest recorded department
     * transfer by the previous assignee, never names or client-provided history. */
    public static function hydrateLegacy(User $viewer, array &$documents): void
    {
        if (!$viewer->employee_id) return;
        $ids = [];
        foreach ($documents as $index => $task) {
            if (isset($task['followUp']) || empty($task['id']) || !self::eligible($task)) continue;
            if (RecordAccess::taskOwn($viewer, $task) || (empty($task['assigneeId'])
                && ($task['employeeState'] ?? 'new') === 'new' && $viewer->manages($task['department']))) {
                $ids[$task['id']] = $index;
            }
        }
        if (!$ids) return;
        $moves = AuditEvent::where('resource', 'tasks')->whereIn('record_id', array_keys($ids))
            ->whereColumn('before_data->department', '<>', 'after_data->department')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->get(['record_id', 'actor_id', 'before_data->assigneeId as sender',
                'before_data->department as source', 'after_data->department as destination'])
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
            $documents[$index]['followUp'] = self::route($sender, $move->source, $move->destination);
        }
    }

    /** Runs for every write including batch updates and privileged accounts. */
    public static function observe(User $actor, ?array $old, array &$task, bool $takeover): void
    {
        $id = (string) $task['id'];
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
        $stage = $old['followUp']['stage'] ?? '';
        $needsApproval = !empty($old['followUp']['publishingRevision'])
            && !CommandContext::permits(TaskQueueTransfer::APPROVE_PUBLISHING, $id);
        abort_if($needsApproval && $old['department'] !== $task['department']
            && $task['department'] === SocialSubtaskFlow::PUBLISHING, 409,
            'أرسل التعديل لمدير التسويق لاعتماده قبل النشر.');
        if (in_array($stage, ['review', 'final', 'changes'], true) && self::eligible($old)) {
            abort_unless(self::eligible($task), 409, 'أكمل مسار المراجعة أولاً.');
            $fields = ['department', 'assigneeId', 'assignmentMode', 'parentTaskId', 'keyAccountFlow'];
            if ($stage !== 'changes') $fields[] = 'employeeState';
            foreach ($fields as $field) {
                abort_if(($task[$field] ?? null) !== ($old[$field] ?? null), 409,
                    'أكمل المراجعة من إجراءات المتابعة الخاصة بهذه المهمة.');
            }
            abort_if($stage === 'changes' && in_array($task['employeeState'] ?? '', ['submitted', 'finished'], true),
                409, 'أعد إرسال التعديل إلى المرسل للمراجعة أولاً.');
        }
        if (!ManagerTaskDistribution::ordinary($task) || $takeover) {
            unset($task['followUp']);
            return;
        }
        $source = $old['department'] ?? '';
        $destination = $task['department'];
        $previous = (string) ($old['assigneeId'] ?? '');
        $next = (string) ($task['assigneeId'] ?? '');
        if ($source === $destination && $previous === $next) return;
        $flow = $old['followUp'] ?? [];
        $seen = $flow['previousIds'] ?? [];
        if ($previous !== '') $seen[] = $previous;
        if (CommandContext::permits(TaskQueueTransfer::APPROVE_PUBLISHING, $id)) {
            $flow = self::route($actor, $source, $destination, $old);
        } elseif ($source !== $destination) {
            // The logged-in employee who actually sent it can differ from its creator.
            $flow = ManagerTaskDistribution::ordinary($old) && $actor->employee
                && BusinessRules::taskEmployeeEligible($actor->employee, $source)
                ? self::route($actor, $source, $destination) : [];
        } elseif (!$flow) {
            $legacy = [$old];
            self::hydrateLegacy($actor, $legacy);
            $flow = $legacy[0]['followUp'] ?? [];
        }
        // A new ordinary assignment invalidates old return-specific UI and actions.
        if (in_array($flow['stage'] ?? '', ['returned', 'delivered'], true)) $flow = [];
        if ($needsApproval) $flow['publishingRevision'] = true;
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
        $excluded = [$task['department']];
        if (!empty($task['followUp']['publishingRevision'])) $excluded[] = SocialSubtaskFlow::PUBLISHING;
        return array_values(array_diff(TaskQueueTransfer::destinations(), $excluded));
    }

    /** Only a manager-approved handoff carries a trusted Marketing submitter. */
    private static function publishingHandoff(array $task): bool
    {
        $flow = $task['followUp'] ?? [];
        if (($flow['stage'] ?? '') !== 'routed' || $task['department'] !== SocialSubtaskFlow::PUBLISHING
            || ($flow['productionDepartment'] ?? '') !== SocialSubtaskFlow::PUBLISHING
            || ($flow['senderDepartment'] ?? '') !== SocialSubtaskFlow::MARKETING
            || empty($task['assigneeId']) || !empty($task['parentTaskId'])
            || in_array($task['assignmentMode'] ?? '', ['shared', 'shared_team'], true)) return false;
        if (isset($flow['publishingApproved'])) return $flow['publishingApproved'] === true;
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
            return ManagerTaskDistribution::canDistribute($actor, $task['department']) ? ['deliver'] : [];
        }
        if (!RecordAccess::canChangeTaskState($actor, $task)) return [];
        if ($employee === $flow['senderId'] && $task['department'] === $flow['senderDepartment']) {
            if ($stage === 'review') return ['request_changes', 'approve_review'];
            if (in_array($stage, ['returned', 'delivered'], true)
                && in_array($state, ['new', 'received', 'working', 'paused'], true)
                && self::destinations($task)) return ['reroute'];
        }
        if ($production && $employee !== $flow['senderId'] && in_array($state, ['new', 'received', 'working', 'paused'], true)
            && ($stage === 'routed' || ($stage === 'changes' && $flow['workerId'] === $employee))
            && !ManagerTaskDistribution::pending($actor, $task)) {
            $actions = $state === 'new' ? [] : ['request_review'];
            if (self::publishingHandoff($task)) $actions[] = 'publish_return';
            return $actions;
        }
        return [];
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

    private static function transition(User $actor, array $task, array $input): array
    {
        $command = $input['command'];
        $flow = $task['followUp'] ?? [];
        $department = $flow['senderDepartment'] ?? '';
        $target = $flow['senderId'] ?? '';
        $seen = array_unique([...($flow['previousIds'] ?? []), (string) $actor->employee_id]);
        switch ($command) {
            case 'publish_return':
                $target = $input['employeeId'] ?? $target;
                $names = array_column(SocialSubtaskFlow::marketingDirectory($task)['marketingEmployees'], 'name', 'id');
                abort_unless(isset($names[$target]), 422, 'اختر موظفاً متاحاً من قسم التسويق.');
                $flow['stage'] = 'returned';
                $flow['publishingRevision'] = true;
                unset($flow['publishingApproved']);
                $flow['senderId'] = $target;
                $flow['senderName'] = $names[$target];
                $text = 'أعاد قسم النشر المهمة لموظف التسويق للتعديل';
                break;
            case 'return_sender':
                $flow['stage'] = 'returned';
                $text = 'أُعيدت المهمة للمرسل للمتابعة';
                break;
            case 'reroute':
                $department = $input['department'];
                abort_unless(in_array($department, self::destinations($task), true), 422, 'اختر قسماً متاحاً للتوزيع.');
                $flow = self::route($actor, $task['department'], $department);
                if (!empty($task['followUp']['publishingRevision'])) $flow['publishingRevision'] = true;
                $target = '';
                $text = 'حُوّلت المهمة لتوزيع قسم '.$department;
                break;
            case 'request_review':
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
                $target = DepartmentManagers::effective()[$department] ?? '';
                $flow['stage'] = 'final';
                $text = 'تمت الموافقة وأُرسل العمل لمدير القسم للاعتماد النهائي والتسليم';
                break;
            case 'deliver':
                $flow['stage'] = 'delivered';
                $text = 'اعتمد مدير القسم العمل وسلّمه للمرسل';
                break;
        }
        $recipient = $target ?: (DepartmentManagers::effective()[$department] ?? '');
        $person = $recipient ? Employee::find($recipient) : null;
        abort_unless($person && BusinessRules::taskEmployeeEligible($person, $department), 409,
            'المستلم غير متاح في القسم حالياً. راجع مسؤول الحسابات.');
        $patch = [
            'department' => $department, 'assigneeId' => $target,
            'assignee' => $target ? $person->data['name'] : '',
            'assignmentMode' => $target ? 'follow_up' : 'manager',
            'employeeState' => 'new', 'reviewManager' => '', 'returnedForRevision' => false,
        ];
        abort_if(PurchaseExecutiveReview::isRouted($patch), 409, 'هذه المهمة لها مسار اعتماد خاص.');
        $manager = in_array($command, ['approve_review', 'reroute'], true);
        $available = User::with(['employee', 'role'])->where('employee_id', $recipient)
            ->where('active', true)->where('must_change', false)->get()
            ->contains(fn (User $user) => $manager
                ? ManagerTaskDistribution::canDistribute($user, $department)
                : RecordAccess::canExecuteTaskFromDetails($user, array_replace($task, $patch)));
        abort_unless($available, 409, 'لا يوجد حساب متاح للمستلم بصلاحيات متابعة هذه المهمة.');

        $note = trim($input['note'] ?? '');
        $chat = $task['workChat'] ?? [];
        $last = end($chat);
        $comment = ($last['byId'] ?? '') === (string) $actor->id && empty($last['deletedAt'])
            && empty($last['system']) ? trim((string) ($last['text'] ?? '')) : '';
        if ($note !== '' && $comment !== $note) {
            $patch['workChat'] = [...$chat, ['id' => 'MSG/'.Str::ulid(), 'kind' => 'text', 'text' => $note]];
        }
        if ($note === '' && in_array($command, ['return_sender', 'request_changes'], true)) {
            $note = mb_substr($comment, 0, 2000);
        }
        $flow['actorName'] = $actor->name;
        $flow['note'] = $note;
        $flow['at'] = now()->toIso8601String();
        $flow['previousIds'] = array_values($seen);
        $flow['repeat'] = $target !== '' && in_array($target, $seen, true);
        $patch['followUp'] = $flow;
        $patch['history'] = [...($task['history'] ?? []), [
            'type' => 'task_follow_up', 'command' => $command, 'fromEmployeeId' => (string) $actor->employee_id,
            'toEmployeeId' => $recipient, 'text' => $text.' — '.$person->data['name'].($note !== '' ? "\n".$note : ''),
        ]];
        return $patch;
    }
}
