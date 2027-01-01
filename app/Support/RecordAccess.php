<?php
namespace App\Support;
use App\Models\{User,Task,Employee};
use Illuminate\Support\Arr;

class RecordAccess
{
    private const SALES_PRINT_FAMILIES = ['عرض مبيعات','عقد مبيعات','quotation','sales','service-contract'];

    public static function own(User $u, array $d): bool {
        return $u->employee_id && (string)($d['employeeId']??$d['assigneeId']??'')===(string)$u->employee_id;
    }
    public static function taskOwn(User $u,array $d): bool {
        $assigned=array_key_exists('assigneeId',$d)?$d['assigneeId']:($d['employeeId']??'');
        return (string)($u->employee_id??'')!=='' && (string)$assigned===(string)$u->employee_id
            && !ManagerTaskDistribution::awaitingDelegate($d);
    }
    public static function module(string $resource, array $d=[]): string {
        if ($resource==='print-layouts' && in_array($d['family'] ?? '', self::SALES_PRINT_FAMILIES, true)) return 'sales';
        if ($resource==='tasks') return User::departmentApp($d['department']??'tasks');
        if ($resource==='support-requests') return ($d['type']??'')==='logistics'?'logistics':'purchases';
        return config('mosh.spec.resources.'.$resource.'.module','');
    }
    public static function readable(User $u,string $resource,array $d,string $action='list'): bool {
        if (!$u->active) return false;
        if (!SalesCustomerScope::permits($u, $resource, $d)) return false;
        if (in_array($resource, ['customers','quotations','service-contracts'], true)
            && in_array($action, ['list','details'], true) && SalesCustomerAssignments::restricted($u)) {
            return SalesCustomerScope::canWork($u, $action);
        }
        if ($resource === 'hr-requests' && ProfilePhotoChange::isRequest($d)) {
            return ProfilePhotoChange::canReadRequest($u, $d);
        }
        if ($u->root()) return true;
        // All active accounts need the staff directory for assignments/managers.
        // document() still removes private HR fields from other employees.
        if ($resource==='employees') return true;
        // A personal logistics receipt does not require access to the dispatch workspace.
        if ($resource === 'support-requests' && ($d['type'] ?? '') === 'logistics'
            && in_array($action, ['list', 'details'], true)
            && ($d['createdById'] ?? null) === ($u->employee_id ?: $u->id)) return true;
        // Self-service and a manager's assigned approval are available from their own workspaces.
        if ($resource === 'hr-requests' && in_array($action, ['list', 'details'], true)) {
            if (($d['type'] ?? null) === 'sick_leave' && !empty($d['data']['medicalReportKey'])) {
                return self::own($u, $d) || $u->allows('hr', $action) || $u->allows('hr', 'approve')
                    || (\App\Services\R34\Hierarchy::executiveLeave($d) && \App\Services\R34\Hierarchy::isHrApprover($u, $d));
            }
            if (self::own($u, $d) || (($d['status'] ?? '') === 'pending' && \App\Services\R34\Hierarchy::isHrApprover($u, $d))) return true;
        }
        // Customers are shared: denying Sales must not cancel a Marketing grant.
        if ($resource==='customers') {
            if (SalesCustomerAssignments::canManage($u)) return true;
            foreach (['sales','marketing','accounting'] as $customerModule) {
                if ($u->allows($customerModule,'view') && $u->allows($customerModule,$action)) return true;
            }
            if (in_array($action,['list','details'],true) && $u->allows('social','view')) return true;
        }
        if ($resource==='tasks') {
            if (in_array($action, ['list', 'details'], true) && PurchaseExecutiveReview::canReview($u, $d)) return true;
            if ($action === 'details' && PersonalTask::ownedBy($u, $d)) return true;
            $access=self::taskDepartmentAccess($u,$d['department']??null,$action);
            if ($action === 'details' && $access === 'none') return self::assignedMarketingWork($u, $d);
            return $access==='all'||($access==='mine'&&(self::taskOwn($u,$d)
                || self::managesFollowUp($u, $d, $action)
                || (in_array($action, ['list','details'], true) && isset($d['socialFlow']) && SocialSubtaskFlow::inQueue($u,$d))));
        }
        $m=self::module($resource,$d);
        foreach (['view',$action] as $permission) if (data_get($u->data,'moduleOverrides.'.$m.'.'.$permission)===false) return false;
        if ($resource==='employment-contracts') return \App\Services\R29\HrWorkflow::hr($u,$action==='list'?'details':$action);
        if ($resource==='print-layouts') return self::printFamily($u,$d['family']??'',$action);
        if (in_array($resource,['employees','wisdom','field-templates','announcements'],true)) {
            if ($resource==='announcements') return $u->allows('hr',$action) || $u->allows('admin',$action) || in_array((string)$u->employee_id,array_map('strval',$d['recipientIds']??[]),true) || ($d['targetType']??'')==='all';
            return true;
        }
        if (in_array($resource,['work-presence','field-work'],true)) return self::own($u,$d) || ($u->manages($d['department']??'') && ($d['department']??''));
        if ($resource==='customers') return Task::where('employee_id',$u->employee_id)->where('data->customer',$d['name']??'')->exists();
        if ($resource==='payments' && $u->allows('hr',$action)) return (FinanceRules::document($d['docId']??'')['kind']??'')==='employee';
        if ($resource==='financial-documents' && ($d['kind']??'')==='employee' && $u->allows('hr',$action)) return true;
        if (in_array($resource,['hr-requests','hr-approvals','employment-contracts','offboarding','recognition','payroll-hours'],true)) {
            if (self::own($u,$d)) return true;
            if (in_array($resource,['hr-requests','hr-approvals'],true)&&\App\Services\R34\Hierarchy::wasHrApprover($u,$d)) return true;
            if ($u->allows('hr',$action)) return true;
            if (in_array($resource,['employment-contracts','payroll-hours'],true)) return $resource==='payroll-hours'&&$u->allows('accounting','reports');
            if ($resource==='offboarding'&&($u->allows('logistics','approve')||$u->allows('accounting','approve')||$u->allows('admin','approve'))) return true;
            $dep=$d['department']??Employee::find($d['employeeId']??'')?->department;
            if ($dep && $u->manages($dep)) return true;
            if (in_array($resource,['hr-requests','hr-approvals','offboarding'],true)) {
                $route=$d['route']??$d['levels']??[];
                return $u->allows($m,'approvals') || in_array($u->department,$route,true) && $u->allows(User::departmentApp($u->department),'approve');
            }
            return false;
        }
        if ($resource==='executive-reports') return $u->allows('admin','reports') || $u->manages($d['department']??'');
        if ($resource==='support-requests') return $u->allows($m,$action)||($d['sourceDepartment']??'')===$u->department||($d['createdById']??'')===$u->id;
        if (in_array($resource,['warehouses','stock-items','suppliers'],true)) return $u->allows($m,$action)||$u->allows('logistics',$action)||$u->allows('purchases',$action)||$u->allows('accounting',$action);
        if (in_array($u->role?->data['scope']??'',['department','department_limited'],true)&&!empty($d['department'])&&$d['department']!==$u->department&&!$u->manages($d['department'])) return false;
        return $u->allows($m,$action);
    }
    public static function taskDepartmentAccess(User $u, ?string $department, string $action='list'): string {
        if (!$u->active) return 'none';
        if ($u->root()) return 'all';
        $module = User::departmentApp($department ?? 'tasks');
        $manual = DepartmentManagers::workCoverage()['manual'][$department ?? ''] ?? null;
        if ($manual) {
            if ($manual['managerUserId'] === (string) $u->id) return 'mine';
            if ($manual['delegateUserId'] === (string) $u->id && in_array($action, ['list','details'], true)) return 'all';
        }
        foreach (['view',$action] as $permission) {
            if (data_get($u->data,'moduleOverrides.'.$module.'.'.$permission)===false) return 'none';
        }
        if (in_array($department, DepartmentManagers::workActingDepartments($u), true)) return $u->allows($module,$action) ? 'all' : 'mine';
        $scope = $u->taskScope();
        if ($scope === 'mine') return 'mine';
        // Legacy account grants can widen an employee's configured scope. Only
        // the effective manager of this specific department may use that wider view.
        if (($u->role_id === 'role_employee' || ($u->role?->data['scope'] ?? '') === 'department_limited')
            && !$u->managesWork($department ?? '')) return 'mine';
        if ($scope === 'department') {
            $department ??= '';
            return ($department === $u->department || $u->managesWork($department)) && $u->allows($module,$action) ? 'all' : 'mine';
        }
        return $u->allows($module,$action) || $u->globalPermission('viewAllTasks') ? 'all' : 'mine';
    }

