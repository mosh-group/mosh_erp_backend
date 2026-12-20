<?php

namespace App\Support;

use App\Models\{Customer, Invoice, Setting, Task, User};
use App\Services\R29\CustomerWork;
use App\Services\R34\Cancellation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\{DB, Validator};
use Illuminate\Support\Str;

/** A package is a customer agreement. Its deliverables are ordinary task roots. */
final class CustomerPackages
{
    private const PREFIX = '_mosh_private_customer_package_';
    private const TYPES = ['post', 'reel', 'story'];
    public const CURRENCIES = 'USD,SYP,EUR,AED,SAR,LBP,JOD,TRY,EGP';
    public const AMOUNT_FORMAT = 'regex:/^[0-9]{1,12}(?:\.[0-9]{1,2})?$/D';

    public static function decimalAmount(string $amount): string
    {
        [$whole, $fraction] = array_pad(explode('.', $amount), 2, '');
        return (ltrim($whole, '0') ?: '0').'.'.str_pad($fraction, 2, '0');
    }

    private static function publishingPackage(array $task): ?array
    {
        $seen = [];
        while (empty($task['customerPackageId']) && !empty($task['parentTaskId'])) {
            $parent = (string) $task['parentTaskId'];
            abort_if(isset($seen[$parent]), 409, 'تعذّر تحديد عملة الباقة.');
            $seen[$parent] = true;
            $task = Task::whereKey($parent)->first(['data->customerPackageId as customerPackageId',
                'data->parentTaskId as parentTaskId'])?->getAttributes() ?? [];
        }
        return empty($task['customerPackageId']) ? null : self::find($task['customerPackageId']);
    }

    private static function balance(array $package): ?array
    {
        // Older packages can lack a currency. Never invent a balance or mix currencies.
        $spent = (string) ($package['spentAmount'] ?? '0.00');
        if (!in_array($package['currency'] ?? '', explode(',', self::CURRENCIES), true)
            || !preg_match('/^[0-9]+(?:\.[0-9]{1,2})?$/D', (string) ($package['budget'] ?? ''))
            || !preg_match('/^[0-9]+(?:\.[0-9]{1,2})?$/D', $spent)) return null;
        return [
            'currency' => $package['currency'], 'budget' => $package['budget'], 'spentAmount' => $spent,
            'remainingAmount' => bcsub($package['budget'], $spent, 2),
        ];
    }

    public static function publishingBudget(array $task): ?array
    {
        $package = self::publishingPackage($task);
        return $package ? self::balance($package) : null;
    }

    /** Called only by the versioned publish command, under the same lock and transaction as the handoff. */
    public static function recordPublication(User $actor, array $task, array $input, string $tx): array
    {
        $package = self::publishingPackage($task);
        $currency = $package['currency'] ?? ($input['currency'] ?? '');
        abort_if($currency === '' || ($input['currency'] ?? $currency) !== $currency, 422, 'تحقق من عملة التمويل.');
        $amount = self::decimalAmount($input['spentAmount']);
        if ($package) {
            $before = self::balance($package);
            abort_unless($before, 409, 'راجع ميزانية الباقة وعملتها مع مسؤول الباقات قبل تسجيل الصرف.');
            $package['spentAmount'] = bcadd($before['spentAmount'], $amount, 2);
            R19Store::put(self::PREFIX.$package['id'], $package, $package['_version']);
            Audit::record($actor, 'marketing', 'customer-packages', $package['id'], 'publish', $before,
                self::balance($package) + ['taskId' => $task['id'], 'publicationAmount' => $amount], $tx);
        }
        return ['spentAmount' => $amount, 'currency' => $currency];
    }

