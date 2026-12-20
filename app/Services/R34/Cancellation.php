<?php

namespace App\Services\R34;

use App\Models\{Task, User};
use App\Support\{Audit, R19HrAccess, R19Store, RecordAccess, Records};
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\{Crypt, Validator};
use Illuminate\Support\Str;

final class Cancellation
{
    public const PREFIX = '_r34_cancel_task_';
    private const TTL = 600;
    private const ATTEMPTS = 3;

    public static function manager(User $actor, array $task): bool
    {
        return $actor->active && !$actor->must_change
            && RecordAccess::readable($actor, 'tasks', $task, 'details')
            && ($actor->root() || ($actor->manages($task['department'] ?? '')
                && $actor->allows(RecordAccess::module('tasks', $task), 'edit')));
    }

    public static function cancelled(array $task): bool
    {
        return in_array($task['status'] ?? '', ['cancelled', 'canceled'], true);
    }

    public static function cancellable(array $task): bool
    {
        return empty($task['deletedAt'])
            && in_array($task['status'] ?? '', ['new', 'in_progress', 'shared_container'], true)
            && !in_array($task['employeeState'] ?? '', ['finished', 'submitted'], true);
    }

    public static function canCancelDirectly(User $actor, array $task): bool
    {
        return self::cancellable($task)
            && RecordAccess::readable($actor, 'tasks', $task, 'details')
            && self::isGeneralManager($actor);
    }

    private static function approver(string $employeeId): ?User
    {
        $account = Hierarchy::userFor($employeeId);
        $employee = $account?->employee;
        return $employee && !$account->must_change && empty($employee->data['archivedAt'])
            && empty($employee->data['deletedAt']) && R19HrAccess::activeEmployee($employee) ? $account : null;
    }

    public static function isGeneralManager(User $actor): bool
    {
        return (string) self::approver((string) Hierarchy::get()['generalManagerId'])?->id === (string) $actor->id;
    }

    private static function accountApprovers(): array
    {
        $hierarchy = Hierarchy::get();
        $approvers = [];
        foreach (['generalManagerId', 'executiveId'] as $role) {
            $account = self::approver((string) $hierarchy[$role]);
            if ($account) $approvers[(string) $account->id] = $account;
        }
        return $approvers;
    }

    private static function isAccountRequest(array $request): bool
    {
        return ($request['approvalMode'] ?? '') === 'account';
    }

    private static function isRequester(User $actor, array $request): bool
    {
        return (string) $actor->id === $request['requestedById']
            && (string) $actor->employee_id === $request['requestedEmployeeId'];
    }

    private static function canReview(User $actor, array $request, array $approvers): bool
    {
        return isset($approvers[(string) $actor->id])
            && (string) $actor->id !== $request['requestedById']
            && (string) $actor->employee_id !== $request['requestedEmployeeId'];
    }

    private static function isLegacyExecutive(User $actor, array $request): bool
    {
        return $actor->active && !$actor->must_change
            && (string) $actor->id === $request['executiveUserId']
            && (string) $actor->employee_id === $request['executiveEmployeeId']
            && Hierarchy::get()['executiveId'] === $request['executiveEmployeeId'];
    }

    private static function pending(array $request): bool
    {
        return $request['status'] === 'pending'
            && (self::isAccountRequest($request) || strtotime($request['expiresAt']) > time());
    }

    public static function fingerprint(array $task): string
    {
        return R19Store::hash(Arr::only($task, ['id', 'title', 'description', 'customer', 'customerId',
            'department', 'assigneeId', 'parentTaskId', 'sharedDistributionRoot', 'sharedDistributionChild']));
    }

    private static function codeHash(string $code, string $id): string
    {
        return hash_hmac('sha256', $id.'|'.$code, (string) config('app.key'));
    }

    private static function row(string $id): array
    {
        $request = R19Store::get(self::PREFIX.$id);
        abort_unless($request, 404);
        return $request;
    }