    // Keep the originating manager's explicit follow-up rights for one finished
    // execution, without exposing the central queue or another department's work.
    private static function managesFollowUp(User $user, array $task, string $action): bool
    {
        $origin = $task['followUpFromDepartment'] ?? '';
        return ($task['department'] ?? '') === 'المهمات' && ($task['status'] ?? '') === 'in_progress'
            && ($task['employeeState'] ?? '') === 'finished' && ($task['assigneeId'] ?? null) === ''
            && is_string($origin) && $origin !== '' && $user->taskScope() === 'all' && $user->managesWork($origin)
            && $user->allows('tasks', 'view') && $user->allows('tasks', 'list') && $user->allows('tasks', $action)
            && $user->allows('tasks', 'edit') && $user->allows('tasks', 'assign');
    }

    /** Keep the workflow's own audience rules, including claim, handoff and review. */
    private static function assignedMarketingWork(User $user, array $task): bool
    {
        if (($task['department'] ?? '') !== SocialSubtaskFlow::MARKETING) return false;
        if (!empty($task['socialFlow']) || !empty($task['socialMediaTask']) || !empty($task['customerPackageId'])) {
            return SocialSubtaskFlow::marketingAssignment($user, $task);
        }
        return self::taskOwn($user, $task) && in_array($task['status'] ?? '', ['new', 'in_progress'], true)
            && empty($task['deletedAt']) && empty($task['archivedAt']) && !PersonalTask::matches($task)
            && empty($task['keyAccountFlow']) && empty($task['sharedDistributionRoot'])
            && empty($task['sharedTeamContainer']) && ($task['sharedNodeType'] ?? '') !== 'team'
            && $user->usesAssignedMarketingAccess();
    }

