<?php

namespace App\Support;

use App\Models\{Setting, Task, User};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Arr;

final class TaskReadQuery
{
    public function __construct(private readonly bool $mysql)
    {
    }

    public static function forDatabase(): self
    {
        return new self(in_array((new Task)->getConnection()->getDriverName(), ['mysql', 'mariadb'], true));
    }

    /** Refine a personal-owner predicate before adding any shared assignments.
     * Keep manager-only queues visible to the current manager after handover and
     * drop them from a previous manager's inbox even without a task mutation. */
    private static function routeManagerQueues(Builder|QueryBuilder $owners, User $user): void
    {
        $managerMap = DepartmentManagers::workEffective();
        if (!$managerMap) return;
        $managed = array_keys($managerMap, (string) $user->employee_id, true);
        $others = array_diff(array_keys($managerMap), $managed);
        $column = \Illuminate\Support\Facades\DB::raw(SocialDepartments::taskColumn());
        $queue = static fn ($query, $departments) => $query
            ->whereNotNull('status')->where('status', 'in_progress')
            ->whereNotNull('employee_id')->whereNotNull($column)->whereIn($column, $departments)
            ->whereNull('data->deletedAt')->whereNull('data->archivedAt')
            ->where(fn ($slot) => $slot
                ->where(fn ($social) => $social->whereNotNull('data->socialFlow->stage')
                    ->whereIn('data->socialFlow->stage', ManagerTaskDistribution::REVIEW_STAGES))
                ->orWhere(fn ($follow) => $follow->whereNotNull('data->followUp->stage')
                    ->whereIn('data->followUp->stage', ManagerTaskDistribution::FOLLOW_UP_MANAGER_STAGES)));
        if ($others) $owners->whereNot(fn ($other) => $queue($other, $others));
        if ($managed) $owners->orWhere(fn ($mine) => $queue($mine, $managed));
    }

    // Key Accounts share the queue until claim. Production staff leave it individually.
    private static function includeSocialQueue(Builder|QueryBuilder $owners, User $user, string $action = 'list'): void
    {
        self::routeManagerQueues($owners, $user);
        if ($user->active && !$user->must_change && $user->employee) {
            $departments = array_filter(SocialSubtaskFlow::productionDepartments($user), fn ($department) =>
                BusinessRules::taskEmployeeEligible($user->employee, $department)
                && RecordAccess::taskDepartmentAccess($user, $department, $action) !== 'none');
            if ($departments) {
                $owners->orWhere(fn ($queue) => $queue->where('status', 'in_progress')
                    ->whereIn(\Illuminate\Support\Facades\DB::raw(SocialDepartments::taskColumn()), $departments)
                    ->where('data->socialFlow->stage', 'production')
                    ->whereJsonContains('data->socialFlow->pendingProductionIds', (string) $user->employee_id));
            }
        }
        if (!SocialSubtaskFlow::canReceiveSocialTasks($user)
            || ($action !== 'details' && RecordAccess::taskDepartmentAccess($user, SocialSubtaskFlow::MARKETING, $action) === 'none')) return;
        $owners->orWhere(fn ($queue) => $queue->where('status', 'in_progress')
            ->whereRaw(SocialDepartments::taskColumn().' = ?', [SocialSubtaskFlow::MARKETING])
            ->where(fn ($eligible) => $eligible->where(fn ($unclaimed) => $unclaimed
                ->where('data->employeeState', 'new')
                ->where('data->socialFlow->stage', 'key_account')
                ->whereJsonLength('data->socialFlow->keyAccountIds', '>', 1)
                ->whereJsonContains('data->socialFlow->keyAccountIds', (string) $user->employee_id))
                ->orWhere(fn ($review) => $review->whereNull('parent_id')
                    ->where('data->socialFlow->stage', 'approval')
                    ->where('data->socialFlow->keyAccountId', (string) $user->employee_id))));
    }

    public static function assignedInbox(Builder|QueryBuilder $query, User $user): Builder|QueryBuilder
    {
        return $query->where(function ($owners) use ($user) {
            $owners->where('employee_id', $user->employee_id);
            self::includeSocialQueue($owners, $user, 'details');
        });
    }