    private static function project(User $actor, array $request, array $approvers = []): array
    {
        $account = self::isAccountRequest($request);
        $reviewer = $account && self::canReview($actor, $request, $approvers);
        $executive = !$account && (string) $actor->id === $request['executiveUserId'];
        $requester = (string) $actor->id === $request['requestedById'];
        abort_unless($requester || $reviewer || $executive || $actor->allows('admin', 'reports'), 403);

        $data = Arr::only($request, ['id', 'taskId', 'taskTitle', 'department', 'customer', 'reason',
            'requestedById', 'requestedBy', 'executiveUserId', 'executiveEmployeeId', 'executiveName',
            'createdAt', 'expiresAt', 'status', 'attempts', 'decidedAt', 'decidedBy', 'rejectReason', '_version']);
        $pending = self::pending($request);
        if ($data['status'] === 'pending' && !$pending) $data['status'] = 'expired';

        $data['approvalMode'] = $account ? 'account' : 'code';
        $data['canConfirm'] = $pending && !$account && self::isRequester($actor, $request);
        $data['canReadCode'] = $pending && $executive && self::isLegacyExecutive($actor, $request);
        $data['canApprove'] = $pending && $reviewer;
        $data['canReject'] = $data['canApprove'] || $data['canReadCode'];
        $data['attemptsRemaining'] = $account ? 0 : max(0, self::ATTEMPTS - (int) ($request['attempts'] ?? 0));
        return $data;
    }

    public static function overview(User $actor): array
    {
        abort_unless($actor->active && !$actor->must_change, 403);
        $approvers = self::accountApprovers();
        $items = [];
        foreach (R19Store::prefixed(self::PREFIX) as $request) {
            if ((string) $actor->id === $request['requestedById']
                || (self::isAccountRequest($request) && self::canReview($actor, $request, $approvers))
                || (!self::isAccountRequest($request) && (string) $actor->id === $request['executiveUserId'])) {
                $items[] = self::project($actor, $request, $approvers);
            }
        }
        usort($items, fn ($a, $b) => strcmp($b['createdAt'], $a['createdAt']));
        return ['items' => $items, 'pendingCount' => count(array_filter($items, fn ($row) => $row['canReadCode'] || $row['canApprove']))];
    }

    private static function hasLiveChildren(string $taskId): bool
    {
        return Task::where('parent_id', $taskId)->orWhere('data->parentTaskId', $taskId)
            ->get(['id', 'data', 'status'])
            ->contains(fn (Task $child) => empty($child->data['deletedAt'])
                && !self::cancelled(['status' => $child->data['status'] ?? $child->status]));
    }

    public static function request(User $actor, string $taskId, array $input): array
    {
        Validator::make($input, [
            'reason' => 'required|string|min:3|max:3000',
            'approvalMode' => 'sometimes|in:account,code',
        ])->validate();
        $result = R19Store::commit($actor, 'r34:cancel:request:'.$taskId, $input, function ($tx) use ($actor, $taskId, $input) {
            $task = Task::findOrFail($taskId)->document();
            abort_unless(self::manager($actor, $task), 403);
            abort_unless(self::cancellable($task), 409, 'لا يمكن طلب إلغاء مهمة منجزة أو مؤرشفة أو بانتظار الاعتماد أو الفوترة.');
            abort_if(self::hasLiveChildren($taskId), 409, 'ألغِ المهام الفرعية أولاً قبل إلغاء المهمة الأم.');

            $account = ($input['approvalMode'] ?? 'code') === 'account';
            $id = (string) Str::ulid();
            $request = [
                'id' => $id, 'taskId' => $taskId, 'taskTitle' => $task['title'] ?? '',
                'department' => $task['department'] ?? '', 'customer' => $task['customer'] ?? '',
                'reason' => trim($input['reason']), 'requestedById' => (string) $actor->id,
                'requestedEmployeeId' => (string) $actor->employee_id, 'requestedBy' => $actor->name,
                'createdAt' => now()->toIso8601String(), 'expiresAt' => null, 'status' => 'pending', 'attempts' => 0,
                'approvalMode' => $account ? 'account' : 'code', 'taskFingerprint' => self::fingerprint($task),
            ];
            if ($account) {
                $available = array_filter(self::accountApprovers(), fn (User $reviewer) =>
                    (string) $reviewer->id !== (string) $actor->id && (string) $reviewer->employee_id !== (string) $actor->employee_id);
                abort_unless($available, 422, 'اربط المدير العام أو التنفيذي بحساب نشط يستطيع مراجعة الطلب.');
            } else {
                $exec = (string) Hierarchy::get()['executiveId'];
                $executive = Hierarchy::userFor($exec);
                abort_unless($executive, 422, 'حدد المدير التنفيذي وحسابه من تبعية المدراء أولاً.');
                abort_if((string) $executive->id === (string) $actor->id || (string) $actor->employee_id === $exec, 403,
                    'لا يمكن إصدار رمز لاعتماد إلغاء طلبك بنفسك.');
                $code = str_pad((string) random_int(0, 99999), 5, '0', STR_PAD_LEFT);
                $request['expiresAt'] = now()->addSeconds(self::TTL)->toIso8601String();
                $request += ['executiveUserId' => (string) $executive->id, 'executiveEmployeeId' => $exec,
                    'executiveName' => $executive->name, 'codeHash' => self::codeHash($code, $id),
                    'encryptedCode' => Crypt::encryptString($code)];
            }

            $recent = 0;
            foreach (R19Store::prefixed(self::PREFIX) as $existing) {
                abort_if($existing['taskId'] === $taskId && self::pending($existing), 409,
                    'يوجد طلب إلغاء معلق لهذه المهمة. افتحه من طلبات الإلغاء.');
                if ($existing['requestedById'] === (string) $actor->id && strtotime($existing['createdAt']) > time() - 3600) $recent++;
            }
            abort_if($recent >= 20, 429, 'وصلت إلى الحد الوقائي لطلبات الإلغاء. أعد المحاولة لاحقاً.');
            R19Store::put(self::PREFIX.$id, $request, 0);
            Audit::record($actor, 'tasks', 'task-cancellation', $id, 'requested', null,
                Arr::except($request, ['codeHash', 'encryptedCode']), $tx);
            return ['id' => $id];
        });
        return self::project($actor, self::row($result['id']));
    }

