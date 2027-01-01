<?php
namespace App\Support;

use App\Models\{Announcement, AdminDecision, Customer, Quotation, Setting, SupportRequest, Task, User};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{DB, Validator};
use Illuminate\Support\Str;

/** Persistent delivery/receipts for the authenticated account. Looking at a
 * notice never modifies task state or task clocks. Existing business records
 * remain the source of authority, including after a role/assignment change. */
final class R19Notifications
{
    private const CIRCULAR_PREFIX = 'r19-administrative-circular:';
    private const ROUTINE_TASK_NOTICE_SOURCE = 'task-transaction-v1';
    private const PACKAGE_DISTRIBUTION = 'customer-package-distribution';
    private const PACKAGE_REDUCTION = 'customer-package-reduction';
    public const CLIENT_APPROVAL_REMINDER = 'key-account-client-approval';
    private const WORK_ENDING = 'work-delegation-ending';
    private const QUOTE_REVIEW = 'sales-quotation-review';

    public static function publishCircular(User $actor, array $input): array
    {
        abort_unless($actor->globalPermission('publishAdministrativeCirculars'), 403, 'لا تملك صلاحية نشر تعميم إداري.');
        $data = Validator::make($input, [
            'title' => 'required|string|max:250',
            'message' => 'required|string|max:10000',
            'days' => 'required|integer|between:1,3650',
            'displaySeconds' => 'nullable|integer|between:1,86400',
            'repeatOnRefresh' => 'sometimes|boolean',
            'requestId' => 'required|string|min:8|max:128',
        ])->validate();

        return R19Store::commit($actor, 'administrative-circular.publish', $data, function ($transaction) use ($actor, $data) {
            abort_unless($actor->globalPermission('publishAdministrativeCirculars'), 403, 'لا تملك صلاحية نشر تعميم إداري.');
            $publishedAt = now('UTC');
            $id = (string) Str::ulid();
            $document = [
                'id' => $id,
                'title' => $data['title'],
                'message' => $data['message'],
                'author' => $actor->name,
                'displaySeconds' => isset($data['displaySeconds']) ? (int) $data['displaySeconds'] : null,
                'repeatOnRefresh' => (bool) ($data['repeatOnRefresh'] ?? false),
                'publishedAt' => $publishedAt->toIso8601String(),
                'expiresAt' => $publishedAt->copy()->addDays((int) $data['days'])->toIso8601String(),
            ];
            R19Store::put(self::CIRCULAR_PREFIX.$id, $document, 0);
            Audit::record($actor, 'hr', 'administrative-circulars', $id, 'publish', null, $document, $transaction);

            return ['id' => $id, 'expiresAt' => $document['expiresAt']];
        });
    }

    private static function circularActive(array $document): bool
    {
        $expires = TaskExecutionClock::epoch($document['expiresAt'] ?? null);

        return $expires !== null && $expires > now()->getTimestampMs();
    }

    private static function activeCirculars(User $user): array
    {
        $recipient = self::owner($user);
        $result = [];
        foreach (Setting::query()->where('id', 'like', self::CIRCULAR_PREFIX.'%')
            ->where('value->expiresAt', '>', now('UTC')->toIso8601String())->get(['value']) as $row) {
            $circular = $row->value;
            $id = self::id('administrative-circular:'.$circular['id']);
            $result[$id] = [
                'id' => $id,
                'type' => 'administrative-circular',
                'title' => $circular['title'],
                'body' => $circular['message'],
                'recipientIds' => [$recipient],
                'source' => $circular['author'],
                'sourceId' => $circular['id'],
                'taskId' => '',
                'details' => '',
                'urgent' => false,
                'displaySeconds' => $circular['displaySeconds'] ?? null,
                'repeatOnRefresh' => (bool) ($circular['repeatOnRefresh'] ?? false),
                'createdAt' => $circular['publishedAt'],
                'expiresAt' => $circular['expiresAt'],
            ];
        }
        return $result;
    }

    private static function key(User $user): string
    {
        return self::keyForAccount((string) $user->id);
    }

    private static function keyForAccount(string $accountId): string
    {
        return 'r19-notifications:'.hash('sha256', $accountId);
    }

    /** Service requests share the bell, dashboard and explicit read receipts.
     * Replace only the earlier alert for this request. Keep the actual history
     * on the request. A stale "read all" cannot acknowledge a newer update. */
    public static function operation(User $actor, string $accountId, array $r, string $message, bool $released = false): void
    {
        $key = self::keyForAccount($accountId);
        $box = R19Store::get($key) ?? ['items'=>[], '_version'=>0];
        foreach ($box['items'] as $id=>$notice) {
            if (($notice['type'] ?? '') === 'operation' && $notice['sourceId'] === $r['id']) {
                unset($box['items'][$id]);
            }
        }
        $approval = $r['type']==='purchase' && ($r['financeStatus']??'')==='pending'
            && $accountId !== $r['ownerId'] && $message === $r['stage'];
        $id = self::id('operation:'.$r['id'].':'.$accountId.':'.Str::ulid());
        $box['items'][$id] = [
            'id'=>$id, 'type'=>'operation','sourceId'=>$r['id'], 'taskId'=>'',
            'title'=>$released ? $r['requestNo'].' · إلغاء التعيين' : $r['requestNo'].' · '.$r['title'], 'source'=>$actor->name,
            'body'=>$released ? 'أُلغي تكليفك بهذا الطلب قبل بدء التنفيذ.' : $message, 'urgent'=>false, 'recipientIds'=>[$accountId],
            'details'=>['approval'=>$approval,'released'=>$released], 'createdAt'=>now()->toIso8601String(),
        ];
        R19Store::put($key,$box,$box['_version']);
    }

    public static function operationUnread(User $actor): array
    {
        $unread = [];
        foreach (R19Store::get(self::key($actor))['items'] ?? [] as $notice) {
            if (($notice['type'] ?? '')==='operation' && empty($notice['readAt'])) {
                $unread[$notice['sourceId']] = true;
            }
        }
        return $unread;
    }

    public static function readOperation(User $actor, string $requestId): void
    {
        $key = self::key($actor);
        $box = R19Store::get($key);
        foreach ($box['items'] ?? [] as $id=>$notice) {
            if (($notice['type'] ?? '')==='operation' && $notice['sourceId']===$requestId && empty($notice['readAt'])) {
                $box['items'][$id]['readAt'] = now()->toIso8601String();
                R19Store::put($key,$box,$box['_version']);
                return;
            }
        }
    }

    public static function version(User $user): int
    {
        return (int) Setting::whereKey(self::key($user))->value('version');
    }

    /** Called by the normal task write transaction, under its business lock. */
    public static function observeTaskChange(User $actor, ?array $previous, ?array $task): void
    {
        $taskId = (string) ($task['id'] ?? $previous['id'] ?? '');
        $from = self::waitingDepartment($previous);
        $to = self::waitingDepartment($task);
        if ($previous && ManagerTaskDistribution::pending($actor, $previous)
            && (!$task || !ManagerTaskDistribution::pending($actor, $task))) {
            $from = $previous['department'];
            self::removeRoutineNotices((string) $actor->employee_id, $taskId);
        }
        if ($from !== $to) self::syncDistribution($taskId, $from, $to, $task);
        $before = self::taskRecipients($previous ?? []);
        $after = self::taskRecipients($task ?? []);
        $visible = $task !== null && self::routineTaskVisible($task);
        // One person can manage both queues. Moving between them is still a new assignment.
        $queueChanged = ($previous['department'] ?? '') !== ($task['department'] ?? '')
            && ((!empty($task['socialFlow']['senderId'])
                && in_array($task['socialFlow']['stage'] ?? '', ['production_assignment', 'distribution'], true))
                || ($task['followUp']['stage'] ?? '') === 'published');
        // The feedback request is resolved even when the manager takes the work personally.
        if ($previous && $task && TaskHandoff::isOpinion($previous) && !TaskHandoff::isOpinion($task)) {
            $queueChanged = true;
        }
        foreach (array_diff($before, $visible && !$queueChanged ? $after : []) as $former) {
            self::removeRoutineNotices($former, $taskId);
        }
        if (!$visible) return;
        foreach ($after as $assignee) {
            self::notifyAssignee($actor, $previous, $task, $taskId, $assignee, $queueChanged || !in_array($assignee, $before, true));
        }
    }

    private static function taskRecipients(array $task): array
    {
        $flow = $task['socialFlow'] ?? [];
        if (($flow['stage'] ?? '') === 'production' && !empty($flow['pendingProductionIds'])) {
            return $flow['pendingProductionIds'];
        }
        if (($flow['stage'] ?? '') === 'key_account' && ($task['employeeState'] ?? '') === 'new'
            && count($flow['keyAccountIds'] ?? []) > 1) return $flow['keyAccountIds'];
        $assignee = self::assignee($task);
        return $assignee === '' ? [] : [$assignee];
    }