    public function visibleTo(User $user, array $filters = []): Builder
    {
        $query = $this->undeleted();
        $department = $this->scalar('department');
        $status = $this->scalar('status');

        if (($filters['view'] ?? null) === 'main') {
            abort_unless($user->canOpenTasksSection(), 403);
            $parent = $this->scalar('parentTaskId');
            $query->whereNull('parent_id')
                ->whereRaw("COALESCE($parent, '') IN ('', '0')")
                ->whereRaw("COALESCE($status, '') NOT IN (?, ?, ?, ?)", ['archived_invoiced', 'archived_no_invoice', 'cancelled', 'canceled']);
        }

        if (($filters['scope'] ?? null) === 'mine') {
            // The explicit resource scope historically uses employeeId before assigneeId.
            $owner = $this->binary('COALESCE('.$this->scalar('employeeId').', '.$this->scalar('assigneeId').", '')");
            $query->where(function (Builder $owners) use ($owner, $user) {
                $owners->whereRaw("$owner = ?", [(string)$user->employee_id]);
                self::includeSocialQueue($owners, $user);
            });
            if (!$user->employee_id) $query->whereRaw('1 = 0');
        } elseif (($filters['scope'] ?? null) === 'department') {
            $query->whereRaw($this->binary("COALESCE($department, '')").' = ?', [$user->department]);
        }

        foreach ($filters['filter'] ?? [] as $field => $value) {
            $query->whereRaw($this->binary('COALESCE('.$this->field($field).", '')").' = ?', [(string)$value]);
        }
        $date = 'COALESCE('.$this->scalar('date').', '.$this->scalar('createdDate').', SUBSTR('.$this->scalar('createdAt').", 1, 10), '')";
        if (!empty($filters['from'])) $query->whereRaw("$date >= ?", [$filters['from']]);
        if (!empty($filters['to'])) $query->whereRaw("$date <= ?", [$filters['to']]);

        if (!$user->active) return $query->whereRaw('1 = 0');
        if (PurchaseExecutiveReview::isReviewer($user)) {
            $ordinary = clone $query;
            $this->restrictAccess($ordinary, $user, $department);
            $query->where(function (Builder $allowed) use ($ordinary, $department, $status) {
                $allowed->whereIn('tasks.id', $ordinary->select('tasks.id'))
                    ->orWhere(function (Builder $pending) use ($department, $status) {
                        $pending->whereRaw($this->binary($department).' = ?', [PurchaseExecutiveReview::DEPARTMENT])
                            ->whereRaw($this->binary($this->scalar('assigneeId')).' = ?', [PurchaseExecutiveReview::ASSIGNEE_ID])
                            ->whereRaw("$status = ?", ['in_progress'])
                            ->whereRaw($this->scalar('employeeState').' = ?', ['submitted']);
                    });
            });
        } else {
            $this->restrictAccess($query, $user, $department);
        }

        if (!empty($filters['q'])) {
            $text = $this->mysql ? 'CAST(data AS CHAR CHARACTER SET utf8mb4)' : 'CAST(data AS TEXT)';
            $needle = mb_strtolower($filters['q']);
            $find = $this->mysql ? 'LOCATE(?, LOWER(%s) COLLATE utf8mb4_bin)' : 'INSTR(LOWER(%s), ?)';
            $query->where(function (Builder $search) use ($text, $needle, $find) {
                $search->whereRaw(sprintf($find, $text).' > 0', [$needle])
                    ->orWhereRaw(sprintf($find, 'id').' > 0', [$needle]);
                if (!$this->mysql) {
                    // SQLite may store escaped JSON. Search decoded keys and scalar values.
                    $search->orWhereExists(fn($tree) => $tree->selectRaw('1')->fromRaw('json_tree(tasks.data) AS task_search')
                        ->whereRaw('INSTR(LOWER(CAST(task_search.atom AS TEXT)), ?) > 0 OR INSTR(LOWER(CAST(task_search.key AS TEXT)), ?) > 0',
                            [$needle, $needle]));
                }
                else {
                    // MariaDB keeps JSON as text, so decode the main visible fields as well.
                    foreach (['taskNo', 'number', 'title', 'customer', 'department', 'assignee', 'description', 'notes', 'origin'] as $field) {
                        $search->orWhereRaw(sprintf($find, $this->scalar($field)).' > 0', [$needle]);
                    }
                }
            });
        }

        return $query;
    }