    public static function code(User $actor, string $id): array
    {
        $request = self::row($id);
        abort_unless(!self::isAccountRequest($request) && self::isLegacyExecutive($actor, $request), 403);
        abort_unless(self::pending($request), 410, 'انتهت صلاحية طلب الإلغاء.');
        Audit::record($actor, 'tasks', 'task-cancellation', $id, 'code-viewed', null, ['taskId' => $request['taskId']]);
        return ['code' => Crypt::decryptString($request['encryptedCode']), 'expiresAt' => $request['expiresAt'],
            'request' => self::project($actor, $request)];
    }

    public static function confirm(User $actor, string $id, array $input): array
    {
        Validator::make($input, ['code' => ['required', 'string', 'regex:/^[0-9]{5}$/D']])->validate();
        // Keep the secret out of the generic transaction input and audit.
        $safe = ['requestId' => $input['requestId'] ?? '', 'proof' => self::codeHash($input['code'], $id)];
        $result = R19Store::commit($actor, 'r34:cancel:confirm:'.$id, $safe, function ($tx) use ($actor, $id, $input) {
            $request = self::row($id);
            abort_unless(!self::isAccountRequest($request) && self::isRequester($actor, $request), 403);
            abort_unless($request['status'] === 'pending', 409, 'الطلب غير معلق أو استُخدم سابقاً.');
            $fail = function (string $status, string $message, int $http = 409) use (&$request, $id) {
                $request['status'] = $status;
                unset($request['encryptedCode'], $request['codeHash']);
                R19Store::put(self::PREFIX.$id, $request, $request['_version']);
                return ['error' => $message, 'http' => $http];
            };
            if (!self::pending($request)) return $fail('expired', 'انتهت صلاحية الرمز. اطلب مصادقة جديدة.');
            $executive = User::find($request['executiveUserId']);
            if (!$executive || !self::isLegacyExecutive($executive, $request)) {
                return $fail('invalidated', 'تغير حساب المدير التنفيذي. اطلب مصادقة جديدة.');
            }
            $task = Task::findOrFail($request['taskId']);
            $data = $task->document();
            abort_unless(self::manager($actor, $data), 403);
            if (!self::cancellable($data) || !hash_equals($request['taskFingerprint'], self::fingerprint($data))) {
                return $fail('invalidated', 'تغيرت المهمة منذ الطلب. راجعها وأعد طلب المصادقة.');
            }
            if (!hash_equals($request['codeHash'], self::codeHash($input['code'], $id))) {
                $request['attempts']++;
                if ($request['attempts'] >= self::ATTEMPTS) return $fail('locked', 'انتهت محاولات الرمز وأُبطل الطلب.', 429);
                R19Store::put(self::PREFIX.$id, $request, $request['_version']);
                return ['error' => 'الرمز غير صحيح. المحاولات المتبقية: '.(self::ATTEMPTS - $request['attempts']), 'http' => 422];
            }
            if (self::hasLiveChildren((string) $task->id)) {
                return $fail('invalidated', 'ظهرت مهمة فرعية لم تُلغ. أعد مراجعة المهمة.');
            }
            self::approveRequest($actor, $task, $request, 'executive-code', $tx);
            return ['taskId' => (string) $task->id];
        });
        if (isset($result['error'])) abort($result['http'], $result['error']);
        return self::decisionResponse($actor, $id, $result['taskId'], []);
    }