    private static function notifyAssignee(User $actor, ?array $previous, array $task, string $taskId, string $assignee, bool $assignment): void
    {
        $open = ['new', 'in_progress'];
        $activeChange = in_array($task['status'] ?? '', $open, true)
            || (!$assignment && in_array($previous['status'] ?? '', $open, true));
        // Creating a package item can put its creator in charge of distribution.
        // It still needs a handoff, even after the last package target was created.
        $self = $assignee === (string) $actor->employee_id;
        $ownHandoff = $assignment && (in_array($task['socialFlow']['stage'] ?? '', ['distribution','production_assignment'], true)
            || ($task['followUp']['stage'] ?? '') === 'published');
        if (!$activeChange || ($self && !$ownHandoff)) {
            return;
        }
        $opinionReturn = $assignment && !empty($task['returnedForRevision']) && TaskHandoff::isOpinion($previous ?? []);
        $handoff = $opinionReturn ? ['مهمة معادة للمتابعة · ', 'راجع رأي مدير القسم ثم اختر «استلام التعديل».']
            : ($assignment ? self::followUpHandoff($task) ?? self::productionHandoff($previous, $task) : null);
        if ($assignment && ($task['socialFlow']['stage'] ?? $task['followUp']['stage'] ?? '') === 'published'
            && $previous && ($previous['department'] ?? '') !== SocialSubtaskFlow::PUBLISHING) {
            $handoff = ['عادت المهمة بعد النشر · ', 'راجع العمل الإضافي ثم حوّل المهمة أو أكّد الإنهاء.'];
        }
        $urgent = $assignment && self::isUrgentTask($task);
        if ($urgent && !$handoff) {
            // Ordinary urgent assignments already have a notice in sourceRows.
            return;
        }
        if (!$assignment && (!self::materialTaskChange($previous ?? [], $task)
            || (!empty($task['returnedForRevision']) && ($previous['employeeState'] ?? '') === 'submitted'))) {
            return;
        }

        $recipient = $self ? $actor : User::where('employee_id', $assignee)->where('active', true)
            ->first(['id', 'employee_id', 'department', 'role_id', 'active', 'is_root', 'must_change', 'data']);
        if (!$recipient || (!$self && $recipient->is($actor)) || !self::canSeeRoutineTask($recipient, $task)) {
            return;
        }

        $event = $assignment ? 'assignment' : 'update';
        $id = self::id('task:'.$taskId.':'.$recipient->id.':'.$event.':'.(int) ($task['_version'] ?? 0));
        $key = self::key($recipient);
        $box = R19Store::get($key) ?? ['items' => [], '_version' => 0];
        if (isset($box['items'][$id])) {
            return;
        }
        $title = (string) (($task['title'] ?? '') ?: ($task['service'] ?? 'مهمة'));
        // Keep one assignment alert per handoff, with the manager's actual next action.
        [$prefix, $message] = $handoff ?? match ($assignment ? ($task['socialFlow']['stage'] ?? '') : '') {
            'distribution' => ['مهمة بانتظار التوزيع: ', 'اختر موظفاً أو أكثر من قسم التسويق لاستلام المهمة.'],
            'approval' => ['مهمة بانتظار اعتماد النشر: ', 'راجع المهمة واختر مسؤول النشر عند الاعتماد.'],
            default => $assignment ? ['مهمة جديدة: ', 'تم إسناد المهمة إليك.']
                : ['تحديث مهمة: ', 'تم تعديل تفاصيل المهمة المسندة إليك.'],
        };
        $box['items'][$id] = [
            'id' => $id, 'type' => 'task', 'taskEvent' => $event, 'taskId' => $taskId,
            'eventSource' => self::ROUTINE_TASK_NOTICE_SOURCE,
            'title' => $prefix.$title, 'body' => $message,
            'recipientIds' => [$assignee],
            'source' => $actor->name, 'sourceId' => '', 'details' => '', 'urgent' => $urgent,
            'createdAt' => (string) ($task['updatedAt'] ?? now()->toIso8601String()),
        ];

        R19Store::put($key, $box, $box['_version']);
    }

    private static function followUpHandoff(array $task): ?array
    {
        if (TaskHandoff::isOpinion($task)) {
            $sender = $task['socialFlow']['opinionFrom']['name'] ?? $task['followUp']['opinionFrom']['name'] ?? 'موظف القسم';
            return ['للاطلاع وإبداء الرأي · ', 'وصلك طلب من '.$sender.'. يمكنك إعادة المهمة للمرسل أو إسنادها أو تحويلها.'];
        }
        $flow = $task['followUp'] ?? [];
        return match ($flow['stage'] ?? '') {
            'published' => ['تم النشر: ', 'مبلغ التمويل: '.$flow['spentAmount'].' '.$flow['currency'].'. أكّد الإنهاء لإغلاق المهمة.'],
            'returned' => !empty($flow['publishingRevision']) && ($flow['productionDepartment'] ?? '') === SocialSubtaskFlow::PUBLISHING
                ? ['إرجاع من النشر: ', 'سبب الإرجاع: '.$flow['note']]
                : ['مهمة معادة للمتابعة: ', 'راجع سبب الإرجاع وأكمل المطلوب أو حوّل المهمة إلى القسم المناسب.'],
            'changes' => ['مطلوب تعديل: ', 'راجع ملاحظات التعديل ثم أعد تسليم العمل.'],
            'final' => ['مطلوب الاعتماد النهائي والتسليم: ', 'تمت الموافقة على العمل. اعتمده وسلّمه إلى المرسل.'],
            'delivered' => ['تم تسليم العمل إليك: ', 'وصلك العمل من القسم المنفّذ. يمكنك متابعته أو طلب تعديل.'],
            'routed' => !empty($flow['repeat']) ? ['مهمة معادة للمتابعة: ', 'عادت المهمة إليك. راجع آخر الملاحظات.'] : null,
            default => null,
        };
    }

    private static function productionHandoff(?array $previous, array $task): ?array
    {
        $flow = $task['socialFlow'] ?? [];
        $stage = $flow['stage'] ?? '';
        if (in_array($stage, ['key_account','production_assignment','distribution'], true) && !empty($flow['returnedForInfo'])) {
            return ['مهمة معادة للمتابعة: ', 'سبب الإرجاع: '.$flow['handoffNote']];
        }
        if (in_array($stage, ['production_assignment','distribution'], true) && !empty($flow['senderDepartment'])) {
            return ['مهمة بانتظار التوزيع: ', 'حُوّلت من قسم '.$flow['senderDepartment'].' لتوزيعها على قسمك.'];
        }
        if (($previous['socialFlow']['stage'] ?? '') === 'publishing') {
            if ($stage === 'published') {
                return ['تم النشر: ', 'مبلغ التمويل: '.$flow['spentAmount'].' '.$flow['currency'].'. أكّد الإنهاء لإغلاق المهمة.'];
            }
            if ($stage === 'key_account') return ['إرجاع من النشر: ', 'سبب الإرجاع: '.$flow['handoffNote']];
        }
        if ($stage === 'production' && !empty($flow['handoffFrom']['name'])) {
            return ['مهمة جديدة للتنفيذ: ', 'المرسل: '.$flow['handoffFrom']['name'].' — '.$flow['handoffFrom']['department'].'. راجع تفاصيل المهمة وملاحظاتها.'];
        }
        if ($stage === 'production' && !empty($flow['revisionNote'])) {
            return ['مطلوب تعديل: ', 'راجع ملاحظات التعديل ثم أعد تسليم العمل.'];
        }
        if ($stage === 'production' && !empty($flow['producerId']) && $flow['producerId'] === self::assignee($task)) {
            return ['مهمة جديدة للتنفيذ: ', 'بعد التنفيذ سلّم العمل لموظف التسويق الذي طلبه أو اطلب رأي مدير قسمك.'];
        }
        return match ($stage) {
            'production_assignment' => ['مهمة بانتظار التوزيع: ', 'اختر موظفاً من قسمك لتنفيذ طلب التسويق.'],
            'production_review' => ['مطلوب إبداء رأيك: ', 'راجع العمل وأرسله لموظف التسويق الذي طلبه أو أعده للمنفّذ للتعديل.'],
            'production_approval' => ['مهمة بانتظار التسليم النهائي: ', 'وافق موظف التسويق على العمل. اعتمده وسلّمه للتسويق أو أعده للمنفّذ للتعديل.'],
            'key_account' => ($previous['socialFlow']['stage'] ?? '') === 'production_approval'
                ? ['تم التسليم للتسويق: ', 'سلّمك مدير القسم المنفّذ العمل. يمكنك إرساله للنشر مباشرة أو طلب رأي مديرك.']
                : (in_array($previous['socialFlow']['stage'] ?? '', ['production','production_review'], true)
                    && !empty($flow['deliveredProduction'])
                    ? ['تم التسليم للتسويق: ', 'وصلك العمل من القسم المنفّذ. يمكنك متابعته أو طلب تعديل.'] : null),
            default => null,
        };
    }