    private static function usesAssignedExecution(User $user, array $task): bool
    {
        if (PersonalTask::ownedBy($user, $task)) return true;
        if (($task['department'] ?? '') !== SocialSubtaskFlow::MARKETING) return false;
        $stage = $task['socialFlow']['stage'] ?? 'key_account';
        return ($stage === 'requester_review'
                || ($stage === 'key_account' && count($task['socialFlow']['keyAccountIds'] ?? []) <= 1))
            && self::taskOwn($user, $task) && self::assignedMarketingWork($user, $task)
            && SocialSubtaskFlow::canExecuteMarketingAssignment($user);
    }

    public static function canChangeTaskState(User $user, array $task): bool
    {
        if (TaskHandoff::isOpinion($task)) return false;
        return $user->allowsWork(self::module('tasks', $task), 'status') || self::usesAssignedExecution($user, $task);
    }

    public static function canExecuteTaskFromDetails(User $user, array $task): bool
    {
        $employeeId = (string) $user->employee_id;
        return $employeeId !== '' && $employeeId === (string) ($task['assigneeId'] ?? '')
            && !$user->must_change
            && self::readable($user, 'tasks', $task, 'details')
            && self::canChangeTaskState($user, $task);
    }

    private static function isTaskExecutionUpdate(array $before, array $after, array $changed): bool
    {
        if (($before['status'] ?? '') !== 'in_progress'
            || ($before['history'] ?? []) !== ($after['history'] ?? [])
            || ($before['auditTrail'] ?? []) !== ($after['auditTrail'] ?? [])
            || array_diff($changed, ['employeeState', 'workChat', 'workTiming', 'returnedForRevision', 'reviewManager', 'marketingApprovalIntent'])) {
            return false;
        }

        if (in_array('workTiming', $changed, true)) {
            if (($after['employeeState'] ?? '') === 'working' && ($before['employeeState'] ?? '') !== 'working'
                && in_array($after['workTiming'] ?? [], [['_slot'=>'focus'], ['_slot'=>'back']], true)) {
                return !array_diff($changed, ['employeeState', 'workTiming', 'workChat']);
            }
            $timing = $after['workTiming'] ?? [];
            if (in_array($timing['_slot'] ?? null, ['focus','back'], true)) unset($timing['_slot']);
            return $timing === ['_command' => 'repair_missing']
                && !array_diff($changed, ['workTiming', 'workChat']);
        }
        if (in_array('employeeState', $changed, true)) {
            return match ($after['employeeState'] ?? '') {
                'received', 'working', 'paused' => !array_diff($changed, ['employeeState', 'workChat']),
                'submitted' => true,
                default => false,
            };
        }

        // A returned task is acknowledged by appending a receipt for its new cycle.
        if (array_values($changed) !== ['workChat'] || empty($before['returnedForRevision'])
            || !in_array($before['employeeState'] ?? '', ['received', 'paused'], true)) {
            return false;
        }
        $previous = $before['workChat'] ?? [];
        $messages = $after['workChat'] ?? [];
        $receiptId = $messages[count($previous)]['id'] ?? null;
        return count($messages) === count($previous) + 1
            && array_slice($messages, 0, count($previous)) === $previous
            && is_string($receiptId) && preg_match('~\AMR49/receive/[^/]+/[^/]+\z~', $receiptId) === 1;
    }
    public static function settingsReadable(User $u, string $key): bool {
        return $u->active && ($key === 'department-managers' || self::settings($u, $key));
    }
    public static function settings(User $u,string $key): bool {
        if (!$u->active) return false;
        if ($u->root()) return true;
        if (in_array($key,['system','ui-controls'],true)) return $u->globalPermission('systemCustomization') || $u->globalPermission('appearanceSettings');
        if (in_array($key,['finance','finance-chart','finance-links','purchasing','executive-report-reviews'],true)) return $u->administration();
        if ($key==='print-defaults') return $u->allows('accounting','edit')||$u->allows('hr','edit')||$u->allows('sales','edit')||$u->globalPermission('systemCustomization');
        return $u->allows(config('mosh.spec.settings.'.$key.'.module',''),'edit');
    }
    public static function printFamily(User $u,string $family,string $action='edit'): bool {
        if ($u->root()||$u->globalPermission('systemCustomization')) return true;
        if (in_array($family, self::SALES_PRINT_FAMILIES, true)) return $u->allows('sales', $action);
        $module=match($family) {
            'قسيمة راتب','كشف رواتب','employment-contract','payroll','payslip','hr' => 'hr',
            default => 'accounting',
        };
        return $u->allows($module,$action);
    }
    public static function document(User $u,string $resource,array $d): array {
        if ($resource === 'work-presence' && !self::own($u, $d)) {
            unset($d['directWorkTitle'], $d['directWorkAssignedBy'], $d['directWorkBillable'],
                $d['breakSlots'], $d['directWorkFirstAt'], $d['directWorkElapsedMs']);
        }
        if ($resource==='tasks') return self::taskDocuments($u,[$d])[0];
        if ($resource === 'hr-requests' && ($d['status'] ?? '') === 'pending'
            && \App\Services\R34\Hierarchy::executiveLeave($d)) {
            $d['pendingApprovalStage'] = \App\Services\R34\Hierarchy::EXECUTIVE_LEAVE_STAGE;
        }
        if ($resource==='employees' && !$u->root() && !($u->allows('hr','view') && $u->allows('hr','details')) && (string)$u->employee_id!==(string)($d['id']??'')) {
            return Arr::only($d,['id','_version','employeeNo','name','department','jobTitle','employmentStatus','active','directManager','isManager','fieldWorkTemplateId','fieldTemplateId']);
        }
        return $d;
    }
    public static function taskDocuments(User $u, array $documents): array {
        TaskFollowUp::hydrateLegacy($u, $documents);
        $executive = null;
        $transferTargets = null;
        $transfers = [];
        $approved = [];
        $salesOrders = [];
        foreach ($documents as $index => &$document) {
            $roster = $document['executionRoster'] ?? null;
            unset($document['executionRoster'], $document['followUpEmployees'], $document['transferEmployees']);
            unset($document['approvedInvoiceId'], $document['pendingPublication']);
            if (($document['pricingStatus'] ?? '') === 'approved') $approved[] = $document['id'];
            if (($document['pricingStatus'] ?? '') === SalesOrderWork::PRICING && empty($document['parentTaskId'])
                && ($document['status'] ?? '') === 'awaiting_invoice') $salesOrders[$index] = $document['salesOrderId'];
            unset($document['handoffAvailable'], $document['managerRoutingAvailable']);
            if (ManagerTaskRouting::available($u, $document)) $document['managerRoutingAvailable'] = true;
            if (TaskHandoff::available($u, $document)) $document['handoffAvailable'] = true;
            unset($document['pendingManagerDistribution'], $document['followUpActions'], $document['followUpDestinations'],
                $document['adminTransferDestinations'], $document['canApproveForPublishing']);
            // An opinion is addressed to the manager for a decision, never for
            // execution, formal approval or ordinary department distribution.
            if (TaskHandoff::isOpinion($document)) continue;
            if (TaskFollowUp::requiresReview($document)) {
                $document['followUp']['requiresReview'] = true;
            } elseif (TaskQueueTransfer::canApproveForPublishing($u, $document)) {
                $document['canApproveForPublishing'] = true;
            }
            if (TaskQueueTransfer::canSendFromStore($u, $document)) {
                $transferTargets ??= TaskQueueTransfer::destinations();
                if ($transferTargets) $document['adminTransferDestinations'] = $transferTargets;
            }
            if (ManagerTaskDistribution::pending($u, $document)) $document['pendingManagerDistribution'] = true;
            if (isset($document['followUp']) || isset($document['pendingManagerDistribution'])
                || (empty($document['assigneeId']) && ($document['employeeState'] ?? 'new') === 'new')) {
                $actions = TaskFollowUp::actions($u, $document);
                if ($actions || isset($document['followUp'])) $document['followUpActions'] = $actions;
                if (array_intersect(['reroute', 'supplement'], $actions)) {
                    $document['followUpDestinations'] = TaskFollowUp::destinations($document);
                    if (in_array($document['followUp']['stage'] ?? '', ['returned','delivered','review'], true)) {
                        $transfers[$index] = $document;
                        if ($roster !== null) $transfers[$index]['executionRoster'] = $roster;
                    }
                }
            }
            if ($stage = SocialSubtaskFlow::legacyStage($u, $document)) $document['legacySocialStage'] = $stage;
            if (!PurchaseExecutiveReview::isPending($document)) {
                if (($document['employeeState'] ?? '') === 'submitted' && ($document['status'] ?? '') === 'in_progress') {
                    $manager = DepartmentManagers::workEffective()[$document['department'] ?? ''] ?? '';
                    if ($manager !== '') $document['reviewManager'] = ManagerTaskDistribution::managerName($manager);
                }
                continue;
            }
            $executive ??= PurchaseExecutiveReview::name();
            $document['purchaseExecutiveReview'] = true;
            $document['reviewExecutive'] = $document['reviewManager'] = $executive;
            $document['canReviewPurchaseTask'] = PurchaseExecutiveReview::canReview($u, $document);
        }
        unset($document);
        $candidates = TaskExecutionRoster::forTasks($transfers);
        foreach ($transfers as $index => $task) {
            $people = TaskFollowUp::transferEmployees($task, $candidates[$task['id']] ?? []);
            if (in_array('manager_finish', $task['followUpActions'] ?? [], true)) {
                $people = [...$people, ...TaskFollowUp::marketingRecipients($u, $task)];
            }
            if ($people) $documents[$index]['followUpEmployees'] = $people;
        }
        if ($salesOrders && TaskPricing::canBill($u)) {
            $posted = \App\Models\Invoice::whereIn('quotation_id', array_values(array_unique($salesOrders)))
                ->where('data->finance21->status', 'posted')->pluck('id','quotation_id');
            foreach ($salesOrders as $index => $orderId) {
                if (isset($posted[$orderId])) $documents[$index]['approvedInvoiceId'] = 'INV:'.$posted[$orderId];
            }
        }
        if ($approved && TaskPricing::canBill($u)) {
            $posted = TaskPricing::postedInvoices($approved);
            foreach ($documents as &$document) {
                if (isset($posted[$document['id']])) $document['approvedInvoiceId'] = $posted[$document['id']];
            }
            unset($document);
        }
        if (!$u->allows('sales','view') || !$u->allows('sales','details')) {
            foreach ($documents as &$document) {
                if (isset($document['taskServices'])) {
                    $document['taskServices'] = array_map(fn (array $line) => Arr::except($line, ['unitPrice', 'currency', 'total']),
                        $document['taskServices']);
                }
            }
            unset($document);
        }
        $parents = [];
        foreach ($documents as $index => $task) {
            if (!empty($task['sharedDistributionChild']) && ($task['sharedNodeType'] ?? '') === 'department'
                && ($task['department'] ?? '') === 'التسويق' && !empty($task['parentTaskId'])
                && (string)$task['parentTaskId'] === (string)($task['sharedRootTaskId'] ?? '')) {
                $parents[$index] = (string)$task['parentTaskId'];
            }
        }
        if (!$parents || (!$u->managesWork('التسويق') && !$u->allowsWork('marketing','assign'))) return $documents;
        $participating = Task::whereIn('parent_id', array_values(array_unique($parents)))
            ->where('data->sharedNodeType','department')
            ->get(['parent_id','department','data'])
            ->reject(fn($unit) => !empty($unit->data['deletedAt']))
            ->groupBy('parent_id')
            ->map(fn($units) => $units->map(fn($unit) => $unit->data['sharedDepartment'] ?? $unit->department)
                ->filter()->unique()->values()->all());
        foreach ($parents as $index => $parent) $documents[$index]['participatingDepartments'] = $participating->get($parent, []);
        return $documents;
    }
    public static function write(User $u,string $resource,string $action,?array $old,array $new): void {
        SalesCustomerScope::guardWrite($u, $resource, $old, $new);
        if (in_array($resource, ['quotations', 'service-contracts'], true)
            && in_array($action, ['create', 'edit'], true) && SalesCustomerAssignments::restricted($u)) {
            abort_unless(SalesCustomerScope::canWork($u, $action), 403);
            return;
        }
        if ($resource === 'invoices' && $action === 'create'
            && ($new['finance21']['status'] ?? '') === 'draft'
            && \App\Services\R34\CommandContext::permits(\App\Services\R34\SalesTaskBilling::DRAFT_CONTEXT, (string) $new['id'])) return;
        if ($resource==='stock-movements'&&\App\Services\R34\CommandContext::permits('damage',(string)($new['id']??''))) return;
        if ($resource === 'hr-requests' && (ProfilePhotoChange::isRequest($old ?? []) || ProfilePhotoChange::isRequest($new))) {
            ProfilePhotoChange::authorizeRequestWrite($u, $action, $old, $new);
            return;
        }
        if ($resource === 'employees' && $action === 'edit') {
            ProfilePhotoChange::guardOwnProfileWrite($u, $old, $new);
        }
        if ($u->root()) return;
        if ($resource==='employment-contracts') { abort_unless(\App\Services\R29\HrWorkflow::hr($u,$action),403,'العقود للموارد البشرية فقط.'); return; }
        if ($resource==='announcements') {
            if ($action==='create') {abort_unless($u->allows('hr','create')||$u->allows('admin','create'),403);return;}
            if ($action==='edit' && ($u->allows('hr','edit') ||
                ($u->allows('admin','edit') && (string)($old['createdById']??'')===(string)$u->id))) return;
        }
        if ($resource==='print-layouts') {
            abort_unless(self::printFamily($u,($new['family']??$old['family']??''),$action)&&(!$old||self::printFamily($u,$old['family'],$action)),403);return;
        }
        $d=$old??$new; $module=self::module($resource,$d);
        $changed=array_keys(array_filter($new,fn($v,$k)=>!array_key_exists($k,$old??[])||$v!==$old[$k],ARRAY_FILTER_USE_BOTH));
        $changed=array_diff($changed,['id','_version','updatedAt','createdAt','createdBy','history','auditTrail']);
        if ($resource === 'customers') {
            if ($action === 'create') {
                abort_unless($u->customerPermission('create'), 403, 'لا تملك صلاحية إضافة عميل.');
                return;
            }
            if ($action === 'delete') {
                abort_unless($u->customerPermission('edit'), 403, 'لا تملك صلاحية حذف عميل.');
                return;
            }
            // Marketing may still update its own discovery/plans without altering the master card.
            if ($action === 'edit' && !array_diff($changed, ['marketingProfile'])) {
                abort_unless($u->allows('marketing', 'edit') || $u->customerPermission('edit'), 403);
                return;
            }
            abort_unless($u->customerPermission('edit'), 403, 'تعديل بيانات العميل محصور بالحسابات المخولة.');
            return;
        }
        if ($resource==='financial-documents' && ($d['kind']??'')==='employee' && $u->allows('hr',$action)) return;
        if (in_array($resource,['stock-items','stock-movements'],true) && ($u->allows('logistics',$action)||\App\Models\Warehouse::where('data->managerId',$u->employee_id)->exists())) return;
        if ($resource==='support-requests' && $action==='edit') {
            $phase=$old['operation18']['phase']??'new';
            if (($old['createdById']??'')===($u->employee_id?:$u->id) && in_array($phase,['new','draft','pricing','returned'],true)) return;
            if (in_array($phase,['review','deferred'],true) && ($u->administration()||in_array($u->employee_id?:$u->id,\App\Models\Setting::valueOf('purchasing'),true))) return;
            if (($new['operation18']['managerApproval']??null)!==($old['operation18']['managerApproval']??null)&&$u->manages($old['sourceDepartment']??'')) return;
        }
        if (in_array($resource,['work-presence','field-work'],true)) { abort_unless(self::own($u,$d),403); return; }
        if ($resource==='employees' && !$u->allows('hr',$action)) {
            abort_unless($action==='edit' && (string)$u->employee_id===(string)($d['id']??'') && !array_diff($changed,['hrNoticeArchive']),403); return;
        }
        if ($resource==='tasks') {
            if ($action === 'edit' && $u->active && !$u->must_change
                && (\App\Services\R34\CommandContext::permits('cancel-task', (string) $d['id'])
                    || \App\Services\R34\CommandContext::permits(TaskPricing::COMMAND, (string) $d['id'])
                    || \App\Services\R34\CommandContext::permits('restore-task', (string) $d['id'])
                    || \App\Services\R34\CommandContext::permits(SocialSubtaskFlow::COMMAND, (string) $d['id'])
                    || \App\Services\R34\CommandContext::permits(TaskFollowUp::COMMAND, (string) $d['id'])
                    || \App\Services\R34\CommandContext::permits(KeyAccountTaskFlow::COMMAND, (string) $d['id']))) return;
            if ($action === 'create') {
                if (SocialSubtaskFlow::starts($u, $d)) return;
                // Records and BusinessRules validate the actual parent, package or approved order.
                // A destination department's create permission alone cannot start a standalone task.
                $linkedWork = !empty($d['parentTaskId']) || !empty($d['customerPackageId']);
                abort_unless($linkedWork || filled($d['salesOrderId'] ?? null)
                    ? $u->legacyTaskCreationGrant() || ($linkedWork ? $u->allowsWork($module, 'create')
                        : $u->allows($module, 'create') || $u->canCreateGeneralTask())
                    : $u->canCreateGeneralTask(), 403, 'لا تملك صلاحية إنشاء هذه المهمة.');
                return;
            }
            if ($old && PurchaseExecutiveReview::isPending($old) &&
                ($action === 'delete' || PurchaseExecutiveReview::changesReview($old, $new))) {
                abort_unless($action === 'edit' && PurchaseExecutiveReview::canWriteDecision($u, $old, $new, $changed), 403,
                    'قرار مراجعة هذه المهمة من اختصاص المدير التنفيذي.');
                return;
            }
            $chatCommand = $action === 'edit' && \App\Services\R34\CommandContext::permits('chat', (string) $d['id']);
            if ($old && PurchaseExecutiveReview::canReview($u, $old) && !$chatCommand
                && self::taskDepartmentAccess($u, $d['department'] ?? null) !== 'all') abort(403);
            if ($action === 'edit' && !$chatCommand && self::usesAssignedExecution($u, $d)
                && self::isTaskExecutionUpdate($old, $new, $changed)) return;
            if (!self::readable($u, $resource, $d, $chatCommand ? 'details' : 'list')) {
                abort_unless(!$chatCommand && $action === 'edit' && $old !== null
                    && self::isTaskExecutionUpdate($old, $new, $changed)
                    && self::canExecuteTaskFromDetails($u, $old), 403);
            }
            if ($action==='delete') { abort_unless($u->globalPermission('deleteTasks') && $u->allows($module,'delete'),403); return; }
            $worker=['employeeState','status','workTiming','workChat','attachments','notes','completedAt','completedBy','returnedForRevision','reviewManager','marketingApprovalIntent'];
            if ($chatCommand && SocialSubtaskFlow::productionMember($u, $old ?? [])
                && !array_diff($changed, ['workChat', 'attachments'])) return;
            if (self::taskOwn($u,$d) && !array_diff($changed,$worker)) {
                if (array_intersect($changed,['employeeState','status','workTiming','returnedForRevision'])) abort_unless($u->allowsWork($module,'status'),403);
                if (in_array('attachments',$changed,true)) {
                    abort_unless($chatCommand || $u->allowsWork($module, 'attachments'), 403);
                }
                abort_if(in_array($new['status']??'',['awaiting_invoice','invoiced','no_invoice','cancelled'],true),403); return;
            }
            abort_unless($u->allowsWork($module,'edit')||$u->managesWork($d['department']??''),403);
            if (array_intersect($changed,['department','assignee','assigneeId','assignmentMode','sharedDistributionRoot'])) abort_unless($u->allowsWork($module,'assign')||$u->managesWork($d['department']),403);
            return;
        }
        if (in_array($resource,['hr-requests','hr-approvals'],true)) {
            if ($action==='create') { abort_unless(self::own($u,$new)||$u->allows('hr','create'),403); return; }
            if (!array_diff($changed,['finalSeenAt','finalSeenBy','resultSeenAt','resultSeenBy','employeeSeenAt','employeeSeenBy'])) { abort_unless(self::own($u,$d),403); return; }
            if (\App\Services\R34\Hierarchy::executiveLeave($d) || \App\Services\R34\Hierarchy::currentHrApprover($d)) {abort_unless(\App\Services\R34\Hierarchy::isHrApprover($u,$d)&&self::readable($u,$resource,$d,'details'),403,'هذا الطلب مخصص للمسؤول المحدد في سلسلة الاعتماد.');return;}
            $stage=($d['route']??$d['levels']??[])[$d['stageIndex']??$d['currentLevel']??0]??'';
            $dep=$d['department']??Employee::find($d['employeeId']??'')?->department??'';
            $manager=in_array($stage,['المدير المباشر','مدير القسم','مدير القسم الحالي','مدير القسم الجديد'],true);
            if ($stage==='مدير القسم الجديد') $dep=$d['data']['target']??'';
            $stageModule=User::departmentApp(is_array($stage)?($stage['department']??''):$stage);
            $stageModule=['مسؤول الموارد البشرية'=>'hr','المدير التنفيذي / الإدارة العليا'=>'admin'][$stageModule]??$stageModule;
            abort_unless($manager?$u->manages($dep):$u->allows($stageModule,'approve'),403,'لا يمكنك اعتماد هذه المرحلة.'); return;
        }
        if ($resource==='announcements' && $action==='edit' && !array_diff($changed,['readBy','readAtBy'])) { abort_unless(self::readable($u,$resource,$d),403); return; }
        if ($resource==='employment-contracts' && $action==='edit' && !array_diff($changed,['signatures','status'])) { abort_unless(self::own($u,$d)||$u->allows('hr','approve'),403); return; }
        if ($resource==='executive-reports' && $action==='create') { abort_unless($u->manages($d['department']??'')||$u->allows('admin','create'),403); return; }
        if ($resource==='support-requests' && $action==='create') {
            if ($module === 'logistics') {
                $source = StockRules::logisticsSource($u);
                abort_unless(($source !== '' && ($new['sourceDepartment'] ?? '') === $source) || $u->allows($module,'create'),
                    403, 'تعذّر تحديد قسم مقدّم الطلب اللوجستي. راجع قسم الموظف في حسابك.');
            } else {
                abort_unless(($new['sourceDepartment']??'')===$u->department||$u->allows($module,'create'),403);
            }
            return;
        }
        abort_unless($u->allows($module,$action),403,'لا تملك صلاحية تنفيذ هذا الإجراء.');
    }
}
