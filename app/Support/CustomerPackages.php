<?php

namespace App\Support;

use App\Models\{Customer, Setting, Task, User};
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

    public static function index(User $actor): array
    {
        abort_unless(self::permissions($actor)['view'], 403);
        $packages = array_reverse(R19Store::prefixed(self::PREFIX));

        return ['items' => self::project($packages)];
    }

    public static function show(User $actor, string $id): array
    {
        abort_unless(self::permissions($actor)['view'], 403);
        $package = R19Store::get(self::PREFIX.$id);
        abort_unless($package && $package['id'] === $id, 404, 'الباقة غير موجودة.');

        return Setting::readOnlySnapshot(fn () => self::project([$package], $actor)[0]);
    }

    public static function create(User $actor, array $input): array
    {
        abort_unless(self::permissions($actor)['create'], 403);
        $values = Validator::make($input, [
            'name' => 'required|string|max:200',
            'customerId' => 'required|string|max:190',
            'targets' => 'required|array:post,reel,story|required_array_keys:post,reel,story',
            'targets.*' => 'required|integer:strict|between:0,999',
            'budget' => ['required', 'string', 'regex:/^[0-9]{1,12}(?:\.[0-9]{1,2})?$/D'],
            'currency' => 'required|in:USD,SYP,EUR,AED,SAR,LBP,JOD,TRY,EGP',
            'notes' => 'nullable|string|max:3000',
            'requestId' => 'required|string',
        ])->validate();
        abort_unless(array_sum($values['targets']) > 0, 422, 'حدد محتوى واحداً على الأقل للباقة.');
        [$whole, $fraction] = array_pad(explode('.', $values['budget']), 2, '');
        $values['budget'] = (ltrim($whole, '0') ?: '0').'.'.str_pad($fraction, 2, '0');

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
            $package['customer'] = $customers[$package['customerId']] ?? '';
            $package['counts'] = array_fill_keys(self::TYPES, ['created' => 0, 'done' => 0]);
            if ($viewer) $package['tasks'] = [];
            $items[$package['id']] = $package;
        }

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