    private static function assignee(array $task): string
    {
        return (string) (array_key_exists('assigneeId', $task) ? $task['assigneeId'] : ($task['employeeId'] ?? ''));
    }

    private static function isUrgentTask(array $task): bool
    {
        return (bool) ($task['isUrgent'] ?? $task['urgent'] ?? (($task['priority'] ?? '') === 'urgent'));
    }

    private static function routineTaskVisible(array $task): bool
    {
        return empty($task['deletedAt']) && empty($task['sharedTeamContainer']) && empty($task['sharedDistributionRoot'])
            && ($task['sharedNodeType'] ?? '') !== 'team'
            && !in_array($task['status'] ?? '', ['cancelled', 'canceled', 'deleted', 'shared_container'], true);
    }

    private static function canSeeRoutineTask(User $user, array $task): bool
    {
        return self::routineTaskVisible($task) && self::inTaskInbox($user, $task)
            && RecordAccess::readable($user, 'tasks', $task, 'details');
    }

    private static function inTaskInbox(User $user, array $task): bool
    {
        return RecordAccess::taskOwn($user, $task)
            || (isset($task['socialFlow']) && SocialSubtaskFlow::inQueue($user, $task));
    }

    private static function materialTaskChange(array $previous, array $task): bool
    {
        foreach (['title', 'description', 'notes', 'dueDate', 'customer', 'customerId', 'department', 'status',
            'serviceCode', 'serviceDescription'] as $field) {
            if (($previous[$field] ?? '') !== ($task[$field] ?? '')) {
                return true;
            }
        }

        return ($task['employeeState'] ?? '') === 'finished' && ($previous['employeeState'] ?? '') !== 'finished';
    }

    private static function removeRoutineNotices(string $assignee, string $taskId): void
    {
        $accountId = User::where('employee_id', $assignee)->value('id');
        if (!$accountId) {
            return;
        }
        $key = self::keyForAccount((string) $accountId);
        $box = R19Store::get($key);
        if (empty($box['items'])) {
            return;
        }
        $items = array_filter($box['items'], fn ($notice) =>
            ($notice['taskId'] ?? '') !== $taskId
            || ($notice['eventSource'] ?? '') !== self::ROUTINE_TASK_NOTICE_SOURCE);
        if (count($items) !== count($box['items'])) {
            R19Store::put($key, ['items' => $items], $box['_version']);
        }
    }


    private static function owner(User $user): string
    {
        return (string) ($user->employee_id ?: $user->id);
    }

    private static function iso(mixed $value, mixed $fallback): string
    {
        $epoch = TaskExecutionClock::epoch($value);
        return $epoch !== null ? \Illuminate\Support\Carbon::createFromTimestampMs($epoch)->toIso8601String()
            : ($fallback instanceof \DateTimeInterface ? $fallback->format(DATE_ATOM) : (string) $fallback);
    }

    private static function id(string $source): string
    {
        return 'N19-'.hash('sha256', $source);
    }

    private static function addressed(User $user, array $document): bool
    {
        $keys = array_filter([(string) $user->id, (string) $user->employee_id]);
        if (array_key_exists('recipientIds', $document) && is_array($document['recipientIds'])) {
            return (bool) array_intersect($keys, array_map('strval', $document['recipientIds']));
        }
        if (is_array($document['recipientSnapshots'] ?? null)) {
            foreach ($document['recipientSnapshots'] as $person) {
                if (is_array($person) && in_array((string) ($person['employeeId'] ?? $person['id'] ?? ''), $keys, true)) return true;
            }
            return false;
        }
        return match ($document['targetType'] ?? 'all') {
            'employee' => in_array((string) ($document['targetValue'] ?? ''), $keys, true),
            'department' => $user->department !== '' && $user->department === ($document['targetValue'] ?? ''),
            'all', '' => true,
            default => false,
        };
    }

    private static function canSeeTask(User $user, array $document): bool
    {
        return empty($document['deletedAt']) && (RecordAccess::taskOwn($user, $document)
            || (isset($document['socialFlow']) && SocialSubtaskFlow::inQueue($user, $document)))
            && RecordAccess::readable($user, 'tasks', $document, 'details');
    }
    private static function canReviewTask(User $user, array $task, array $managed): bool
    {
        if (PurchaseExecutiveReview::isRouted($task)) {
            return PurchaseExecutiveReview::isPending($task) && PurchaseExecutiveReview::isReviewer($user);
        }
        $module = RecordAccess::module('tasks', $task);
        return empty($task['deletedAt']) && ($task['status'] ?? '') === 'in_progress'
            && ($task['employeeState'] ?? '') === 'submitted'
            && in_array($task['department'] ?? '', $managed, true)
            && $user->allowsWork($module, 'view') && $user->allowsWork($module, 'approve')
            && RecordAccess::readable($user, 'tasks', $task, 'details');
    }

    private static function managedDepartments(User $user): array
    {
        if (!$user->active || !$user->employee_id) return [];
        return array_keys(array_filter(DepartmentManagers::workEffective(),
            fn ($id, $department) => $id === (string)$user->employee_id && $user->managesWork($department), ARRAY_FILTER_USE_BOTH));
    }

    private static function canDistributePackages(User $user, ?array $managed = null): bool
    {
        return in_array(SocialSubtaskFlow::MARKETING, $managed ?? self::managedDepartments($user), true)
            && $user->employee && BusinessRules::taskEmployeeEligible($user->employee, SocialSubtaskFlow::MARKETING)
            && CustomerPackages::permissions($user)['link'];
    }

    // Unassigned rows are department-wide. Older direct assignments are resolved per viewer.
    private static function waitingDepartment(?array $task): ?string
    {
        if (!$task || ($task['status'] ?? '') !== 'in_progress' || !self::routineTaskVisible($task)
            || self::assignee($task) !== '' || filled($task['assignee'] ?? null)
            || in_array($task['employeeState'] ?? '', ['submitted', 'finished'], true)
            || PersonalTask::matches($task)
            || (isset($task['socialFlow']) && ($task['socialFlow']['stage'] ?? '') !== 'production')) return null;

        $department = $task['department'] ?? '';
        // These are not standalone assignment boards in PRODUCTIVE_DEPARTMENTS.
        return in_array($department, BusinessRules::departments(), true)
            && !in_array($department, ['المهمات', 'الخدمات الإدارية'], true) ? $department : null;
    }

    private static function distributionDepartments(User $user, array $managed): array
    {
        return array_values(array_filter($managed, fn (string $department) =>
            ManagerTaskDistribution::canDistribute($user, $department)));
    }

    private static function distributionNotice(User $user, array $task, ?array $existing = null): array
    {
        $department = $task['department'];
        $recipient = self::owner($user);
        $title = ($task['title'] ?? '') ?: ($task['service'] ?? 'مهمة');
        // Keep the entry version and time for the whole wait, even across edits.
        $id = $existing['id'] ?? self::id('task:'.$task['id'].':'.$recipient.':distribution:'.$department.':'.($task['_version'] ?? 0));
        return [
            'id' => $id, 'type' => 'task', 'taskEvent' => 'distribution', 'taskId' => (string) $task['id'],
            'recipientIds' => [$recipient], 'source' => $department, 'sourceId' => '', 'details' => '',
            'title' => 'مهمة بانتظار التوزيع: '.$title,
            'body' => 'القسم: '.$department.' · افتح توزيع المهام لاختيار المنفّذ.',
            'urgent' => self::isUrgentTask($task),
            'createdAt' => $existing['createdAt'] ?? self::iso($task['updatedAt'] ?? $task['createdAt'] ?? null, now()),
        ];
    }

    // Update the manager's inbox revision inside the task transaction so the
    // normal notification polling loop sees both arrivals and departures.
    private static function syncDistribution(string $id, ?string $from, ?string $to, ?array $task): void
    {
        $managers = DepartmentManagers::workEffective();
        $ids = array_filter([$managers[$from] ?? null, $managers[$to] ?? null]);
        if (!$ids) return;
        foreach (User::whereIn('employee_id', $ids)->where('active', true)->get() as $user) {
            $key = self::key($user);
            $box = R19Store::get($key) ?? ['items' => [], '_version' => 0];
            $items = array_filter($box['items'], fn ($notice) =>
                ($notice['taskEvent'] ?? '') !== 'distribution' || ($notice['taskId'] ?? '') !== $id);
            if ($to && ($managers[$to] ?? null) === (string) $user->employee_id
                && Setting::readOnlySnapshot(fn () => $user->managesWork($to) && self::distributionDepartments($user, [$to]))) {
                $notice = self::distributionNotice($user, $task);
                $items[$notice['id']] = $notice;
            }
            if ($items !== $box['items']) R19Store::put($key, ['items' => $items], $box['_version']);
        }
    }

