<?php

namespace App\Support;

use App\Models\{Invoice, Setting, Task, User};
use App\Services\R34\{Cancellation, CommandContext, Hierarchy, SalesTaskBilling};
use Illuminate\Support\Facades\Validator;

/** Money stays in private workflow records. Only the stage travels with the task. */
final class TaskPricing
{
    public const COMMAND = 'approve-task-pricing';

    private static function key(string $id): string
    {
        return '_task_pricing_'.hash('sha256', $id);
    }

    public static function executive(): ?User
    {
        return Setting::memoizedRead('@task-pricing-executive', function () {
            $id = (string) Hierarchy::get()['executiveId'];
            $user = Hierarchy::userFor($id);
            return $user && !$user->must_change && $user->employee
                && R19HrAccess::activeEmployee($user->employee) && empty($user->employee->data['archivedAt'])
                && empty($user->employee->data['deletedAt']) ? $user : null;
        });
    }

    public static function canApprove(User $actor): bool
    {
        if ($actor->primaryAdmin()) return true;
        return $actor->active && !$actor->must_change && $actor->employee_id
            && (string) $actor->employee_id === (string) Hierarchy::get()['executiveId']
            && self::executive()?->is($actor) === true;
    }

    public static function canPropose(User $actor): bool
    {
        return $actor->active && !$actor->must_change && ($actor->root() || self::canApprove($actor)
            || (($actor->department === 'المبيعات' || $actor->manages('المبيعات'))
                && $actor->allows('sales', 'view') && $actor->allows('sales', 'create')));
    }

    public static function canBill(User $actor): bool
    {
        return $actor->active && !$actor->must_change && ($actor->root() ||
            (($actor->department === 'المحاسبة' || $actor->manages('المحاسبة'))
                && $actor->allows('accounting', 'view') && $actor->allows('accounting', 'details')
                && $actor->allows('accounting', 'create')));
    }

    private static function standalone(array $task): bool
    {
        return ($task['pricingStatus'] ?? '') !== SalesOrderWork::PRICING
            && empty($task['customerPackageId']) && empty($task['parentTaskId'])
            && empty($task['sharedDistributionChild']) && empty($task['sharedTeamContainer'])
            && empty($task['sharedRootTaskId']) && !PersonalTask::matches($task);
    }

    private static function price(array $values): array
    {
        Validator::make($values, ['currency' => 'required|string|size:3', 'amount' => 'required'])->validate();
        $currency = $values['currency'];
        abort_if(is_bool($values['amount']), 422, 'أدخل قيمة السعر.');
        $minor = Money::minor($values['amount'], $currency);
        $scale = $currency === 'JOD' ? 3 : 2;
        return ['amount' => bcdiv((string) $minor, (string) (10 ** $scale), $scale), 'currency' => $currency];
    }

    public static function propose(User $actor, array $task, mixed $input): void
    {
        abort_unless(self::canPropose($actor), 403);
        abort_unless(self::standalone($task) && is_array($input), 422, 'السعر للمهمة المستقلة فقط.');
        $id = (string) $task['id'];
        R19Store::put(self::key($id), ['taskId' => $id, 'initial' => self::price($input),
            'createdBy' => (string) $actor->id, 'createdAt' => now()->toIso8601String()], 0);
    }