    public static function permissions(User $actor): array
    {
        $department = User::departmentApp((string) $actor->department);
        $view = $actor->active && !$actor->must_change && ($actor->root()
            || (in_array($department, ['admin', 'sales', 'marketing', 'accounting'], true)
                && $actor->allows($department, 'view') && $actor->allows($department, 'list')
                && $actor->allows($department, 'details')));

        return [
            'view' => $view,
            'create' => ($actor->active && !$actor->must_change && $actor->globalPermission('createTasks'))
                || ($view && in_array($department, ['admin', 'sales'], true) && $actor->allows($department, 'create')),
            'link' => $view && ($actor->root() || (in_array($department, ['admin', 'marketing'], true)
                && ($actor->globalPermission('createTasks') || $actor->allows($department, 'create')))),
        ];
    }

    public static function index(User $actor, bool $archived = false): array
    {
        abort_unless(self::permissions($actor)['view'], 403);
        $packages = array_filter(R19Store::prefixed(self::PREFIX),
            static fn (array $pkg) => isset($pkg['archive']) === $archived);

        return ['items' => self::project(array_reverse($packages))];
    }

    private static function find(string $id, bool $archived = false): array
    {
        $package = R19Store::get(self::PREFIX.$id);
        abort_unless($package && $package['id'] === $id && isset($package['archive']) === $archived, 404);
        return $package;
    }

    public static function show(User $actor, string $id, bool $archived = false): array
    {
        abort_unless(self::permissions($actor)['view'], 403);
        return Setting::readOnlySnapshot(function () use ($actor, $id, $archived) {
            $package = self::find($id, $archived);
            $detail = self::project([$package], $actor)[0];
            if (!$archived && Cancellation::isGeneralManager($actor)) {
                $detail['archivePreview'] = self::preview($package, self::taskTree($id));
            }
            return $detail;
        });
    }

    /** Only roots carry the package ID. Follow parent_id through shared teams and ordinary subtasks. */
    private static function taskTree(string $id): array
    {
        $columns = ['id', 'parent_id', 'version', 'status', 'data->employeeState as state',
            'data->socialFlow->stage as stage', 'data->deletedAt as deletedAt'];
        $level = Task::whereNull('parent_id')->where('data->customerPackageId', $id)->get($columns);
        $tasks = [];
        while ($level->isNotEmpty()) {
            $parents = [];
            foreach ($level as $row) {
                abort_if(isset($tasks[$row->id]), 409, 'تداخلت فروع الباقة. راجع ارتباط المهام أولاً.');
                $tasks[$row->id] = $row;
                $parents[] = (string) $row->id;
            }
            $level = collect();
            foreach (array_chunk($parents, 400) as $ids) {
                $level = $level->concat(Task::whereIn('parent_id', $ids)->get($columns));
            }
        }
        // Never overwrite the original cancellation record of a replaced deliverable.
        return array_filter($tasks, static fn (Task $t) => !$t->deletedAt && !Cancellation::cancelled($t->getAttributes()));
    }

    private static function preview(array $package, array $tasks): array
    {
        $roots = $review = 0;
        $versions = [];
        foreach ($tasks as $task) {
            if ($task->parent_id === null) $roots++;
            if ($task->state === 'submitted' || in_array($task->stage,
                ['production_review', 'requester_review', 'production_approval', 'approval'], true)) $review++;
            $versions[(string) $task->id] = $task->version;
        }
        ksort($versions);
        return ['roots' => $roots, 'branches' => count($tasks) - $roots, 'review' => $review,
            'key' => R19Store::hash([$package['id'], $package['_version'], $versions])];
    }