    private static function canSeeDeadlineReminder(User $user, array $task, ?array $managed = null): bool
    {
        if ($user->must_change || !self::routineTaskVisible($task)
            || !in_array($task['status'] ?? 'new', ['new', 'in_progress'], true)
            || ($task['employeeState'] ?? '') === 'finished') {
            return false;
        }

        $responsible = self::assignee($task) !== ''
            ? self::inTaskInbox($user, $task)
            : in_array($task['department'] ?? '', $managed ?? self::managedDepartments($user), true);

        return $responsible && RecordAccess::readable($user, 'tasks', $task, 'details');
    }

    private static function deadlineReminder(User $user, array $task, string $dueDate, string $remindAt): array
    {
        $taskId = (string) $task['id'];
        $id = self::id('task:'.$taskId.':'.self::owner($user).':deadline:'.$dueDate);
        $title = (string) (($task['title'] ?? '') ?: ($task['service'] ?? 'مهمة'));

        return [
            'id' => $id, 'type' => 'task', 'taskEvent' => 'deadline', 'taskId' => $taskId,
            'title' => 'تذكير بموعد التسليم: '.$title,
            'body' => 'موعد تسليم المهمة: '.$dueDate,
            'recipientIds' => [self::owner($user)],
            'source' => (string) ($task['department'] ?? ''), 'sourceId' => '',
            'details' => ['dueDate' => $dueDate], 'urgent' => false, 'createdAt' => $remindAt,
        ];
    }

    private static function reviewNoticeId(User $user, array $task): string
    {
        $cycle = $task['workTiming']['finishedAt'] ?? '';
        foreach (array_reverse($task['workChat'] ?? []) as $message) {
            if (str_starts_with((string)($message['id'] ?? ''), 'MR49/submit/')) {
                $cycle = $message['id'];
                break;
            }
        }
        return self::id('task:'.$task['id'].':'.self::owner($user).':approval:'.$cycle);
    }

    /** Recheck even replayed receipts, sharing one lookup across a read snapshot. */
    private static function quotationReviews(User $user): array
    {
        return Setting::memoizedRead('@r19-quotation-reviews:'.$user->id, fn () => self::loadQuotationReviews($user));
    }

    /** Project only current reviews. No prices, notes or client details enter the inbox. */
    private static function loadQuotationReviews(User $user): array
    {
        if ($user->must_change || !$user->allows('sales', 'view')
            || (!$user->allows('sales', 'details') && !SalesCustomerScope::canWork($user, 'details'))) return [];

        $manager = SalesQuotationReview::manager($user);
        $account = (string) $user->id;
        $rows = Quotation::query()
            ->where(function ($query) use ($account, $manager) {
                $query->where('data->salesReview->submittedBy', $account)
                    ->whereIn('data->salesReview->state', ['approved', 'returned']);
                if ($manager) $query->orWhere('data->salesReview->state', 'pending');
            })
            ->where(fn ($query) => $query->whereIn('data->status', ['draft', 'sent'])->orWhereNull('data->status'))
            ->get(['id', 'customer_id', 'data->customerId as customer_ref', 'data->department as department',
                'data->number as quote_number', 'data->status as quote_status', 'data->salesReview->state as review_state',
                'data->salesReview->submittedBy as submitted_by', 'data->salesReview->revision as review_revision',
                'data->salesReview->at as reviewed_at']);
        $titles = ['pending' => 'عرض سعر بانتظار اعتمادك', 'approved' => 'اعتمد مدير المبيعات عرض السعر',
            'returned' => 'أعاد مدير المبيعات عرض السعر للتعديل'];
        $result = [];
        foreach ($rows as $row) {
            $state = $row->review_state;
            if (!isset($titles[$state]) || ($state === 'pending' ? !$manager : $row->submitted_by !== $account)) continue;
            if ($state === 'approved' && $row->quote_status === 'sent') continue;
            if (!RecordAccess::readable($user, 'quotations', [
                'id' => $row->id, 'customerId' => $row->customer_id ?: $row->customer_ref, 'department' => $row->department,
            ], 'details')) continue;
            $number = preg_match('/^S[0-9]{1,20}$/D', (string) $row->quote_number) ? $row->quote_number : '';
            // An edit during review keeps the receipt. A new submission has its own revision.
            $id = self::id(implode(':', [self::QUOTE_REVIEW, $account, $row->id, $state, $row->review_revision]));
            $result[$id] = [
                'id' => $id, 'type' => self::QUOTE_REVIEW, 'sourceId' => $row->id,
                'title' => $titles[$state].($number !== '' ? ' · '.$number : ''), 'body' => '',
                'source' => 'المبيعات', 'taskId' => '', 'recipientIds' => [$account], 'urgent' => false,
                'details' => ['state' => $state, 'number' => $number], 'createdAt' => $row->reviewed_at,
            ];
        }
        return $result;
    }

