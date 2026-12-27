<?php

namespace Tests\Feature;

use App\Models\{AuditEvent, Employee, Setting, Task, User, WorkPresence};
use App\Support\WorkDelegations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class DepartmentActivityTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/task-views/department-activity';
    private const MARKETING = 'التسويق';
    private const DESIGN = 'التصميم';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->travelTo(now()->startOfSecond());
        foreach (['lead'=>self::MARKETING, 'writer'=>self::MARKETING, 'peer'=>self::MARKETING,
            'editor'=>self::DESIGN, 'admin'=>'الإدارة'] as $id=>$department) {
            Employee::create(['id'=>$id, 'department'=>$department, 'version'=>1,
                'data'=>['name'=>'Staff '.$id, 'department'=>$department, 'active'=>true]]);
            $root = $id === 'admin';
            User::create(['id'=>'u-'.$id, 'name'=>$id, 'username'=>$root?'mosh_admin':'user_'.$id,
                'role_id'=>$root?'app_programmer':($id === 'lead'?'role_manager':'role_employee'),
                'department'=>$department, 'employee_id'=>$id, 'active'=>true, 'is_root'=>$root,
                'must_change'=>false, 'auth_version'=>1, 'version'=>1, 'password'=>'test-only-password',
                'data'=>$id === 'lead' ? ['taskScope'=>'department'] : []]);
        }
        Setting::updateOrCreate(['id'=>'department-managers'], ['version'=>1, 'value'=>[self::MARKETING=>'lead']]);
    }

    private function loginAs(string $id): void
    {
        $this->actingAs(User::findOrFail('u-'.$id))->withSession(['auth_version'=>1, 'last_activity'=>now()->getTimestamp()]);
    }

    private function url(string $department = self::MARKETING): string
    {
        return self::URL.'?department='.urlencode($department);
    }

    private function task(string $id, string $worker = 'writer', array $extra = []): Task
    {
        $data = $extra + [
            'department'=>self::MARKETING, 'status'=>'in_progress', 'title'=>'Task '.$id, 'taskNo'=>'TASK/'.$id,
            'customer'=>'Client '.$id, 'assigneeId'=>$worker, 'assignee'=>'Staff '.$worker, 'employeeState'=>'working',
            'workTiming'=>['activeWorkerId'=>$worker, 'activeStartedAt'=>now()->subMinutes(4)->getTimestampMs()],
            'workChat'=>[['text'=>'Private discussion']], 'attachments'=>[['name'=>'Private document']],
        ];
        return Task::create(['id'=>$id, 'employee_id'=>$worker, 'department'=>$data['department'],
            'status'=>$data['status'], 'data'=>$data, 'version'=>1]);
    }

    private function direct(string $id, array $extra = []): WorkPresence
    {
        return WorkPresence::create(['id'=>'id:'.$id, 'employee_id'=>$id, 'version'=>1, 'data'=>$extra + [
            'employeeId'=>$id, 'mode'=>'active', 'directWork'=>true, 'directWorkTitle'=>'Side '.$id,
            'directWorkAt'=>now()->subMinutes(7)->toIso8601String(), 'directWorkBillable'=>true,
            'directWorkAssignedBy'=>'Private assigner', 'directWorkCustomer'=>'Private client',
        ]]);
    }

    private function rows(string $department = self::MARKETING): array
    {
        return $this->getJson($this->url($department))->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.department', $department)->assertJsonIsArray('data.rows')
            ->assertDontSee('Private ')->assertDontSee('directWorkBillable')->json('data.rows');
    }

    public function test_manager_sees_all_slots_including_overdue_work_and_side_work_without_an_ordinary_task(): void
    {
        $this->loginAs('lead');
        $ordinary = $this->task('ordinary', 'writer', ['customerPackageId'=>'PACKAGE']);
        $late = $this->task('late', 'writer', ['dueDate'=>'2020-01-01', 'workTiming'=>[
            'activeStartedAt'=>now()->subMinute()->getTimestampMs(), 'activeSlot'=>'back', 'totalMs'=>15000,
        ]]);
        $side = $this->direct('writer');
        $this->direct('peer', ['directWorkElapsedMs'=>30000]);
        $this->direct('editor');
        $this->task('outside', 'editor', ['department'=>self::DESIGN]);
        foreach (['new', 'received', 'paused', 'submitted', 'finished'] as $state) {
            $this->task($state, 'peer', ['employeeState'=>$state]);
        }
        $this->task('archived', 'peer', ['archivedAt'=>now()->toIso8601String()]);
        $this->task('deleted', 'peer', ['deletedAt'=>now()->toIso8601String()]);
        $this->task('done', 'peer', ['status'=>'completed']);
        $snapshot = fn () => [$ordinary->fresh()->getAttributes(), $late->fresh()->getAttributes(),
            $side->fresh()->getAttributes(), AuditEvent::count(),
            DB::table('app_locks')->where('id', 'business')->value('revision')];
        $before = $snapshot();
        $rows = collect($this->rows());
        $this->assertSame($before, $snapshot());
        $this->assertCount(4, $rows);
        $this->assertEqualsCanonicalizing(['writer','writer','writer','peer'], $rows->pluck('employeeId')->all());
        $this->assertSame('Staff writer', $rows->firstWhere('taskId', 'ordinary')['employeeName']);
        $this->assertSame('2020-01-01', $rows->firstWhere('taskId', 'late')['dueDate']);
        $this->assertSame(75000, $rows->firstWhere('taskId', 'late')['elapsedMs']);
        $this->assertEqualsCanonicalizing(['Side writer','Side peer'], $rows->where('kind','direct')->pluck('title')->all());
        $this->assertSame(450000, $rows->firstWhere('employeeId', 'peer')['elapsedMs']);
        $this->assertNull($rows->firstWhere('employeeId', 'peer')['taskId']);

        $late->update(['data'=>['employeeState'=>'paused'] + $late->data]);
        $side->update(['data'=>['directWork'=>false] + $side->data]);
        $this->assertEqualsCanonicalizing(['Task ordinary', 'Side peer'], array_column($this->rows(), 'title'));
    }

    public function test_each_running_participant_is_visible_once_even_when_the_nominal_assignee_is_paused(): void
    {
        $this->loginAs('lead');
        $start = now()->subMinute()->getTimestampMs();
        $shared = $this->task('shared', 'lead', ['employeeState'=>'new', 'workTiming'=>[], 'socialFlow'=>[
            'stage'=>'production', 'pendingProductionIds'=>['lead', 'writer', 'peer'],
            'productionTimers'=>['lead'=>['state'=>'paused'], 'writer'=>['state'=>'working','activeStartedAt'=>$start],
                'peer'=>['state'=>'working','activeStartedAt'=>$start+10000,'totalMs'=>25000], 'editor'=>['state'=>'working']],
        ]]);
        $rows = collect($this->rows());
        $this->assertEqualsCanonicalizing(['writer','peer'], $rows->pluck('employeeId')->all());
        $this->assertSame(['shared','shared'], $rows->pluck('kind')->all());
        $this->assertSame(75000, $rows->firstWhere('employeeId','peer')['elapsedMs']);
        $shared->update(['data'=>['employeeState'=>'working',
            'workTiming'=>['activeWorkerId'=>'writer', 'activeStartedAt'=>$start]] + $shared->data]);
        $this->assertEqualsCanonicalizing(['writer','peer'], array_column($this->rows(), 'employeeId'));
        $shared->update(['data'=>['workTiming'=>['activeWorkerId'=>'lead', 'activeStartedAt'=>$start]] + $shared->data]);
        $this->assertEqualsCanonicalizing(['writer','peer'], array_column($this->rows(), 'employeeId'));
    }

    public function test_active_worker_wins_over_a_stale_assignee_and_no_time_is_invented_for_legacy_work(): void
    {
        $this->loginAs('lead');
        $this->task('changed', 'writer', ['workTiming'=>['activeWorkerId'=>'peer']]);
        $this->task('borrowed', 'editor', ['workTiming'=>[], 'assigneeId'=>null]);
        $rows = collect($this->rows());
        $this->assertCount(2, $rows);
        $this->assertSame('Staff peer', $rows->firstWhere('taskId','changed')['employeeName']);
        $this->assertSame('editor', $rows->firstWhere('taskId','borrowed')['employeeId']);
        $this->assertNull($rows->firstWhere('taskId','changed')['startedAt']);
        $this->assertNull($rows->firstWhere('taskId','changed')['elapsedMs']);
    }

    public function test_restricted_clocks_show_the_worker_but_never_leak_task_data_or_other_departments_staff(): void
    {
        $this->loginAs('lead');
        $this->task('Private other', 'writer', ['department'=>self::DESIGN]);
        $this->task('Private personal', 'peer', ['origin'=>'personal-task', 'creatorId'=>'u-peer']);
        $this->task('Private outsider', 'editor', ['origin'=>'personal-task', 'creatorId'=>'u-editor']);
        $rows = $this->rows();
        $this->assertEqualsCanonicalizing(['writer', 'peer'], array_column($rows, 'employeeId'));
        foreach ($rows as $row) {
            $this->assertSame('restricted', $row['kind']);
            $this->assertNull($row['taskId']);
            $this->assertSame('مهمة قيد العمل', $row['title']);
            foreach (['customer','taskNo','dueDate'] as $key) $this->assertSame('', $row[$key]);
        }
    }

    public function test_side_work_follows_the_hr_roster_even_when_the_department_index_is_stale(): void
    {
        $this->loginAs('lead');
        Employee::findOrFail('editor')->update(['data'=>['name'=>'Transferred', 'department'=>self::MARKETING]]);
        Employee::findOrFail('writer')->update(['data'=>['name'=>'Former', 'department'=>self::DESIGN]]);
        $this->direct('writer');
        $this->direct('editor', ['directWorkTitle'=>'']);
        $this->direct('peer', ['mode'=>'break']);
        $rows = $this->rows();
        $this->assertSame(['editor'], array_column($rows,'employeeId'));
        $this->assertSame('مهمة جانبية', $rows[0]['title']);
    }

    public function test_legacy_social_staff_are_split_between_marketing_and_publishing_using_the_current_rosters(): void
    {
        config(['mosh.key_account_task_accounts'=>['u-writer'=>'writer'],
            'mosh.personal_publishing_accounts'=>['u-peer'=>'peer']]);
        foreach (['writer','peer'] as $id) {
            $former = 'السوشل ميديا';
            Employee::findOrFail($id)->update(['department'=>$former, 'data'=>['name'=>'Staff '.$id, 'department'=>$former]]);
            $this->task($id, $id, ['department'=>$former]);
            $this->direct($id);
        }
        $this->loginAs('lead');
        $this->assertSame(['writer','writer'], array_column($this->rows(), 'employeeId'));
        $this->loginAs('admin');
        $this->assertSame(['peer','peer'], array_column($this->rows('النشر'), 'employeeId'));
    }

    public function test_all_department_dashboards_get_only_their_own_workers_even_for_a_common_manager(): void
    {
        $departments = WorkDelegations::departments();
        Setting::findOrFail('department-managers')->update(['value'=>array_fill_keys($departments, 'lead')]);
        foreach ($departments as $i=>$department) {
            $id = 'worker-'.$i;
            $home = $department === 'اللوجستيات' ? 'الخدمات الإدارية' : $department;
            Employee::create(['id'=>$id, 'department'=>$home, 'version'=>1,
                'data'=>['name'=>'Staff '.$id, 'department'=>$home, 'active'=>true]]);
            $this->direct($id);
            $this->task('package-'.$i, $id, ['department'=>$department]);
        }
        $this->loginAs('lead');
        foreach ($departments as $i=>$department) {
            $rows = $this->rows($department);
            $this->assertSame(['worker-'.$i,'worker-'.$i], array_column($rows, 'employeeId'), $department);
            $this->assertEqualsCanonicalizing(['task', 'direct'], array_column($rows, 'kind'), $department);
        }
    }

    public function test_only_authorized_managers_and_root_can_open_the_requested_department(): void
    {
        $this->getJson($this->url())->assertUnauthorized();
        $this->loginAs('writer');
        $this->getJson($this->url())->assertForbidden();
        $this->loginAs('lead');
        $this->getJson($this->url(self::DESIGN))->assertForbidden();
        foreach ([['view'=>false], ['details'=>false], ['running'=>false], ['list'=>false], ['assign'=>false,'approve'=>false]] as $denied) {
            User::findOrFail('u-lead')->update(['data'=>['taskScope'=>'department','moduleOverrides'=>['marketing'=>$denied]]]);
            $this->loginAs('lead');
            $this->getJson($this->url())->assertForbidden();
        }
        User::findOrFail('u-lead')->update(['data'=>['taskScope'=>'mine']]);
        $this->loginAs('lead');
        $this->getJson($this->url())->assertForbidden();
        $this->loginAs('admin');
        $this->getJson(self::URL)->assertUnprocessable();
        $this->getJson($this->url('unknown'))->assertUnprocessable();
        $this->direct('editor');
        $this->assertSame(['editor'], array_column($this->rows(self::DESIGN), 'employeeId'));
        $this->assertSame([], $this->rows());
    }

    public function test_only_the_effective_work_manager_can_read_during_a_manual_delegation(): void
    {
        $this->direct('peer');
        $command = fn (array $data) => $this->postJson('/api/work-delegations',
            $data + ['department'=>self::MARKETING,'requestId'=>(string)Str::uuid()])->assertOk();
        $this->loginAs('admin');
        $command(['action'=>'configure', 'enabled'=>true]);
        $this->loginAs('lead');
        $command(['action'=>'start', 'delegateId'=>'writer', 'hours'=>2, 'reason'=>'meeting']);
        $this->getJson($this->url())->assertForbidden();
        $this->loginAs('writer');
        $this->assertSame(['peer'], array_column($this->rows(), 'employeeId'));
        $this->getJson($this->url(self::DESIGN))->assertForbidden();
        $this->travel(2)->hours();
        $this->loginAs('writer');
        $this->getJson($this->url())->assertForbidden();
        $this->loginAs('lead');
        $this->assertSame(['peer'], array_column($this->rows(), 'employeeId'));
    }
}
