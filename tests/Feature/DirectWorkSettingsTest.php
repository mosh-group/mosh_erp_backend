<?php

namespace Tests\Feature;

use App\Models\{AuditEvent, Employee, Setting, User, WorkPresence};
use App\Support\WorkDelegations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class DirectWorkSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/direct-work-settings';
    private const ENABLE = ['requestId'=>'enable-design','department'=>'التصميم','expectedEnabled'=>false,'enabled'=>true];
    private const DISABLE = ['requestId'=>'disable-design','department'=>'التصميم','expectedEnabled'=>true,'enabled'=>false];
    private const ALLOW_WORKER = ['requestId'=>'allow-worker','employeeId'=>'worker','department'=>'التصميم',
        'expectedEnabled'=>false,'expectedPolicy'=>'default','policy'=>'allow'];
    private const START = ['_version'=>1,'directWork'=>true,'mode'=>'active'];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->travelTo(now()->setTime(10,0));
        foreach (['mosh_admin'=>'الإدارة','root2'=>'الإدارة','worker'=>'التصميم','manager'=>'التصميم','other'=>'المونتاج'] as $name=>$dept) {
            $root = in_array($name,['mosh_admin','root2'],true);
            Employee::create(['id'=>$name,'department'=>$dept,'data'=>['name'=>$name,'department'=>$dept,'active'=>true]]);
            User::create(['id'=>'u-'.$name,'name'=>$name,'username'=>$name,'employee_id'=>$name,
                'role_id'=>$root?'app_programmer':'role_employee','department'=>'التصميم',
                'active'=>true,'is_root'=>$root,'must_change'=>false,'auth_version'=>1,
                'password'=>'test-only-password','data'=>['taskScope'=>'mine']]);
        }
        Setting::findOrFail('department-managers')->update(['value'=>['التصميم'=>'manager']]);
    }

    private function signIn(string $name): void
    {
        $this->actingAs(User::findOrFail('u-'.$name))->withSession(['auth_version'=>1,'last_activity'=>now()->getTimestamp()]);
    }

    private function assertPolicy(bool $expected): void
    {
        foreach (['/api/bootstrap?section=dashboard&tasks=omit','/api/r19/notifications'] as $url) {
            $this->getJson($url)->assertOk()->assertJsonPath('data.directWorkEnabled',$expected)
                ->assertJsonMissingPath('data.settings._direct_work_settings');
        }
    }

    public function test_only_primary_root_can_change_policy_and_delayed_retries_read_current_flags(): void
    {
        foreach (['worker','manager','root2'] as $name) {
            $this->signIn($name);
            $this->getJson(self::API)->assertForbidden();
            $this->postJson(self::API,self::ENABLE)->assertForbidden();
        }
        $this->signIn('mosh_admin');
        $list = $this->getJson(self::API)->assertOk()->json('data.departments');
        $this->assertSame(WorkDelegations::departments(),array_column($list,'department'));
        $this->assertSame([false],array_values(array_unique(array_column($list,'enabled'))));
        foreach ([['enabled'=>'1'],['expectedEnabled'=>0],['department'=>'المهمات'],['department'=>'missing']] as $invalid) {
            $this->postJson(self::API,$invalid + self::ENABLE)->assertUnprocessable();
        }
        $this->assertFalse(Setting::whereKey('_direct_work_settings')->exists());
        $this->postJson(self::API,self::ENABLE)->assertOk()->assertJsonFragment(['department'=>'التصميم','enabled'=>true]);
        $this->postJson(self::API,self::ENABLE)->assertOk();
        $this->postJson(self::API,['requestId'=>'stale-design'] + self::ENABLE)->assertConflict();
        $this->postJson(self::API,['requestId'=>'enable-design'] + self::DISABLE)->assertConflict();
        $audit = AuditEvent::where('resource','direct-work-settings')->sole();
        $this->assertSame('u-mosh_admin',$audit->actor_id);
        $this->assertSame('التصميم',$audit->record_id);
        $this->assertFalse($audit->before_data['enabled']);
        $this->assertTrue($audit->after_data['enabled']);
        $this->postJson(self::API,['requestId'=>'enable-editing','department'=>'المونتاج'] + self::ENABLE)->assertOk();
        $this->postJson(self::API,self::DISABLE)->assertOk();
        $this->postJson(self::API,self::ENABLE)->assertOk()
            ->assertJsonFragment(['department'=>'التصميم','enabled'=>false])
            ->assertJsonFragment(['department'=>'المونتاج','enabled'=>true]);
        $this->assertSame(3,AuditEvent::where('resource','direct-work-settings')->count());
    }

    public function test_logistics_and_administrative_services_use_the_same_policy_after_employee_transfer(): void
    {
        $this->signIn('mosh_admin');
        $this->postJson(self::API,['department'=>'اللوجستيات'] + self::ENABLE)->assertOk();
        $this->signIn('worker');
        $this->assertPolicy(false);
        $this->postJson('/api/work-presence',['id'=>'id:worker','mode'=>'active'])->assertCreated();
        $employee = Employee::findOrFail('worker');
        $employee->update(['department'=>'الخدمات الإدارية','data'=>['department'=>'الخدمات الإدارية'] + $employee->data]);
        $this->patchJson('/api/work-presence/id:worker',self::START)->assertOk();
        $this->signIn('worker');
        $this->assertPolicy(true);
    }

    public function test_individual_access_overrides_department_without_enabling_other_employees_or_losing_previous_sessions(): void
    {
        foreach (['worker', 'manager', 'root2'] as $name) {
            $this->signIn($name);
            $this->postJson(self::API, self::ALLOW_WORKER)->assertForbidden();
        }
        $this->signIn('mosh_admin');
        $list = $this->getJson(self::API)->assertOk()->json('data.employees');
        $record = collect($list)->firstWhere('id', 'worker');
        $this->assertSame(['id'=>'worker','name'=>'worker','employeeNo'=>'','department'=>'التصميم','policy'=>'default'], $record);
        $this->postJson(self::API, self::ALLOW_WORKER)->assertOk()->assertJsonFragment(['id'=>'worker','policy'=>'allow']);
        $this->postJson(self::API, self::ALLOW_WORKER)->assertOk();
        $this->postJson(self::API, ['requestId'=>'invalid-stale-worker'] + self::ALLOW_WORKER)->assertConflict();
        $audit = AuditEvent::where('resource','direct-work-settings')->sole();
        $this->assertSame('worker', $audit->record_id);
        $this->assertSame('default', $audit->before_data['policy']);
        $this->assertSame('allow', $audit->after_data['policy']);
        $this->signIn('manager');
        $this->assertPolicy(false);
        $this->signIn('worker');
        $this->assertPolicy(true);
        $this->postJson('/api/work-presence', ['id'=>'id:worker','mode'=>'active'])->assertCreated();
        $started = $this->patchJson('/api/work-presence/id:worker', self::START)->assertOk()->json('data.directWorkAt');
        $this->travel(5)->minutes();
        $this->signIn('mosh_admin');
        $this->postJson(self::API, self::ENABLE)->assertOk()->assertJsonFragment(['id'=>'worker','policy'=>'allow']);
        $deny = ['requestId'=>'deny-worker','expectedEnabled'=>true,'expectedPolicy'=>'allow','policy'=>'deny'] + self::ALLOW_WORKER;
        $this->postJson(self::API, $deny)->assertOk()->assertJsonFragment(['id'=>'worker','policy'=>'deny']);
        $this->postJson(self::API, self::DISABLE)->assertOk();
        $this->postJson(self::API, ['requestId'=>'reenable-department'] + self::ENABLE)->assertOk();
        $this->signIn('manager');
        $this->assertPolicy(true);
        $this->signIn('worker');
        $this->assertPolicy(false);
        $this->patchJson('/api/work-presence/id:worker', ['_version'=>2, 'directWork'=>false,
            'directWorkDetails'=>['description'=>'side task','assignedBy'=>'lead','billable'=>false]])->assertOk();
        $this->getJson('/api/workday')->assertOk()->assertJsonPath('data.workday.activities.0.endAt',$started + 300000);
        $this->patchJson('/api/work-presence/id:worker', ['_version'=>3] + self::START)->assertUnprocessable();
        $this->signIn('mosh_admin');
        $this->postJson(self::API, ['requestId'=>'inherit-worker','policy'=>'default','expectedPolicy'=>'deny'] + $deny)
            ->assertOk()->assertJsonFragment(['id'=>'worker','policy'=>'default']);
        $this->signIn('worker');
        $this->assertPolicy(true);
        $this->patchJson('/api/work-presence/id:worker', ['_version'=>3] + self::START)->assertOk();
    }

    public function test_employee_permissions_validate_policy_and_follow_the_current_employment_department(): void
    {
        $this->signIn('mosh_admin');
        foreach ([['employeeId'=>''],['employeeId'=>[]],['enabled'=>true],['expectedPolicy'=>null],['policy'=>'surprise']] as $bad) {
            $this->postJson(self::API,$bad + self::ALLOW_WORKER)->assertUnprocessable();
        }
        $this->postJson(self::API,['employeeId'=>'other'] + self::ALLOW_WORKER)->assertConflict();
        $this->postJson(self::API,['employeeId'=>'unknown'] + self::ALLOW_WORKER)->assertConflict();
        $this->postJson(self::API,['expectedEnabled'=>true] + self::ALLOW_WORKER)->assertConflict();
        $this->assertFalse(Setting::whereKey('_direct_work_settings')->exists());
        $this->postJson(self::API,self::ALLOW_WORKER)->assertOk();
        $worker = Employee::findOrFail('worker');
        $worker->update(['department'=>'المونتاج','data'=>['department'=>'المونتاج'] + $worker->data]);
        $this->getJson(self::API)->assertOk()
            ->assertJsonFragment(['id'=>'worker','department'=>'المونتاج','policy'=>'default']);
        $this->postJson(self::API,['requestId'=>'worker-transferred'] + self::ALLOW_WORKER)->assertConflict();
        $this->signIn('worker');
        $this->assertPolicy(false);
        $this->signIn('mosh_admin');
        $worker->update(['data'=>['active'=>false] + $worker->data]);
        $this->getJson(self::API)->assertOk()->assertJsonMissing(['id'=>'worker']);
        $this->postJson(self::API,['department'=>'المونتاج','requestId'=>'inactive-worker'] + self::ALLOW_WORKER)->assertConflict();
    }

    public function test_department_gate_uses_employee_record_and_disabling_preserves_active_sessions_history_and_review(): void
    {
        $this->signIn('worker');
        $this->assertPolicy(false);
        $this->postJson('/api/work-presence',['id'=>'id:worker','mode'=>'active'])->assertCreated();
        $this->patchJson('/api/work-presence/id:worker',self::START)->assertUnprocessable();
        $this->signIn('mosh_admin');
        $this->postJson(self::API,self::ENABLE)->assertOk()->assertJsonPath('data.directWorkEnabled',false);
        // Other's account lists design, but the employee record belongs to editing.
        $this->signIn('other');
        $this->assertPolicy(false);
        $this->postJson('/api/work-presence',['id'=>'id:other','mode'=>'active'])->assertCreated();
        $this->patchJson('/api/work-presence/id:other',self::START)->assertUnprocessable();
        $this->signIn('worker');
        $this->assertPolicy(true);
        $start = $this->patchJson('/api/work-presence/id:worker',self::START)->assertOk()->json('data.directWorkAt');
        $this->travel(3)->minutes();
        $this->signIn('mosh_admin');
        $this->postJson(self::API,self::DISABLE)->assertOk();
        $this->signIn('worker');
        $this->assertPolicy(false);
        $this->patchJson('/api/work-presence/id:worker',['_version'=>2] + self::START)
            ->assertOk()->assertJsonPath('data.directWorkAt',$start);
        $this->patchJson('/api/work-presence/id:worker',['_version'=>3,'directWork'=>false])->assertUnprocessable();
        $this->patchJson('/api/work-presence/id:worker',['_version'=>3,'directWork'=>false,
            'directWorkDetails'=>['description'=>'work','assignedBy'=>'lead','billable'=>true]])->assertOk();
        $this->patchJson('/api/work-presence/id:worker',['_version'=>4] + self::START)->assertUnprocessable();
        $this->assertFalse(WorkPresence::findOrFail('id:worker')->data['directWork']);
        $this->signIn('manager');
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.directWorkEnabled',false)
            ->assertJsonPath('data.directWorkReviewCount',1);
        $review = $this->getJson('/api/direct-work-reviews')->assertOk()->json('data.reviews.0.id');
        $this->postJson('/api/direct-work-reviews/resolve',['id'=>$review,'decision'=>'reject',
            'reason'=>'عمل داخلي','requestId'=>'decline-internal'])->assertOk();
        $this->signIn('worker');
        $this->getJson('/api/workday')->assertOk()->assertJsonPath('data.workday.activities.0.description','work')
            ->assertJsonPath('data.workday.activities.0.endAt',$start + 180000);
    }
}