    private static function sourceRows(User $user, array $waiting): array
    {
        $result = self::quotationReviews($user);
        $recipient = self::owner($user);
        foreach (DepartmentManagers::workCoverage()['manual'] as $department => $grant) {
            if (!in_array((string)$user->id, [$grant['delegateUserId'], $grant['managerUserId']], true)) continue;
            $at = \Illuminate\Support\Carbon::parse($grant['endsAt'])->subMinutes(15);
            if (now()->lt($at)) continue;
            $id = self::id(self::WORK_ENDING.':'.$grant['id'].':'.$user->id);
            $result[$id] = [
                'id'=>$id, 'type'=>self::WORK_ENDING, 'sourceId'=>$grant['id'],
                'title'=>'اقترب انتهاء تفويض إدارة العمل في قسم '.$department,
                'body'=>'ينتهي تفويض '.$grant['delegateName'].' وتعود إدارة العمل إلى '.$grant['managerName']
                    .' الساعة '.$at->copy()->addMinutes(15)->setTimezone('Asia/Damascus')->format('H:i').'.',
                'source'=>'تفويض إدارة العمل', 'taskId'=>'', 'recipientIds'=>[$recipient],
                'urgent'=>false, 'details'=>'', 'createdAt'=>$at->toIso8601String(),
            ];
        }
        // A date-only deadline lasts through the selected day. Midnight at
        // its start is 24 hours before the next midnight in Damascus.
        $remindAt = now('Asia/Damascus')->startOfDay();
        $dueToday = $remindAt->toDateString();
        $remindAtIso = $remindAt->toIso8601String();
        if ($user->employee_id) foreach (TaskReadQuery::assignedInbox(Task::query(), $user)->get() as $task) {
            $d = $task->document();
            if (ManagerTaskDistribution::pending($user, $d)) {
                $existing = $waiting[$task->id] ?? null;
                $d['updatedAt'] ??= $d['createdAt'] ?? $task->updated_at;
                $notice = self::distributionNotice($user, $d, ($existing['source'] ?? '') === $d['department'] ? $existing : null);
                $result[$notice['id']] = $notice;
                continue;
            }
            if (($d['dueDate'] ?? '') === $dueToday && self::canSeeDeadlineReminder($user, $d)) {
                $notice = self::deadlineReminder($user, $d, $dueToday, $remindAtIso);
                $result[$notice['id']] = $notice;
            }
            if (!self::canSeeTask($user, $d) || !empty($d['sharedTeamContainer']) || ($d['sharedNodeType'] ?? '') === 'team') continue;
            // Existing delivered notices stay available after closure. Do not
            // manufacture an upgrade backlog for old completed work.
            if (in_array(strtolower((string) ($d['status'] ?? '')), ['completed','cancelled','canceled','deleted','done','archived','archived_invoiced','archived_no_invoice','invoiced','awaiting_invoice','no_invoice'], true)) continue;
            $title = (string) (($d['title'] ?? '') ?: ($d['service'] ?? 'مهمة'));
            $urgent = self::isUrgentTask($d);
            $base = ['type' => 'task', 'taskId' => (string) $task->id, 'recipientIds' => [$recipient],
                'source' => (string) ($d['department'] ?? 'مدير القسم'), 'sourceId' => '',
                'details' => '', 'urgent' => $urgent];
            // Role handoffs can occur without a task edit or a new transaction notice.
            // Reuse the normal assignment key so polling cannot duplicate the alert.
            if ((string) $task->employee_id !== $recipient && ($d['assigneeId'] ?? '') === $recipient
                && self::canSeeRoutineTask($user, $d)) {
                $id = self::id('task:'.$task->id.':'.$user->id.':assignment:'.(int) $task->version);
                [$prefix, $message] = self::followUpHandoff($d) ?? self::productionHandoff(null, $d)
                    ?? (($d['socialFlow']['stage'] ?? '') === 'distribution'
                        ? ['مهمة بانتظار التوزيع: ', 'اختر موظفاً أو أكثر من قسم التسويق لاستلام المهمة.']
                        : ['مهمة بانتظار اعتماد النشر: ', 'راجع المهمة واختر مسؤول النشر عند الاعتماد.']);
                $result[$id] = $base + ['id'=>$id, 'taskEvent'=>'assignment',
                    'eventSource'=>self::ROUTINE_TASK_NOTICE_SOURCE, 'title'=>$prefix.$title, 'body'=>$message,
                    'createdAt'=>self::iso($d['updatedAt'] ?? null, $task->created_at)];
                continue;
            }
            // R21 attention policy: routine task assignment belongs in the task inbox, not
            // the alert center. An alert is created only for a real attention event:
            // urgency (at creation or when enabled later) or a revision return below.
            if ($urgent) {
                $urgentAt = $d['urgentUpdatedAt'] ?? $d['assignedAt'] ?? $d['createdAt'] ?? null;
                $urgentKey = (string) ($d['urgentUpdatedAt'] ?? $d['assignedAt'] ?? $d['createdAt'] ?? 'urgent');
                $id = self::id('task:'.$task->id.':'.$recipient.':urgent:'.$urgentKey);
                $changedLater = !empty($d['urgentUpdatedAt']) && !empty($d['createdAt'])
                    && TaskExecutionClock::epoch($d['urgentUpdatedAt']) !== TaskExecutionClock::epoch($d['createdAt']);
                $result[$id] = $base + ['id' => $id, 'taskEvent' => 'urgent', 'title' => 'مهمة مستعجلة: '.$title,
                    'body' => ($changedLater ? 'تم تحديد المهمة كمستعجلة' : 'وصلتك مهمة مستعجلة').' · '.($d['customer'] ?? ''),
                    'createdAt' => self::iso($urgentAt, $task->created_at)];
            }
            // Prior revision requests belonged to the worker, not the manager.
            if (TaskHandoff::isOpinion($d)) continue;
            $hasReturn = false;
            foreach (is_array($d['workChat'] ?? null) ? $d['workChat'] : [] as $index => $message) {
                if (!is_array($message)) continue;
                $messageId = (string) ($message['id'] ?? '');
                $text = (string) ($message['text'] ?? '');
                if (!str_starts_with($messageId, 'MR49/return/') && !(($message['system'] ?? false) && preg_match('/أعيدت المهمة للتعديل|أُعيدت المهمة للتعديل/u', $text))) continue;
                $hasReturn = true;
                // Opinion handoffs already carry an assignment notice for this cycle.
                if (str_starts_with($messageId, 'MR49/return/opinion-')) continue;
                $id = self::id('task:'.$task->id.':'.$recipient.':return:'.($messageId ?: hash('sha256', json_encode([$index, $message]))));
                $result[$id] = $base + ['id' => $id, 'taskEvent' => 'revision', 'title' => 'مطلوب تعديل: '.$title,
                    'body' => $text ?: 'راجع ملاحظات المدير ثم أكد استلام دورة التعديل.',
                    'createdAt' => self::iso($message['time'] ?? null, $task->created_at)];
            }
            if (!$hasReturn && !empty($d['returnedForRevision'])) {
                $id = self::id('task:'.$task->id.':'.$recipient.':legacy-return:'.($d['workTiming']['finishedAt'] ?? ''));
                $result[$id] = $base + ['id' => $id, 'taskEvent' => 'revision', 'title' => 'مطلوب تعديل: '.$title,
                    'body' => 'أعيدت المهمة للتعديل. راجع ملاحظات المدير قبل الاستلام.',
                    'createdAt' => self::iso($d['updatedAt'] ?? null, $task->created_at)];
            }
        }
        $managed = self::managedDepartments($user);
        foreach (CustomerPackages::pendingReductionReviews($user) as $package) {
            $request = $package['latestReduction'];
            $id = self::id(self::PACKAGE_REDUCTION.':'.$user->id.':'.$request['id']);
            $kind = ['reel' => 'ريلز', 'post' => 'منشورات', 'story' => 'ستوري'][$request['kind']];
            $result[$id] = [
                'id' => $id, 'type' => self::PACKAGE_REDUCTION, 'recipientIds' => [$recipient],
                'source' => $request['requestedBy'], 'sourceId' => $package['id'], 'taskId' => '',
                'title' => 'طلب تخفيض محتوى الباقة: '.$package['name'],
                'body' => $kind.' من '.$request['from'].' إلى '.$request['target'].' · '.$request['reason'],
                'details' => ['number' => $package['number'], 'requestId' => $request['id']],
                'urgent' => false, 'createdAt' => $request['requestedAt'],
            ];
        }
        if (self::canDistributePackages($user, $managed)) {
            // Use the batched progress projection. Once created, each deliverable
            // has its own assignment notice, even if execution is still pending.
            foreach (CustomerPackages::index($user)['items'] as $package) {
                $remaining = 0;
                foreach ($package['targets'] as $type => $target) {
                    $remaining += max(0, $target - $package['counts'][$type]['created']);
                }
                if (!$remaining) continue;
                $id = self::id(self::PACKAGE_DISTRIBUTION.':'.$user->id.':'.$package['id']);
                $result[$id] = [
                    'id' => $id, 'type' => self::PACKAGE_DISTRIBUTION, 'recipientIds' => [$recipient],
                    'source' => SocialSubtaskFlow::MARKETING, 'sourceId' => $package['id'], 'taskId' => '',
                    'title' => 'باقة بانتظار التوزيع: '.$package['name'],
                    'body' => 'عدد المهام المتبقية للإنشاء: '.$remaining,
                    'details' => ['number' => $package['number'], 'name' => $package['name'], 'pendingCount' => $remaining],
                    'urgent' => false, 'createdAt' => $package['createdAt'],
                ];
            }
        }
        if ($managed) {
            // Reconcile existing work and changes in manager/leave coverage even
            // when no task write has occurred since the last inbox refresh.
            $boards = self::distributionDepartments($user, $managed);
            $former = array_column(array_intersect_key(DepartmentManagers::workCoverage()['manual'], array_flip($boards)), 'managerId');
            $unassigned = Task::whereIn(\Illuminate\Support\Facades\DB::raw(SocialDepartments::taskColumn()), $managed)
                ->where(fn ($slots) => $slots->whereNull('employee_id')->orWhereIn('employee_id', $former))
                ->whereIn('status', ['new', 'in_progress'])
                ->where(fn ($query) => $query->where('data->dueDate', $dueToday)
                    ->orWhere(fn ($queue) => $queue->where('status', 'in_progress')->whereIn(\Illuminate\Support\Facades\DB::raw(SocialDepartments::taskColumn()), $boards)));
            foreach ($unassigned->get() as $task) {
                $d = $task->document();
                $slot = ManagerTaskDistribution::pending($user, $d) ? $d['department'] : self::waitingDepartment($d);
                if (in_array($slot, $boards, true)) {
                    $existing = $waiting[$task->id] ?? null;
                    $d['updatedAt'] ??= $d['createdAt'] ?? $task->updated_at;
                    $notice = self::distributionNotice($user, $d, ($existing['source'] ?? '') === $d['department'] ? $existing : null);
                    $result[$notice['id']] = $notice;
                }
                if (($d['dueDate'] ?? '') !== $dueToday || self::assignee($d) !== ''
                    || !self::canSeeDeadlineReminder($user, $d, $managed)) continue;
                $notice = self::deadlineReminder($user, $d, $dueToday, $remindAtIso);
                $result[$notice['id']] = $notice;
            }
        }
        $executiveReview = PurchaseExecutiveReview::isReviewer($user);
        $reviewTasks = Task::where('status', 'in_progress')->where('data->employeeState', 'submitted')
            ->where(function ($query) use ($managed, $executiveReview) {
                $query->whereIn(\Illuminate\Support\Facades\DB::raw(SocialDepartments::taskColumn()), $managed);
                if ($executiveReview) $query->orWhere(fn ($pending) =>
                    $pending->where('department', PurchaseExecutiveReview::DEPARTMENT)
                        ->where('data->assigneeId', PurchaseExecutiveReview::ASSIGNEE_ID));
            });
        if ($managed || $executiveReview) foreach ($reviewTasks->get() as $task) {
            $d = $task->document();
            if (!self::canReviewTask($user, $d, $managed)) continue;
            $id = self::reviewNoticeId($user, $d);
            $result[$id] = ['id'=>$id, 'type'=>'task', 'taskEvent'=>'approval', 'taskId'=>(string)$task->id,
                'recipientIds'=>[$recipient], 'source'=>$d['department'], 'sourceId'=>'', 'details'=>'',
                'urgent'=>false, 'title'=>'مهمة بانتظار اعتمادك: '.($d['title'] ?: 'مهمة'),
                'body'=>'أُرسلت المهمة للمراجعة. افتح تفاصيلها للاعتماد أو الإعادة للتعديل.',
                'createdAt'=>self::iso($d['workTiming']['finishedAt'] ?? $d['updatedAt'] ?? null, $task->created_at)];
        }
        foreach (Announcement::all() as $announcement) {
            $d = $announcement->document();
            if (!empty($d['deletedAt']) || ($d['active'] ?? true) === false || !self::addressed($user, $d)
                || !RecordAccess::readable($user, 'announcements', $d, 'details')) continue;
            $start = TaskExecutionClock::epoch($d['publishAt'] ?? $d['startAt'] ?? null);
            $end = TaskExecutionClock::epoch($d['expiresAt'] ?? $d['endAt'] ?? null);
            if ($start !== null && $start > now()->getTimestampMs() || $end !== null && $end <= now()->getTimestampMs()) continue;
            $id = self::id('announcement:'.$announcement->id);
            $result[$id] = ['id' => $id, 'type' => 'announcement', 'title' => (string) ($d['title'] ?? 'تعميم جديد'),
                'body' => (string) ($d['message'] ?? $d['body'] ?? ''), 'recipientIds' => [$recipient],
                'source' => (string) ($d['sourceDepartment'] ?? $d['createdBy'] ?? 'الموارد البشرية'),
                'sourceId' => (string) $announcement->id, 'taskId' => '',
                'details' => is_string($d['details'] ?? null) ? $d['details'] : '',
                'urgent' => (bool) ($d['isUrgent'] ?? $d['urgent'] ?? (($d['priority'] ?? '') === 'urgent')),
                'createdAt' => self::iso($d['publishAt'] ?? $d['createdAt'] ?? null, $announcement->created_at)];
            $readBy = is_array($d['readBy'] ?? null) ? $d['readBy'] : [];
            $receipt = $d['readAtBy'][$recipient] ?? null;
            if ($receipt || in_array($recipient, array_map('strval', $readBy), true)) {
                $result[$id]['readAt'] = self::iso($receipt, $announcement->updated_at);
            }
        }
        // R24 purchasing approvals are addressed to the exact configured account,
        // independently of whether the approver belongs to Administration.
        // Ordinary new requests never generate an employee task notification.
        foreach (SupportRequest::where('data->type','purchase')->get() as $purchase) {
            $p=$purchase->data['operation18']['r24']??[];
            if(!in_array($p['stage']??'',['quotation_pending','purchase_pending'],true))continue;
            if (R24PurchaseRules::expected($p)!==(string)$user->id)continue;
            $stage=$p['stage'];$number=(int)($p['position']??0)+1;
            $identity=(string)$purchase->id.':'.$stage.':'.$number.':'.count($p['history']??[]);
            $nid=self::id('r24:purchasing:approval:'.$identity);
            $d=$purchase->document();
            $result[$nid]=['id'=>$nid,'type'=>'r24-purchase-approval',
              'title'=>($stage==='quotation_pending'?'اعتماد طلب عرض سعر: ':'اعتماد الشراء: ').($d['title']??'طلب شراء'),
              'body'=>'طلب شراء ينتظر موافقتك في المرحلة '.$number.'، من نوع '.($p['policyName']??'المشتريات').'.',
              'recipientIds'=>[$recipient], 'source'=>'قسم المشتريات',
              'sourceId'=>(string)$purchase->id,'taskId'=>'',
              'details'=>['purchaseId'=>(string)$purchase->id,'stage'=>$stage],
              'urgent'=>false,
              'createdAt'=>self::iso($purchase->updated_at?->toIso8601String(),$purchase->created_at)];
        }
        foreach (R19HrWorkflow::noticesFor($user) as $notice) {
            $id = self::id('hr:'.($notice['id'] ?? ''));
            $requestId = (string) ($notice['requestId'] ?? $notice['details']['requestId'] ?? '');
            $result[$id] = ['id' => $id, 'type' => 'hr', 'title' => (string) ($notice['title'] ?? 'إشعار إداري'),
                'body' => (string) ($notice['body'] ?? ''), 'recipientIds' => [$recipient],
                'source' => (string) ($notice['source'] ?? 'الموارد البشرية'), 'sourceId' => '', 'taskId' => '',
                'details' => ['requestId' => $requestId], 'urgent' => false,
                'createdAt' => (string) ($notice['createdAt'] ?? '')];
        }
        // Administration records are delivered through the existing durable
        // receipt/archiving subsystem, not through a new browser-only inbox.
        foreach (R19Store::prefixed('_r24_admin_alert_') as $a) {
            if (!in_array($recipient,array_map('strval',$a['recipientIds']??[]),true)) {
                if((string)($a['sentBy']??'')===(string)$user->id && !empty($a['reply'])) {
                    $key=(string)($a['id']??'');$nid=self::id('r24:alert:reply:'.$key.':'.($a['replyAt']??''));
                    $result[$nid]=['id'=>$nid,'type'=>'r24-admin-reply','sourceId'=>$key,'taskId'=>'',
                        'title'=>'وصل رد على تنبيه إداري','body'=>(string)($a['reply']??''),
                        'source'=>(string)($a['employeeName']??'الموظف'),'recipientIds'=>[$recipient],
                        'urgent'=>false,'details'=>['alertId'=>$key],'createdAt'=>(string)($a['replyAt']??self::iso(null,now()))];
                }
                continue;
            }
            $nid=self::id('r24:alert:'.($a['id']??''));
            $result[$nid]=['id'=>$nid,'type'=>'r24-alert','sourceId'=>(string)($a['id']??''),'taskId'=>'',
                'title'=>'تنبيه إداري','body'=>(string)($a['message']??''),'source'=>(string)($a['sentByName']??'الإدارة'),
                'recipientIds'=>[$recipient],'urgent'=>false,'details'=>['alertId'=>(string)($a['id']??''),'replied'=>!empty($a['reply']),'replyText'=>(string)($a['reply']??'')],
                'createdAt'=>(string)($a['createdAt']??'')];
        }
        foreach (AdminDecision::all() as $decision) {
            $d=$decision->data??[];$key=(string)$decision->id;
            if(empty($d['notify']) || !in_array($recipient,array_map('strval',$d['recipientIds']??[]),true))continue;
            $isCancelled=($d['status']??'')==='cancelled';
            $revision=(int)($d['noticeRevision']??1);
            $event=$isCancelled?'cancel:'.($d['cancelNoticeAt']??''):('revision:'.$revision);
            $nid=self::id('r24:decision:'.$key.':'.$event);
            $result[$nid]=['id'=>$nid,'type'=>'r24-decision','sourceId'=>$key,'taskId'=>'',
                'title'=>($isCancelled?'إلغاء قرار إداري: ':($revision>1?'تعديل قرار إداري: ':'قرار إداري جديد: ')).($d['number']??$key),
                'body'=>($isCancelled?'تم إلغاء القرار. السبب: '.($d['cancelReason']??''):'الموضوع: '.($d['title']??'').'. تاريخ السريان: '.($d['effectiveDate']??$d['date']??'')),
                'source'=>(string)($d['owner']??'الإدارة'),'recipientIds'=>[$recipient],
                'urgent'=>false,'details'=>['decisionId'=>$key],
                'createdAt'=>$isCancelled?($d['cancelNoticeAt']??''):(($revision>1?$d['noticeChangedAt']??null:null)??($d['issuedAt']??$decision->created_at?->toIso8601String()??''))];
        }
        return $result;
    }