    private function restrictAccess(Builder $query, User $user, string $department): void
    {
        if ($user->root()) return;

        $scope = $user->taskScope();
        $owner = $this->taskOwner();
        $employee = (string)$user->employee_id;

        if ($scope === 'mine') {
            if ($employee === '') {
                $query->whereRaw('1 = 0');
                return;
            }
            $acting = DepartmentManagers::workActingDepartments($user);
            $query->where(function (Builder $candidates) use ($acting, $department, $owner, $employee, $user) {
                $candidates->whereRaw("$owner = ?", [$employee]);
                self::includeSocialQueue($candidates, $user);
                if ($acting) $candidates->orWhere(fn (Builder $cover) => $this->whereDepartments($cover, $department, $acting));
            });
            if (!$acting && empty($user->data['moduleOverrides'])) return;
        }

        if ($scope === 'department') {
            $managed = array_keys(array_filter(
                DepartmentManagers::workEffective(),
                fn($id) => $employee !== '' && (string)$id === $employee
            ));
            $departments = array_unique(array_merge([(string)$user->department], $managed));
            if (in_array('', $departments, true)) $departments[] = null;
            $query->where(function (Builder $candidates) use ($department, $departments, $owner, $employee, $user) {
                $this->whereDepartments($candidates, $department, $departments);
                if ($employee !== '') $candidates->orWhere(function (Builder $extra) use ($owner, $employee, $user) {
                    $extra->whereRaw("$owner = ?", [$employee]);
                    self::includeSocialQueue($extra, $user);
                });
            });
        }

        // Department values (including custom legacy departments) use the same role
        // policy as task details. The query returns only the distinct keys, never documents.
        $values = (clone $query)->distinct()->toBase()
            ->selectRaw($this->binary($department).' AS access_department')->pluck('access_department');
        $all = [];
        $mine = [];
        foreach ($values as $value) {
            $access = RecordAccess::taskDepartmentAccess($user, $value);
            if ($access === 'all') $all[] = $value;
            if ($access === 'mine' && $employee !== '') $mine[] = $value;
        }
        if (!$all && !$mine) {
            $query->whereRaw('1 = 0');
            return;
        }

        $query->where(function (Builder $visible) use ($department, $all, $mine, $owner, $employee, $scope, $user) {
            if ($all) $visible->where(fn(Builder $allRows) => $this->whereDepartments($allRows, $department, $all));
            if ($mine) {
                $visible->orWhere(function (Builder $ownRows) use ($department, $mine, $owner, $employee, $scope, $user) {
                    if ($scope !== 'mine') $ownRows->where(function (Builder $owners) use ($owner, $employee, $user) {
                        $owners->whereRaw("$owner = ?", [$employee]);
                        self::includeSocialQueue($owners, $user);
                    });
                    $ownRows->where(fn(Builder $ownDepartments) => $this->whereDepartments($ownDepartments, $department, $mine));
                });
            }
        });
    }

    private function whereDepartments(Builder $query, string $department, array $values): void
    {
        $names = array_values(array_filter($values, fn($value) => $value !== null));
        if ($names) {
            $placeholders = implode(', ', array_fill(0, count($names), '?'));
            $query->whereRaw($this->binary($department)." IN ($placeholders)", $names);
        }
        if (in_array(null, $values, true)) $query->orWhereRaw("$department IS NULL");
    }

