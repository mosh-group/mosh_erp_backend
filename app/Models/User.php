<?php
namespace App\Models;

use App\Services\R34\Hierarchy;
use App\Support\{AccountAccess, DepartmentManagers, R19HrAccess, SocialDepartments, SocialSubtaskFlow};

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Auth\User as LaravelUser;
use Illuminate\Notifications\Notifiable;

class User extends LaravelUser implements Authenticatable
{
    use Notifiable;

    private const ZKTECO_HR_READ_PERMISSIONS = ['zktecoStatus', 'zktecoMappings', 'zktecoUnmapped'];
    private const PERSONAL_TASK_PERMISSIONS = ['personalTaskCreate', 'personalTaskCompleted'];
    private const EMPLOYEE_ACTIONS = ['view', 'running', 'details', 'status'];

    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];
    protected $hidden = ['password','remember_token','failed_attempts','locked_until','auth_version'];
    protected static function booted(): void
    {
        static::updating(function (self $user) {
            if ($user->isDirty('active') && !$user->isDirty('auth_version')) {
                $user->auth_version = (int) $user->auth_version + 1;
            }
            if ($user->isDirty(['auth_version', 'password', 'must_change'])) {
                $user->setRememberToken(null);
            }
        });
    }
    protected function casts(): array
    {
        return ['data'=>'array','active'=>'boolean','is_root'=>'boolean','must_change'=>'boolean',
            'locked_until'=>'datetime','last_login'=>'datetime','password'=>'hashed','version'=>'integer'];
    }
    public function getDepartmentAttribute(?string $value): ?string
    {
        return SocialDepartments::employee($value, $this->attributes['employee_id'] ?? null, $this->attributes['id'] ?? null);
    }

    public function role() { return $this->belongsTo(Role::class); }
    public function employee() { return $this->belongsTo(Employee::class); }
    public static function departmentApp(string $department): string
    {
        return ['الإدارة'=>'admin','تكنولوجيا المعلومات'=>'it','قسم تكنولوجيا المعلومات'=>'it','IT'=>'it','الموارد البشرية'=>'hr','المبيعات'=>'sales','التسويق'=>'marketing','النشر'=>'social','قسم النشر'=>'social','السوشال ميديا'=>'social','السوشل ميديا'=>'social','قسم السوشال ميديا'=>'social',
            'التصميم'=>'design','التصوير'=>'photo','المونتاج'=>'editing','الترويج'=>'promotion',
            'الخدمات الإدارية'=>'logistics','اللوجستيات'=>'logistics','المشتريات'=>'purchases','المحاسبة'=>'accounting',
            'المستودعات العامة'=>'warehouses','المهمات'=>'tasks','MOSH MEDIA'=>'platform'][$department] ?? $department;
    }
    public function root(): bool { return $this->is_root && $this->role_id === 'app_programmer'; }
    public function primaryAdmin(): bool
    {
        return $this->active && !$this->must_change && $this->root() && $this->username === 'mosh_admin';
    }
    /** The default follows actual department membership and the current Marketing appointment. */
    public function generalTaskDefault(): bool
    {
        return $this->root() || $this->role_id === 'role_admin'
            || in_array(self::departmentApp(AccountAccess::department($this)), ['admin', 'sales'], true)
            || $this->manages(SocialSubtaskFlow::MARKETING);
    }

    /** Older permission editors saved every checkbox, including inherited role grants. */
    public function canCreateGeneralTask(): bool
    {
        if (!$this->active || $this->must_change) return false;
        if ($this->root()) return true;
        $override = data_get($this->data, 'globalOverrides.createGeneralTasks');
        return is_bool($override) ? $override : $this->generalTaskDefault();
    }

    /** Package and subtask workflows retain their existing independent grants. */
    public function legacyTaskCreationGrant(): bool
    {
        return $this->active && ($this->root() || (bool) data_get($this->data, 'globalOverrides.createTasks',
            fn () => data_get($this->role?->data, 'globals.createTasks', false)));
    }

    public function globalPermission(string $key): bool
    {
        if (!$this->active || $key === 'personalTaskCreate') return false;
        if ($key === 'createTasks' || $key === 'createGeneralTasks') return $this->canCreateGeneralTask();
        if ($key === 'createCustomers' || $key === 'editCustomers') return $this->customerPermission($key === 'createCustomers' ? 'create' : 'edit');
        $personalTaskPermission = in_array($key, self::PERSONAL_TASK_PERMISSIONS, true);
        if ($personalTaskPermission && ($this->must_change || !$this->employee_id)) return false;
        if ($this->root()) return true;
        if ($key==='appearanceSettings' && $this->globalPermission('systemCustomization')) return true;
        return (bool) data_get($this->data, 'globalOverrides.'.$key, function () use ($key, $personalTaskPermission) {
            if (data_get($this->role?->data, 'globals.'.$key, false)) return true;
            if ($personalTaskPermission) return \App\Support\PersonalTask::publishingEmployee($this) !== null;
            // Reuse the designated HR manager account for attendance integration monitoring.
            return in_array($key, self::ZKTECO_HR_READ_PERMISSIONS, true)
                && \App\Support\HrLeavePolicy::canManage($this);
        });
    }
    public function allows(string $module, string $action='view'): bool
    {
        if (!$this->active) return false;
        if ($module === 'sales' && $action === 'roadsideBoards') return $this->canManageSalesBoards();
        if ($module === 'instructions') {
            if ($action === 'view') return true;
            if (in_array($action, ['create', 'edit', 'delete'], true)) {
                return \App\Support\R19HrAccess::canManageHandbook($this);
            }
        }
        if ($this->root() || $module === 'dashboard') return true;
        $marketing = in_array($module, ['marketing','social'], true) ? $this->marketingEmployeePermissions() : null;
        if ($marketing !== null && in_array($action, self::EMPLOYEE_ACTIONS, true)) {
            if ($module === 'marketing') return $marketing[$action];
            if ($marketing['formerPreset']) return false;
        }
        // A stale Social login must not grant the publishing workspace by inheritance.
        $home = $marketing !== null && $module === 'social' ? 'marketing' : self::departmentApp((string)$this->department);
        return $this->configuredModuleAction($module, $action, $home);
    }

    /** Cross-department customer files retain their original account permissions.
     * Opening the employee's own work must not grant this separate directory. */
    public function canTrackMarketingCustomers(): bool
    {
        if (!$this->active) return false;
        $home = self::departmentApp((string)$this->department);
        return $this->root() || ($this->configuredModuleAction('marketing', 'view', $home)
            && $this->configuredModuleAction('marketing', 'details', $home));
    }

    private function configuredModuleAction(string $module, string $action, string $home): bool
    {
        $role=$this->role?->data ?? [];
        $base=(bool)data_get($role,'modules.'.$module.'.'.$action,false);
        if ($module==='social' && $this->legacySocialAccess() && $action==='view') $base=true;

        if (($role['scope']??'')==='all') $base=true;
        if (in_array($role['scope']??'', ['department','department_limited'],true) && ($module === $home || $this->managesModule($module))) {
            $base=(bool)data_get($role,'scopeActions.'.$action,false);
        }
        if (!$base && in_array($module, array_map(self::departmentApp(...), \App\Support\DepartmentManagers::actingDepartments($this)), true)) {
            $base = (bool)(\App\Support\DepartmentManagers::actions()[$action] ?? false);
        }
        return (bool)data_get($this->data,'moduleOverrides.'.$module.'.'.$action,$base);
    }
    /** Legacy publishing grants retain access to the moved social workspace only, not department approvals. */
    public function legacySocialAccess(): bool
    {
        if (!$this->active || !$this->allows('marketing','view')) return false;
        foreach (['connectInstagram','publishInstagramDirect','scheduleInstagramDirect','approveInstagramPosts','viewInstagramInsights','connectFacebook','publishFacebookDirect','scheduleFacebookDirect','approveFacebookPosts','viewFacebookInsights'] as $key) {
            if ($this->globalPermission($key)) return true;
        }
        return false;
    }
    /** Old role and per-user toggles cannot grant rights over the customer master. */
    public function customerPermission(string $action): bool
    {
        return in_array($action, ['create', 'edit'], true)
            && \App\Support\SalesCustomerAssignments::canManage($this);
    }

    /** Separate the standalone board from department management and task actions. */
    public function canOpenTasksSection(): bool
    {
        if (!$this->active || $this->must_change) return false;
        return $this->root() || $this->canTrackCompanyTasks();
    }

    public function canTrackCompanyTasks(): bool
    {
        // Only explicitly delegated accounts use the limited company summary.
        if ($this->root() || !$this->employee_id
            || data_get($this->data, 'globalOverrides.viewAllTasks') === false
            || data_get($this->data, 'moduleOverrides.tasks.view') === false
            || data_get($this->data, 'moduleOverrides.tasks.list') === false) {
            return false;
        }

        return \App\Support\AccountAccess::allowedActiveEmployee($this, config('mosh.general_task_accounts', [])) !== null;
    }

    public function taskScope(): string
    {
        if ($this->root()) return 'all';
        $own=$this->data['taskScope']??'inherit';
        return in_array($own,['mine','department','all'],true)?$own:($this->role?->data['taskScope']??'mine');
    }
    /** Use the ordinary employee role for the HR department, without rewriting
     * saved settings or granting list, management, package or publishing rights. */
    public function marketingEmployeePermissions(): ?array
    {
        if (!$this->employee_id || $this->root() || ($this->role?->data['scope'] ?? '') !== 'department_limited'
            || !$this->employee || !SocialDepartments::marketingStaff($this->employee, $this)) return null;
        $former = SocialSubtaskFlow::formerMarketingPreset($this);
        $overrides = $former ? [] : ($this->data['moduleOverrides']['marketing'] ?? []);
        $defaults = $this->role->data['scopeActions'] ?? [];
        $permissions = ['formerPreset'=>$former];
        foreach (self::EMPLOYEE_ACTIONS as $action) {
            $permissions[$action] = (bool) ($overrides[$action] ?? $defaults[$action] ?? false);
        }
        return $permissions;
    }

    /** The assigned-work entry is separate from access to Marketing records and customers. */
    public function marketingTasksOnly(): bool
    {
        return !$this->root() && SocialSubtaskFlow::canReceiveSocialTasks($this)
            && !$this->managesWork(SocialSubtaskFlow::MARKETING)
            && (!$this->allows('marketing', 'view') || ($this->taskScope() === 'mine' && $this->marketingEmployeePermissions() === null));
    }
    /** An old preset can still have an explicit list denial. Preserve its
     * assignment-based reads without granting access to the general list. */
    public function usesAssignedMarketingAccess(): bool
    {
        return ($this->marketingEmployeePermissions()['formerPreset'] ?? false) || $this->marketingTasksOnly();
    }
    /** Delegated billing and service access for existing tasks only. */
    public function isSalesTaskDelegate(): bool
    {
        return !$this->root() && self::departmentApp((string) $this->department) === 'sales'
            && ($this->employee_id === 'EMP/00496' || $this->username === 'احمد_ديب');
    }

    public function canBillSalesTasks(): bool
    {
        return $this->active && !$this->must_change && $this->isSalesTaskDelegate()
            && $this->allows('sales', 'view') && $this->allows('sales', 'edit') && $this->allows('sales', 'create');
    }

    /** A saved account decision takes precedence over the two reporting hierarchy positions. */
    public function canManageSalesBoards(): bool
    {
        if ($this->primaryAdmin()) return true;
        if (!$this->active || $this->must_change || !$this->employee_id) return false;

        $employeeId = (string) $this->employee_id;
        $grant = data_get($this->data, 'moduleOverrides.sales.roadsideBoards');
        if ($grant === null) {
            $hierarchy = Hierarchy::get();
            $grant = in_array($employeeId, [$hierarchy['generalManagerId'], $hierarchy['executiveId']], true);
        }
        if ($grant !== true) {
            return false;
        }

        // A missing or ambiguous employee link must not authorize a login.
        $account = Hierarchy::userFor($employeeId);
        if (!$account || !$account->is($this) || $account->must_change) return false;
        $employee = $account->employee;
        return $employee && R19HrAccess::activeEmployee($employee)
            && empty($employee->data['archivedAt']) && empty($employee->data['deletedAt']);
    }

    public function completedPackageTasksOnly(): bool
    {
        return data_get($this->data, 'globalOverrides.completedPackageTasksOnly') === true;
    }

    public function manages(string $department): bool
    {
        if (!$this->active) return false;
        if ($this->root()) return true;
        $employee = $this->employee;
        if (!$employee || !\App\Support\R19HrAccess::activeEmployee($employee)) return false;
        return (string)(\App\Support\DepartmentManagers::effective()[$department] ?? '') === (string)$this->employee_id;
    }
    /** Manual delegation affects task operations only. Never feed these grants into
     * allows(), customer, billing, hiring, leave, payroll or general creation policies. */
    public function managesWork(string $department): bool
    {
        if (!$this->active || $this->must_change) return false;
        if ($this->root()) return true;
        return $this->employee_id && $this->employee && \App\Support\R19HrAccess::activeEmployee($this->employee)
            && (DepartmentManagers::workEffective()[$department] ?? '') === (string) $this->employee_id;
    }

    private function workPermissions(): array
    {
        if (!$this->active || $this->must_change || !$this->employee_id || $this->root()) return [];
        $result = [];
        foreach (DepartmentManagers::workCoverage()['manual'] as $department => $term) {
            $module = self::departmentApp($department);
            if ($term['delegateUserId'] === (string) $this->id) {
                // "create" here only permits linked work, never a new standalone task.
                $result[$module] = array_fill_keys(['view','list','details','running','approvals',
                    'assign','edit','status','approve','attachments','create'], true);
            } elseif ($term['managerUserId'] === (string) $this->id) {
                $result[$module] = array_fill_keys(['assign','edit','approve','approvals','create'], false);
            }
        }
        return $result;
    }

    public function allowsWork(string $module, string $action = 'view'): bool
    {
        return $this->workPermissions()[$module][$action] ?? $this->allows($module, $action);
    }

    private function managesModule(string $module): bool
    {
        if (!$this->employee_id) return false;
        foreach (\App\Support\DepartmentManagers::effective() as $department => $id) {
            if ($id === (string)$this->employee_id && self::departmentApp($department) === $module && $this->manages($department)) return true;
        }
        return false;
    }
    public function administration(): bool
    {
        return $this->root() || ($this->allows('admin','approve') && ($this->role?->data['scope']??'')==='all') || ($this->department==='الإدارة' && $this->manages('الإدارة'));
    }
    public function effectivePermissions(): array
    {
        $modules=['it','dashboard','tasks','admin','hr','sales','marketing','social','design','photo','editing','promotion','logistics','purchases','accounting','warehouses','platform','archive','instructions'];
        $actions=['view','dashboard','running','approvals','list','details','create','edit','status','assign','delete','approve','attachments','reports','print','export'];
        $globals=['communicationOversight','connectFacebook','publishFacebookDirect','scheduleFacebookDirect','approveFacebookPosts','viewFacebookInsights','viewITSecrets','manageITAccounts','connectInstagram','scheduleInstagramDirect','publishInstagramDirect','approveInstagramPosts','viewInstagramInsights','systemCustomization','appearanceSettings','manageUsers','managePermissions','viewPasswords','auditLog','publishAdministrativeCirculars','createTasks','createCustomers','editCustomers','notifications','viewAllTasks','editCoreTaskData','deleteTasks','viewArchive','zktecoStatus','zktecoSyncActivity','zktecoUnmapped','zktecoRetry','zktecoReconciliation','zktecoErrors','zktecoDeviceDetails','zktecoRawAudit','zktecoMappings','zktecoMappingActions','manageOfficialStationery','approveOfficialSeal'];
        $globals = array_merge($globals, self::PERSONAL_TASK_PERMISSIONS);
        $permissions=[];foreach ($modules as $module) foreach ($actions as $action) $permissions[$module][$action]=$this->allows($module,$action);
        return ['role'=>$this->role?->document(),'workPermissions'=>$this->workPermissions(),'effectivePermissions'=>['modules'=>$permissions,'globals'=>array_combine($globals,array_map(fn($key)=>$key==='createCustomers'?$this->customerPermission('create'):($key==='editCustomers'?$this->customerPermission('edit'):$this->globalPermission($key)),$globals))],'effectiveTaskScope'=>$this->taskScope()]
            + \App\Support\PurchaseExecutiveReview::permissions($this);
    }
    public function document(): array
    {
        $data = $this->data ?? [];
        unset($data['globalOverrides']['personalTaskCreate'], $data['canUseCustomerContacts'], $data['canManageCustomerPrivacy'], $data['canViewPrivateCustomerDetails']);
        unset($data['canManageCustomerRecords'], $data['canManageCustomerAssignments'], $data['salesCustomerRevision'], $data['salesCustomerActions'], $data['canReviewSalesQuotes']);
        if (request()->user()?->id === $this->id) {
            $data['canReviewSalesQuotes'] = \App\Support\SalesQuotationReview::manager($this);
            $data['canManageCustomerRecords'] = $data['canManageCustomerAssignments'] =
                \App\Support\SalesCustomerAssignments::canManage($this);
            $data['salesCustomerRevision'] = \App\Support\SalesCustomerAssignments::revision($this) ?: null;
            if ($data['salesCustomerRevision']) {
                $data['salesCustomerActions'] = \App\Models\Setting::readOnlySnapshot(fn () =>
                    array_values(array_filter(['list', 'details', 'create', 'edit'],
                        fn ($action) => \App\Support\SalesCustomerScope::canWork($this, $action))));
            }
            $data['canUseCustomerContacts'] = \App\Support\CustomerContacts::allowed($this);
            $data['canManageCustomerPrivacy'] = \App\Support\CustomerContacts::canManagePrivacy($this);
            $data['canViewPrivateCustomerDetails'] = \App\Support\CustomerContacts::canViewPrivate($this);
        }
        return array_merge($data, ['id'=>$this->id,'name'=>$this->name,'username'=>$this->username,
            'roleId'=>$this->role_id,'employeeId'=>$this->employee_id??'','department'=>$this->department,
            'active'=>$this->active,'isRoot'=>$this->root(),'mustChange'=>$this->must_change,
            'workPermissions'=>$this->workPermissions(),
            'canOpenTasksSection'=>$this->canOpenTasksSection(),
            'canCorrectTaskCustomer'=>\App\Support\TaskQueueTransfer::canManageStore($this),
            'canTrackCompanyTasks'=>$this->canTrackCompanyTasks(),
            'canCreateGeneralTask'=>$this->canCreateGeneralTask(),
            'generalTaskDefault'=>$this->generalTaskDefault(),
            'taskCreationDepartments'=>null, // Standard creation mode, including on older clients.
            'canManageSalesBoards'=>$this->canManageSalesBoards(),
            'canBillSalesTasks'=>$this->canBillSalesTasks(),
            'canSetTaskPrice'=>\App\Support\TaskPricing::canPropose($this),
            'canApproveTaskPricing'=>\App\Support\TaskPricing::canApprove($this),
            'canBillApprovedTasks'=>\App\Support\TaskPricing::canBill($this),
            'taskPricingNeedsExecutive'=>$this->root() && !\App\Support\TaskPricing::executive(),
            'customerPackagePermissions'=>\App\Support\CustomerPackages::permissions($this),
            'canViewCompanyAccountDirectory'=>\App\Support\AccountAccess::canViewCompanyDirectory($this),
            'completedPackageTasksOnly'=>$this->completedPackageTasksOnly(),
            'canCorrectAttendance'=>\App\Support\R19HrAccess::canCorrectAttendance($this),
            'canManageHandbook'=>\App\Support\R19HrAccess::canManageHandbook($this),
            'manageLeavePolicy'=>\App\Support\HrLeavePolicy::canManage($this),
            'zktecoReadPermissions'=>array_combine(self::ZKTECO_HR_READ_PERMISSIONS,
                array_map(fn ($permission) => $this->globalPermission($permission), self::ZKTECO_HR_READ_PERMISSIONS)),
            'manageExternalContacts'=>\App\Support\ExternalContactDirectory::canManage($this),
            'canAccessPublishingCalendar'=>\App\Support\PublishingCalendar::canAccess($this),
            ...\App\Support\PublishingPaymentCards::permissions($this),
            'canAccessCompanyFollowup'=>\App\Support\CompanyFollowup::canAccess($this),
            'canUseKeyAccountFlow'=>\App\Support\KeyAccountTaskFlow::employee($this) !== null,
            'canReceiveSocialTasks'=>SocialSubtaskFlow::canReceiveSocialTasks($this),
            'marketingTasksOnly'=>$this->marketingTasksOnly(),
            'canTrackMarketingCustomers'=>$this->canTrackMarketingCustomers(),
            'marketingEmployeePermissions'=>$this->marketingEmployeePermissions(),
            'canExecuteMarketingAssignment'=>SocialSubtaskFlow::canExecuteMarketingAssignment($this),
            'canCreateSocialSubtask'=>SocialSubtaskFlow::canCreate($this),
            'personalTaskCreate'=>$this->globalPermission('personalTaskCreate'),
            'personalTaskCompleted'=>$this->globalPermission('personalTaskCompleted'),
            'canPublishPersonalTask'=>false, // Old clients use this solely to offer personal publishing creation.
            'lastLogin'=>$this->last_login?->toIso8601String()??'','createdAt'=>$this->created_at?->toIso8601String(),
            '_version'=>$this->version], \App\Support\PurchaseExecutiveReview::permissions($this));
    }
}