    public static function approve(User $actor, string $id, array $input): array
    {
        $result = R19Store::commit($actor, 'r34:cancel:approve:'.$id, $input, function ($tx) use ($actor, $id) {
            $request = self::row($id);
            abort_unless(self::isAccountRequest($request) && self::canReview($actor, $request, self::accountApprovers()), 403);
            abort_unless(self::pending($request), 409, 'الطلب لم يعد قيد المراجعة.');
            $task = Task::findOrFail($request['taskId']);
            $data = $task->document();
            if (!self::cancellable($data) || !hash_equals($request['taskFingerprint'], self::fingerprint($data))) {
                self::saveDecision($actor, $request, 'invalidated', $tx);
                return ['error' => 'تغيرت المهمة منذ الطلب. أعد طلب إلغائها.'];
            }
            abort_if(self::hasLiveChildren((string) $task->id), 409, 'ألغِ المهام الفرعية أولاً قبل إلغاء المهمة الأم.');
            self::approveRequest($actor, $task, $request, 'account', $tx);
            return ['taskId' => (string) $task->id];
        });
        if (isset($result['error'])) abort(409, $result['error']);
        $approvers = self::accountApprovers();
        abort_unless(self::canReview($actor, self::row($id), $approvers), 403);
        return self::decisionResponse($actor, $id, $result['taskId'], $approvers);
    }

    private static function decisionResponse(User $actor, string $id, string $taskId, array $approvers): array
    {
        $request = self::row($id);
        $task = Task::findOrFail($taskId)->document();
        if (!RecordAccess::readable($actor, 'tasks', $task, 'details')) {
            abort_unless(self::isAccountRequest($request), 403);
            $task = Arr::only($task, ['id', '_version', 'status']);
        } else {
            $task = RecordAccess::document($actor, 'tasks', $task);
        }
        return ['request' => self::project($actor, $request, $approvers), 'task' => $task];
    }

    private static function approveRequest(User $actor, Task $task, array $request, string $method, string $tx): void
    {
        self::archiveTask($actor, $task, $method, $request, $tx);
        self::saveDecision($actor, $request, 'approved', $tx, $method === 'executive-code' ? 'confirmed' : 'approved');
    }

    private static function saveDecision(User $actor, array $request, string $status, string $tx, ?string $auditAction = null): void
    {
        $request['status'] = $status;
        $request['decidedAt'] = now()->toIso8601String();
        $request['decidedBy'] = $actor->name;
        $request['decidedById'] = (string) $actor->id;
        unset($request['codeHash'], $request['encryptedCode']);
        R19Store::put(self::PREFIX.$request['id'], $request, $request['_version']);
        Audit::record($actor, 'tasks', 'task-cancellation', $request['id'], $auditAction ?? $status, null, $request, $tx);
    }

    public static function reject(User $actor, string $id, array $input): array
    {
        Validator::make($input, ['reason' => 'required|string|min:3|max:3000'])->validate();
        R19Store::commit($actor, 'r34:cancel:reject:'.$id, $input, function ($tx) use ($actor, $id, $input) {
            $request = self::row($id);
            $allowed = self::isAccountRequest($request) ? self::canReview($actor, $request, self::accountApprovers())
                : self::isLegacyExecutive($actor, $request);
            abort_unless($allowed, 403);
            abort_unless(self::pending($request), 409, 'الطلب لم يعد قيد المراجعة.');
            $request['rejectReason'] = trim($input['reason']);
            self::saveDecision($actor, $request, 'rejected', $tx);
            return ['id' => $id];
        });
        $request = self::row($id);
        $approvers = self::isAccountRequest($request) ? self::accountApprovers() : [];
        abort_unless(self::isAccountRequest($request) ? self::canReview($actor, $request, $approvers)
            : self::isLegacyExecutive($actor, $request), 403);
        return self::project($actor, $request, $approvers);
    }

