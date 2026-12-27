<?php
namespace Tests\Feature;

use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use App\Models\{Task,Employee,WorkPresence,Setting,AuditEvent,User};
use App\Services\R34\Hierarchy;
use App\Support\{Audit,R19Store,WorkdayReport,WorkdayHistory};

/** Run only on an isolated EMPTY test database. Never on restored/user data. */
class WorkdayR8Test extends TestCase
{
    use RefreshDatabase;
    private int $clock;
    protected function setUp(): void
    {
        parent::setUp();
        // Match Laravel's boot behavior so "today" and the report use the same day.
        $originalZone = date_default_timezone_get();
        $this->beforeApplicationDestroyed(static fn () => date_default_timezone_set($originalZone));
        config(['app.timezone'=>'Asia/Damascus']);
        date_default_timezone_set(config('app.timezone'));
        $this->travelTo(Carbon::parse('2026-09-29T09:00:00+03:00'));
        $this->clock=now()->getTimestampMs(); $this->seed();
        $this->postJson('/api/auth/setup',['name'=>'QA Admin','username'=>'qa_admin','password'=>'Test-only-Secret123!','password_confirmation'=>'Test-only-Secret123!'])->assertCreated();
        $this->postJson('/api/customers',['id'=>'QA-C','name'=>'QA Client'])->assertCreated();
        foreach(['QA-E1','QA-E2'] as $id){
            $this->postJson('/api/employees',['id'=>$id,'name'=>$id,'department'=>'التصميم','active'=>true,'jobTitle'=>'QA role','hireDate'=>'2025-01-01','attendanceMode'=>'fingerprint','workdayHours'=>8,'zktecoEnrollmentNumber'=>substr($id,-1)])->assertCreated();
            $this->postJson('/api/users',['name'=>$id,'username'=>strtolower($id),'employeeId'=>$id,'roleId'=>'role_employee','password'=>'Test-only-Secret123!','mustChange'=>false,'active'=>true])->assertCreated();
            $this->postJson('/api/tasks',['id'=>'T-'.$id,'title'=>'Test Task','customer'=>'QA Client','department'=>'التصميم','assigneeId'=>$id,'assignee'=>$id,'status'=>'in_progress','employeeState'=>'new'])->assertCreated();
        }
        $this->login('qa-e1');
    }
    private function login(string $name): void {$this->postJson('/api/auth/logout')->assertOk();$this->postJson('/api/auth/login',['username'=>$name,'password'=>'Test-only-Secret123!'])->assertOk();}
    private function step(int $seconds): void {$this->clock+=$seconds*1000;$this->travelTo(Carbon::createFromTimestampMs($this->clock));}
    private function task(array $p): array {return $this->patchJson('/api/tasks/T-QA-E1',['_version'=>Task::find('T-QA-E1')->version,...$p])->assertOk()->json('data');}
    private function presence(string $mode,bool $noWork=false): array {
        $r=WorkPresence::find('id:QA-E1'); if(!$r && $mode==='break'){$this->presence('active');$r=WorkPresence::find('id:QA-E1');} $p=['mode'=>$mode,'noWork'=>$noWork];
        return ($r?$this->patchJson('/api/work-presence/id:QA-E1',['_version'=>$r->version,...$p]):$this->postJson('/api/work-presence',['id'=>'id:QA-E1',...$p]))->assertSuccessful()->json('data');
    }
    private function report(?string $date=null): array {return $this->getJson('/api/workday'.($date?'?date='.$date:''))->assertOk()->json('data.workday');}
    private function minutes(array $w,string $kind): float|int {
        [$a,$b]=WorkdayReport::bounds($w['date'],$w['timeZone']);$sum=0;
        foreach($w['activities'] as $s)if($s['kind']===$kind)$sum+=max(0,min($b,$s['endAt'])-max($a,$s['startAt']));return $sum/60000;
    }
    public function test_task_break_and_no_work_without_attendance_survive_new_reads_and_login(): void {
        $this->task(['employeeState'=>'received']);$this->task(['employeeState'=>'working']);$this->presence('active');
        $this->step(1800);$this->task(['employeeState'=>'paused']);$this->presence('break');
        $this->step(600);$this->presence('active',true);$this->step(300);$this->presence('off');
        $w=$this->report();$this->assertSame('workday-r8',$w['version']);
        $this->assertSame(30,$this->minutes($w,'task'));$this->assertSame(10,$this->minutes($w,'break'));$this->assertSame(5,$this->minutes($w,'no_work'));
        $this->assertEmpty($w['attendance']);$this->assertEmpty(Employee::find('QA-E1')->data['attendanceRecords']??[]);
        $this->login('qa-e1');$this->assertSame($w,$this->report());
        $this->assertTrue($w['historyPartial']);$this->assertFalse($w['complete']);
    }
    public function test_active_break_continues_using_server_clock(): void {
        $this->presence('break');$this->step(120);$w=$this->report();
        $this->assertSame(2,$this->minutes($w,'break'));$this->assertTrue($w['activities'][0]['open']);
        $this->step(180);$this->assertSame(5,$this->minutes($this->report(),'break'));
    }
    public function test_workday_windows_use_server_start_and_end_without_manufacturing_attendance(): void {
        $start = $this->clock;
        $this->presence('active');
        $this->step(60);
        $this->presence('break');
        $this->step(120);
        $this->presence('active', true);
        $this->step(180);
        $w = $this->report();
        $this->assertSame([['startAt'=>$start, 'endAt'=>$this->clock, 'open'=>true]], $w['workdayWindows']);
        $this->assertTrue($w['coverage'][0]['open']);
        $this->assertSame(2, $this->minutes($w, 'break'));
        $this->assertSame(3, $this->minutes($w, 'no_work'));
        $this->presence('off');
        $first = ['startAt'=>$start, 'endAt'=>$this->clock, 'open'=>false];
        $this->step(7200);
        $this->assertSame([$first], $this->report()['workdayWindows']);
        $secondStart = $this->clock;
        $this->presence('active');
        $this->step(300);
        $this->login('qa-e1');
        $w = $this->report();
        $this->assertSame([$first, ['startAt'=>$secondStart, 'endAt'=>$this->clock, 'open'=>true]], $w['workdayWindows']);
        $this->assertEmpty($w['attendance']);
        $this->assertEmpty(Employee::find('QA-E1')->data['attendanceRecords'] ?? []);
        $this->login('qa-e2');
        $this->assertEmpty($this->report()['workdayWindows']);
    }
    public function test_workday_windows_respect_day_boundaries_and_reject_stale_or_untracked_starts(): void {
        $this->step(14 * 3600);
        $this->postJson('/api/auth/login',['username'=>'qa-e1','password'=>'Test-only-Secret123!'])->assertOk();
        $start = $this->clock;
        $this->presence('active');
        $this->step(7200);
        $midnight = $start + 3600000;
        $old = $this->report('2026-09-29');
        $this->assertSame([['startAt'=>$start, 'endAt'=>$midnight, 'open'=>false]], $old['workdayWindows']);
        $this->assertFalse($old['coverage'][0]['open']);
        $this->assertSame([['startAt'=>$midnight, 'endAt'=>$this->clock, 'open'=>true]], $this->report()['workdayWindows']);
        $this->step(23 * 3600);
        $this->postJson('/api/auth/login',['username'=>'qa-e1','password'=>'Test-only-Secret123!'])->assertOk();
        $this->assertEmpty($this->report()['workdayWindows']);
        $this->presence('off');
        $this->assertEmpty($this->report()['workdayWindows']);
        $this->presence('active');
        $this->step(120);
        Setting::where('id', WorkdayHistory::key('QA-E1'))->delete();
        $this->assertEmpty($this->report()['workdayWindows']);
    }
    public function test_ambiguous_workday_starts_cannot_authorize_idle_time(): void {
        $p = ['employeeId'=>'QA-E1', 'startedAt'=>$this->clock - 3600000, 'mode'=>'active'];
        $w = WorkdayReport::assemble(['id'=>'QA-E1'], '2026-09-29', 'Asia/Damascus', $this->clock,
            [], [], [$p, ['startedAt'=>$this->clock - 1800000] + $p], [], $this->clock - 86400000);
        $this->assertEmpty($w['workdayWindows']);
    }
    public function test_read_does_not_create_marker_or_change_records(): void {
        Setting::where('id',WorkdayHistory::key('QA-E1'))->delete();
        $before=[Task::find('T-QA-E1')->version,WorkPresence::count(),AuditEvent::count(),Setting::count()];
        $this->report();$this->report();
        $this->assertSame($before,[Task::find('T-QA-E1')->version,WorkPresence::count(),AuditEvent::count(),Setting::count()]);
        $this->assertNull(WorkdayHistory::since('QA-E1'));
    }
    public function test_employee_parameter_cannot_expose_other_employee_data(): void {
        $this->login('qa-e2');$this->patchJson('/api/tasks/T-QA-E2',['_version'=>Task::find('T-QA-E2')->version,'employeeState'=>'received'])->assertOk();
        $this->patchJson('/api/tasks/T-QA-E2',['_version'=>Task::find('T-QA-E2')->version,'employeeState'=>'working'])->assertOk();$this->step(300);
        $this->login('qa-e1');$w=$this->getJson('/api/workday?employeeId=QA-E2')->assertOk()->json('data.workday');
        $this->assertSame('QA-E1',$w['employeeId']);$this->assertEmpty($w['activities']);
    }
    public function test_unauthenticated_request_is_rejected_and_unlinked_admin_has_no_personal_report(): void {
        $this->postJson('/api/auth/logout')->assertOk();$this->getJson('/api/workday')->assertUnauthorized();
        \App\Models\User::where('username','qa_admin')->update(['employee_id'=>null]);
        $this->postJson('/api/auth/login',['username'=>'qa_admin','password'=>'Test-only-Secret123!'])->assertOk();
        $this->getJson('/api/workday')->assertOk()->assertJsonPath('data.workday',null);
    }
    public function test_invalid_and_future_dates_are_rejected(): void {
        foreach(['2026-02-30','2026-09-30','not-a-date'] as $date)$this->getJson('/api/workday?date='.$date)->assertUnprocessable();
        $this->assertSame('2026-09-29',$this->report()['date']);
    }
    public function test_reassigned_task_retains_only_my_historical_intervals(): void {
        $task = Task::findOrFail('T-QA-E1');
        $task->update(['data'=>['taskNo'=>'TASK/00469'] + $task->data]);
        $this->task(['employeeState'=>'received']);$this->task(['employeeState'=>'working']);$this->step(600);$this->task(['employeeState'=>'paused']);
        $d = $task->refresh()->data;
        $d['assigneeId'] = $d['assignee'] = 'QA-E2';
        // Some handoffs only retain the customer's reference on the task.
        unset($d['customer']);
        $d['customerId'] = 'QA-C';
        $d['description'] = 'Private details';
        $d['workChat'][] = ['text'=>'Private message'];
        $d['attachments'] = [['name'=>'Private file']];
        // The worker ID, not a matching display name, owns the later session.
        $d['workTiming']['sessions'][] = ['workerId'=>'QA-E2','worker'=>'QA-E1',
            'startAt'=>$this->clock,'endAt'=>$this->clock+300000];
        $task->update(['data'=>$d,'employee_id'=>'QA-E2','customer_id'=>null]);
        $this->step(300);
        $this->getJson('/api/tasks/'.$task->id)->assertNotFound();
        $w = $this->report();
        $this->assertSame(10,$this->minutes($w,'task'));$this->assertCount(1,$w['activities']);
        $row = $w['activities'][0];
        $this->assertSame($task->id, $row['taskId']);
        $this->assertSame('Test Task', $row['taskTitle']);
        $this->assertSame('TASK/00469', $row['taskNo']);
        $this->assertSame('QA Client', $row['customer']);
        $this->assertEmpty(array_intersect_key($row, array_flip([
            'description','workChat','attachments','assignee','workTiming','customerId',
        ])));
        $this->assertStringNotContainsString('Private', json_encode($w, JSON_THROW_ON_ERROR));
        $this->getJson('/api/tasks/'.$task->id)->assertNotFound();
        $this->patchJson('/api/tasks/'.$task->id, ['_version'=>$task->version, 'employeeState'=>'working'])->assertForbidden();
        $this->login('qa-e2');
        $this->assertSame(5, $this->minutes($this->report(), 'task'));
    }
    public function test_renamed_task_uses_my_execution_snapshot_not_the_new_assignees_labels(): void {
        $task = Task::findOrFail('T-QA-E2');
        $mine = ['employeeId'=>'QA-E1', 'title'=>'غلاف المعرض', 'taskNo'=>'TASK/00468',
            'customer'=>'العميل الأول', 'completedAt'=>$this->clock-30000];
        $other = ['employeeId'=>'QA-E2', 'title'=>'Private title', 'taskNo'=>'Private number',
            'customer'=>'Private client', 'completedAt'=>$this->clock];
        $task->update(['data'=>[
            'title'=>'Private renamed task', 'taskNo'=>'Private new number', 'customer'=>'Private new client',
            'workTiming'=>['clockVersion'=>'server-r7', 'sessions'=>[[
                'workerId'=>'QA-E1', 'startAt'=>$this->clock-180000, 'endAt'=>$this->clock-60000,
            ]], 'approvedExecutions'=>[$mine,$other], 'confirmedExecution'=>$other],
        ] + $task->data]);
        $report = $this->report();
        $this->assertSame(2, $this->minutes($report, 'task'));
        $row = $report['activities'][0];
        $this->assertSame($mine['title'], $row['taskTitle']);
        $this->assertSame($mine['taskNo'], $row['taskNo']);
        $this->assertSame($mine['customer'], $row['customer']);
        $this->assertStringNotContainsString('Private', json_encode($report, JSON_THROW_ON_ERROR));
    }
    public function test_live_primary_and_shared_background_show_task_labels_for_my_clocks_only(): void {
        $main = Task::findOrFail('T-QA-E1');
        $main->update(['data'=>['taskNo'=>'TASK/00001'] + $main->data]);
        $this->task(['employeeState'=>'received']);
        $this->task(['employeeState'=>'working']);
        $this->step(120);
        $shared = Task::findOrFail('T-QA-E2');
        $shared->update(['data'=>[
            'title'=>'تصميم مشترك', 'taskNo'=>'TASK/00002', 'customer'=>'العميل الثاني',
            'socialFlow'=>['stage'=>'production', 'pendingProductionIds'=>['QA-E1','QA-E2'],
                'productionTimers'=>[
                    'QA-E1'=>['state'=>'working','activeSlot'=>'back','activeStartedAt'=>$this->clock],
                    'QA-E2'=>['state'=>'working','activeSlot'=>'focus','activeStartedAt'=>$this->clock-60000],
                ]],
        ] + $shared->data]);
        $this->step(60);
        $w = $this->report();
        $this->assertSame(3, $this->minutes($w,'task'));
        $this->assertSame(['TASK/00001'], array_column($w['activities'],'taskNo'));
        $this->assertSame('QA Client', $w['activities'][0]['customer']);
        $this->assertCount(1, $w['backgroundActivities']);
        $row = $w['backgroundActivities'][0];
        $this->assertSame('تصميم مشترك', $row['taskTitle']);
        $this->assertSame('TASK/00002', $row['taskNo']);
        $this->assertSame('العميل الثاني', $row['customer']);
        $this->assertSame(60000, $row['endAt'] - $row['startAt']);
    }
    public function test_archiving_and_restoring_a_paused_task_keeps_its_workday_minutes(): void {
        $this->task(['employeeState'=>'received']);$this->task(['employeeState'=>'working']);$this->step(180);$this->task(['employeeState'=>'paused']);
        $task = Task::findOrFail('T-QA-E1');
        $manager = User::where('username', 'qa_admin')->firstOrFail();
        R19Store::put(Hierarchy::KEY, ['generalManagerId'=>$manager->employee_id], 0);
        $this->login('qa_admin');
        $this->deleteJson('/api/tasks/'.$task->id, ['_version'=>$task->version])->assertForbidden();

        foreach (['cancel'=>'cancelled', 'restore'=>'in_progress'] as $action=>$status) {
            $this->step(120);
            $this->postJson('/api/r34/cancelled-tasks/'.$action, [
                'taskId'=>$task->id, '_version'=>$task->version,
                'reason'=>'Workday history check', 'requestId'=>'r8-paused-'.$action,
            ])->assertOk();
            $this->assertSame($status, $task->refresh()->status);
            $this->login('qa-e1');
            $this->step(60);
            $report = $this->report();
            $this->assertSame(3, $this->minutes($report, 'task'));
            $this->assertSame([$task->id], array_column($report['activities'], 'taskId'));
            if ($action === 'cancel') $this->login('qa_admin');
        }
    }
    public function test_deleted_task_time_is_read_from_audit_without_recreating_task(): void {
        // Only legacy records can have a delete event without a surviving task.
        $id = 'T-LEGACY-DELETED';
        Audit::record(null, 'design', 'tasks', $id, 'delete', [
            'id'=>$id, 'title'=>'Legacy task', 'department'=>'التصميم', 'assigneeId'=>'QA-E2',
            'number'=>'LEGACY/001', 'customer'=>'Legacy client',
            'status'=>'in_progress', 'employeeState'=>'paused',
            'workTiming'=>['sessions'=>[[
                'workerId'=>'QA-E1', 'startAt'=>$this->clock-180000, 'endAt'=>$this->clock,
            ]]],
        ]);
        $this->assertNull(Task::find($id));
        $report = $this->report();
        $this->assertSame(3, $this->minutes($report,'task'));
        $this->assertSame([$id], array_column($report['activities'], 'taskId'));
        $this->assertSame('Legacy task', $report['activities'][0]['taskTitle']);
        $this->assertSame('LEGACY/001', $report['activities'][0]['taskNo']);
        $this->assertSame('Legacy client', $report['activities'][0]['customer']);
        $this->assertNull(Task::find($id));
    }
    public function test_duplicate_transaction_does_not_repeat_break_or_marker(): void {
        $this->presence('break');$marker=WorkdayHistory::since('QA-E1');$this->step(600);
        $body=['operations'=>[['resource'=>'work-presence','id'=>'id:QA-E1','action'=>'update','version'=>WorkPresence::find('id:QA-E1')->version,'data'=>['mode'=>'active','noWork'=>true]]]];
        $this->withHeader('Idempotency-Key','r8-identical-transition')->postJson('/api/transactions',$body)->assertOk();
        $this->step(60);$this->withHeader('Idempotency-Key','r8-identical-transition')->postJson('/api/transactions',$body)->assertOk();
        $w=$this->report();$this->assertSame(10,$this->minutes($w,'break'));$this->assertSame(1,$this->minutes($w,'no_work'));$this->assertSame($marker,WorkdayHistory::since('QA-E1'));
    }
    public function test_failed_transaction_does_not_create_history_marker(): void {
        Setting::where('id',WorkdayHistory::key('QA-E1'))->delete();
        $ops=[['resource'=>'work-presence','id'=>'id:QA-E1','action'=>'create','data'=>['mode'=>'active']],
              ['resource'=>'tasks','id'=>'T-QA-E2','action'=>'update','version'=>Task::find('T-QA-E2')->version,'data'=>['employeeState'=>'working']]];
        $this->withHeader('Idempotency-Key','r8-rollback')->postJson('/api/transactions',['operations'=>$ops])->assertForbidden();
        $this->assertNull(WorkdayHistory::since('QA-E1'));$this->assertSame(0,WorkPresence::count());
    }
    public function test_no_work_cannot_remain_active_after_off_or_break(): void {
        $this->presence('active',true);$this->step(60);$a=$this->presence('off',true);$this->assertFalse($a['noWork']);
        $this->step(60);$this->assertSame(1,$this->minutes($this->report(),'no_work'));
    }
    public function test_midnight_is_split_in_company_timezone(): void {
        $this->travelTo(Carbon::parse('2026-09-28T23:50:00+03:00'));$this->clock=now()->getTimestampMs();
        $this->presence('break');$this->step(1800);
        $this->assertSame('2026-09-29', $this->report()['date']);
        $this->assertSame(20, $this->minutes($this->report(), 'break'));
        $this->presence('off');
        $this->assertSame(10,$this->minutes($this->report('2026-09-28'),'break'));
        $this->assertSame(20,$this->minutes($this->report('2026-09-29'),'break'));
    }
    public function test_task_crossing_midnight_is_split_and_not_its_lifetime_total(): void {
        $this->travelTo(Carbon::parse('2026-09-28T23:50:00+03:00'));$this->clock=now()->getTimestampMs();
        $this->task(['employeeState'=>'received']);$this->task(['employeeState'=>'working']);$this->step(1800);
        $this->assertSame('2026-09-29', $this->report()['date']);
        $this->assertSame(20, $this->minutes($this->report(), 'task'));
        $this->task(['employeeState'=>'paused']);
        $this->assertSame(10,$this->minutes($this->report('2026-09-28'),'task'));$this->assertSame(20,$this->minutes($this->report('2026-09-29'),'task'));
    }
    public function test_legacy_missing_and_overlong_times_are_not_fabricated(): void {
        $r=Task::find('T-QA-E1');$d=$r->data;$d['employeeState']='working';$d['workTiming']=['activeStartedAt'=>0,'activeWorkerId'=>'QA-E1','totalMs'=>9999999];$r->update(['data'=>$d]);
        $w=$this->report();$this->assertEmpty($w['activities']);$this->assertNotEmpty($w['issues']);$this->assertFalse($w['complete']);
        $d['workTiming']['activeStartedAt']=$this->clock-90000000;$r->update(['data'=>$d]);$this->assertEmpty($this->report()['activities']);
    }
    public function test_coverage_is_complete_only_after_known_tracking_start(): void {
        $this->presence('active');$this->assertFalse($this->report()['complete']);
        $this->travelTo(Carbon::parse('2026-09-30T09:00:00+03:00'));$this->clock=now()->getTimestampMs();
        $this->postJson('/api/auth/login',['username'=>'qa-e1','password'=>'Test-only-Secret123!'])->assertOk();
        $w=$this->report();$this->assertTrue($w['complete']);$this->assertEmpty($w['attendance']);$this->assertEmpty($w['activities']);
    }
}