    /** Authorization is checked again for retained delivery snapshots. */
    private static function visible(User $user, array $notice, ?Collection $taskSnapshots = null, ?array $boards = null, ?bool $packageManager = null, ?array $requests = null): bool
    {
        if (!$user->active) return false;
        if (($notice['type'] ?? '') === 'operation') {
            if (!in_array((string)$user->id, $notice['recipientIds']??[],true)) return false;
            // A cancellation receipt contains only the reference and a fixed message.
            // The former worker no longer has access to the request or its files.
            if (!empty($notice['details']['released'])) return true;
            if (!empty($notice['details']['approval'])) {
                $pending = Setting::memoizedRead('@operation-approvals:'.$user->id, fn()=>
                    array_column(OperationsFinance::inbox($user),'id'));
                return in_array($notice['sourceId'],$pending,true);
            }
            $requests ??= OperationsRequests::getMany([$notice['sourceId']]);
            $request = $requests[$notice['sourceId']] ?? null;
            return $request && OperationsRequests::readable($user,$request);
        }
        if (($notice['type'] ?? '') === LongPrimaryReminder::TYPE) {
            return LongPrimaryReminder::visible($user, $notice);
        }
        if (($notice['type'] ?? '') === self::QUOTE_REVIEW) {
            return isset(self::quotationReviews($user)[$notice['id']]);
        }
        if (($notice['type'] ?? '') === self::WORK_ENDING) {
            foreach (DepartmentManagers::workCoverage()['manual'] as $grant) {
                if ($grant['id'] === $notice['sourceId']
                    && in_array((string)$user->id, [$grant['delegateUserId'], $grant['managerUserId']], true)) return true;
            }
            return false;
        }
        if (($notice['type'] ?? '') === self::PACKAGE_DISTRIBUTION) {
            return self::addressed($user, $notice) && ($packageManager ?? self::canDistributePackages($user));
        }
        if (($notice['type'] ?? '') === self::PACKAGE_REDUCTION) {
            if (!self::addressed($user, $notice) || !TaskPricing::canApprove($user)) return false;
            if (!SalesCustomerAssignments::restricted($user)) return true;
            $pending = Setting::memoizedRead('@package-review-ids:'.$user->id, fn () =>
                array_fill_keys(array_column(CustomerPackages::pendingReductionReviews($user), 'id'), true));
            return isset($pending[$notice['sourceId']]);
        }
        if (($notice['type'] ?? '') === self::CLIENT_APPROVAL_REMINDER) {
            return self::addressed($user, $notice) && KeyAccountTaskFlow::employee($user) !== null;
        }
        if (($notice['type'] ?? '') === 'task') {
            $taskId = (string) ($notice['taskId'] ?? '');
            $task = $taskSnapshots === null ? Task::find($taskId) : $taskSnapshots->get($taskId);
            if (($notice['taskEvent'] ?? '') === 'distribution') {
                $d = $task?->document();
                $department = $d && ManagerTaskDistribution::pending($user, $d) ? $d['department'] : self::waitingDepartment($d);
                return $department && $department === ($notice['source'] ?? '')
                    && in_array(self::owner($user), $notice['recipientIds'] ?? [], true)
                    && in_array($department, $boards ?? self::distributionDepartments($user, self::managedDepartments($user)), true);
            }
            if (($notice['taskEvent'] ?? '') === 'approval') {
                if (!$task) return false;
                $d = $task->document();
                return self::canReviewTask($user, $d, self::managedDepartments($user))
                    && ($notice['id'] ?? '') === self::reviewNoticeId($user, $d);
            }
            if (($notice['taskEvent'] ?? '') === 'deadline') {
                if (!$task) return false;
                $d = $task->document();
                return ($d['dueDate'] ?? '') === ($notice['details']['dueDate'] ?? null)
                    && in_array(self::owner($user), $notice['recipientIds'] ?? [], true)
                    && self::canSeeDeadlineReminder($user, $d);
            }
            if ($task && ManagerTaskDistribution::pending($user, $task->document())) return false;
            if (in_array($notice['taskEvent'] ?? '', ['assignment', 'update'], true)) {
                return ($notice['eventSource'] ?? '') === self::ROUTINE_TASK_NOTICE_SOURCE
                    && in_array(self::owner($user), $notice['recipientIds'] ?? [], true)
                    && $task && self::canSeeRoutineTask($user, $task->document());
            }
            if (!$task || !self::canSeeTask($user, $task->document())) return false;
            // Older routine snapshots without explicit event types remain hidden.
            $event = (string) ($notice['taskEvent'] ?? '');
            if (in_array($event, ['urgent', 'revision'], true)) return true;
            if (str_starts_with((string) ($notice['title'] ?? ''), 'مطلوب تعديل:')) return true;
            return !empty($notice['urgent']);
        }
        if (($notice['type'] ?? '') === 'administrative-circular') {
            return !empty($notice['readAt']) || self::circularActive($notice);
        }
        if (($notice['type'] ?? '') === 'announcement') {
            $row = Announcement::find((string) ($notice['sourceId'] ?? ''));
            $d = $row?->document();
            return $d && empty($d['deletedAt']) && ($d['active'] ?? true) !== false
                && self::addressed($user, $d) && RecordAccess::readable($user, 'announcements', $d, 'details');
        }
        if (($notice['type'] ?? '') === 'r24-alert') {
            $a=R19Store::get('_r24_admin_alert_'.(string)($notice['sourceId']??''));
            return $a && in_array(self::owner($user),array_map('strval',$a['recipientIds']??[]),true);
        }
        if (($notice['type'] ?? '') === 'r24-admin-reply') {
            $a=R19Store::get('_r24_admin_alert_'.(string)($notice['sourceId']??''));
            return $a && !empty($a['reply']) && (string)($a['sentBy']??'')===(string)$user->id;
        }
        if (($notice['type'] ?? '') === 'r24-decision') {
            $row=AdminDecision::find((string)($notice['sourceId']??''));$d=$row?->data??[];
            return !empty($d['notify']) && in_array(self::owner($user),array_map('strval',$d['recipientIds']??[]),true);
        }
        if (($notice['type'] ?? '') === 'r24-purchase-approval') {
            $row=SupportRequest::find((string)($notice['sourceId']??''));
            $d=$row?->data??[];$stage=$d['operation18']['r24']??[];
            return ($d['type']??'')==='purchase' &&
                R24PurchaseRules::expected($stage)===(string)$user->id &&
                ($notice['details']['stage']??'')===($stage['stage']??'');
        }
        if (($notice['type'] ?? '') === 'hr') {
            return R19HrWorkflow::canReadDisciplinary($user, (string) ($notice['details']['requestId'] ?? ''));
        }
        return false;
    }

