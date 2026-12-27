<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Setting, Task, User};
use App\Support\{DepartmentManagers, ManagerTaskDistribution, R19HrAccess, WorkDelegations};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class WorkDelegationTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/work-delegations';
    private const DESIGN = 'التصميم';
    private const MARKETING = 'التسويق';
    private const START = ['action'=>'start','delegateId'=>'ahmad','hours'=>2,'reason'=>'meeting'];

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
        foreach (['walid'=>self::DESIGN, 'ahmad'=>self::DESIGN, 'peer'=>self::DESIGN,
            'tuqa'=>self::MARKETING, 'publisher'=>'النشر', 'admin'=>'الإدارة'] as $id=>$department) {
            $root = $id === 'admin';
            $manager = in_array($id, ['walid','publisher'], true);
            Employee::create(['id'=>$id, 'department'=>$department, 'version'=>1,
                'data'=>['name'=>$id,'department'=>$department,'active'=>true]]);
            User::create(['id'=>'u-'.$id, 'name'=>$id, 'username'=>$root?'mosh_admin':'user_'.$id, 'department'=>$department,
                'role_id'=>$root?'app_programmer':($manager?'role_manager':'role_employee'), 'is_root'=>$root,
                'employee_id'=>$id, 'active'=>true, 'must_change'=>false, 'auth_version'=>1, 'version'=>1,
                'password'=>'test-credentials', 'data'=>$manager?[]:['moduleOverrides'=>[
                    User::departmentApp($department)=>['assign'=>false,'approve'=>false,'edit'=>false],
                ]]]);
        }
        Setting::updateOrCreate(['id'=>'department-managers'], ['version'=>1,'value'=>[
            self::DESIGN=>'walid',self::MARKETING=>'walid','النشر'=>'publisher',
        ]]);
    }

    private function loginAs(string $name): User
    {
        $user = User::findOrFail('u-'.$name);
        $this->actingAs($user)->withSession(['auth_version'=>1,'last_activity'=>now()->getTimestamp()]);
        return $user;
    }

    private function command(string $name, array $data)
    {
        $this->loginAs($name);
        return $this->postJson(self::API, $data + ['department'=>self::DESIGN,'requestId'=>(string)Str::uuid()]);
    }

    private function enable(string $dept = self::DESIGN): void
    {
        $this->command('admin', ['action'=>'configure','enabled'=>true,'department'=>$dept])->assertOk();
    }

    public function test_defaults_and_permissions_are_scoped_to_the_current_primary_and_selected_department(): void
    {
        $this->command('walid', self::START)->assertForbidden();
        $this->command('walid', ['action'=>'configure','enabled'=>true])->assertForbidden();
        $this->enable();
        $this->loginAs('walid');
        $this->getJson(self::API.'?department='.urlencode(self::DESIGN))->assertOk()
            ->assertJsonCount(1, 'data.departments')->assertJsonCount(2, 'data.employees')
            ->assertJsonPath('data.employees.0.id', 'ahmad');
        $this->command('walid', ['department'=>self::MARKETING,'delegateId'=>'tuqa'] + self::START)->assertForbidden();
        $this->command('walid', ['delegateId'=>'tuqa'] + self::START)->assertStatus(422);
        $this->command('walid', ['delegateId'=>'walid'] + self::START)->assertStatus(422);
        $this->command('peer', self::START)->assertForbidden();
        $this->command('admin', self::START)->assertForbidden();
        $this->command('walid', self::START)->assertOk();
        $this->command('ahmad', ['delegateId'=>'peer'] + self::START)->assertForbidden();
        $this->getJson(self::API.'?department='.urlencode(self::DESIGN))->assertForbidden();
        $this->loginAs('peer');
        $this->getJson(self::API)->assertOk()->assertJsonCount(0, 'data.departments');
        $this->getJson(self::API.'?department='.urlencode(self::DESIGN))->assertForbidden();
    }

    public function test_durations_reasons_retries_stale_revocation_and_disabling(): void
    {
        $this->enable();
        foreach ([0,1,3,6,9,24,2.1] as $hours) {
            $this->command('walid', ['hours'=>$hours] + self::START)->assertStatus(422);
        }
        foreach (['','other','unknown'] as $reason) {
            $this->command('walid', ['reason'=>$reason]+self::START)->assertStatus(422);
        }
        $this->command('walid', ['reason'=>'other','details'=>'   '] + self::START)->assertStatus(422);
        $request = ['reason'=>'other','details'=>'مراجعة ميدانية','requestId'=>(string)Str::uuid()] + self::START;
        $first = $this->command('walid', $request)->assertOk()->json('data.history.0.id');
        $this->command('walid', $request)->assertOk()->assertJsonCount(1, 'data.history')->assertJsonPath('data.history.0.id', $first);
        $this->command('walid', self::START)->assertStatus(409);
        $revoke = ['action'=>'revoke','id'=>$first];
        $this->command('ahmad', $revoke)->assertForbidden();
        $this->command('walid', $revoke)->assertOk()->assertJsonPath('data.history.0.status','revoked');
        $this->travel(1)->second();
        $this->command('walid', ['hours'=>4] + self::START)->assertOk()
            ->assertJsonPath('data.history.0.endsAt',now()->addHours(4)->toIso8601String());
        $this->command('walid', $revoke)->assertStatus(409);
        $this->command('admin', ['action'=>'configure','enabled'=>false])->assertOk()->assertJsonPath('data.history.0.status','disabled');
        $this->assertSame('walid', DepartmentManagers::workEffective()[self::DESIGN]);
        $this->enable();
        $this->travel(1)->second();
        $id = $this->command('walid', ['hours'=>8,'reason'=>'work'] + self::START)->assertOk()
            ->assertJsonPath('data.history.0.endsAt',now()->addHours(8)->toIso8601String())->json('data.history.0.id');
        $this->command('admin', ['action'=>'revoke','id'=>$id])->assertOk()->assertJsonPath('data.history.0.endedBy','admin');
        $this->assertSame('walid', DepartmentManagers::workEffective()[self::DESIGN]);
    }

    public function test_work_only_scope_countdown_and_expiry_without_an_open_browser(): void
    {
        $this->enable();
        $delegate = $this->loginAs('ahmad');
        $old = $delegate->effectivePermissions()['effectivePermissions'];
        $this->command('walid', self::START)->assertOk();
        $manager = $this->loginAs('walid');
        $this->assertTrue($delegate->managesWork(self::DESIGN));
        $this->assertFalse($manager->managesWork(self::DESIGN));
        $this->assertTrue($manager->managesWork(self::MARKETING));
        $this->assertFalse($delegate->managesWork(self::MARKETING));
        $this->assertTrue($delegate->allowsWork('design','approve'));
        $this->assertSame($old, $delegate->effectivePermissions()['effectivePermissions']);
        $this->assertFalse($delegate->manages(self::DESIGN));
        $this->assertTrue($manager->manages(self::DESIGN));
        $this->assertSame('walid', R19HrAccess::directManagerId(Employee::findOrFail('peer')));
        $this->assertFalse(ManagerTaskDistribution::canDistribute($manager, self::DESIGN));
        $this->assertTrue(ManagerTaskDistribution::canDistribute($delegate, self::DESIGN));
        $this->assertFalse($delegate->canCreateGeneralTask());
        $this->loginAs('peer');
        $this->getJson('/api/bootstrap?section=dashboard')->assertOk()
            ->assertJsonCount(0, 'data.departmentManagerCoverage.workDelegation.departments');
        $this->loginAs('ahmad');
        $stamp = WorkDelegations::stamp($delegate);
        $this->getJson('/api/bootstrap?section=dashboard')->assertOk()
            ->assertJsonPath('data.user.workPermissions.design.approve',true)
            ->assertJsonPath('data.departmentManagerCoverage.workDelegation.stamp',$stamp)
            ->assertJsonPath('data.departmentManagerCoverage.workEffective.'.self::DESIGN,'ahmad')
            ->assertJsonPath('data.departmentManagerCoverage.effective.'.self::DESIGN,'walid')
            ->assertJsonMissingPath('data.departmentManagerCoverage.workDelegation.departments.0.active.reason');
        $this->travel(104)->minutes();
        $this->assertCount(0, $this->warnings('walid'));
        $this->travel(1)->minute();
        foreach (['walid','ahmad','walid'] as $name) $this->assertCount(1, $this->warnings($name));
        $this->assertCount(0, $this->warnings('peer'));
        $this->travel(15)->minutes();
        $this->assertTrue($manager->managesWork(self::DESIGN));
        $this->assertFalse($delegate->managesWork(self::DESIGN));
        $this->assertFalse($delegate->allowsWork('design','approve'));
        $this->assertNotSame($stamp, WorkDelegations::stamp($delegate));
        $this->assertCount(0, $this->warnings('ahmad'));
        $this->loginAs('walid');
        $this->getJson(self::API.'?department='.urlencode(self::DESIGN))->assertOk()->assertJsonPath('data.history.0.status','expired');
    }

    private function warnings(string $name): array
    {
        $user = $this->loginAs($name);
        $data = $this->getJson('/api/r19/notifications')->assertOk()->json('data');
        $this->assertSame(WorkDelegations::stamp($user), $data['workDelegationStamp']);
        return array_filter($data['items'], fn ($n) => $n['type'] === 'work-delegation-ending');
    }

    public function test_marketing_delegation_uses_current_hr_membership_for_the_list_grant_and_renewed_checks(): void
    {
        $this->enable(self::MARKETING);
        config(['mosh.key_account_task_accounts'=>['u-peer'=>'peer'],
            'mosh.personal_publishing_accounts'=>['u-publisher'=>'publisher']]);
        // Ahmad's directory index has not caught up with the transfer to Marketing.
        $employee = Employee::findOrFail('ahmad');
        $employee->update(['data'=>['department'=>self::MARKETING] + $employee->data]);
        User::whereKey('u-ahmad')->update(['department'=>self::MARKETING]);
        $peer = Employee::findOrFail('peer');
        $peer->update(['department'=>'السوشال ميديا', 'data'=>['department'=>'السوشال ميديا'] + $peer->data]);
        User::whereKey('u-peer')->update(['department'=>'السوشال ميديا']);
        // Even with stale Marketing labels and view access, a publishing account is ineligible.
        $publisher = Employee::findOrFail('publisher');
        $publisher->update(['department'=>self::MARKETING, 'data'=>['department'=>self::MARKETING] + $publisher->data]);
        User::whereKey('u-publisher')->update(['department'=>self::MARKETING]);

        $this->loginAs('walid');
        $url = self::API.'?department='.urlencode(self::MARKETING);
        $this->assertEqualsCanonicalizing(['tuqa','ahmad','peer'], $this->getJson($url)->assertOk()->json('data.employees.*.id'));
        $this->command('walid', ['department'=>self::MARKETING,'delegateId'=>'publisher'] + self::START)->assertStatus(422);
        $this->command('walid', ['department'=>self::MARKETING] + self::START)->assertOk();
        $this->assertSame('ahmad', DepartmentManagers::workEffective()[self::MARKETING]);

        $employee->update(['department'=>self::MARKETING, 'data'=>['department'=>self::DESIGN] + $employee->data]);
        $this->assertSame('walid', DepartmentManagers::workEffective()[self::MARKETING]);
        $this->assertEqualsCanonicalizing(['tuqa','peer'], $this->getJson($url)->assertOk()->json('data.employees.*.id'));
        $this->command('walid', ['department'=>self::MARKETING] + self::START)->assertStatus(422);
    }

    public function test_marketing_employee_with_the_former_personal_preset_can_be_a_temporary_delegate(): void
    {
        $this->enable(self::MARKETING);
        $preset = ['taskScope'=>'mine', 'moduleOverrides'=>[
            'marketing'=>['view'=>false,'running'=>false,'list'=>false,'details'=>false,'status'=>false],
            'social'=>['view'=>true,'running'=>true,'list'=>false,'details'=>true,'status'=>true],
        ]];
        $user = User::findOrFail('u-tuqa');
        $user->update(['department'=>'السوشال ميديا', 'data'=>$preset]);
        $user->employee->update(['department'=>'السوشال ميديا']);
        $this->loginAs('walid');
        $this->getJson(self::API.'?department='.urlencode(self::MARKETING))->assertOk()
            ->assertJsonPath('data.employees.*.id', ['tuqa']);
        $this->command('walid', ['department'=>self::MARKETING, 'delegateId'=>'tuqa'] + self::START)->assertOk();
        $this->assertTrue($user->allowsWork('marketing', 'assign'));
        $this->assertFalse($user->allows('marketing', 'assign'));
        $this->travel(2)->hours();
        $this->assertFalse($user->allowsWork('marketing', 'assign'));
        $this->assertTrue($user->allows('marketing', 'view'));
        $this->assertSame($preset, $user->fresh()->data);
    }

    public function test_marketing_delegate_loses_eligibility_when_view_is_explicitly_revoked(): void
    {
        $this->enable(self::MARKETING);
        $start = ['department'=>self::MARKETING, 'delegateId'=>'tuqa'] + self::START;
        $this->command('walid', $start)->assertOk();
        $this->assertSame('tuqa', DepartmentManagers::workEffective()[self::MARKETING]);
        User::findOrFail('u-tuqa')->update(['data'=>['moduleOverrides'=>['marketing'=>['view'=>false]]]]);
        $this->assertSame('walid', DepartmentManagers::workEffective()[self::MARKETING]);
        $this->getJson(self::API.'?department='.urlencode(self::MARKETING))->assertOk()->assertJsonCount(0, 'data.employees');
        $this->command('walid', $start)->assertStatus(422);
    }

    public function test_delegate_must_have_access_to_the_department_before_appointment_and_throughout_the_term(): void
    {
        $this->enable();
        \App\Models\Role::create(['id'=>'restricted', 'name'=>'Restricted', 'data'=>['modules'=>[]]]);
        $account = User::findOrFail('u-ahmad');
        $account->update(['role_id'=>'restricted']);
        $this->loginAs('walid');
        $this->getJson(self::API.'?department='.urlencode(self::DESIGN))->assertOk()
            ->assertJsonCount(1, 'data.employees')->assertJsonPath('data.employees.0.id', 'peer');
        $this->command('walid', self::START)->assertStatus(422);
        $account->update(['role_id'=>'role_employee']);
        $this->command('walid', self::START)->assertOk();
        $this->assertSame('ahmad', DepartmentManagers::workEffective()[self::DESIGN]);
        $account->update(['role_id'=>'restricted']);
        $this->assertSame('walid', DepartmentManagers::workEffective()[self::DESIGN]);
    }

    public function test_unavailable_candidates_and_leave_coverage(): void
    {
        $this->enable();
        $person = Employee::findOrFail('ahmad');
        $leave = ['leaveRecords'=>[['status'=>'approved','startDate'=>now()->toDateString(),'endDate'=>now()->toDateString()]]];
        $person->update(['data'=>$leave + $person->data]);
        $this->command('walid', self::START)->assertStatus(422);
        $this->command('walid', ['delegateId'=>'peer'] + self::START)->assertOk();
        $account = User::findOrFail('u-peer');
        $account->update(['active'=>false]);
        $this->assertSame('walid', DepartmentManagers::workEffective()[self::DESIGN]);
        $this->assertFalse($account->managesWork(self::DESIGN));
        $account->update(['active'=>true]);
        $walid = Employee::findOrFail('walid');
        Setting::updateOrCreate(['id'=>'_hr_department_manager_backups'], ['version'=>1,'value'=>[self::DESIGN=>'peer']]);
        $walid->update(['data'=>$leave + $walid->data]);
        $this->assertSame('peer', DepartmentManagers::effective()[self::DESIGN]);
        $this->assertArrayNotHasKey(self::DESIGN, DepartmentManagers::workCoverage()['manual']);
        $this->command('walid', ['delegateId'=>'peer'] + self::START)->assertForbidden();
    }

    public function test_design_self_assignment_and_approval_are_logged_as_two_distinct_decisions(): void
    {
        $this->enable();
        $this->command('walid', self::START)->assertOk();
        $this->loginAs('ahmad');
        Task::create(['id'=>'DESIGN', 'department'=>self::DESIGN, 'version'=>1, 'status'=>'in_progress',
            'data'=>['id'=>'DESIGN','title'=>'رسم توضيحي','department'=>self::DESIGN,'status'=>'in_progress',
                'employeeState'=>'new','assignmentMode'=>'manager','assigneeId'=>'','assignee'=>'']]);
        $url = '/api/tasks/DESIGN';
        $this->patchJson($url, ['_version'=>1, 'assigneeId'=>'ahmad','assignmentMode'=>'manager_self'])
            ->assertOk()->assertJsonPath('data._workDelegated',true);
        $this->patchJson($url, ['_version'=>2, 'employeeState'=>'received'])->assertOk();
        $this->patchJson($url, ['_version'=>3, 'employeeState'=>'working'])->assertOk();
        $this->travel(2)->minutes();
        $this->patchJson($url, ['_version'=>4, 'employeeState'=>'submitted'])->assertOk();
        $this->loginAs('walid');
        $this->getJson(self::API.'?department='.urlencode(self::DESIGN))->assertOk()
            ->assertJsonCount(2,'data.history.0.actions')
            ->assertJsonPath('data.history.0.actions.0.selfApproval',true)
            ->assertJsonPath('data.history.0.actions.0.managerName','walid')
            ->assertJsonPath('data.history.0.actions.0.actorName','ahmad')
            ->assertJsonPath('data.history.0.actions.1.selfApproval',false);
    }

    public function test_self_approval_keeps_attribution_and_never_grants_another_departments_history(): void
    {
        $this->enable(self::MARKETING);
        $this->command('walid', ['delegateId'=>'tuqa','department'=>self::MARKETING,'reason'=>'other','details'=>'سبب خاص'] + self::START)->assertOk();
        $id = 'TASK/11223';
        Customer::create(['id'=>'customer','data'=>['name'=>'Client']]);
        $task = Task::create(['id'=>$id,'department'=>self::MARKETING,'employee_id'=>'tuqa','customer_id'=>'customer',
            'status'=>'in_progress','version'=>1,'data'=>['id'=>$id,'title'=>'Post','department'=>self::MARKETING,
                'status'=>'in_progress','employeeState'=>'submitted','assigneeId'=>'tuqa','assignee'=>'tuqa',
                'assignmentMode'=>'manager_assigned','customer'=>'Client','customerId'=>'customer','creatorId'=>'u-walid','history'=>[]]]);
        $this->loginAs('tuqa');
        $this->postJson('/api/r34/tasks/'.rawurlencode($id).'/approve-publishing',
            ['version'=>1,'requestId'=>(string)Str::uuid()])->assertOk();
        $this->assertTrue($task->fresh()->data['_workDelegated']);
        $this->assertSame('النشر', $task->fresh()->department);
        $this->travel(2)->hours();
        $this->loginAs('walid');
        $history = $this->getJson(self::API.'?department='.urlencode(self::MARKETING))->assertOk()
            ->assertJsonPath('data.history.0.status','expired')->json('data.history.0.actions');
        $this->assertCount(1, $history);
        $this->assertTrue($history[0]['selfApproval']);
        $this->assertSame('tuqa', $history[0]['actorName']);
        $this->assertSame('walid', $history[0]['managerName']);
        $this->assertSame('اعتماد المهمة للنشر', $history[0]['action']);
        $this->loginAs('publisher');
        $this->getJson(self::API.'/task-actions?taskId='.urlencode($id))->assertOk()
            ->assertJsonPath('data.actions.0.selfApproval',true)->assertDontSee('سبب خاص');
        $this->loginAs('peer');
        $this->getJson(self::API.'/task-actions?taskId='.urlencode($id))->assertForbidden();
    }
}
