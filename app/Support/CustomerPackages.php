<?php

namespace App\Support;

use App\Models\{Customer, Invoice, Setting, Task, User};
use App\Services\R29\CustomerWork;
use App\Services\R34\{Cancellation, CancellationFinance, CommandContext};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\{DB, Validator};
use Illuminate\Support\Str;

/** A package is a customer agreement. Its deliverables are ordinary task roots. */
final class CustomerPackages
{
    use CustomerPackageBilling;
    use TaskCustomerCorrection;
    use CustomerPackageRevisions;
    use CustomerPackageReductions;

    private const PREFIX = '_mosh_private_customer_package_';
    private const TYPES = ['post', 'reel', 'story'];
    public const CURRENCIES = 'USD,SYP,EUR,AED,SAR,LBP,JOD,TRY,EGP';
    public const AMOUNT_FORMAT = 'regex:/^[0-9]{1,12}(?:\.[0-9]{1,2})?$/D';

    public static function decimalAmount(string $amount): string
    {
        [$whole, $fraction] = array_pad(explode('.', $amount), 2, '');
        return (ltrim($whole, '0') ?: '0').'.'.str_pad($fraction, 2, '0');
    }

    private static function packageId(array $task): ?string
    {
        $seen = [];
        while (empty($task['customerPackageId']) && !empty($task['parentTaskId'])) {
            $parent = (string) $task['parentTaskId'];
            abort_if(isset($seen[$parent]), 409, 'تعذّر تحديد عملة الباقة.');
            $seen[$parent] = true;
            $task = Task::whereKey($parent)->first(['data->customerPackageId as customerPackageId',
                'data->parentTaskId as parentTaskId'])?->getAttributes() ?? [];
        }
        return $task['customerPackageId'] ?? null;
    }

    public static function includesTask(array $task): bool
    {
        return !empty(self::packageId($task));
    }

    private static function publishingPackage(array $task): ?array
    {
        $id = self::packageId($task);
        return $id ? self::find($id) : null;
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

        $marketingTerm = DepartmentManagers::workCoverage()['manual'][SocialSubtaskFlow::MARKETING] ?? null;
        $canDistribute = $marketingTerm && $marketingTerm['delegateUserId'] === (string) $actor->id;
        $delegated = $marketingTerm && $marketingTerm['managerUserId'] === (string) $actor->id;
        $create = ($actor->active && !$actor->must_change && $actor->legacyTaskCreationGrant())
            || ($view && in_array($department, ['admin', 'sales'], true) && $actor->allows($department, 'create'));
        $pricing = $view && ($actor->root() || in_array($department, ['admin', 'sales', 'accounting'], true));

        return [
            'view' => $view || $canDistribute,
            ...(TaskPricing::canApprove($actor) ? ['reviewReductions' => true] : []),
            'create' => $create,
            'link' => $canDistribute || (!$delegated && $view && ($actor->root() || (in_array($department, ['admin', 'marketing'], true)
                && ($actor->legacyTaskCreationGrant() || $actor->allows($department, 'create'))))),
            'pricing' => $pricing,
            'price' => $view && ($actor->root() || ($create && in_array($department, ['admin', 'sales'], true))),
            'bill' => $view && ($actor->root() || (in_array($department, ['admin', 'accounting'], true)
                && $actor->allows('accounting', 'view') && $actor->allows('accounting', 'create'))),
        ];
    }

    public static function index(User $actor, bool $archived = false): array
    {
        abort_unless(self::permissions($actor)['view'], 403);
        $allowed = SalesCustomerAssignments::restricted($actor)
            ? array_fill_keys(SalesCustomerAssignments::ids($actor), true) : null;
        $packages = array_filter(R19Store::prefixed(self::PREFIX),
            static fn (array $pkg) => isset($pkg['archive']) === $archived
                && ($allowed === null || isset($allowed[$pkg['customerId'] ?? ''])));

        return ['items' => self::project(array_reverse($packages), $actor)];
    }

    private static function find(string $id, bool $archived = false): array
    {
        $package = R19Store::get(self::PREFIX.$id);
        abort_unless($package && $package['id'] === $id && isset($package['archive']) === $archived, 404);
        return $package;
    }

