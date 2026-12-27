<?php

namespace Tests\Feature;

use App\Models\{Employee, Setting, User, WorkPresence};
use App\Support\{Audit, WorkDelegations};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class DirectWorkArchiveTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/direct-work-archive';
    private const TEAM = 'التصميم';
    private const OTHER = 'التسويق';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->travelTo(now()->setTime(12, 0));
        foreach (['worker'=>self::TEAM, 'peer'=>self::TEAM, 'manager'=>self::TEAM, 'denied'=>self::TEAM,
            'other'=>self::OTHER, 'root'=>'الإدارة'] as $id=>$dept) {
            Employee::create(['id'=>$id, 'department'=>$dept, 'status'=>'active',
                'data'=>['name'=>$id, 'department'=>$dept, 'active'=>true, 'employmentStatus'=>'active']]);
            User::create(['id'=>'u-'.$id, 'name'=>$id, 'username'=>'test_'.$id, 'employee_id'=>$id, 'department'=>$dept,
                'role_id'=>match ($id) { 'root'=>'app_programmer', 'manager','other'=>'role_manager', default=>'role_employee' },
                'active'=>true, 'must_change'=>false, 'is_root'=>$id==='root', 'auth_version'=>1, 'password'=>'test-only-password',
                'data'=>['globalOverrides'=>['viewArchive'=>$id!=='denied'],
                    'moduleOverrides'=>[User::departmentApp($dept)=>['view'=>true, 'details'=>true]]]]);
        }
        Setting::updateOrCreate(['id'=>'department-managers'], ['value'=>[self::TEAM=>'manager', self::OTHER=>'other']]);
        Setting::create(['id'=>'_direct_work_settings', 'version'=>1, 'value'=>['enabled'=>[self::TEAM=>true]]]);
        $this->login('worker');
    }

    private function login(string $id): void
    {
        $this->actingAs(User::findOrFail('u-'.$id))->withSession(['auth_version'=>1, 'last_activity'=>now()->getTimestamp()]);
    }

    private function legacy(string $id, string $description, int $minutes, bool $billable = false): void
    {
        $before = ['id'=>'id:'.$id, 'employeeId'=>$id, 'name'=>$id, 'mode'=>'active', 'directWork'=>true,
            'directWorkAt'=>now()->subMinutes($minutes)->getTimestampMs()];
        $after = ['directWork'=>false, 'directWorkAt'=>0, 'updatedAt'=>now()->getTimestampMs(),
            'directWorkDetails'=>['description'=>$description, 'assignedBy'=>'وليد', 'billable'=>$billable]] + $before;
        Audit::record(User::find('u-'.$id), 'dashboard', 'work-presence', $before['id'], 'update', $before, $after);
    }

    private function change(array $patch): void
    {
        $current = WorkPresence::find('id:worker');
        $op = ['resource'=>'work-presence', 'id'=>'id:worker', 'action'=>$current ? 'update' : 'create', 'data'=>$patch];
        if ($current) $op['version'] = $current->version;
        $this->postJson('/api/transactions', ['operations'=>[$op]], ['Idempotency-Key'=>(string) Str::uuid()])->assertOk();
    }

    public function test_archive_enforces_the_permission_and_scopes_rows_totals_and_employee_names(): void
    {
        $this->legacy('worker', 'Unbilled', 1);
        $this->legacy('peer', 'Another', 2, true);
        $this->legacy('other', 'Private', 3);
        $this->legacy('missing', 'No remaining department', 4);
        $this->getJson(self::PATH)->assertOk()->assertJsonCount(1, 'data.employees')
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.items.0.title', 'Unbilled')
            ->assertJsonPath('data.items.0.billable', false)->assertJsonPath('data.durationMs', 60000);
        $this->login('denied');
        $this->getJson(self::PATH)->assertForbidden();
        $this->login('manager');
        $this->getJson(self::PATH)->assertOk()->assertJsonCount(2, 'data.employees')
            ->assertJsonPath('data.total', 2)->assertJsonPath('data.durationMs', 180000)
            ->assertJsonMissing(['name'=>'other'])->assertJsonMissing(['name'=>'missing']);
        $this->getJson(self::PATH.'?employeeId=other')->assertOk()->assertJsonPath('data.total', 0)
            ->assertJsonPath('data.durationMs', 0);
        $worker = Employee::findOrFail('worker');
        $worker->update(['data'=>['department'=>self::OTHER] + $worker->data]);
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.items.0.employeeId', 'peer');
        $this->login('other');
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.items.0.employeeId', 'other');
        $this->login('root');
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('data.total', 4)->assertJsonPath('data.durationMs', 600000);
    }

    public function test_filters_are_literal_and_inclusive_with_totals_across_all_matching_pages(): void
    {
        $this->legacy('worker', 'Work 100%_!', 1);
        $from = now()->toDateString();
        $this->travel(1)->day();
        $this->login('worker');
        $this->legacy('worker', 'WORK 100%', 2, true);
        $to = now()->toDateString();
        $this->travel(1)->day();
        $this->login('worker');
        $this->legacy('worker', 'WORK 1000', 3);
        $params = ['from'=>$from, 'to'=>$to, 'q'=>'work 100%', 'employeeId'=>'worker', 'perPage'=>1];
        $this->getJson(self::PATH.'?'.http_build_query($params))->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.durationMs', 180000)->assertJsonPath('data.items.0.durationMs', 120000);
        $this->getJson(self::PATH.'?'.http_build_query($params + ['page'=>2]))->assertOk()
            ->assertJsonPath('data.page', 2)->assertJsonPath('data.items.0.durationMs', 60000);
        foreach (['q=%25_!'=>1, 'q=WORKER'=>3, 'q='.urlencode('وليد')=>3, 'billable=1'=>1, 'billable=0'=>2] as $q=>$count) {
            $this->getJson(self::PATH.'?'.$q)->assertOk()->assertJsonPath('data.total', $count);
        }
        $this->getJson(self::PATH.'?q=&billable=&employeeId=&from=&to=')->assertOk()->assertJsonPath('data.total', 3);
        foreach (['from='.$to.'&to='.$from, 'perPage=101', 'page=0', 'from=not-a-date', 'billable=yes', 'q[]=x'] as $invalid) {
            $this->getJson(self::PATH.'?'.$invalid)->assertUnprocessable();
        }
    }

    public function test_ending_the_day_on_break_archives_the_original_assignment_and_billing_choice(): void
    {
        $this->change(['mode'=>'active']);
        $this->change(['workOrder'=>['@direct'], 'directWork'=>true, 'directWorkTitle'=>'Follow-up',
            'directWorkAssignedBy'=>'Lead', 'directWorkBillable'=>false]);
        $this->travel(2)->minutes();
        $this->change(['breakCommand'=>'pause', 'breakSlots'=>['@direct']]);
        $this->travel(3)->minutes();
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('data.total', 0);
        $this->change(['mode'=>'off', 'directWork'=>false, 'directWorkDetails'=>['description'=>'Replied']]);
        $this->getJson(self::PATH.'?q=Lead')->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.title', 'Follow-up')->assertJsonPath('data.items.0.durationMs', 120000)
            ->assertJsonPath('data.items.0.assignedBy', 'Lead')->assertJsonPath('data.items.0.billable', false)
            ->assertJsonPath('data.items.0.description', 'Replied');
    }

    public function test_multiple_breaks_produce_one_entry_even_when_day_ends_on_break_and_employee_transfers(): void
    {
        $this->travelTo(now()->setTime(23, 50));
        $this->login('worker');
        $this->change(['mode'=>'active']);
        $start = now()->getTimestampMs();
        $this->change(['workOrder'=>['@direct'], 'directWork'=>true, 'directWorkTitle'=>'Follow-up']);
        $this->travel(2)->minutes();
        $this->change(['breakCommand'=>'pause', 'breakSlots'=>['@direct']]);
        $this->travel(3)->minutes();
        $this->change(['breakCommand'=>'resume']);
        $this->travel(4)->minutes();
        $this->change(['breakCommand'=>'pause', 'breakSlots'=>['@direct']]);
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('data.total', 0);
        $this->travel(1)->minute();
        $this->change(['mode'=>'off','directWork'=>false,
            'directWorkDetails'=>['description'=>'Replied', 'assignedBy'=>'Lead', 'billable'=>false]]);
        $this->getJson(self::PATH.'?q=follow')->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.durationMs', 360000)->assertJsonPath('data.items.0.durationMs', 360000)
            ->assertJsonPath('data.items.0.startedAt', $start)->assertJsonPath('data.items.0.endedAt', $start + 600000)
            ->assertJsonPath('data.items.0.description', 'Replied')->assertJsonPath('data.items.0.department', self::TEAM);
        $this->getJson(self::PATH.'?from='.now()->toDateString())->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson(self::PATH.'?to='.now()->subDay()->toDateString())->assertOk()->assertJsonPath('data.total', 0);
        $worker = Employee::findOrFail('worker');
        $worker->update(['department'=>self::OTHER,'data'=>['department'=>self::OTHER] + $worker->data]);
        $this->login('other');
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('data.total', 0);
        $this->login('manager');
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.items.0.department', self::TEAM);
    }

    public function test_current_delegation_transfers_only_department_archive_visibility(): void
    {
        $this->legacy('worker', 'Team', 2);
        $this->legacy('other', 'Other', 3);
        Setting::create(['id'=>'_work_delegations', 'version'=>1, 'value'=>['enabled'=>[self::TEAM=>true]]]);
        WorkDelegations::change(User::findOrFail('u-manager'), ['department'=>self::TEAM, 'action'=>'start', 'reason'=>'meeting',
            'hours'=>2, 'delegateId'=>'peer', 'requestId'=>(string) Str::uuid()]);
        $this->login('manager');
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('data.total', 0);
        $this->login('peer');
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.items.0.employeeId', 'worker');
        $this->travel(3)->hours();
        $this->login('peer');
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('data.total', 0);
    }
}