    // Both task lists have their own permission boundaries. Only derive names from
    // the already scoped query, before narrowing the list to a single customer.
    public function filterCustomer(Builder $query, array $filters): array
    {
        $name = $this->binary('TRIM('.$this->scalar('customer').')');
        $meta = [];
        if (!empty($filters['includeCustomers'])) {
            $meta['customers'] = (clone $query)->reorder()->toBase()
                ->whereRaw("$name <> ''")->distinct()->selectRaw("$name AS customer_name")
                ->pluck('customer_name')->all();
        }
        $customer = trim($filters['customer'] ?? '');
        if ($customer !== '') $query->whereRaw("$name = ?", [$customer]);
        return $meta;
    }

    public function ordered(Builder $query, array $filters = []): Builder
    {
        $urgent = $this->scalar('isUrgent');
        $legacyUrgent = $this->scalar('urgent');
        $priority = $this->scalar('priority');
        $query->orderByRaw("CASE WHEN ".$this->exists('isUrgent')." THEN COALESCE($urgent, '') NOT IN ('', '0')
            WHEN ".$this->exists('urgent')." THEN COALESCE($legacyUrgent, '') NOT IN ('', '0')
            ELSE COALESCE($priority, '') = 'urgent' END DESC");
        if (!empty($filters['sort'])) {
            $sort = 'COALESCE('.$this->field($filters['sort']).", '')";
            $order = ($filters['order'] ?? '') === 'desc' ? 'DESC' : 'ASC';
            $query->orderByRaw($this->binary($sort)." $order");
        }
        return $query->orderBy('created_at')->orderBy('id');
    }

    public function companyTracking(User $user, array $filters): Builder
    {
        abort_unless($user->canTrackCompanyTasks(), 403);

        $status = $this->scalar('status');
        $query = $this->undeleted()->whereRaw("COALESCE($status, '') NOT IN (?, ?)", ['cancelled', 'canceled']);
        if (data_get($user->data, 'globalOverrides.viewArchive') === false) {
            $query->whereRaw("COALESCE($status, '') NOT IN (?, ?, ?)", ['archived', 'archived_invoiced', 'archived_no_invoice']);
        }

        $completedPackagesOnly = $user->completedPackageTasksOnly();
        if ($completedPackagesOnly) {
            $this->completedPackageServices($query);
        }

        // The account opt-in grants a limited company summary for completed package services.
        $overrides = $completedPackagesOnly ? [] : ($user->data['moduleOverrides'] ?? []);
        $blockedModules = array_filter($overrides, static fn ($actions) =>
            ($actions['view'] ?? null) === false || ($actions['list'] ?? null) === false);
        if ($blockedModules) {
            $department = $this->scalar('department');
            $departments = (clone $query)->distinct()->toBase()
                ->selectRaw($this->binary($department).' AS access_department')->pluck('access_department');
            $visible = $departments->reject(fn ($name) => isset($blockedModules[User::departmentApp($name ?? 'tasks')]))->all();
            if (!$visible) return $query->whereRaw('1 = 0');
            $query->where(fn (Builder $rows) => $this->whereDepartments($rows, $department, $visible));
        }

        if (!empty($filters['q'])) {
            $find = $this->mysql ? 'LOCATE(?, LOWER(%s) COLLATE utf8mb4_bin)' : 'INSTR(LOWER(%s), ?)';
            $term = mb_strtolower($filters['q']);
            $searchFields = ['title', 'department', 'assignee', 'customer', 'taskNo', 'number'];
            if ($completedPackagesOnly) {
                array_push($searchFields, 'parentTaskNo', 'parentTaskTitle');
            }
            $query->where(function (Builder $search) use ($find, $term, $searchFields) {
                foreach ($searchFields as $field) {
                    $search->orWhereRaw(sprintf($find, $this->scalar($field)).' > 0', [$term]);
                }
            });
        }

        return $this->ordered($query);
    }

    private function completedPackageServices(Builder $query): void
    {
        $status = $this->scalar('status');
        $parentId = $this->parentReference('tasks');
        $packageParentId = $this->parentReference('packages');
        $packageDeleted = $this->scalar('deletedAt', 'packages.data');
        $packageStatus = $this->scalar('status', 'packages.data');
        $siblingParentId = $this->parentReference('siblings');
        $siblingDeleted = $this->scalar('deletedAt', 'siblings.data');

        $query->whereRaw("$status IN (?, ?, ?, ?, ?)", [
            'completed', 'awaiting_invoice', 'invoiced', 'archived_invoiced', 'archived_no_invoice',
        ])->whereExists(function (QueryBuilder $packages) use ($parentId, $packageParentId, $packageDeleted, $packageStatus, $siblingParentId, $siblingDeleted) {
            $packages->selectRaw('1')->from('tasks as packages')
                ->whereRaw($this->binary('packages.id').' = '.$this->binary($parentId))
                ->whereNull('packages.data->customerPackageId')
                ->whereRaw("COALESCE($packageParentId, '') IN ('', '0')")
                ->whereRaw("COALESCE($packageDeleted, '') IN ('', '0')")
                ->whereRaw("COALESCE($packageStatus, '') NOT IN (?, ?)", ['cancelled', 'canceled'])
                ->whereExists(function (QueryBuilder $siblings) use ($siblingParentId, $siblingDeleted) {
                    $siblings->selectRaw('1')->from('tasks as siblings')
                        ->whereColumn('siblings.id', '<>', 'tasks.id')
                        ->whereRaw($this->binary($siblingParentId).' = '.$this->binary('packages.id'))
                        ->whereRaw("COALESCE($siblingDeleted, '') IN ('', '0')");
                });
        });
    }

    private function parentReference(string $table): string
    {
        return "COALESCE($table.parent_id, ".$this->scalar('parentTaskId', "$table.data").')';
    }

    public function companyTrackingDocuments(iterable $rows, bool $completedPackagesOnly = false): array
    {
        $fields = [
            'id', 'title', 'customer', 'department', 'assignee', 'status', 'employeeState', 'taskNo',
            'number', 'assignmentMode', 'returnedForRevision', 'managerApprovalStatus',
            'parentTaskId', 'sharedDistributionRoot', 'sharedReady',
        ];
        if ($completedPackagesOnly) {
            array_push($fields, 'parentTaskNo', 'parentTaskTitle');
        }

        $documents = [];
        foreach ($rows as $row) {
            $documents[] = Arr::only($row->document(), $fields);
        }
        return $documents;
    }

    public function mine(User $user): array
    {
        $employeeId = (string) $user->employee_id;
        if (!$user->active || $employeeId === '') return [];

        $rows = $this->ordered($this->undeleted()->where(function (Builder $owners) use ($employeeId, $user) {
            $owners->whereRaw($this->taskOwner().' = ?', [$employeeId]);
            self::includeSocialQueue($owners, $user, 'details');
        }))
            ->get()->filter(fn (Task $task) => RecordAccess::readable($user, 'tasks', $task->document(), 'details'));
        return array_values(array_filter($this->documents($user, $rows),
            fn (array $task) => empty($task['pendingManagerDistribution'])));
    }

    /**
     * Review moves the actual assignment to another person. Show only the handoff
     * summary to the previous worker and production board, never the other
     * department's editable document, chat, files or review notes.
     */
    public function followUpWaiting(User $user): array
    {
        $employee = (string) $user->employee_id;
        if (!$user->active || $user->must_change || $employee === '' || !$user->employee) return [];
        $managed = array_filter(array_keys(DepartmentManagers::workEffective(), $employee, true),
            fn (string $department) => ManagerTaskDistribution::canDistribute($user, $department));
        $rows = $this->undeleted()->where('status', 'in_progress')
            ->whereIn('data->followUp->stage', ['review', 'final'])
            ->whereRaw("COALESCE(".$this->scalar('archivedAt').", '') IN ('', '0')")
            ->where(function (Builder $audience) use ($employee, $managed) {
                $audience->where('data->followUp->workerId', $employee);
                if ($managed) $audience->orWhere(fn (Builder $board) => $board
                    ->where('data->followUp->stage', 'review')
                    ->whereIn('data->followUp->productionDepartment', $managed));
            })->orderByDesc('updated_at')->orderBy('id')->toBase()->get([
                'id', 'employee_id', 'data->title as title',
                'data->customer as customer', 'data->taskNo as taskNo', 'data->number as number',
                'data->followUp->stage as stage', 'data->followUp->workerId as workerId',
                'data->followUp->workerName as workerName', 'data->followUp->senderName as senderName',
                'data->followUp->productionDepartment as productionDepartment', 'data->followUp->at as at',
            ]);

        $waiting = [];
        foreach ($rows as $row) {
            $department = $row->productionDepartment;
            $worker = $row->workerId;
            if (!$department || !$worker || !$row->employee_id || $employee === $row->employee_id
                || !in_array($row->stage, ['review', 'final'], true)) continue;
            $personal = $employee === $worker;
            if ($personal) {
                if (!BusinessRules::taskEmployeeEligible($user->employee, $department)
                    || RecordAccess::taskDepartmentAccess($user, $department, 'details') === 'none') continue;
            } elseif ($row->stage !== 'review' || !in_array($department, $managed, true)) {
                continue;
            }
            $waiting[] = [
                'id' => (string) $row->id, 'title' => $row->title ?? '', 'customer' => $row->customer ?? '',
                'taskNo' => $row->taskNo ?? $row->number ?? '', 'department' => $department,
                'assigneeId' => $worker, 'assignee' => $row->workerName ?? '',
                'followUpWaiting' => true, 'departmentOnly' => !$personal,
                'followUp' => Arr::only((array) $row, ['stage', 'workerId', 'workerName', 'productionDepartment', 'senderName', 'at']),
            ];
        }
        return $waiting;
    }

    public function completedMine(User $user): array
    {
        $employeeId = (string) $user->employee_id;
        if (!$user->active || $employeeId === '') return [];

        $candidates = $this->undeleted()->where(function (Builder $owners) use ($employeeId) {
            $owners->whereRaw($this->taskOwner().' = ?', [$employeeId])
                ->orWhere('data->workTiming->confirmedExecution->employeeId', $employeeId);
            $this->orWhereExecution($owners, 'approvedExecutions', ['employeeId' => $employeeId]);
            $this->orWhereExecution($owners, 'sessions', ['workerId' => $employeeId, 'reason' => 'submitted']);
        })->lazyById();

        $completed = [];
        foreach ($candidates as $candidate) {
            $task = $candidate->document();
            $task['status'] ??= $candidate->status;
            if (in_array($task['status'], ['cancelled', 'canceled'], true)) continue;
            $result = self::employeeCompletion($task, $employeeId);
            if ($result === null) continue;

            [$execution, $reviewStatus] = $result;
            $department = (string) ($execution['department'] ?? '');
            if (!PersonalTask::ownedBy($user, $task)
                && RecordAccess::taskDepartmentAccess($user, $department, 'details') === 'none'
                && !($department === SocialSubtaskFlow::MARKETING && $user->marketingTasksOnly()
                    && ((($task['socialFlow']['stage'] ?? '') === 'completed'
                            && ($task['socialFlow']['keyAccountId'] ?? '') === $employeeId)
                        || (($task['followUp']['stage'] ?? '') === 'completed'
                            && ($task['followUp']['senderId'] ?? '') === $employeeId
                            && ($task['followUp']['completedBy'] ?? '') === (string) $user->id)))) continue;

            $when = TaskExecutionClock::epoch($execution['completedAt'] ?? null);
            $completed[] = [
                'id' => (string) $candidate->id,
                'title' => (string) ($execution['title'] ?? $task['title'] ?? ''),
                'customer' => (string) ($execution['customer'] ?? $task['customer'] ?? ''),
                'department' => $department,
                'employeeName' => (string) (($execution['employeeName'] ?? '') ?: $user->name),
                'taskNo' => (string) ($execution['taskNo'] ?? $task['taskNo'] ?? $task['number'] ?? ''),
                'completedAt' => $when === null ? '' : gmdate('Y-m-d\TH:i:s\Z', intdiv($when, 1000)),
                'reviewStatus' => $reviewStatus,
            ];
        }

        usort($completed, fn (array $a, array $b) =>
            strcmp($b['completedAt'], $a['completedAt']) ?: strcmp($a['id'], $b['id']));
        return $completed;
    }

    private function orWhereExecution(Builder $query, string $collection, array $fields): void
    {
        if ($this->mysql) {
            $query->orWhereJsonContains('data->workTiming->'.$collection, $fields);
            return;
        }

        $object = "CASE WHEN entry.type = 'object' THEN entry.value ELSE '{}' END";
        $matches = array_map(fn (string $field) => "json_extract($object, '$.$field') = ?", array_keys($fields));
        $query->orWhereRaw("EXISTS (SELECT 1 FROM json_each(data, '$.workTiming.$collection') AS entry WHERE "
            .implode(' AND ', $matches).')', array_values($fields));
    }

    private static function employeeCompletion(array $task, string $employeeId): ?array
    {
        $submitted = empty($task['returnedForRevision']) && $task['status'] === 'in_progress'
            && ($task['employeeState'] ?? '') === 'submitted';
        if ($submitted || TaskExecutionClock::approvedExecution($task)) {
            $current = TaskExecutionClock::completedSnapshot($task);
            if (($current['employeeId'] ?? null) === $employeeId) {
                return [$current, $submitted ? 'submitted' : 'approved'];
            }
        }

        $history = $task['workTiming']['approvedExecutions'] ?? null;
        if (is_array($history) && ($task['workTiming']['clockVersion'] ?? null) === 'server-r7') {
            foreach ($history as $snapshot) {
                if (($snapshot['employeeId'] ?? null) === $employeeId) return [$snapshot, 'approved'];
            }
        }
        return null;
    }

    public function summary(Builder $query): array
    {
        $status = $this->binary('COALESCE('.$this->scalar('status').", 'new')");
        $department = $this->binary('COALESCE('.$this->scalar('department').", '')");
        $due = $this->scalar('dueDate');
        $groups = $query->toBase()
            ->selectRaw("$status AS task_status, $department AS task_department, COUNT(*) AS task_count")
            ->selectRaw("SUM(CASE WHEN $status = 'in_progress' AND $due <> '' AND $due < ? THEN 1 ELSE 0 END) AS overdue",
                [now()->toDateString()])
            ->groupBy('task_status', 'task_department')->get();

        $summary = ['total' => 0, 'byStatus' => [], 'byDepartment' => [], 'overdue' => 0];
        foreach ($groups as $group) {
            $count = (int)$group->task_count;
            $summary['total'] += $count;
            $summary['overdue'] += (int)$group->overdue;
            $summary['byStatus'][$group->task_status] = ($summary['byStatus'][$group->task_status] ?? 0) + $count;
            $summary['byDepartment'][$group->task_department] = ($summary['byDepartment'][$group->task_department] ?? 0) + $count;
        }
        return $summary;
    }

    public function documents(User $user, iterable $rows): array
    {
        $documents = [];
        foreach ($rows as $row) $documents[] = $row->document();
        return RecordAccess::taskDocuments($user, $documents);
    }

    public function family(User $user, string $id): array
    {
        $selected = Task::findOrFail($id);
        abort_unless(empty($selected->data['deletedAt'])
            && RecordAccess::readable($user, 'tasks', $selected->document(), 'details'), 404);

        $root = $selected;
        $ancestors = [(string)$root->id => true];
        while (true) {
            $documentParent = $root->data['parentTaskId'] ?? null;
            $parentId = $documentParent ?: $root->parent_id;
            if (!$parentId) break;
            $parent = Task::find((string)$parentId);
            if (!$parent || isset($ancestors[(string)$parent->id])) break;
            // A legacy column-only link must not reveal a private parent's other children.
            if (!$documentParent && (!empty($parent->data['deletedAt'])
                || !RecordAccess::readable($user, 'tasks', $parent->document(), 'details'))) break;
            $root = $parent;
            $ancestors[(string)$root->id] = true;
        }

        $family = [];
        $seen = [];
        $batch = [$root];
        while ($batch) {
            $parents = [];
            foreach ($batch as $row) {
                $rowId = (string)$row->id;
                if (isset($seen[$rowId])) continue;
                $seen[$rowId] = true;
                $parents[] = $rowId;
                if (empty($row->data['deletedAt']) && RecordAccess::readable($user, 'tasks', $row->document(), 'details')) {
                    $family[$rowId] = $row;
                }
            }

            $batch = $this->childrenOf($parents);
        }

        $family[(string)$selected->id] = $selected;
        $documents = $this->documents($user, $family);
        // Only project missing links between two readable records in this response.
        foreach ($documents as $index => $document) {
            $parentId = $family[$document['id']]->parent_id ?? null;
            if (empty($document['parentTaskId']) && $parentId && isset($family[$parentId]) && $parentId !== $document['id']) {
                $documents[$index]['parentTaskId'] = (string)$parentId;
            }
        }
        return $documents;
    }

    /** Unfiltered by user. Callers must check access before returning any child.
     * Cancellation also needs to detect inconsistent links before changing records.
     * @return list<Task>
     */
    public function childrenOf(array $parents, bool $forCancellation = false): array
    {
        $batch = [];
        foreach (array_chunk($parents, 200) as $parentIds) {
            // A deleted container can still have live assignments below it.
            $rows = $forCancellation ? Task::query() : $this->undeleted();
            $children = $rows->where(function (Builder $query) use ($parentIds, $forCancellation) {
                $query->whereIn('parent_id', $parentIds)->orWhere(function (Builder $legacy) use ($parentIds, $forCancellation) {
                    if (!$forCancellation) $legacy->whereNull('parent_id');
                    $placeholders = implode(', ', array_fill(0, count($parentIds), '?'));
                    $legacy->whereRaw($this->binary($this->scalar('parentTaskId'))." IN ($placeholders)", $parentIds);
                });
            })->orderBy('created_at')->orderBy('id')->get();
            foreach ($children as $child) $batch[] = $child;
        }
        return $batch;
    }

    private function undeleted(): Builder
    {
        $deleted = $this->scalar('deletedAt');
        return Task::query()->whereRaw("COALESCE($deleted, '') IN ('', '0')");
    }

    private function field(string $field): string
    {
        return $field === 'id' ? 'COALESCE('.$this->scalar($field).', id)' : $this->scalar($field);
    }

    private function scalar(string $field, string $column = 'data'): string
    {
        if ($field === 'department' && $column === 'data') {
            return SocialDepartments::taskColumn($this->rawScalar('department', $column), $this->taskOwner());
        }
        return $this->rawScalar($field, $column);
    }

    private function rawScalar(string $field, string $column): string
    {
        $json = "JSON_EXTRACT($column, '$.\"$field\"')";
        if ($this->mysql) {
            return "CASE JSON_TYPE($json) WHEN 'NULL' THEN NULL WHEN 'BOOLEAN' THEN
                CASE JSON_UNQUOTE($json) WHEN 'true' THEN '1' ELSE '' END ELSE JSON_UNQUOTE($json) END";
        }
        return "CASE JSON_TYPE($column, '$.\"$field\"') WHEN 'false' THEN '' ELSE CAST($json AS TEXT) END";
    }

    private function exists(string $field): string
    {
        $path = "'$.\"$field\"'";
        return $this->mysql ? "JSON_CONTAINS_PATH(data, 'one', $path)" : "JSON_TYPE(data, $path) IS NOT NULL";
    }

    private function taskOwner(): string
    {
        return $this->binary('CASE WHEN '.$this->exists('assigneeId').' THEN '.$this->scalar('assigneeId')
            .' ELSE '.$this->scalar('employeeId').' END');
    }

    private function binary(string $expression): string
    {
        return $this->mysql ? "CAST($expression AS BINARY)" : "($expression) COLLATE BINARY";
    }
}