    /** Every newly finished standalone job enters the executive queue, even without a proposal. */
    public static function observe(User $actor, ?array $before, array &$after): void
    {
        if (!$before) {
            // Reserve new work for executive approval before a manual invoice can pick it up.
            if (self::standalone($after) && in_array($after['status'] ?? 'in_progress', ['new', 'in_progress'], true)) {
                $after['pricingStatus'] = 'open';
            }
            return;
        }
        if (!self::standalone($before)) return;
        $id = (string) $before['id'];
        $stage = $before['pricingStatus'] ?? '';
        if (CommandContext::permits(self::COMMAND, $id)) return;
        if ($stage && (($after['finance21ExternalInvoice'] ?? '') !== ($before['finance21ExternalInvoice'] ?? '')
            || ($after['finance21InvoiceId'] ?? '') !== ($before['finance21InvoiceId'] ?? ''))) {
            abort_unless($stage === 'approved' && $before['status'] === 'awaiting_invoice'
                && $after['status'] === 'archived_invoiced' && empty($after['finance21ExternalInvoice']),
                409, 'يُربط مرجع الفاتورة عند أرشفة المهمة بعد الترحيل فقط.');
        }
        if (in_array($stage, ['approved', 'free'], true)) {
            if (Cancellation::permitsPricedTransition($actor, $before, $after)) return;
            foreach (['customerId', 'customer', 'salesOrderId', 'department', 'employeeState', 'assigneeId',
                'title', 'parentTaskId', 'origin', 'deletedAt'] as $key) {
                // Correcting the work description must not alter its billing decision or identity.
                if ($key === 'title' && $actor->primaryAdmin()) continue;
                abort_if(($before[$key] ?? null) !== ($after[$key] ?? null), 409, 'لا يمكن تغيير بيانات المهمة بعد اعتماد سعرها.');
            }
            if ($after['status'] !== $before['status']) {
                $free = $stage === 'free';
                abort_unless($before['status'] === 'awaiting_invoice'
                    && $after['status'] === ($free ? 'archived_no_invoice' : 'archived_invoiced'), 409,
                    'يجب أن تطابق الأرشفة قرار التسعير.');
                if (!$free) {
                    $invoice = self::postedInvoices([$id])[$id] ?? null;
                    abort_unless($invoice && ($after['finance21InvoiceId'] ?? null) === $invoice, 409,
                        'اربط الفاتورة المرحّلة لهذه المهمة أولاً.');
                }
            }
            return;
        }
        if (CommandContext::permits('cancel-task', $id) || CommandContext::permits('restore-task', $id)) return;
        if ($stage === 'pending') {
            if (($after['employeeState'] ?? '') === 'new' && ($after['status'] ?? '') === 'in_progress'
                && ($after['department'] ?? '') !== $before['department']) {
                $after['pricingStatus'] = 'open';
                return;
            }
            foreach (['status','department','employeeState','assigneeId','customerId','customer','parentTaskId','origin','deletedAt'] as $field) {
                abort_if(($before[$field] ?? null) !== ($after[$field] ?? null), 409,
                    'المهمة بانتظار قرار التسعير من المدير التنفيذي.');
            }
            return;
        }
        if (!self::standalone($after) || !in_array($before['status'] ?? '', ['new', 'in_progress'], true)
            || ($before['employeeState'] ?? '') === 'finished' || !TaskExecutionClock::approvedExecution($after)) return;
        if (($after['status'] ?? '') === 'awaiting_invoice') {
            $after['department'] = 'المهمات';
            $after['followUpFromDepartment'] = $before['department'];
            $after['status'] = 'in_progress';
            $after['assignee'] = $after['assigneeId'] = $after['reviewManager'] = '';
            unset($after['closedAt'], $after['closedBy'], $after['closedFromDepartment']);
        }
        $after['employeeState'] = 'finished';
        $after['pricingStatus'] = 'pending';
        $after['history'][] = ['text' => 'انتهى التنفيذ وأُرسلت المهمة إلى المدير التنفيذي لاعتماد السعر.',
            'time' => now()->toIso8601String(), 'by' => $actor->name];
    }

    private static function pending(): \Illuminate\Database\Eloquent\Builder
    {
        return Task::query()->whereNull('parent_id')->where('data->pricingStatus', 'pending')
            ->whereIn('status', ['in_progress', 'completed'])->where('data->employeeState', 'finished');
    }

    public static function listing(User $actor, int $page, int $perPage): array
    {
        abort_unless(self::canApprove($actor), 403);
        $query = self::pending();
        $total = $query->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($lastPage, $page);
        $rows = $query->orderBy('updated_at')->orderBy('id')->forPage($page, $perPage)->get();
        $offers = Setting::whereIn('id', $rows->map(fn ($row) => self::key($row->id))->all())->get()->keyBy('id');
        $items = $rows->map(function (Task $row) use ($offers) {
            $data = $row->data;
            $price = $offers->get(self::key($row->id))?->value['initial'] ?? [];
            return ['id' => $row->id, 'version' => $row->version, 'title' => $data['title'] ?? '',
                'taskNo' => $data['taskNo'] ?? $data['number'] ?? $row->id, 'customer' => $data['customer'] ?? '',
                'amount' => $price['amount'] ?? null, 'currency' => $price['currency'] ?? 'USD'];
        })->all();
        return compact('items', 'page', 'lastPage', 'total', 'perPage');
    }