    public static function show(User $actor, string $id, bool $archived = false): array
    {
        $rights = self::permissions($actor);
        abort_unless($rights['view'] || (!$archived && isset($rights['reviewReductions'])), 403);
        return Setting::readOnlySnapshot(function () use ($actor, $id, $archived, $rights) {
            $package = self::find($id, $archived);
            abort_unless(SalesCustomerScope::assigned($actor, $package['customerId']), 404);
            abort_unless($rights['view'] || isset($package['latestReduction']), 403);
            $detail = self::project([$package], $actor, true)[0];
            if (!$archived) self::addReductionActions($actor, $package, $detail);
            if (!$archived) self::addRevisionActions($actor, $detail);
            if (!$archived && !isset($detail['finishedAt']) && self::allDelivered($detail['targets'], $detail['counts'])
                && self::canFinish($actor)) {
                $detail['finishVersion'] = $package['_version'];
            }
            if (!$archived && Cancellation::canArchive($actor)) {
                $detail['archivePreview'] = self::preview($actor, $package, self::taskTree($id, TaskQueueTransfer::canManageStore($actor)));
            }
            return $detail;
        });
    }

    private static function canFinish(User $actor): bool
    {
        return self::permissions($actor)['view'] && ($actor->root() || $actor->role_id === 'role_admin'
            || ManagerTaskDistribution::canDistribute($actor, SocialSubtaskFlow::MARKETING));
    }

    /** Move a completed agreement out of the current list without touching tasks or invoices. */
    public static function finish(User $actor, string $id, array $input): array
    {
        abort_unless(self::canFinish($actor), 403);
        $values = Validator::make($input, [
            'requestId' => 'required|string', 'version' => 'required|integer|min:1',
        ])->validate();
        R19Store::commit($actor, 'customer-packages:finish:'.$id, $values, function (string $tx) use ($actor, $id, $values) {
            abort_unless(self::canFinish($actor), 403);
            $package = self::find($id);
            abort_unless(SalesCustomerScope::assigned($actor, $package['customerId']), 404);
            abort_if(isset($package['finishedAt']) || $package['_version'] !== (int) $values['version'],
                409, 'تغيّرت الباقة. حدّث التفاصيل قبل الإنهاء.');
            ['counts' => $counts] = self::progress([$id]);
            abort_unless(self::allDelivered($package['targets'], $counts[$id]), 409, 'أكمل جميع بنود الباقة ومهامها قبل الإنهاء.');
            $finish = ['finishedAt' => now()->toIso8601String(), 'finishedBy' => $actor->name];
            R19Store::put(self::PREFIX.$id, $package + $finish, $package['_version']);
            Audit::record($actor, 'marketing', 'customer-packages', $id, 'finish', null, $finish, $tx);
            return ['id' => $id];
        });

        return self::show($actor, $id);
    }

    /** Read only the terms relevant to cancellation of a single deliverable. */
    public static function cancellationAgreement(string $id): ?array
    {
        $package = R19Store::get(self::PREFIX.$id);
        if (!$package || ($package['id'] ?? null) !== $id || isset($package['archive'])) return null;
        return array_intersect_key($package, array_flip(['id', '_version', 'spentAmount', 'currency']))
            + (isset($package['pricing']) ? ['pricing' => true] : []);
    }