    public static function archive(User $actor, string $id, array $input): array
    {
        abort_unless(self::permissions($actor)['view'] && Cancellation::isGeneralManager($actor), 403);
        $values = Validator::make($input, [
            'requestId' => 'required|string', 'previewKey' => 'required|string|size:64',
            'reason' => 'nullable|string|max:500',
        ])->validate();

        return R19Store::commit($actor, 'customer-packages:archive:'.$id, $values, function (string $tx) use ($actor, $id, $values) {
            abort_unless(self::permissions($actor)['view'] && Cancellation::isGeneralManager($actor), 403);
            $package = self::find($id);
            $tasks = self::taskTree($id);
            $preview = self::preview($package, $tasks);
            abort_unless(hash_equals($preview['key'], $values['previewKey']), 409,
                'تغيّرت مهام الباقة. حدّث التفاصيل وراجع العدد قبل تأكيد الأرشفة.');
            self::guardInvoices(array_keys($tasks));
            $reason = trim($values['reason'] ?? '');
            $note = 'أرشفة الباقة '.$package['number'].($reason !== '' ? ' — '.$reason : '');
            Cancellation::archivePackageTasks($actor, $id, array_reverse($tasks), $note, $tx);

            unset($preview['key']);
            $package['archive'] = $preview + [
                'at' => now()->toIso8601String(), 'by' => $actor->name, 'reason' => $reason,
            ];
            R19Store::put(self::PREFIX.$id, $package, $package['_version']);
            Audit::record($actor, 'sales', 'customer-packages', $id, 'archive', null, $package['archive'], $tx);
            return ['id' => $id, 'archived' => true];
        });
    }

    private static function guardInvoices(array $ids): void
    {
        // Draft invoices may reference a task before its own status changes.
        foreach (array_chunk($ids, 100) as $chunk) {
            $linked = Invoice::where(function (Builder $query) use ($chunk) {
                foreach ($chunk as $id) {
                    $query->orWhereJsonContains('data->finance21->taskIds', (string) $id);
                    if (is_int($id)) $query->orWhereJsonContains('data->finance21->taskIds', $id);
                }
            })->exists();
            abort_if($linked, 409, 'إحدى مهام الباقة مرتبطة بفاتورة. لم تُؤرشف الباقة أو أي من مهامها.');
        }
    }

    public static function create(User $actor, array $input): array
    {
        abort_unless(self::permissions($actor)['create'], 403);
        $values = Validator::make($input, [
            'name' => 'required|string|max:200',
            'customerId' => 'required|string|max:190',
            'targets' => 'required|array:post,reel,story|required_array_keys:post,reel,story',
            'targets.*' => 'required|integer:strict|between:0,999',
            'budget' => ['required', 'string', self::AMOUNT_FORMAT],
            'currency' => 'required|in:'.self::CURRENCIES,
            'notes' => 'nullable|string|max:3000',
            'requestId' => 'required|string',
        ])->validate();
        abort_unless(array_sum($values['targets']) > 0, 422, 'حدد محتوى واحداً على الأقل للباقة.');
        $values['budget'] = self::decimalAmount($values['budget']);

        $receipt = R19Store::commit($actor, 'customer-packages:create', $values, function (string $tx) use ($actor, $values) {
            abort_unless(self::permissions($actor)['create'], 403);
            $customer = self::activeCustomer($values['customerId']);
            abort_unless(CustomerWork::canReadCustomer($actor, $customer->document()), 403);

            $id = (string) Str::ulid();
            DB::table('sequences')->insertOrIgnore(['id' => 'customer-package', 'value' => 0]);
            $sequence = DB::table('sequences')->where('id', 'customer-package');
            $sequence->increment('value');
            R19Store::put(self::PREFIX.$id, [
                'id' => $id,
                'number' => sprintf('PKG-%06d', $sequence->value('value')),
                'customerId' => (string) $customer->id,
                'name' => trim($values['name']),
                'targets' => $values['targets'],
                'budget' => $values['budget'],
                'currency' => $values['currency'],
                'notes' => trim($values['notes'] ?? ''),
                'createdAt' => now()->toIso8601String(),
                'createdBy' => $actor->name,
            ], 0);
            Audit::record($actor, 'sales', 'customer-packages', $id, 'create', transaction: $tx);

            return ['id' => $id];
        });

        // A task creator without package access receives only the creation receipt.
        return self::permissions($actor)['view'] ? self::show($actor, $receipt['id']) : $receipt;
    }

