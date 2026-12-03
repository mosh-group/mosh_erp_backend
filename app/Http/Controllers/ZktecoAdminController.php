<?php
namespace App\Http\Controllers;use Illuminate\Http\Request;use App\Models\{ZktecoDevice,ZktecoEmployeeMapping,ZktecoAttendanceEvent,Employee};use App\Services\ZKTeco\ZktecoService;
class ZktecoAdminController extends Controller{
 private function can(Request $r,string $p):void{abort_unless($r->user()->globalPermission($p),403);}
 public function status(Request $r){$u=$r->user();abort_unless($u->globalPermission('zktecoStatus')||$u->globalPermission('zktecoSyncActivity')||$u->globalPermission('zktecoUnmapped')||$u->globalPermission('zktecoRetry')||$u->globalPermission('zktecoReconciliation')||$u->globalPermission('zktecoErrors')||$u->globalPermission('zktecoDeviceDetails'),403);$data=[];if($u->globalPermission('zktecoStatus'))$data['devices']=ZktecoDevice::orderBy('name')->get(['id','name','status','last_seen_at','last_sync_at','active']);if($u->globalPermission('zktecoDeviceDetails'))$data['deviceDetails']=ZktecoDevice::orderBy('name')->get();if($u->globalPermission('zktecoUnmapped'))$data['unmappedCount']=ZktecoAttendanceEvent::where('processing_status','unmapped')->count();if($u->globalPermission('zktecoRetry'))$data['pendingCount']=ZktecoAttendanceEvent::where('processing_status','pending')->count();if($u->globalPermission('zktecoErrors'))$data['errorCount']=ZktecoAttendanceEvent::where('processing_status','error')->count();if($u->globalPermission('zktecoSyncActivity'))$data['lastEventAt']=ZktecoAttendanceEvent::max('received_at');return $this->ok($data);}
 public function events(Request $r)
 {
     $user = $r->user();
     $raw = $user->globalPermission('zktecoRawAudit');
     $readableStatuses = [];
     foreach (['unmapped' => 'zktecoUnmapped', 'error' => 'zktecoErrors', 'pending' => 'zktecoRetry'] as $status => $permission) {
         if ($user->globalPermission($permission)) $readableStatuses[] = $status;
     }
     abort_unless($raw || $readableStatuses, 403);

     $filters = $r->validate([
         'status' => 'nullable|in:pending,processed,unmapped,error',
         'deviceId' => 'nullable|string|max:190',
         'employeeId' => 'nullable|string|max:190',
         'perPage' => 'nullable|integer|between:1,100',
     ]);
     $query = ZktecoAttendanceEvent::orderByDesc('device_time');
     if (!$raw) {
         $query->whereIn('processing_status', $readableStatuses)->select([
             'id', 'device_id', 'enrollment_number', 'employee_id',
             'device_time', 'received_at', 'processed_at', 'source',
             'processing_status', 'ignored_for_attendance', 'ignore_reason',
         ]);
     }
     if (!empty($filters['status'])) $query->where('processing_status', $filters['status']);
     if (!empty($filters['deviceId'])) $query->where('device_id', $filters['deviceId']);
     if (!empty($filters['employeeId'])) $query->where('employee_id', $filters['employeeId']);

     return $this->ok($query->paginate($filters['perPage'] ?? 50));
 }

 public function mappings(Request $r)
 {
     $this->can($r, 'zktecoMappings');
     $user = $r->user();
     $query = ZktecoEmployeeMapping::orderBy('device_id')->orderBy('enrollment_number');
     if ($user->root()) {
         return $this->ok($query->with(['device', 'employee'])->get());
     }

     $query->with([
         'employee' => fn ($employee) => $employee->select(
             'id', 'department', 'data->name as name', 'data->employeeNo as employee_number'
         ),
         'device' => fn ($device) => $user->globalPermission('zktecoDeviceDetails')
             ? $device
             : $device->select('id', 'name', 'status', 'last_seen_at', 'last_sync_at', 'active'),
     ]);
     $mappings = $query->get();
     foreach ($mappings as $mapping) {
         $employee = $mapping->employee;
         if ($employee) {
             $mapping->setRelation('employee', collect([
                 'id' => $employee->id,
                 'department' => $employee->department,
                 'data' => ['name' => $employee->name, 'employeeNo' => $employee->employee_number],
             ]));
         }
     }

     return $this->ok($mappings);
 }
 public function map(Request $r){$this->can($r,'zktecoMappingActions');$v=$r->validate(['deviceId'=>'required|string|max:190','employeeId'=>'required|string|max:190','enrollmentNumber'=>'required|string|max:100']);abort_unless(ZktecoDevice::whereKey($v['deviceId'])->exists()&&Employee::whereKey($v['employeeId'])->exists(),422,'Device or employee not found.');$conflict=ZktecoEmployeeMapping::where(['device_id'=>$v['deviceId'],'enrollment_number'=>$v['enrollmentNumber']])->where('employee_id','!=',$v['employeeId'])->exists();abort_if($conflict,422,'Enrollment number is already mapped on this device.');$m=ZktecoEmployeeMapping::updateOrCreate(['device_id'=>$v['deviceId'],'employee_id'=>$v['employeeId']],['enrollment_number'=>$v['enrollmentNumber'],'active'=>true]);return $this->ok($m,201);}
 public function replay(Request $r,string $id,ZktecoService $s){$this->can($r,'zktecoMappingActions');$e=ZktecoAttendanceEvent::findOrFail($id);$s->replay($e);return $this->ok($e->fresh());}
}