    private static function merged(User $user, array $before): array
    {
        $items = is_array($before['items'] ?? null) ? $before['items'] : [];
        $waiting = [];
        $urgentHandoffs = [];
        foreach ($items as $id => $notice) {
            if (($notice['taskEvent'] ?? '') === 'assignment' && !empty($notice['urgent'])
                && ($notice['eventSource'] ?? '') === self::ROUTINE_TASK_NOTICE_SOURCE) {
                $urgentHandoffs[$notice['taskId']] = TaskExecutionClock::epoch($notice['createdAt']);
            }
            if (in_array($notice['type'] ?? '', [self::PACKAGE_DISTRIBUTION, self::PACKAGE_REDUCTION, self::WORK_ENDING, self::QUOTE_REVIEW], true)) {
                unset($items[$id]);
                continue;
            }
            if (($notice['taskEvent'] ?? '') !== 'distribution') continue;
            unset($items[$id]);
            if (in_array(self::owner($user), $notice['recipientIds'] ?? [], true)) $waiting[$notice['taskId']] = $notice;
        }
        $longPrimary = Setting::readOnlySnapshot(fn () => LongPrimaryReminder::due($user, $items));
        foreach (self::sourceRows($user, $waiting) + $longPrimary as $id => $notice) {
            // An urgent handoff already includes the action. A later priority change is a new event.
            if (($notice['taskEvent'] ?? '') === 'urgent' && isset($urgentHandoffs[$notice['taskId']])
                && TaskExecutionClock::epoch($notice['createdAt']) <= $urgentHandoffs[$notice['taskId']]) {
                unset($items[$id]);
                continue;
            }
            $existing = $before['items'][$id] ?? [];
            // Keep the explicit receipt on text changes and future refreshes.
            $items[$id] = array_merge($existing, $notice);
            if (!empty($existing['readAt'])) $items[$id]['readAt'] = $existing['readAt'];
        }
        return ['items' => self::withClientApprovalReminder($user, $items)];
    }