    private static function activeCustomer(string $id): Customer
    {
        $customer = Customer::find($id);
        abort_unless($customer && empty($customer->data['deletedAt']) && ($customer->data['active'] ?? true)
            && filled($customer->data['name'] ?? null), 422, 'حدد عميلاً موجوداً ونشطاً.');

        return $customer;
    }

    public static function guardCustomerDeletion(string $customerId): void
    {
        abort_if(Setting::whereRaw('substr(id, 1, ?) = ?', [strlen(self::PREFIX), self::PREFIX])
            ->where('value->customerId', $customerId)->exists(), 409, 'العميل مرتبط بباقة ولا يمكن حذفه.');
    }

    /** Called under the same business lock as task creation, batches and cancellation restores. */
    public static function guardTask(User $actor, ?array $old, array &$task): void
    {
        $id = $task['customerPackageId'] ?? null;
        $type = $task['packageItemType'] ?? null;
        if ($old !== null) {
            abort_if($id !== ($old['customerPackageId'] ?? null) || $type !== ($old['packageItemType'] ?? null),
                403, 'يُحدّد ارتباط المهمة بالباقة عند إنشائها فقط.');
        }
        if ($id === null && $type === null) return;

        abort_unless(is_string($id) && Str::isUlid($id) && in_array($type, self::TYPES, true),
            422, 'حدد الباقة ونوع المحتوى معاً.');
        abort_if(PersonalTask::matches($task) || !empty($task['parentTaskId']) || !empty($task['sharedDistributionChild'])
            || !empty($task['sharedRootTaskId']) || !empty($task['sharedTeamContainer']),
            422, 'تُربط المهمة الرئيسية بالباقة مرة واحدة فقط.');
        if ($old !== null) {
            abort_unless(isset($task['status']), 422, 'حالة المهمة مطلوبة.');
            abort_if($task['status'] === 'invoiced' && !in_array($old['status'], TaskExecutionClock::APPROVED_STATUSES, true),
                422, 'اعتمد المهمة قبل الفوترة.');
            abort_if(($task['customerId'] ?? null) !== $old['customerId'] || ($task['customer'] ?? null) !== $old['customer'],
                403, 'لا يمكن تغيير عميل مهمة مرتبطة بباقة.');
            if (!Cancellation::cancelled($old) || Cancellation::cancelled($task)) return;
        } else {
            // RecordAccess::write also checks the normal task creation permission in its target department.
            abort_unless(self::permissions($actor)['link'], 403, 'لا تملك صلاحية ربط مهمة بباقة.');
            $task['status'] ??= 'in_progress';
            abort_unless(in_array($task['status'], ['new', 'in_progress'], true), 422, 'أنشئ مهمة قيد التنفيذ.');
        }
        $package = R19Store::get(self::PREFIX.$id);
        abort_unless($package && $package['id'] === $id, 422, 'الباقة غير موجودة.');
        abort_if(isset($package['archive']), 409, 'الباقة مؤرشفة ولا يمكن إضافة مهمة إليها أو استعادتها منفردة.');
        abort_unless(($task['customerId'] ?? null) === $package['customerId'], 422, 'عميل المهمة مختلف عن عميل الباقة.');
        $customer = self::activeCustomer($package['customerId']);
        abort_if(filled($task['customer'] ?? null) && $task['customer'] !== $customer->data['name'],
            422, 'اسم العميل لا يطابق الباقة.');
        $task['customer'] = $customer->data['name'];
        $used = self::linkedTasks([$id])->where('data->packageItemType', $type)->count();
        abort_if($used >= $package['targets'][$type], 409, 'اكتمل العدد المتفق عليه لهذا النوع من المحتوى في الباقة.');
    }