    /** Called under the package command's business lock, descendants before parents. */
    public static function archivePackageTasks(User $actor, string $packageId, array $tasks, string $reason, string $tx): void
    {
        abort_unless(self::isGeneralManager($actor), 403);
        $ids = [];
        foreach ($tasks as $row) {
            $task = Task::findOrFail($row->id);
            $data = $task->document();
            abort_unless(RecordAccess::readable($actor, 'tasks', $data, 'details'), 403);
            abort_unless($task->version === $row->version && empty($data['deletedAt'])
                && !self::cancelled($data) && ($data['customerPackageId'] ?? $packageId) === $packageId,
                409, 'تغيّر ارتباط إحدى المهام. حدّث الباقة أولاً.');
            abort_if(in_array($task->status, ['invoiced', 'archived_invoiced'], true)
                || !empty($data['finance21InvoiceId']) || !empty($data['finance21ExternalInvoice']),
                409, 'إحدى مهام الباقة مرتبطة بفاتورة. لم تُؤرشف الباقة أو أي من مهامها.');
            self::archiveTask($actor, $task, 'customer-package', [
                'reason' => $reason, 'packageId' => $packageId,
                'requestedBy' => $actor->name, 'requestedById' => (string) $actor->id,
            ], $tx);
            $ids[$task->id] = true;
        }
        if (!$ids) return;
        foreach (R19Store::prefixed(self::PREFIX) as $request) {
            if (isset($ids[$request['taskId']]) && self::pending($request)) {
                self::saveDecision($actor, $request, 'invalidated', $tx);
            }
        }
    }

    private static function archiveTask(User $actor, Task $task, string $method, array $request, string $tx): void
    {
        $previous = $task->document();
        $at = now()->toIso8601String();
        $state = $previous['employeeState'] ?? 'new';
        $cancellation = [
            'requestId' => $request['id'] ?? null, 'reason' => $request['reason'],
            'requestedBy' => $request['requestedBy'], 'requestedById' => $request['requestedById'],
            'executedBy' => $actor->name, 'executedById' => (string) $actor->id,
            'at' => $at, 'method' => $method, 'priorStatus' => $previous['status'],
            'priorEmployeeState' => $state,
        ] + Arr::only($request, ['executiveName', 'executiveUserId', 'packageId']);
        $pause = $state === 'working' || ($method === 'customer-package' && $state === 'submitted');
        self::writeTask($actor, $task, 'cancel-task', [
            'status' => 'cancelled', 'employeeState' => $pause ? 'paused' : $state,
            'cancellation' => $cancellation, 'archivedAt' => $at, 'archivedBy' => $actor->name,
            'history' => array_merge($previous['history'] ?? [], [['text' => 'أُلغيت المهمة وأُرشفت. السبب: '.$request['reason']]]),
        ], $tx);
        Audit::record($actor, 'tasks', 'task-cancellation', (string) $task->id, 'archived', null, $cancellation, $tx);
    }

    private static function writeTask(User $actor, Task $task, string $command, array $data, string $tx): void
    {
        CommandContext::run($command, (string) $task->id, fn () => Records::change($actor, [
            'resource' => 'tasks', 'action' => 'update', 'id' => (string) $task->id,
            'version' => $task->version, 'data' => $data,
        ], $tx));
    }

    private static function commandInput(array $input): array
    {
        return Validator::make($input, ['taskId' => 'required|string|max:190', 'reason' => 'required|string|min:3|max:3000',
            '_version' => 'required|integer|min:1', 'requestId' => 'required|string'])->validate();
    }

    private static function generalManagerTask(User $actor, string $taskId): Task
    {
        abort_unless(self::isGeneralManager($actor), 403);
        $task = Task::findOrFail($taskId);
        $data = $task->document();
        abort_if(!empty($data['deletedAt']), 404);
        abort_unless(RecordAccess::readable($actor, 'tasks', $data, 'details'), 403);
        return $task;
    }