    private static function withClientApprovalReminder(User $user, array $items): array
    {
        $previous = null;
        foreach ($items as $id => $notice) {
            if (($notice['type'] ?? '') !== self::CLIENT_APPROVAL_REMINDER) continue;
            unset($items[$id]);
            if ($previous === null || ($notice['createdAt'] ?? '') > $previous['createdAt']) $previous = $notice;
        }

        $pending = KeyAccountTaskFlow::pending($user);
        $now = now();
        $hour = 3600000;
        if (!$pending['count'] || $now->getTimestampMs() - $pending['oldest'] < $hour) return $items;

        $previousAt = TaskExecutionClock::epoch($previous['createdAt'] ?? null);
        $notice = $previousAt !== null && $now->getTimestampMs() - $previousAt < $hour ? $previous : [
            'id' => self::id(self::CLIENT_APPROVAL_REMINDER.':'.$user->id.':'.$now->getTimestamp()),
            'type' => self::CLIENT_APPROVAL_REMINDER,
            'title' => 'مهام بانتظار موافقة العميل',
            'recipientIds' => [(string) $user->id],
            'source' => 'متابعة موافقات العملاء', 'sourceId' => '', 'taskId' => '',
            'createdAt' => $now->toIso8601String(),
        ];
        $notice['details'] = ['pendingCount' => $pending['count']];
        $notice['body'] = 'عدد المهام بانتظار موافقة العميل '.$pending['count'].'.';
        $items[$notice['id']] = $notice;
        return $items;
    }

    /** Share the same authorization checks and bulk task lookup for reads and receipts. */
    private static function visibleItems(User $user, array $items): array
    {
        $items = array_filter($items, 'is_array');
        $taskIds = array_filter(array_unique(array_column(array_filter($items,
            fn (array $notice) => in_array($notice['type'] ?? '', ['task', LongPrimaryReminder::TYPE], true)), 'taskId')), fn ($id) => (string) $id !== '');
        $taskSnapshots = collect();
        foreach (array_chunk($taskIds, 400) as $batch) {
            $taskSnapshots = $taskSnapshots->union(Task::whereIn('id', $batch)->get()->keyBy('id'));
        }
        $boards = in_array('distribution', array_column($items, 'taskEvent'), true)
            ? self::distributionDepartments($user, self::managedDepartments($user)) : [];
        $packageManager = in_array(self::PACKAGE_DISTRIBUTION, array_column($items, 'type'), true)
            && self::canDistributePackages($user);
        $operationIds = array_column(array_filter($items,fn($n)=>($n['type']??'')==='operation'
            && empty($n['details']['approval'])), 'sourceId');
        $requests = OperationsRequests::getMany($operationIds);
        $stored = array_filter($items, fn (array $notice) => self::visible($user,$notice,$taskSnapshots,$boards,$packageManager,$requests));
        return [$stored, $taskSnapshots];
    }

    private static function project(User $user, array $box): array
    {
        [$stored, $taskSnapshots] = Setting::readOnlySnapshot(fn () => self::visibleItems($user, $box['items'] ?? []));
        $items = array_values($stored + self::activeCirculars($user));
        $unnamed = [];
        foreach ($items as $index => &$item) {
            if ($item['type'] === LongPrimaryReminder::TYPE) {
                $item = LongPrimaryReminder::project($user, $item, $taskSnapshots->get($item['taskId']));
            }
            if ($item['type'] === 'task' && ($task = $taskSnapshots->get($item['taskId']))) {
                $data = $task->data;
                $item['customerId'] = (string) ($task->customer_id ?: ($data['customerId'] ?? ''));
                $item['customer'] = trim((string) ($data['customer'] ?? ''));
                $item['taskNumber'] = (string) (($data['taskNo'] ?? '') ?: (($data['number'] ?? '') ?: $task->id));
                if ($item['customer'] === '' && $item['customerId'] !== '') $unnamed[$index] = $item['customerId'];
            }
            if ($item['type'] === 'administrative-circular') {
                $item['recipientIds'] = [self::owner($user)];
                $item += ['displaySeconds' => null, 'repeatOnRefresh' => false];
            }
        }
        unset($item);
        $customerNames = [];
        foreach (array_chunk(array_values(array_unique($unnamed)), 400) as $batch) {
            foreach (Customer::whereKey($batch)->get(['id', 'data']) as $customer) {
                $customerNames[$customer->id] = trim((string) ($customer->data['name'] ?? ''));
            }
        }
        foreach ($unnamed as $index => $customerId) $items[$index]['customer'] = $customerNames[$customerId] ?? '';
        usort($items, fn($a, $b) => strcmp($b['createdAt'] ?? '', $a['createdAt'] ?? '') ?: strcmp($b['id'], $a['id']));
        return ['items' => $items, '_version' => $box['_version'] ?? 0,
            'unread' => count(array_filter($items, fn($item) => empty($item['readAt']))),
            'serverTime' => now()->toIso8601String()];
    }

    public static function inbox(User $user): array
    {
        abort_unless($user->active, 403);
        $key = self::key($user);
        // Avoid a write or revision bump on the normal polling path.
        $before = R19Store::get($key) ?? ['items' => [], '_version' => 0];
        $next = self::merged($user, $before);
        if (R19Store::hash($next['items']) === R19Store::hash($before['items'])) return self::project($user, $before);
        $box = DB::transaction(function () use ($user, $key) {
            abort_unless(DB::table('app_locks')->where('id', 'business')->increment('revision') === 1, 503);
            $old = R19Store::get($key) ?? ['items' => [], '_version' => 0];
            $value = self::merged($user, $old);
            return R19Store::hash($value['items']) === R19Store::hash($old['items']) ? $old
                : R19Store::put($key, $value, $old['_version']);
        }, 3);
        return self::project($user, $box);
    }

    /** Called under the business lock. New arrivals outside the displayed snapshot stay unread. */
    private static function saveReceipts(User $user, array $ids, string $tx, bool $single): int
    {
        $key = self::key($user);
        $old = R19Store::get($key) ?? ['items' => [], '_version' => 0];
        $next = Setting::readOnlySnapshot(fn () => self::merged($user, $old));
        $requested = array_fill_keys($ids, true);
        $selected = array_intersect_key($next['items'], $requested);
        if (count($selected) < count($requested)) {
            $selected += array_intersect_key(self::activeCirculars($user), $requested);
        }
        [$visible] = Setting::readOnlySnapshot(fn () => self::visibleItems($user, $selected));
        abort_if($single && !$visible, 404, 'الإشعار غير متاح لهذا الحساب.');

        $at = now()->toIso8601String();
        $changes = [];
        $count = 0;
        foreach ($visible as $id => $notice) {
            if (!empty($notice['readAt'])) continue;
            $notice['readAt'] = $at;
            $next['items'][$id] = $notice;
            $count++;
            if (($notice['type'] ?? '') === 'announcement' && $user->employee_id) {
                $source = Announcement::findOrFail($notice['sourceId']);
                $d = $source->document();
                $owner = self::owner($user);
                $readBy = array_values(array_unique(array_merge(is_array($d['readBy'] ?? null) ? $d['readBy'] : [], [$owner])));
                $readAt = is_array($d['readAtBy'] ?? null) ? $d['readAtBy'] : [];
                $readAt[$owner] = $readAt[$owner] ?? $at;
                $changes[] = Records::change($user, ['resource' => 'announcements', 'action' => 'update', 'id' => $source->id,
                    'version' => $source->version, 'data' => ['readBy' => $readBy, 'readAtBy' => $readAt]], $tx);
            }
            Audit::record($user, 'dashboard', 'r19-notifications', $id, 'acknowledge', null,
                ['id' => $id, 'readAt' => $at, 'accountId' => $user->id], $tx);
        }
        if ($changes) BusinessRules::afterTransaction($user, $changes, $tx);
        // Reconcile receipts recorded in another view even if there was nothing left to mark.
        if ($count || R19Store::hash($next['items']) !== R19Store::hash($old['items'])) {
            R19Store::put($key, $next, $old['_version']);
        }
        return $count;
    }

    public static function acknowledgeAll(User $user, array $input): array
    {
        $data = Validator::make($input, [
            'requestId' => 'required|string|min:8|max:128',
            'ids' => 'required|array|list|min:1|max:2000',
            'ids.*' => ['required', 'string', 'regex:/^N19-[a-f0-9]{64}$/D'],
        ])->validate();
        R19Store::commit($user, 'notifications.ack-all', $data, fn ($tx) => [
            'count' => self::saveReceipts($user, $data['ids'], $tx, single: false),
        ]);
        $box = R19Store::get(self::key($user)) ?? ['items' => []];
        return ['inbox' => self::project($user, $box)];
    }

    public static function acknowledge(User $user, string $id, array $input): array
    {
        Validator::make($input, ['requestId' => 'required|string|min:8|max:128'])->validate();
        R19Store::commit($user, 'notifications.ack:'.$id, $input, function ($tx) use ($user, $id) {
            self::saveReceipts($user, [$id], $tx, single: true);
            return ['id' => $id];
        });
        $box = R19Store::get(self::key($user)) ?? ['items' => []];
        $notice = $box['items'][$id] ?? null;
        abort_unless(is_array($notice) && self::visible($user, $notice), 404);
        return ['id' => $id, 'readAt' => $notice['readAt'] ?? null, 'inbox' => self::project($user, $box)];
    }
}