    /** A team container can still be open when its manager can only see the assigned leaves.
     * Verify the actual approvals after the entire transaction, not the client-side sharedReady flag. */
    public static function requireCompletedDistribution(string $id): void
    {
        $parents = [$id => true];
        do {
            $next = [];
            $rows = Task::whereIn('parent_id', array_map('strval', array_keys($parents)))->get([
                'id', 'parent_id', 'status', 'data->sharedTeamContainer as team', 'data->deletedAt as deletedAt',
                'data->employeeState as employeeState', 'data->returnedForRevision as returnedForRevision',
            ]);
            foreach ($rows as $row) {
                $task = $row->getAttributes();
                if (!empty($task['deletedAt']) || Cancellation::cancelled($task)) continue;
                unset($parents[$row->parent_id]);
                $container = filter_var($row->team, FILTER_VALIDATE_BOOLEAN);
                abort_unless($container || self::done($task), 422, 'أكمل جميع أدوار المهمة المشتركة أولاً.');
                $next[$row->id] = $container;
            }
            abort_if(in_array(true, $parents, true), 422, 'لا توجد أدوار مكتملة للمهمة المشتركة.');
            $parents = $next;
        } while ($parents);
    }

    private static function done(array $task): bool
    {
        return in_array($task['status'] ?? '', TaskExecutionClock::APPROVED_STATUSES, true)
            && ($task['employeeState'] ?? '') !== 'submitted'
            && !filter_var($task['returnedForRevision'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    private static function linkedTasks(array $ids): Builder
    {
        return Task::whereNull('parent_id')->whereIn('data->customerPackageId', $ids)
            ->whereNotIn('status', ['cancelled', 'canceled'])
            ->where(fn (Builder $q) => $q->whereNull('data->deletedAt')->orWhere('data->deletedAt', ''));
    }

    /** Compute progress from current task state, never from mutable counters or handoff history. */
    private static function project(array $packages, ?User $viewer = null): array
    {
        if (!$packages) return [];
        $customers = Customer::whereIn('id', array_unique(array_column($packages, 'customerId')))
            ->get(['id', 'data->name as customerName'])->pluck('customerName', 'id');
        $items = [];
        foreach ($packages as $package) {
            unset($package['_version']);
            $package = array_replace($package, self::balance($package) ?? []);
            $package['customer'] = $customers[$package['customerId']] ?? '';
            $package['counts'] = array_fill_keys(self::TYPES, ['created' => 0, 'done' => 0]);
            if ($viewer) $package['tasks'] = [];
            $items[$package['id']] = $package;
        }

        // Archived packages use the frozen counts and the read-only cancellation archive.
        if (isset($packages[0]['archive'])) return array_values($items);

        // Keep chat histories, attachments and billing data out of both projections.
        $fields = ['customerPackageId', 'packageItemType', 'employeeState', 'returnedForRevision'];
        if ($viewer) array_push($fields, 'title', 'department', 'assignee', 'assigneeId', 'taskNo', 'number');
        $columns = ['id', 'status', ...array_map(fn ($field) => "data->$field as $field", $fields)];
        $query = self::linkedTasks(array_keys($items));
        if ($viewer) $query->orderBy('created_at')->orderBy('id');
        foreach ($query->get($columns) as $row) {
            $id = $row->customerPackageId;
            $type = $row->packageItemType;
            // A departmental approval can leave the task in progress, awaiting the next handoff.
            $task = $row->getAttributes();
            $done = self::done($task);
            $items[$id]['counts'][$type]['created']++;
            if ($done) $items[$id]['counts'][$type]['done']++;
            if (!$viewer) continue;

            $task['department'] = $row->department;
            $canOpen = RecordAccess::readable($viewer, 'tasks', $task, 'details');
            $items[$id]['tasks'][] = [
                'id' => (string) $row->id,
                'taskNo' => (string) ($task['taskNo'] ?? $task['number'] ?? $row->id),
                'title' => $canOpen ? $task['title'] : '',
                'department' => $task['department'],
                'assignee' => $canOpen ? ($task['assignee'] ?? '') : '',
                'status' => $row->status,
                'employeeState' => $row->employeeState ?? '',
                'packageItemType' => $type,
                'done' => $done,
                'canOpen' => $canOpen,
            ];
        }
        return array_values($items);
    }
}