    public static function cancelDirectly(User $actor, array $input): array
    {
        $input = self::commandInput($input);
        $taskId = $input['taskId'];
        R19Store::commit($actor, 'r34:cancel:direct:'.$taskId, $input, function ($tx) use ($actor, $input, $taskId) {
            $task = self::generalManagerTask($actor, $taskId);
            abort_unless((int) $input['_version'] === $task->version, 409, 'تغيرت المهمة. حدّثها قبل الإلغاء.');
            abort_unless(self::cancellable($task->document()), 409, 'لا يمكن إلغاء المهمة في حالتها الحالية.');
            abort_if(self::hasLiveChildren($taskId), 409, 'ألغِ المهام الفرعية أولاً قبل إلغاء المهمة الأم.');
            self::archiveTask($actor, $task, 'general-manager', ['reason' => trim($input['reason']),
                'requestedBy' => $actor->name, 'requestedById' => (string) $actor->id], $tx);
            foreach (R19Store::prefixed(self::PREFIX) as $request) {
                if ($request['taskId'] === $taskId && self::pending($request)) self::saveDecision($actor, $request, 'invalidated', $tx);
            }
            return ['taskId' => $taskId];
        });
        return ['task' => RecordAccess::document($actor, 'tasks', self::generalManagerTask($actor, $taskId)->document())];
    }

    public static function restore(User $actor, array $input): array
    {
        $input = self::commandInput($input);
        $taskId = $input['taskId'];
        R19Store::commit($actor, 'r34:cancel:restore:'.$taskId, $input, function ($tx) use ($actor, $input, $taskId) {
            $task = self::generalManagerTask($actor, $taskId);
            $data = $task->document();
            abort_unless((int) $input['_version'] === $task->version, 409, 'تغيرت المهمة. حدّثها قبل الاستعادة.');
            abort_unless(self::cancelled($data), 409, 'هذه المهمة ليست ملغاة.');
            abort_if(isset($data['cancellation']['packageId']), 409, 'لا يمكن استعادة مهمة منفردة من باقة مؤرشفة.');
            $parentId = ($data['parentTaskId'] ?? '') ?: $task->parent_id;
            if ($parentId) {
                $parent = Task::find($parentId);
                abort_if($parent && (self::cancelled($parent->document()) || !empty($parent->data['deletedAt'])), 409,
                    'استعد المهمة الأم أولاً قبل استعادة المهمة الفرعية.');
            }

            $priorStatus = $data['cancellation']['priorStatus'] ?? null;
            $priorState = $data['cancellation']['priorEmployeeState'] ?? $data['employeeState'] ?? 'new';
            if (!in_array($priorStatus, ['new', 'in_progress', 'shared_container'], true)) {
                $priorStatus = !empty($data['sharedDistributionRoot']) || !empty($data['sharedTeamContainer'])
                    ? 'shared_container' : 'in_progress';
            }
            $restoredState = match ($priorState) {
                'new', 'received', 'paused' => $priorState,
                default => 'paused',
            };
            $reason = trim($input['reason']);
            self::writeTask($actor, $task, 'restore-task', [
                'status' => $priorStatus, 'employeeState' => $restoredState,
                'cancellation' => null, 'archivedAt' => null, 'archivedBy' => null,
                'history' => array_merge($data['history'] ?? [], [['text' => 'استُعيدت المهمة من أرشيف الإلغاء. السبب: '.$reason]]),
            ], $tx);
            Audit::record($actor, 'tasks', 'task-cancellation', $taskId, 'restored', $data['cancellation'] ?? null,
                ['reason' => $reason, 'status' => $priorStatus], $tx);
            return ['taskId' => $taskId];
        });
        return ['task' => RecordAccess::document($actor, 'tasks', self::generalManagerTask($actor, $taskId)->document())];
    }

    public static function archive(User $actor): array
    {
        abort_unless($actor->active && !$actor->must_change, 403);
        $items = [];
        foreach (Task::whereIn('status', ['cancelled', 'canceled'])->orderBy('updated_at', 'desc')->get() as $task) {
            $data = $task->document();
            if (isset($data['cancellation']['packageId'])) $data['canRestore'] = false;
            if (empty($data['deletedAt']) && RecordAccess::readable($actor, 'tasks', $data, 'details')) $items[] = $data;
        }
        return ['items' => RecordAccess::taskDocuments($actor, $items), 'readOnly' => true, 'canRestore' => self::isGeneralManager($actor)];
    }
}