    /** Only roots carry the package ID. Include legacy parent links for the administrative review. */
    private static function taskTree(string $id, bool $adminArchive = false): array
    {
        $columns = ['id', 'parent_id', 'version', 'status', 'data->employeeState as state',
            'data->socialFlow->stage as stage', 'data->deletedAt as deletedAt'];
        $level = Task::where('data->customerPackageId', $id)
            ->when(!$adminArchive, fn ($q) => $q->whereNull('parent_id'))->get($adminArchive ? ['*'] : $columns);
        $tasks = [];
        $parents = [];
        while ($level->isNotEmpty()) {
            $next = [];
            foreach ($level as $row) {
                abort_if(isset($tasks[$row->id]), 409, 'تداخلت فروع الباقة. راجع ارتباط المهام أولاً.');
                if ($adminArchive) {
                    $parent = (string) (($row->data['parentTaskId'] ?? '') ?: $row->parent_id);
                    abort_if(($row->parent_id && (string) $row->parent_id !== $parent)
                        || ($parents ? !in_array($parent, $parents, true) : $parent !== '')
                        || (string) ($row->data['id'] ?? $row->id) !== (string) $row->id,
                        409, 'راجع ارتباط مهام الباقة قبل الأرشفة.');
                }
                $tasks[$row->id] = $row;
                $next[] = (string) $row->id;
            }
            $parents = $next;
            if ($adminArchive) {
                $level = collect(TaskReadQuery::forDatabase()->childrenOf($parents, forCancellation: true));
                continue;
            }
            $level = collect();
            foreach (array_chunk($parents, 400) as $ids) {
                $level = $level->concat(Task::whereIn('parent_id', $ids)->get($columns));
            }
        }
        // Never overwrite the original cancellation record of a replaced deliverable.
        return array_filter($tasks, static fn (Task $t) => !$t->deletedAt && !Cancellation::cancelled($t->getAttributes())
            && (!$adminArchive || (empty($t->data['deletedAt']) && !Cancellation::cancelled($t->data))));
    }

    private static function preview(User $actor, array $package, array $tasks): array
    {
        $roots = $review = 0;
        $versions = [];
        foreach ($tasks as $task) {
            if ($task->parent_id === null && empty($task->data['parentTaskId'])) $roots++;
            if (($task->state ?? $task->data['employeeState'] ?? null) === 'submitted' || in_array($task->stage ?? $task->data['socialFlow']['stage'] ?? null,
                ['production_review', 'requester_review', 'production_approval', 'approval'], true)) $review++;
            $versions[(string) $task->id] = $task->version;
        }
        ksort($versions);
        $preview = ['roots' => $roots, 'branches' => count($tasks) - $roots, 'review' => $review];
        $consent = [$package['id'], $package['_version'], $versions];
        if (TaskQueueTransfer::canManageStore($actor)) {
            $finance = CancellationFinance::review($tasks, $package);
            $preview['reasonRequired'] = true;
            if ($finance->blockedReason) $preview['blockedReason'] = $finance->blockedReason;
            elseif ($finance->priced || $finance->reversed) {
                $preview['pricingWarning'] = trim(($finance->priced ? 'ستتوقف فوترة هذه الباقة وتُؤرشف كل مهامها. سيبقى التسعير الأصلي محفوظاً. ' : '')
                    .($finance->reversed ? CancellationFinance::REVERSED : ''));
            }
            $consent[] = [$actor->id, $finance->versions, $finance->priced];
        }
        return $preview + ['key' => R19Store::hash($consent)];
    }

    public static function archive(User $actor, string $id, array $input): array
    {
        abort_unless(self::permissions($actor)['view'] && Cancellation::canArchive($actor), 403);
        $values = Validator::make($input, [
            'requestId' => 'required|string', 'previewKey' => 'required|string|size:64',
            'reason' => 'nullable|string|max:500', 'confirmPricing' => 'sometimes|boolean:strict',
        ])->validate();

        return R19Store::commit($actor, 'customer-packages:archive:'.$id, $values, function (string $tx) use ($actor, $id, $values) {
            abort_unless(self::permissions($actor)['view'] && Cancellation::canArchive($actor), 403);
            $package = self::find($id);
            abort_unless(SalesCustomerScope::assigned($actor, $package['customerId']), 404);
            $admin = TaskQueueTransfer::canManageStore($actor);
            $tasks = self::taskTree($id, $admin);
            $preview = self::preview($actor, $package, $tasks);
            if (isset($preview['blockedReason'])) abort(409, $preview['blockedReason']);
            abort_unless(hash_equals($preview['key'], $values['previewKey']), 409,
                'تغيّرت مهام الباقة. حدّث التفاصيل وراجع العدد قبل تأكيد الأرشفة.');
            if (!$admin) self::guardInvoices(array_keys($tasks));
            $reason = trim($values['reason'] ?? '');
            abort_if($admin && mb_strlen($reason) < 3, 422, 'اكتب سبب أرشفة الباقة.');
            if (isset($preview['pricingWarning'])) {
                abort_unless(($values['confirmPricing'] ?? false) === true, 409, 'راجع الأثر المالي وأكّد أرشفة الباقة.');
                $preview['pricingConfirmed'] = true;
            }
            $note = 'أرشفة الباقة '.$package['number'].($reason !== '' ? ' — '.$reason : '');
            Cancellation::archivePackageTasks($actor, $id, array_reverse($tasks), $note, $tx);

            unset($preview['key'], $preview['reasonRequired'], $preview['pricingWarning']);
            $package['archive'] = $preview + [
                'at' => now()->toIso8601String(), 'by' => $actor->name, 'reason' => $reason,
            ];
            R19Store::put(self::PREFIX.$id, $package, $package['_version']);
            Audit::record($actor, 'sales', 'customer-packages', $id, 'archive', null, $package['archive'], $tx);
            return ['id' => $id, 'archived' => true];
        });
    }