    public static function approve(User $actor, string $id, array $input): array
    {
        abort_unless(self::canApprove($actor), 403);
        return R19Store::commit($actor, self::COMMAND.':'.$id, $input, function (string $tx) use ($actor, $id, $input) {
            abort_unless(self::canApprove($actor), 403);
            $row = self::pending()->whereKey($id)->lockForUpdate()->first();
            abort_unless($row && $row->version === (int) $input['version'] && self::standalone($row->data),
                409, 'تغيّرت المهمة أو صدر قرارها. حدّث قائمة التسعير.');
            $key = self::key($id);
            $record = R19Store::get($key) ?? ['taskId' => $id];
            $price = self::price($input);
            $free = Money::minor($price['amount'], $price['currency']) === 0;
            $reason = trim($input['reason'] ?? '');
            $initial = $record['initial'] ?? null;
            if ($free || ($initial && ($initial['amount'] !== $price['amount'] || $initial['currency'] !== $price['currency']))) {
                abort_unless(preg_match('/[^\s\p{C}]/u', $reason), 422, 'اكتب سبب تعديل السعر أو اعتماد المهمة مجاناً.');
            }
            $record['final'] = $price;
            $record['reason'] = $reason;
            $record['approvedBy'] = (string) $actor->id;
            $record['approver'] = $actor->name;
            $record['approvedAt'] = now()->toIso8601String();
            $version = $record['_version'] ?? 0;
            unset($record['_version']);
            R19Store::put($key, $record, $version);
            $pricingStatus = $free ? 'free' : 'approved';
            $patch = ['department' => 'المحاسبة', 'status' => 'awaiting_invoice', 'employeeState' => 'finished',
                'assigneeId' => '', 'assignee' => '', 'pricingStatus' => $pricingStatus,
                'closedFromDepartment' => ($row->data['followUpFromDepartment'] ?? '') ?: $row->department,
                'closedAt' => $record['approvedAt'], 'closedBy' => $actor->name,
                'history' => [...($row->data['history'] ?? []), ['text' => $actor->primaryAdmin()
                    ? 'اعتمد مسؤول النظام التسعير وأرسل المهمة إلى المحاسبة.'
                    : 'اعتمد المدير التنفيذي التسعير وأرسل المهمة إلى المحاسبة.']]];
            $change = CommandContext::run(self::COMMAND, $id, fn () => Records::change($actor,
                ['resource' => 'tasks', 'action' => 'update', 'id' => $id, 'version' => $row->version, 'data' => $patch], $tx));
            $changes = [$change];
            BusinessRules::afterTransaction($actor, $changes, $tx);
            return compact('id', 'pricingStatus');
        });
    }

    /** Bind a confirmation to existing proposals and decisions without exposing their amounts. */
    public static function versions(array $ids): array
    {
        $versions = [];
        foreach (array_chunk($ids, 400) as $batch) {
            $keys = [];
            foreach ($batch as $id) $keys[self::key((string) $id)] = (string) $id;
            foreach (Setting::whereIn('id', array_keys($keys))->pluck('version', 'id') as $key => $version) {
                $versions[$keys[$key]] = (int) $version;
            }
        }
        ksort($versions);
        return $versions;
    }

    /** A proposal is not an approved charge. Never include the private decision record in a preview. */
    public static function correctionPrice(User $actor, string $id): array
    {
        abort_unless($actor->primaryAdmin(), 403);
        $record = R19Store::get(self::key($id));
        $price = $record['final'] ?? $record['initial'] ?? null;
        if (!$price) return [];
        abort_unless((string) ($record['taskId'] ?? '') === $id, 409, 'راجع ارتباط سعر المهمة قبل النقل.');
        return [isset($record['final']) ? 'price' : 'proposed' => [$price['currency'] => Money::minor($price['amount'], $price['currency'])]];
    }

    public static function decision(string $id): array
    {
        $record = R19Store::get(self::key($id));
        abort_unless(isset($record['final']), 409, 'لا يوجد سعر نهائي معتمد للمهمة.');
        return $record;
    }

    public static function postedInvoices(array $ids): array
    {
        if (!$ids) return [];
        $result = [];
        foreach (Invoice::where('data->finance21->status', 'posted')
            ->whereIn('data->finance21->pricedTaskId', array_map('strval', $ids))->get(['id','data']) as $invoice) {
            $result[$invoice->data['finance21']['pricedTaskId']] = 'INV:'.$invoice->id;
        }
        return $result;
    }

    /** An approved task can only be billed once, at the signed-off amount. */
    public static function guardInvoice(?array $old, array $invoice): void
    {
        $before = $old['finance21'] ?? [];
        $finance = $invoice['finance21'];
        $id = $finance['pricedTaskId'] ?? null;
        // The task tree (including manual invoice references) is checked by CustomerPackages::guardInvoice.
        if ($id === null && !isset($before['pricedTaskId'])) return;
        abort_unless(is_string($id) && ($finance['taskIds'] ?? null) === [$id], 409, 'ارتباط الفاتورة بالمهمة غير قابل للتعديل.');
        if (!$old) {
            abort_unless(CommandContext::permits(SalesTaskBilling::DRAFT_CONTEXT, (string) $invoice['id']), 403);
        } else {
            foreach (['pricedTaskId', 'taskIds', 'currency', 'partyId', 'party', 'total', 'sourceId', 'opening22', 'number'] as $field) {
                abort_if(($finance[$field] ?? null) !== ($before[$field] ?? null), 409, 'لا يمكن تعديل فاتورة مرتبطة بسعر معتمد.');
            }
            abort_if(($finance['lines'] ?? []) != ($before['lines'] ?? []), 409, 'بنود السعر المعتمد غير قابلة للتعديل.');
        }
        $task = Task::findOrFail($id);
        $price = self::decision($id)['final'];
        abort_unless(($task->data['pricingStatus'] ?? '') === 'approved'
            && ($finance['currency'] ?? '') === $price['currency']
            && $finance['total'] === Money::minor($price['amount'], $price['currency'])
            && ($finance['party'] ?? '') === $task->data['customer'], 409, 'الفاتورة لا تطابق قرار التسعير.');
    }
}
