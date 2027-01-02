<?php
namespace App\Http\Controllers;
use App\Models\{Setting,Role};
use App\Services\R34\Hierarchy;
use App\Support\{AccountAccess,DirectWork,SessionIdle,TaskReadQuery};
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
class BootstrapController extends Controller
{
    private const SHARED = [
        'customers', 'services', 'tasks', 'employees', 'hr-requests', 'announcements',
        'work-presence', 'field-work', 'field-templates', 'wisdom',
    ];

    private const SECTION_MODULES = [
        'dashboard' => [], 'employeePortal' => [],
        'tasks' => ['purchases'], 'sales' => ['sales'],
        'marketing' => [], 'social' => [], 'hr' => ['hr'],
        'admin' => ['admin', 'purchases'],
        'it' => [], 'design' => [], 'photo' => [], 'editing' => [], 'promotion' => [], 'platform' => [],
        'purchases' => ['purchases', 'warehouses'],
        'logistics' => ['logistics', 'purchases', 'warehouses'],
        'warehouses' => ['warehouses', 'logistics', 'purchases'],
        'accounting' => ['accounting', 'purchases'],
        'archive' => [], 'instructions' => [],
    ];

    private const SECTION_DEPENDENCIES = [
        'admin' => ['financial-documents', 'payroll-hours', 'payroll-runs', 'hr-approvals'],
        'accounting' => ['quotations', 'payroll-hours', 'payroll-runs'],
    ];

    public function __invoke(Request $r) {
        return Setting::readOnlySnapshot(fn() => $this->build($r));
    }
    private function build(Request $r) {
        $u=$r->user(); $state=['salesOrders'=>[],'operations18'=>['version'=>1,'audit'=>[]],
            'finance21'=>['version'=>1,'audit'=>[]],'finance22'=>['version'=>1,'chart'=>[],'baseline'=>[],'enabledAt'=>now()->toIso8601String(),'audit'=>[]],
            'finance23'=>['version'=>1],'fieldWorkSettingsV30B'=>['version'=>'30B','initialized'=>true],
            'fieldWorkV30B'=>['version'=>'30B'],'employeeContracts'=>[]];
        $filters = $r->validate([
            'section' => ['sometimes', 'required', Rule::in(array_keys(self::SECTION_MODULES))],
            'tasks' => ['sometimes', 'required', Rule::in(['omit', 'mine'])],
        ]);
        $section = $filters['section'] ?? null;
        $settingSpecs = config('mosh.spec.settings');
        $stored = Setting::whereKey(array_keys($settingSpecs))->get(['id','value','version'])->keyBy('id');
        // Resource permissions and the response must use the same request-local values.
        foreach ($settingSpecs as $key => $spec) {
            Setting::memoizedRead($key, fn() => $stored->get($key)?->value);
        }
        $loaded = [];
        foreach (config('mosh.spec.resources') as $resource=>$spec) {
            $include = $section === null || in_array($resource, self::SHARED, true)
                || in_array($spec['module'], self::SECTION_MODULES[$section], true)
                || in_array($resource, self::SECTION_DEPENDENCIES[$section] ?? [], true);
            $taskMode = $resource === 'tasks' ? ($filters['tasks'] ?? null) : null;
            if ($taskMode === 'omit') $include = false;
            if ($include) $loaded[] = $resource;
            $rows = [];
            if ($include && !$u->must_change) {
                $rows = $taskMode === 'mine' ? TaskReadQuery::forDatabase()->mine($u) : ResourceController::rows($r, $resource);
            }
            if ($spec['mode']==='map') $rows=(object)array_column($rows,null,'id');
            data_set($state,$spec['statePath'],$rows);
        }
        if (in_array('tasks', $loaded, true)) {
            $state['followUpWaiting'] = TaskReadQuery::forDatabase()->followUpWaiting($u);
        }
        $settings=[];
        foreach ($settingSpecs as $key=>$spec) {
            $s=$stored->get($key);
            $value=(!$u->must_change&&\App\Support\RecordAccess::settingsReadable($u,$key))?Setting::valueOf($key):[];
            if ($key === 'department-managers') $value = (object)\App\Support\DepartmentManagers::normalize($value);
            data_set($state,$spec['path'],$value); $settings[$key]=['value'=>$value,'_version'=>$s?->version??1];
        }
        $roles=($u->globalPermission('managePermissions')||$u->globalPermission('manageUsers'))?Role::all():collect([$u->role])->filter();
        $users=$u->globalPermission('manageUsers')?AccountAccess::visibleUsers($u)->with(['employee','role'])->get():collect([$u]);
        $reportingHierarchy = $u->must_change ? null : Arr::only(
            Hierarchy::get(), ['enabled','generalManagerId','reportsTo','_version']
        );
        return $this->ok(['state'=>$state,'settings'=>$settings,'reportingHierarchy'=>$reportingHierarchy,
            'directWorkEnabled'=>DirectWork::enabled($u),
            'operationsRequests'=>[
                'enabled'=>!$u->must_change,
                'worker'=>!$u->must_change && \App\Support\OperationsDispatch::worker($u),
                'logisticsMember'=>!$u->must_change && \App\Support\OperationsRequests::member($u,'logistics'),
                'configure'=>\App\Support\OperationsFinance::configure($u),
            ],
            'departmentManagerCoverage'=>$u->must_change?null:\App\Support\DepartmentManagers::view($u),'loadedResources'=>$loaded,'user'=>$u->document(),'roles'=>$roles->map(fn($x)=>$x->document())->values(),
            'users'=>$users->map(fn($x)=>$x->document())->values(),'security'=>$u->root()?SessionIdle::policy(Setting::valueOf('security')):Arr::only(Setting::valueOf('security'),['minLength']),
            'revision'=>DB::table('app_locks')->where('id','business')->value('revision'),'csrfToken'=>csrf_token(),
            'resources'=>array_map(fn($s)=>Arr::only($s,['statePath','mode']),config('mosh.spec.resources')),
            'settingPaths'=>array_map(fn($s)=>$s['path'],$settingSpecs)]);
    }
}