    private static function guardInvoices(array $ids, bool $billing = false): void
    {
        abort_if(self::hasTaskInvoices($ids, $billing), 409, 'إحدى مهام الباقة مرتبطة بفاتورة.');
    }

    private static function invoicesReferencingTasks(array $ids): Builder
    {
        return Invoice::where(function (Builder $query) use ($ids) {
            foreach ($ids as $id) {
                $query->orWhereJsonContains('data->finance21->taskIds', (string) $id);
                if (is_int($id)) $query->orWhereJsonContains('data->finance21->taskIds', $id);
            }
        });
    }

    /** Draft invoices may reference a task before its own status changes. */
    public static function hasTaskInvoices(array $ids, bool $ignoreCancelled = false): bool
    {
        foreach (array_chunk($ids, 100) as $chunk) {
            $linked = self::invoicesReferencingTasks($chunk)
                ->when($ignoreCancelled, fn (Builder $q) => $q->where(fn (Builder $states) =>
                $states->whereNull('data->finance21->status')->orWhere('data->finance21->status', '!=', 'cancelled')))->exists();
            if ($linked) return true;
        }
        return false;
    }

    public static function create(User $actor, array $input): array
    {
        abort_unless(self::permissions($actor)['create'], 403);
        $hasPricing = array_key_exists('serviceFee', $input) || array_key_exists('adFee', $input);
        abort_if($hasPricing && !self::permissions($actor)['price'], 403);
        $values = Validator::make($input, [
            'name' => 'required|string|max:200',
            'customerId' => 'required|string|max:190',
            'targets' => 'required|array:post,reel,story|required_array_keys:post,reel,story',
            'targets.*' => 'required|integer:strict|between:0,999',
            'budget' => ['required', 'string', self::AMOUNT_FORMAT],
            'currency' => 'required|in:'.self::CURRENCIES,
            'notes' => 'nullable|string|max:3000',
            'requestId' => 'required|string',
            ...($hasPricing ? self::priceRules() : []),
        ])->validate();
        abort_unless(array_sum($values['targets']) > 0, 422, 'حدد محتوى واحداً على الأقل للباقة.');
        $values['budget'] = self::decimalAmount($values['budget']);

        $receipt = R19Store::commit($actor, 'customer-packages:create', $values, function (string $tx) use ($actor, $values, $hasPricing) {
            abort_unless(self::permissions($actor)['create'], 403);
            abort_if($hasPricing && !self::permissions($actor)['price'], 403);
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
                ...($hasPricing ? ['pricing' => self::prices($values, $values)] : []),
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

    private static function reopenableRoot(array $task): bool
    {
        $id = $task['customerPackageId'] ?? '';
        return is_string($id) && Str::isUlid($id) && in_array($task['packageItemType'] ?? '', self::TYPES, true)
            && ($task['department'] ?? '') === 'المهمات' && ($task['employeeState'] ?? '') === 'finished'
            && in_array($task['status'] ?? '', ['completed', 'in_progress'], true)
            && empty($task['assigneeId']) && empty($task['assignee']) && empty($task['parentTaskId'])
            && empty($task['archivedAt']) && empty($task['deletedAt']) && !PersonalTask::matches($task)
            && empty($task['workTiming']['activeStartedAt']) && empty($task['workTiming']['activeSession'])
            && empty($task['workTiming']['active_started_at']) && empty($task['workTiming']['active_session'])
            && empty($task['sharedDistributionRoot']) && empty($task['sharedDistributionChild'])
            && empty($task['sharedTeamContainer']) && empty($task['sharedRootTaskId'])
            && ($task['sharedNodeType'] ?? '') !== 'team'
            && !in_array($task['assignmentMode'] ?? '', ['shared','shared_team'], true)
            && (empty($task['socialFlow']) || ($task['socialFlow']['stage'] ?? '') === 'completed')
            && (empty($task['followUp']) || ($task['followUp']['stage'] ?? '') === 'completed')
            && empty($task['followUp']['pendingReviews']) && ($task['keyAccountFlow']['status'] ?? '') !== 'pending';
    }

    /** Recheck the agreement and its live invoices under the business lock before reassignment. */
    public static function requireReopenable(array $task): void
    {
        abort_unless(self::reopenableRoot($task), 409, 'إعادة الفتح متاحة لمهمة باقة رئيسية منتهية في قسم المهمات فقط.');
        $id = $task['customerPackageId'];
        $package = R19Store::get(self::PREFIX.$id);
        abort_unless($package && ($package['id'] ?? '') === $id && !isset($package['archive'])
            && ($package['customerId'] ?? null) === ($task['customerId'] ?? ''),
            409, 'تحقّق من ارتباط المهمة بباقة نشطة للعميل نفسه.');
        ['counts' => $counts] = self::progress([$id]);
        abort_if(self::complete($package['targets'], $counts[$id]), 409, 'اكتملت الباقة ولا يمكن إعادة فتح مهامها.');
        abort_if(!empty($task['finance21InvoiceId']) || !empty($task['finance21ExternalInvoice']) || self::invoices([$id]),
            409, 'ترتبط الباقة بفاتورة أو مسودة. راجع المحاسبة قبل إعادة فتح المهمة.');
        // Legacy drafts can reference only a task or one of its children, without a package ID.
        self::guardInvoices(array_keys(self::taskTree($id)), true);
        abort_if(self::incompleteRoots([(string) $task['id'] => false]), 409, 'أكمل المهام الفرعية أولاً.');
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
        if ($id === null && $type === null) {
            if (!empty($task['parentTaskId']) || !empty($old['parentTaskId'])) self::guardBilledWork($old, $task);
            return;
        }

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
            if (($old['department'] ?? '') === 'المهمات' && ($old['employeeState'] ?? '') === 'finished'
                && in_array($old['status'] ?? '', ['completed','in_progress'], true)
                && in_array($task['status'], ['new','in_progress'], true)
                && (($old['status'] ?? '') !== $task['status'] || ($task['employeeState'] ?? '') !== 'finished'
                    || ($task['department'] ?? '') !== $old['department'] || !empty($task['assigneeId']) || !empty($task['assignee']))) {
                abort_unless(CommandContext::permits(TaskQueueTransfer::REOPEN_PACKAGE, (string) $task['id']),
                    403, 'استخدم إعادة فتح للتعديل من إجراءات مهمة الباقة.');
                unset($task['completedAt'], $task['completedBy'], $task['closedFromDepartment'], $task['closedAt'],
                    $task['closedBy'], $task['followUpFromDepartment']);
            }
            self::guardBilledWork($old, $task);
            if (!Cancellation::cancelled($old) || Cancellation::cancelled($task)) return;
        } else {
            // RecordAccess::write also checks the normal task creation permission in its target department.
            abort_unless(self::permissions($actor)['link'], 403, 'لا تملك صلاحية ربط مهمة بباقة.');
            $task['status'] ??= 'in_progress';
            abort_unless(in_array($task['status'], ['new', 'in_progress'], true), 422, 'أنشئ مهمة قيد التنفيذ.');
            abort_if(!empty($task['finance21InvoiceId']) || !empty($task['finance21ExternalInvoice']), 409,
                'لا يمكن فوترة مهمة من الباقة على حدة.');
        }
        $package = R19Store::get(self::PREFIX.$id);
        abort_unless($package && $package['id'] === $id, 422, 'الباقة غير موجودة.');
        abort_unless(SalesCustomerScope::assigned($actor, $package['customerId']), 403);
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
        abort_if(self::incompleteRoots([$id => true]), 422, 'أكمل جميع أدوار المهمة المشتركة أولاً.');
    }

    /** Check all approved roots one level at a time. Shared containers must have a live child. */
    private static function incompleteRoots(array $roots): array
    {
        $parents = array_combine(array_keys($roots), array_keys($roots));
        $required = array_filter($roots);
        $incomplete = [];
        while ($parents) {
            $next = [];
            $containers = [];
            foreach (array_chunk(array_keys($parents), 400) as $ids) {
                $rows = Task::whereIn('parent_id', array_map('strval', $ids))->get([
                    'id', 'parent_id', 'status', 'data->sharedTeamContainer as team', 'data->deletedAt as deletedAt',
                    'data->employeeState as employeeState', 'data->returnedForRevision as returnedForRevision',
                    'data->socialFlow->stage as socialStage',
                ]);
                foreach ($rows as $row) {
                    $task = $row->getAttributes();
                    if (!empty($task['deletedAt']) || Cancellation::cancelled($task)) continue;
                    unset($required[$row->parent_id]);
                    $root = $parents[$row->parent_id];
                    if (filter_var($row->team, FILTER_VALIDATE_BOOLEAN)) $containers[$row->id] = true;
                    elseif (!self::done($task)) $incomplete[$root] = true;
                    $next[$row->id] = $root;
                }
            }
            foreach ($required as $id => $_) $incomplete[$parents[$id]] = true;
            $parents = $next;
            $required = $containers;
        }
        return $incomplete;
    }

    private static function done(array $task): bool
    {
        return in_array($task['status'] ?? '', TaskExecutionClock::APPROVED_STATUSES, true)
            && ($task['employeeState'] ?? '') !== 'submitted'
            && (empty($task['socialStage']) || $task['socialStage'] === 'completed')
            && !filter_var($task['returnedForRevision'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    private static function linkedTasks(array $ids): Builder
    {
        return Task::whereNull('parent_id')->whereIn('data->customerPackageId', $ids)
            ->whereNotIn('status', ['cancelled', 'canceled'])
            ->where(fn (Builder $q) => $q->whereNull('data->deletedAt')->orWhere('data->deletedAt', ''));
    }

    private static function complete(array $targets, array $counts): bool
    {
        foreach (self::TYPES as $type) {
            if ($counts[$type]['done'] < $targets[$type]) return false;
        }
        return true;
    }

    private static function allDelivered(array $targets, array $counts): bool
    {
        if (array_sum($targets) < 1) return false;
        foreach (self::TYPES as $type) {
            if ($counts[$type]['created'] !== $targets[$type] || $counts[$type]['done'] !== $targets[$type]) return false;
        }
        return true;
    }

    /** Use the same live approvals (including child work) for display and reopening. */
    private static function progress(array $ids, bool $details = false): array
    {
        $counts = array_fill_keys($ids, array_fill_keys(self::TYPES, ['created' => 0, 'done' => 0]));
        // Keep chat histories, attachments and billing data out of both projections.
        $fields = ['customerPackageId', 'packageItemType', 'employeeState', 'returnedForRevision', 'sharedDistributionRoot'];
        if ($details) array_push($fields, 'title', 'customerId', 'department', 'assignee', 'assigneeId', 'taskNo', 'number');
        $columns = ['id', 'status', 'data->socialFlow->stage as socialStage',
            ...array_map(fn ($field) => "data->$field as $field", $fields)];
        $query = self::linkedTasks($ids);
        if ($details) $query->orderBy('created_at')->orderBy('id');
        $rows = $query->get($columns);
        $approved = $blocked = [];
        foreach ($rows as $row) {
            if (self::done($row->getAttributes())) $approved[$row->id] = filter_var($row->sharedDistributionRoot, FILTER_VALIDATE_BOOLEAN);
            if (in_array($row->status, ['invoiced', 'archived_invoiced', 'archived_no_invoice'], true)) $blocked[$row->customerPackageId] = true;
        }
        $approved = array_diff_key($approved, self::incompleteRoots($approved));
        foreach ($rows as $row) {
            $counts[$row->customerPackageId][$row->packageItemType]['created']++;
            if (isset($approved[$row->id])) $counts[$row->customerPackageId][$row->packageItemType]['done']++;
        }
        return compact('counts', 'rows', 'approved', 'blocked');
    }

    /** Compute progress from current task state, never from mutable counters or handoff history. */
    private static function project(array $packages, User $viewer, bool $details = false): array
    {
        if (!$packages) return [];
        $customers = Customer::whereIn('id', array_unique(array_column($packages, 'customerId')))
            ->get(['id', 'data->name as customerName'])->pluck('customerName', 'id');
        $items = [];
        $pricing = self::permissions($viewer)['pricing'];
        foreach ($packages as $package) {
            if ($pricing) {
                $package['version'] = $package['_version'];
                $package['billingStatus'] = isset($package['pricing']) ? 'pending' : 'unpriced';
                $package += $package['pricing'] ?? [];
            }
            if (!isset($package['archive']) && ($package['latestReduction']['status'] ?? '') === 'pending') {
                $package['pendingReduction'] = true;
            }
            unset($package['_version'], $package['pricing'], $package['latestReduction']);
            $package = array_replace($package, self::balance($package) ?? []);
            $package['customer'] = $customers[$package['customerId']] ?? '';
            $package['counts'] = array_fill_keys(self::TYPES, ['created' => 0, 'done' => 0]);
            if ($details) $package['tasks'] = [];
            $items[$package['id']] = $package;
        }

        // Archived packages use the frozen counts and the read-only cancellation archive.
        if (isset($packages[0]['archive'])) return array_values($items);

        ['counts' => $counts, 'rows' => $rows, 'approved' => $approved, 'blocked' => $blocked] =
            self::progress(array_keys($items), $details);
        foreach ($counts as $id => $values) {
            $items[$id]['counts'] = $values;
            // Surface incomplete work in the current list even if a deliverable was removed later.
            if (isset($items[$id]['finishedAt']) && !self::allDelivered($items[$id]['targets'], $values)) {
                unset($items[$id]['finishedAt'], $items[$id]['finishedBy']);
            }
        }
        // The marketing manager can identify completed deliverables even after
        // they leave Marketing. Opening a task still requires its own permission.
        $canIdentifyCompleted = $details && $approved && self::canManageRevisions($viewer);
        if ($details) foreach ($rows as $row) {
            $id = $row->customerPackageId;
            $type = $row->packageItemType;
            $task = $row->getAttributes();
            $done = isset($approved[$row->id]);
            $task['department'] = $row->department;
            $canOpen = RecordAccess::readable($viewer, 'tasks', $task, 'details');
            $showTitle = $canOpen || ($done && $canIdentifyCompleted && $task['customerId'] === $items[$id]['customerId']);
            $items[$id]['tasks'][] = [
                'id' => (string) $row->id,
                'taskNo' => (string) (($task['taskNo'] ?? '') ?: (($task['number'] ?? '') ?: $row->id)),
                'title' => $showTitle ? $task['title'] : '',
                'department' => $task['department'],
                'assignee' => $canOpen ? ($task['assignee'] ?? '') : '',
                'status' => $row->status,
                'employeeState' => $row->employeeState ?? '',
                'packageItemType' => $type,
                'done' => $done,
                'canOpen' => $canOpen,
            ];
        }
        if ($pricing) {
            $invoices = self::invoices(array_keys($items));
            foreach ($items as $id => $item) {
                if (isset($invoices[$id])) {
                    $items[$id]['invoice'] = $invoices[$id];
                    $items[$id]['billingStatus'] = $invoices[$id]['status'] === 'posted' ? 'invoiced' : 'draft';
                    continue;
                }
                if ($item['billingStatus'] === 'pending' && !isset($blocked[$id]) && self::allDelivered($item['targets'], $item['counts'])) {
                    $items[$id]['billingStatus'] = 'ready';
                }
            }
        }
        return array_values($items);
    }
}
