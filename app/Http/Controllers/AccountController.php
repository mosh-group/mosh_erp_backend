<?php
namespace App\Http\Controllers;
use App\Models\{User,Role,Employee,Setting};
use App\Support\{AccountAccess,Audit,ClientWaiting,MarketingTemplates,PersonalReminders,ReceivedTaskOrder};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AccountController extends Controller
{
    private function guard(Request $r, string $resource): void {
        abort_unless($r->user()->globalPermission($resource==='roles'?'managePermissions':'manageUsers'),403);
    }
    private function resource(Request $r): string { return $r->route('accounts'); }
    public function index(Request $r) {
        $kind=$this->resource($r); $this->guard($r,$kind);
        $actor=$r->user();
        $q=$kind==='roles'?Role::query():AccountAccess::directoryUsers($actor);
        if ($s=trim((string)$r->input('q',''))) $q->where('name','like','%'.$s.'%');
        $p=$q->orderBy('name')->orderBy('id')->paginate(min(100,max(1,(int)$r->input('perPage',50))));
        $documents=array_map(fn($item)=>$item instanceof User?AccountAccess::directoryDocument($actor,$item):$item->document(),$p->items());
        return $this->ok($documents,200,['page'=>$p->currentPage(),'perPage'=>$p->perPage(),'total'=>$p->total(),'lastPage'=>$p->lastPage()]);
    }
    public function show(Request $r, string $id) {
        $kind=$this->resource($r); $this->guard($r,$kind);
        $query=$kind==='roles'?Role::query():AccountAccess::visibleUsers($r->user());
        return $this->ok($query->findOrFail($id)->document());
    }
    public function employeeAccountStatus(Request $request)
    {
        $this->guard($request, 'users');
        $actor = $request->user();
        $employees = Employee::query()
            ->select(['id', 'department', 'data->name as name'])
            ->withExists('account')
            ->where(fn ($query) => $query->whereNull('data->archivedAt')->orWhere('data->archivedAt', ''));

        if (!AccountAccess::coversAllDepartments($actor) && !AccountAccess::canCreateEmployeesAcrossDepartments($actor)) {
            $department = AccountAccess::department($actor);
            if ($department === '') return $this->ok([]);
            \App\Support\SocialDepartments::staffIn($employees, $department);
        }

        return $this->ok($employees->orderBy('id')->get()->map(static fn (Employee $employee) => [
            'id' => (string) $employee->id,
            'name' => (string) ($employee->name ?: $employee->id),
            'department' => (string) ($employee->department ?? ''),
            'hasAccount' => (bool) $employee->account_exists,
        ])->all());
    }


    public function store(Request $r) { return $this->write($r,null); }
    public function update(Request $r, string $id) { return $this->write($r,$id); }
    private function write(Request $r, ?string $id) {
        $kind=$this->resource($r); $this->guard($r,$kind);
        $out=DB::transaction(function () use($r,$id,$kind) {
            DB::table('app_locks')->where('id','business')->increment('revision');
            $class=$kind==='roles'?Role::class:User::class;
            $row=$id?$class::findOrFail($id):null;
            if ($row instanceof User) $this->authorizeTarget($r->user(),$row);
            if ($row) abort_unless((int)$r->input('_version')===$row->version,409,'تغير السجل. حدث الصفحة ثم حاول مجدداً.');
            $before=$row?->document();
            // Validate the merged record: PATCH changes only the fields supplied by the caller.
            if ($row) $r->merge(array_replace($before,$r->all()));
            if ($kind==='roles') {
                abort_if($row?->id==='app_programmer',403,'لا يمكن تعديل صلاحيات الحساب الأساسي.');
                $v=$r->validate(['name'=>'required|string|max:150','scope'=>'required|in:all,department,department_limited,custom',
                    'taskScope'=>'required|in:all,department,mine','landing'=>'nullable|string|max:80',
                    'scopeActions'=>'present|array','scopeActions.*'=>'boolean','globals'=>'present|array','globals.*'=>'boolean',
                    'modules'=>'present|array','modules.*'=>'array','modules.*.*'=>'boolean']);
                unset($v['globals']['personalTaskCreate']);
                $this->permissionCeiling($r->user(),$v);
                $row??=new Role(['id'=>'ROLE-'.Str::ulid(),'protected'=>false,'version'=>0]);
                $row->fill(['name'=>$v['name'],'data'=>$v,'version'=>$row->version+1])->save();
            } else {

                $p=Setting::valueOf('security');
                $r->merge(['username'=>mb_strtolower(trim((string)$r->input('username')))]);
                $v=$r->validate(['name'=>'required|string|max:150','username'=>['required','string','min:3','max:80','regex:/^[\pL\pN_.@-]+$/u',Rule::unique('users')->ignore($id)],
                    'roleId'=>'required|string|exists:roles,id','employeeId'=>['nullable','string','exists:employees,id',Rule::unique('users','employee_id')->ignore($id)],
                    'department'=>'nullable|string|max:150','active'=>'required|boolean','mustChange'=>'boolean',
                    'taskScope'=>'nullable|in:inherit,mine,department,all','landing'=>'nullable|string|max:80',
                    'password'=>[$id?'nullable':'required','string','min:'.max(6,$p['minLength']??6),'max:128']]);
                abort_if($v['roleId']==='app_programmer' && !$row?->root(),403);
                if ($row?->root()) abort_unless($v['active'] && $v['roleId']==='app_programmer',422,'لا يمكن تعطيل أو تغيير دور الحساب الأساسي.');
                abort_if($row?->id===$r->user()->id && !$v['active'],422,'لا يمكن تعطيل حسابك الحالي.');
                $role=Role::findOrFail($v['roleId']);
                abort_if($role->id==='role_admin' && $row?->role?->id!=='role_admin',422,'اختر دوراً متاحاً للمستخدم.');
                if (($v['taskScope']??'')==='mine'||$v['roleId']==='role_employee'||($role->data['scope']??'')==='department_limited') abort_unless(!empty($v['employeeId']),422,'اربط الحساب بملف الموظف.');
                $this->permissionCeiling($r->user(),$role->data);
                if (!$r->user()->root() && ($v['taskScope']??'inherit')==='all') abort_unless($r->user()->taskScope()==='all',403);
                $row??=new User(['id'=>'USR-'.Str::ulid(),'data'=>[],'auth_version'=>1,'version'=>0,'is_root'=>false]);
                $employee=isset($v['employeeId'])?Employee::find($v['employeeId']):null;
                abort_if($employee&&!empty($employee->data['archivedAt']),422,'ملف الموظف مؤرشف؛ استعده أولاً قبل ربط حساب دخول.');
                $department=$employee?->department??($v['department']??'');
                $hrEmployeeCreation = $id === null && $employee && $role->id === 'role_employee'
                    && in_array($v['taskScope'] ?? 'inherit', ['inherit','mine'], true)
                    && AccountAccess::canCreateEmployeesAcrossDepartments($r->user());
                abort_unless($hrEmployeeCreation || AccountAccess::coversDepartment($r->user(),$department),403,'إنشاء وإدارة الحسابات خارج قسمك غير متاح.');
                $attrs=['name'=>$v['name'],'username'=>mb_strtolower(trim($v['username'])),'role_id'=>$v['roleId'],
                    'employee_id'=>$employee?->id,'department'=>$department,
                    'active'=>$v['active'],'must_change'=>$v['mustChange']??($id?$row->must_change:($p['forceNewPassword']??true)),
                    'data'=>array_merge($row->data??[],['taskScope'=>$v['taskScope']??'inherit','landing'=>$v['landing']??'dashboard']),
                    'version'=>$row->version+1];
                if (!empty($v['password'])) { $attrs['password']=$v['password']; $attrs['auth_version']=$row->auth_version+1; }
                if ($row->exists && $row->employee_id !== $attrs['employee_id']) {
                    ReceivedTaskOrder::forget($row);
                    MarketingTemplates::forget($row);
                }
                $row->fill($attrs)->save();
                // The old document may have loaded a different employee or role before reassignment.
                $row->setRelation('employee', $employee)->setRelation('role', $role);
            }
            Audit::record($r->user(),'security',$kind,$row->id,$id?'update':'create',$before,$row->document());
            return $row->document();
        });
        return $this->ok($out,$id?200:201);
    }
    private function permissionCeiling(User $actor, array $data): void {
        abort_unless(AccountAccess::withinPermissionCeiling($actor,$data),403);
    }
    private function authorizeTarget(User $actor, User $target): void
    {
        if ($actor->root()) {
            return;
        }
        abort_if($target->root(),403);
        abort_unless(AccountAccess::coversDepartment($actor,AccountAccess::department($target)),403,'إدارة الحسابات خارج قسمك غير متاحة.');
        abort_unless(AccountAccess::canManageTarget($actor,$target),403);
    }

    public function destroy(Request $r,string $id) {
        $kind=$this->resource($r); $this->guard($r,$kind);
        DB::transaction(function () use($r,$id,$kind) {
            DB::table('app_locks')->where('id','business')->increment('revision');
            $class=$kind==='roles'?Role::class:User::class; $row=$class::findOrFail($id);
            if ($row instanceof User) $this->authorizeTarget($r->user(),$row);
            abort_unless((int)$r->input('_version')===$row->version,409);
            if ($kind==='roles') abort_if($row->protected || $row->users()->exists(),409,'الدور محمي أو مستخدم.');
            else abort_if($row->root() || $id===$r->user()->id,403);
            Audit::record($r->user(),'security',$kind,$id,'delete',$row->document()); $row->delete();
            if ($row instanceof User) {
                PersonalReminders::forget($row);
                MarketingTemplates::forget($row);
                ClientWaiting::forget($row);
                ReceivedTaskOrder::forget($row);
            }
        });
        return $this->ok(null);
    }
    public function permissions(Request $r,string $id) {
        return DB::transaction(function () use ($r,$id) {
            DB::table('app_locks')->where('id','business')->increment('revision');
        abort_unless($r->user()->globalPermission('managePermissions'),403);
        $u=User::findOrFail($id); abort_if($u->root(),403);
        $this->authorizeTarget($r->user(),$u);
        $v=$r->validate(['globalOverrides'=>'present|array','globalOverrides.*'=>'boolean',
            'globalOverrides.createGeneralTasks'=>'sometimes|nullable|boolean:strict',
            'moduleOverrides'=>'present|array','moduleOverrides.*'=>'array','moduleOverrides.*.*'=>'boolean',
            'moduleOverrides.sales.roadsideBoards'=>'sometimes|nullable|boolean:strict','_version'=>'required|integer']);
        abort_unless($v['_version']===$u->version,409);
        // Older editors do not send this key. Only an explicit null restores the department default.
        $v['globalOverrides'] ??= [];
        unset($v['globalOverrides']['personalTaskCreate']);
        $previous = data_get($u->data, 'globalOverrides.createGeneralTasks');
        if (!array_key_exists('createGeneralTasks', $v['globalOverrides'])) {
            if (is_bool($previous)) $v['globalOverrides']['createGeneralTasks'] = $previous;
        } elseif ($v['globalOverrides']['createGeneralTasks'] === null) {
            // Clearing a denial can itself grant creation through the department default.
            if ($previous === false && $u->generalTaskDefault()) {
                abort_unless($r->user()->canCreateGeneralTask(), 403);
            }
            unset($v['globalOverrides']['createGeneralTasks']);
        }
        $v['moduleOverrides'] ??= [];
        $previousBoards = data_get($u->data, 'moduleOverrides.sales.roadsideBoards');
        if (array_key_exists('roadsideBoards', $v['moduleOverrides']['sales'] ?? [])) {
            $boards = $v['moduleOverrides']['sales']['roadsideBoards'];
            // Clearing a denial can restore a board grant from the reporting hierarchy.
            if ($boards !== $previousBoards) abort_unless($r->user()->canManageSalesBoards(), 403);
            if ($boards === null) unset($v['moduleOverrides']['sales']['roadsideBoards']);
        } elseif (is_bool($previousBoards)) {
            $v['moduleOverrides']['sales']['roadsideBoards'] = $previousBoards;
        }
        $this->permissionCeiling($r->user(),['globals'=>$v['globalOverrides'],'modules'=>$v['moduleOverrides']]);
        $old=$u->document(); unset($v['_version']);
        $u->update(['data'=>array_merge($u->data??[],$v),'version'=>$u->version+1]);
        Audit::record($r->user(),'security','users',$id,'permissions',$old,$u->document());
        return $this->ok($u->document());
        });
    }
    public function password(Request $r,string $id) {
        return DB::transaction(function () use ($r,$id) {
            DB::table('app_locks')->where('id','business')->increment('revision');
        $this->guard($r,'users'); $u=User::findOrFail($id);
        $this->authorizeTarget($r->user(),$u);
        $min=max(6,Setting::valueOf('security')['minLength']??6);
        $v=$r->validate(['password'=>'required|string|min:'.$min.'|max:128|confirmed','_version'=>'required|integer']);
        abort_unless($v['_version']===$u->version,409);
        $u->update(['password'=>$v['password'],'must_change'=>true,'auth_version'=>$u->auth_version+1,'version'=>$u->version+1,'failed_attempts'=>0,'locked_until'=>null]);
        Audit::record($r->user(),'security','users',$id,'password_reset');
        return $this->ok($u->document());
        });
    }
}
