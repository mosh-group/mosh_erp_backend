<?php
namespace App\Http\Controllers;
use App\Support\{PersonalTask,Records,RecordAccess,TaskReadQuery};
use App\Models\Setting;
use App\Services\R34\TaskServices;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class ResourceController extends Controller
{
    public static function rows(Request $r,string $resource): array {
        if ($resource==='tasks') {
            $tasks = TaskReadQuery::forDatabase();
            return Setting::readOnlySnapshot(fn() => $tasks->documents($r->user(),
                $tasks->ordered($tasks->visibleTo($r->user()))->get()));
        }
        $class=Records::model($resource);
        $user = $r->user();
        $rows = [];
        foreach ($class::orderBy('created_at')->get() as $record) {
            $document = $record->document();
            if (!empty($document['deletedAt']) || ($resource === 'employees' && !empty($document['archivedAt']))) continue;
            if (RecordAccess::readable($user, $resource, $document)) {
                $rows[] = RecordAccess::document($user, $resource, $document);
            }
        }
        if ($resource==='wisdom') {
            $order=array_flip(Setting::valueOf('wisdom')['order']??[]);
            usort($rows,fn($a,$b)=>($order[(string)$a['id']]??PHP_INT_MAX)<=>($order[(string)$b['id']]??PHP_INT_MAX));
        }
        return $rows;
    }
    public function index(Request $r) {
        $res = $r->route('resource');
        $v = $this->listFilters($r, $res);
        if ($res === 'tasks') {
            return Setting::readOnlySnapshot(function () use ($r, $v) {
                $tasks = TaskReadQuery::forDatabase();
                $query = $tasks->ordered($tasks->visibleTo($r->user(), $v), $v);
                $customerMeta = $tasks->filterCustomer($query, $v);
                $page = $query->paginate($v['perPage'] ?? 25, ['*'], 'page', $v['page'] ?? 1);
                return $this->ok($tasks->documents($r->user(), $page->items()), 200, $customerMeta + [
                    'page'=>$page->currentPage(), 'perPage'=>$page->perPage(),
                    'total'=>$page->total(), 'lastPage'=>$page->lastPage(),
                ]);
            });
        }
        $rows = self::rows($r, $res);
        $rows=array_values(array_filter($rows,function($d)use($v,$r) {
            if (($v['scope']??'')==='mine'&&!RecordAccess::own($r->user(),$d)) return false;
            if (($v['scope']??'')==='department'&&($d['department']??'')!==$r->user()->department) return false;
            if (!empty($v['q']) && !str_contains(mb_strtolower(json_encode($d,JSON_UNESCAPED_UNICODE)),mb_strtolower($v['q']))) return false;
            foreach ($v['filter']??[] as $field=>$value) { abort_unless(is_scalar($value),422); if ((string)data_get($d,$field,'')!==(string)$value) return false; }
            $date=$d['date']??$d['createdDate']??substr($d['createdAt']??'',0,10);
            return (empty($v['from'])||$date>=$v['from'])&&(empty($v['to'])||$date<=$v['to']);
        }));
        if ($sort=$v['sort']??'') {
            usort($rows,fn($a,$b)=>(($v['order']??'asc')==='desc'?-1:1)*(data_get($a,$sort,'')<=>data_get($b,$sort,'')));
        }
        if($res==='tasks')usort($rows,fn($a,$b)=>(int)\App\Support\R19TaskPriority::urgent($b)<=>(int)\App\Support\R19TaskPriority::urgent($a));
        $total=count($rows); $page=$v['page']??1; $size=$v['perPage']??25;
        return $this->ok(array_slice($rows,($page-1)*$size,$size),200,['page'=>$page,'perPage'=>$size,'total'=>$total,'lastPage'=>max(1,(int)ceil($total/$size))]);
    }
    private function listFilters(Request $r, string $resource): array {
        $rules = ['q'=>'nullable|string|max:200','page'=>'sometimes|integer|min:1','perPage'=>'sometimes|integer|between:1,100',
            'order'=>'sometimes|in:asc,desc','sort'=>'nullable|string|max:80','filter'=>'nullable|array',
            'from'=>'nullable|date_format:Y-m-d','to'=>'nullable|date_format:Y-m-d','scope'=>'nullable|in:mine,department,all'];
        if ($resource === 'tasks') $rules += [
            'view' => 'nullable|in:main', 'customer' => 'nullable|string|max:500', 'includeCustomers' => 'sometimes|boolean',
        ];
        $filters = $r->validate($rules);
        $scalar = Records::scalarFields($resource);
        foreach ($filters['filter'] ?? [] as $field => $value) {
            abort_unless(in_array($field, $scalar, true) && is_scalar($value), 422, 'حقل تصفية غير صالح.');
        }
        if (!empty($filters['sort'])) abort_unless(in_array($filters['sort'], $scalar, true), 422, 'حقل ترتيب غير صالح.');
        return $filters;
    }
    public function taskSummary(Request $r) {
        $filters = $this->listFilters($r, 'tasks');
        return Setting::readOnlySnapshot(function () use ($r, $filters) {
            $tasks = TaskReadQuery::forDatabase();
            $query = $tasks->visibleTo($r->user(), $filters);
            $tasks->filterCustomer($query, ['customer' => $filters['customer'] ?? '']);
            return $this->ok($tasks->summary($query))->header('Cache-Control', 'private, no-store');
        });
    }
    public function companyTasks(Request $request)
    {
        $filters = $request->validate([
            'q' => 'nullable|string|max:200',
            'customer' => 'nullable|string|max:500',
            'includeCustomers' => 'sometimes|boolean',
            'page' => 'sometimes|integer|min:1',
            'perPage' => 'sometimes|integer|between:1,100',
        ]);
        return Setting::readOnlySnapshot(function () use ($request, $filters) {
            $user = $request->user();
            $tasks = TaskReadQuery::forDatabase();
            $query = $tasks->companyTracking($user, $filters);
            $customerMeta = $tasks->filterCustomer($query, $filters);
            $page = $query->paginate($filters['perPage'] ?? 25, ['*'], 'page', $filters['page'] ?? 1);

            $rows = $page->items();
            $manageableIds = TaskServices::manageableCompanyIds($user, $rows);
            $documents = $tasks->companyTrackingDocuments($rows, $user->completedPackageTasksOnly());
            foreach ($documents as &$document) {
                if (isset($manageableIds[(string) $document['id']])) {
                    $document['canManageTaskServices'] = true;
                }
            }
            unset($document);
            return $this->ok($documents, 200, $customerMeta + [
                'page' => $page->currentPage(),
                'perPage' => $page->perPage(),
                'total' => $page->total(),
                'lastPage' => $page->lastPage(),
            ])->header('Cache-Control', 'private, no-store');
        });
    }

    public function ownTasks(Request $r) {
        return Setting::readOnlySnapshot(function () use ($r) {
            $query = TaskReadQuery::forDatabase();
            $tasks = $query->mine($r->user());
            $data = $r->boolean('withWaiting')
                ? ['tasks' => $tasks, 'followUpWaiting' => $query->followUpWaiting($r->user())]
                : $tasks;
            return $this->ok($data)->header('Cache-Control', 'private, no-store');
        });
    }
    public function createOwnTask(Request $r) {
        $input = $r->validate([
            'title' => 'required|string|max:500',
            'description' => 'nullable|string|max:20000',
            'dueDate' => 'nullable|date_format:Y-m-d',
            'personalTaskKind' => 'sometimes|required|in:general,'.PersonalTask::PUBLISHING,
            'requestId' => 'required|string',
        ]);
        return $this->ok(PersonalTask::create($r->user(), $input), 201)->header('Cache-Control', 'private, no-store');
    }
    public function completedOwnTasks(Request $r) {
        abort_unless($r->user()->globalPermission('personalTaskCompleted'), 403, 'لا تملك صلاحية عرض مهامك المنجزة.');
        return Setting::readOnlySnapshot(fn() => $this->ok(TaskReadQuery::forDatabase()->completedMine($r->user()))
            ->header('Cache-Control', 'private, no-store'));
    }
    public function taskFamily(Request $r, string $id) {
        return Setting::readOnlySnapshot(fn() => $this->ok(TaskReadQuery::forDatabase()->family($r->user(), $id))
            ->header('Cache-Control', 'private, no-store'));
    }
    public function show(Request $r,string $id) {
        $res=$r->route('resource'); $d=Records::find($res,$id)->document();
        abort_unless(empty($d['deletedAt'])&&RecordAccess::readable($r->user(),$res,$d,'details'),404);
        return $this->ok(RecordAccess::document($r->user(),$res,$d));
    }
    public function store(Request $r) { return $this->write($r,'create'); }
    public function update(Request $r,string $id) { return $this->write($r,'update',$id); }
    public function destroy(Request $r,string $id) { return $this->write($r,'delete',$id); }
    private function write(Request $r,string $action,?string $id=null) {
        $data=$r->except('_version');
        $op=['resource'=>$r->route('resource'),'action'=>$action,'version'=>$r->input('_version'),'data'=>$data];
        if ($id!==null) $op['id']=$id;
        $result=TransactionController::commit($r,[$op],false);
        $change=$result['changes'][0]??[];
        $data=$change['data']??null;
        if ($action === 'create' && $op['resource'] === 'tasks' && $data === null) {
            $data = $this->taskCreationConfirmation($r, $result['transactionId']);
        }
        if ($action === 'create' && $op['resource'] === 'hr-requests' && $data === null && isset($op['data']['id'])) {
            // A retry can replay an earlier receipt that omitted the employee's request.
            $saved = Records::find('hr-requests', (string) $op['data']['id'])->document();
            if (RecordAccess::own($r->user(), $saved) && RecordAccess::readable($r->user(), 'hr-requests', $saved, 'details')) {
                $data = RecordAccess::document($r->user(), 'hr-requests', $saved);
            }
        }
        if (($change['outcome']??'')==='follow_up') {
            $data=['id'=>$change['id'],'outcome'=>'follow_up'];
            if (($change['pricingStatus'] ?? '') === 'pending') $data['pricingStatus'] = 'pending';
        }
        return $this->ok($action==='delete'?null:$data,$action==='create'?201:200);
    }

    private function taskCreationConfirmation(Request $request, string $transactionId): ?array
    {
        // The successful write can be confirmed without returning the task's restricted details.
        $stored = DB::table('transactions')->where('id', $transactionId)
            ->where('actor_id', $request->user()->id)->value('changes');
        $created = json_decode((string) $stored, true)[0] ?? [];
        if (($created['resource'] ?? null) !== 'tasks' || ($created['before'] ?? null) !== null
            || empty($created['after']) || !isset($created['id'])) {
            return null;
        }
        return ['id' => (string) $created['id'], 'outcome' => 'task_created'];
    }

    public function setting(Request $r) {
        $key=$r->route('setting'); $spec=config('mosh.spec.settings.'.$key); abort_unless($spec,404);
        if ($r->isMethod('PUT')) {
            $v=$r->validate(['value'=>'present|array','_version'=>'required|integer|min:1']);
            $result=TransactionController::commit($r,[['resource'=>'settings/'.$key,'action'=>'update','id'=>$key,'version'=>$v['_version'],'data'=>$v['value']]],false);
            return $this->ok($result['changes'][0]['data']);
        }
        abort_unless(RecordAccess::settingsReadable($r->user(),$key),403);
        $s=Setting::findOrFail($key); return $this->ok(['value'=>$key==='department-managers'?(object)\App\Support\DepartmentManagers::normalize($s->value):$s->value,'_version'=>$s->version]);
    }
}
