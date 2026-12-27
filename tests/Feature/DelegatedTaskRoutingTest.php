<?php

namespace Tests\Feature;

use App\Models\{Employee, Setting, Task, User};
use App\Support\{Audit, CustomerPackages, DelegatedTaskLog, ManagerTaskDistribution, RecordAccess, TaskExecutionRoster};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class DelegatedTaskRoutingTest extends TestCase
{
    use RefreshDatabase;

    private const DESIGN = 'التصميم';
    private const MARKETING = 'التسويق';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        foreach (['lead'=>self::DESIGN, 'temp'=>self::DESIGN, 'worker'=>self::DESIGN,
            'head'=>self::MARKETING, 'sender'=>self::MARKETING, 'colleague'=>self::MARKETING, 'publisher'=>'النشر'] as $name=>$dept) {
            $manager = in_array($name, ['lead','head','publisher'], true);
            Employee::create(['id'=>$name, 'department'=>$dept, 'status'=>'active',
                'data'=>['name'=>$name, 'department'=>$dept, 'active'=>true, 'employmentStatus'=>'active']]);
            User::create(['id'=>'u-'.$name, 'username'=>'u-'.$name, 'name'=>$name, 'employee_id'=>$name,
                'role_id'=>$manager ? 'role_manager' : 'role_employee', 'department'=>$dept, 'auth_version'=>1,
                'active'=>true, 'is_root'=>false, 'must_change'=>false, 'password'=>'Task-example-only-2026!',
                'data'=>$manager ? [] : ['taskScope'=>'mine', 'moduleOverrides'=>[User::departmentApp($dept)=>[
                    'view'=>true, 'status'=>true, 'details'=>true, 'list'=>false, 'assign'=>false, 'approve'=>false, 'edit'=>false,
                ]]]]);
        }
        Setting::findOrFail('department-managers')->update(['value'=>[
            self::DESIGN=>'lead', 'التصوير'=>'lead', self::MARKETING=>'head', 'النشر'=>'publisher',
        ]]);
        Setting::create(['id'=>'_work_delegations', 'version'=>1,
            'value'=>['enabled'=>[self::DESIGN=>true, self::MARKETING=>true]]]);
    }

    private function loginAs(string $name): User
    {
        $actor = User::findOrFail('u-'.$name);
        $this->actingAs($actor)->withSession(['auth_version'=>1,'last_activity'=>now()->getTimestamp()]);
        return $actor;
    }

    private function start(string $department = self::DESIGN): string
    {
        $this->loginAs($department === self::DESIGN ? 'lead' : 'head');
        return $this->postJson('/api/work-delegations', [
            'department'=>$department, 'action'=>'start', 'reason'=>'meeting', 'hours'=>2,
            'delegateId'=>$department === self::DESIGN ? 'temp' : 'sender', 'requestId'=>(string)Str::uuid(),
        ])->assertOk()->json('data.history.0.id');
    }

    private function task(string $id, string $assignee = '', array $more = []): Task
    {
        $data = $more + compact('id', 'assignee') + ['title'=>$id,'department'=>self::DESIGN,
            'assigneeId'=>$assignee, 'status'=>'in_progress','employeeState'=>'new',
            'assignmentMode'=>$assignee ? 'direct' : 'manager'];
        return Task::create(['id'=>$id, 'department'=>$data['department'], 'status'=>'in_progress',
            'employee_id'=>$assignee ?: null, 'data'=>$data, 'version'=>1]);
    }

    public function test_old_assignments_remain_available_for_follow_up_during_delegation(): void
    {
        $before = ['department'=>self::DESIGN, 'assigneeId'=>'', 'assignmentMode'=>'manager'];
        $after = ['department'=>self::DESIGN, 'assigneeId'=>'worker', 'assignmentMode'=>'manager_assigned', 'employeeState'=>'new'];
        Audit::record($this->loginAs('lead'), 'tasks', 'tasks', 'LEGACY', 'update', $before, $after);
        $task = $this->task('LEGACY', 'sender', ['department'=>self::MARKETING])->document();
        $previous = TaskExecutionRoster::employees($task);
        $this->assertSame(['worker'], array_column($previous, 'id'));
        $this->start();
        $this->assertSame($previous, TaskExecutionRoster::employees($task));
    }

    public function test_legacy_task_review_records_the_delegate_and_manager(): void
    {
        $this->task('HISTORIC', 'worker', ['origin'=>'personal-task', 'personalTaskKind'=>'general',
            'creatorId'=>'u-worker', 'employeeState'=>'submitted']);
        $this->start();
        $this->loginAs('temp');
        $this->patchJson('/api/tasks/HISTORIC', ['_version'=>1, 'status'=>'completed', 'employeeState'=>'finished'])->assertOk();
        $actions = DelegatedTaskLog::forTask('HISTORIC');
        $this->assertCount(1, $actions);
        $this->assertSame('temp', $actions[0]['actorName']);
        $this->assertSame('lead', $actions[0]['managerName']);
    }

    public function test_task_only_distribution_and_immediate_revocation_without_moving_personal_work(): void
    {
        $this->task('QUEUE');
        $this->task('WORKING', 'temp', ['assignmentMode'=>'manager_assigned']);
        $this->task('OLD', 'lead');
        $term = $this->start();
        $lead = $this->loginAs('lead');
        $this->assertTrue($lead->manages(self::DESIGN));
        $this->assertFalse($lead->managesWork(self::DESIGN));
        $this->assertTrue($lead->managesWork('التصوير'));
        $this->assertTrue(ManagerTaskDistribution::canDistribute($lead, 'التصوير'));
        $assignment = ['_version'=>1, 'assigneeId'=>'worker', 'assignmentMode'=>'manager_assigned'];
        $this->patchJson('/api/tasks/QUEUE', $assignment)->assertForbidden();
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');

        $temp = $this->loginAs('temp');
        $this->assertFalse($temp->manages(self::DESIGN));
        $this->assertFalse($temp->allows('design', 'approve'));
        $this->assertTrue($temp->allowsWork('design', 'approve'));
        $this->assertTrue(ManagerTaskDistribution::canDistribute($temp, self::DESIGN));
        $this->assertFalse(ManagerTaskDistribution::canDistribute($temp, 'التصوير'));
        $this->assertFalse($temp->canCreateGeneralTask());
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id','WORKING');
        $this->getJson('/api/tasks/OLD')->assertOk()->assertJsonPath('data.pendingManagerDistribution', true);
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonFragment(['taskId'=>'QUEUE'])->assertJsonFragment(['taskId'=>'OLD']);
        $this->patchJson('/api/tasks/QUEUE', $assignment)->assertOk()->assertJsonPath('data.assigneeId', 'worker');

        $this->loginAs('lead');
        $this->postJson('/api/work-delegations', ['department'=>self::DESIGN,'action'=>'revoke',
            'id'=>$term,'requestId'=>(string)Str::uuid()])->assertOk();
        $this->assertTrue(ManagerTaskDistribution::canDistribute($lead, self::DESIGN));
        $this->assertFalse(ManagerTaskDistribution::canDistribute($temp, self::DESIGN));
        $this->assertFalse(RecordAccess::readable($temp, 'tasks', Task::findOrFail('QUEUE')->document(), 'details'));
        $this->assertSame('worker', Task::findOrFail('QUEUE')->employee_id);
    }

    public function test_pending_approvals_switch_immediately_and_expire_even_without_task_writes(): void
    {
        $social = $this->task('SOCIAL', 'lead', ['socialFlow'=>[
            'stage'=>'production_assignment','productionDepartment'=>self::DESIGN,
            'keyAccountId'=>'sender','keyAccountIds'=>['sender'],
        ]]);
        $this->start();
        $this->loginAs('temp');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.assigneeId','temp');
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonFragment(['taskId'=>'SOCIAL']);
        $this->getJson('/api/r34/social-subtasks/SOCIAL')->assertOk()->assertJsonFragment(['assign']);
        $final = $this->task('FINAL', 'temp', ['assignmentMode'=>'follow_up', 'followUp'=>[
            'stage'=>'final', 'productionDepartment'=>self::DESIGN, 'workerId'=>'worker',
            'senderDepartment'=>self::MARKETING, 'senderId'=>'sender',
        ]]);
        $this->travel(2)->hours();
        $this->loginAs('temp');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonMissing(['taskId'=>'SOCIAL']);
        $this->loginAs('lead');
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonFragment(['taskId'=>'FINAL']);
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/tasks/FINAL')->assertOk()->assertJsonPath('data.assigneeId','lead')
            ->assertJsonFragment(['followUpActions'=>['deliver','request_changes']]);
        $this->assertSame('lead', $social->fresh()->employee_id);
        $this->assertSame('temp', $final->fresh()->employee_id);
        $this->assertSame(1, $final->fresh()->version);
    }

    public function test_social_assignment_to_acting_designer_in_person_and_as_part_of_a_team(): void
    {
        $this->start();
        $this->loginAs('temp');
        $flow = ['stage'=>'production_assignment','productionDepartment'=>self::DESIGN,
            'keyAccountId'=>'sender','keyAccountIds'=>['sender']];
        $this->task('SELF', 'lead', ['socialFlow'=>$flow]);
        $this->task('TEAM', 'temp', ['socialFlow'=>$flow]);
        $command = function (string $id, string $command, array $params = []) {
            return $this->postJson('/api/r34/social-subtasks/'.$id, $params + [
                'command'=>$command, 'version'=>Task::findOrFail($id)->version, 'requestId'=>(string)Str::uuid(),
            ])->assertOk();
        };
        $roster = $this->getJson('/api/r34/social-subtasks/SELF')->assertOk()->json('data.employees');
        $this->assertEqualsCanonicalizing(['worker','temp'], array_column($roster, 'id'));
        $command('SELF', 'assign', ['employeeIds'=>['temp']]);
        $command('SELF', 'send_requester');
        $this->loginAs('sender');
        $accepted = Task::findOrFail('SELF');
        $this->assertSame('key_account', $accepted->data['socialFlow']['stage']);
        $this->assertSame('sender', $accepted->employee_id);
        $this->loginAs('lead');
        $this->getJson('/api/work-delegations?department='.urlencode(self::DESIGN))->assertOk()
            ->assertJsonMissing(['selfApproval'=>true])->assertJsonFragment(['action'=>'توزيع المهمة']);
        $this->loginAs('temp');
        $command('TEAM', 'assign', ['employeeIds'=>['worker','temp']]);
        $this->getJson('/api/r34/social-subtasks/TEAM')->assertOk()->assertJsonPath('data.actions', ['deliver','start_share']);
        $command('TEAM', 'start_share');
    }

    public function test_marketing_delegate_can_claim_existing_shared_work(): void
    {
        $this->task('SHARED', 'colleague', ['department'=>self::MARKETING, 'socialFlow'=>[
            'stage'=>'key_account','keyAccountId'=>'colleague','keyAccountIds'=>['colleague','sender'],
        ]]);
        $this->start(self::MARKETING);
        $this->loginAs('sender');
        $this->postJson('/api/r34/social-subtasks/SHARED', [
            'command'=>'claim','version'=>1,'requestId'=>(string)Str::uuid(),
        ])->assertOk();
        $row = Task::findOrFail('SHARED');
        $this->assertSame('sender', $row->employee_id);
        $this->assertSame('received', $row->data['employeeState']);
    }

    private function delivered(string $id, string $owner): Task
    {
        return $this->task($id, $owner, ['department'=>self::MARKETING, 'assignmentMode'=>'follow_up',
            'followUp'=>['stage'=>'delivered','senderId'=>$owner,'senderName'=>$owner,'senderDepartment'=>self::MARKETING,
                'workerId'=>'worker','workerName'=>'worker','productionDepartment'=>self::DESIGN]]);
    }

    public function test_handoff_after_regular_manager_assignment_keeps_both_names(): void
    {
        $this->task('QUEUE','sender',['department'=>self::MARKETING]);
        $this->loginAs('sender');
        $url = '/api/r34/tasks/QUEUE/handoff';
        $this->postJson($url,['department'=>self::DESIGN,'version'=>1,'requestId'=>(string)Str::uuid()])->assertOk();
        $this->loginAs('lead');
        $this->patchJson('/api/tasks/QUEUE', ['_version'=>2,'assigneeId'=>'worker','assignmentMode'=>'manager_assigned'])->assertOk();
        $this->loginAs('worker');
        $this->getJson('/api/tasks/QUEUE')->assertOk()->assertJsonPath('data.handoffAvailable',true)
            ->assertJsonPath('data.followUp.handoffFrom.name','sender')->assertJsonPath('data.followUp.assignedByName','lead');
        $this->postJson($url,['department'=>self::MARKETING,'employeeId'=>'sender','version'=>3,
            'requestId'=>(string)Str::uuid()])->assertOk();
        $this->assertSame('sender',Task::find('QUEUE')->employee_id);
    }

    public function test_handoff_closes_active_work_session_once(): void
    {
        $this->task('RUN','worker');
        $this->loginAs('worker');
        $this->patchJson('/api/tasks/RUN', ['_version'=>1,'employeeState'=>'received'])->assertOk();
        $this->patchJson('/api/tasks/RUN', ['_version'=>2,'employeeState'=>'working'])->assertOk();
        $this->travel(2)->minutes();
        $input=['department'=>self::MARKETING,'employeeId'=>'sender','version'=>3,'requestId'=>(string)Str::uuid()];
        $this->postJson('/api/r34/tasks/RUN/handoff',$input)->assertOk();
        $this->postJson('/api/r34/tasks/RUN/handoff',$input)->assertOk();
        $record = Task::find('RUN');
        $this->assertSame('sender',$record->employee_id);
        $this->assertSame('new',$record->data['employeeState']);
        $this->assertCount(1,$record->data['workTiming']['sessions']);
        $this->assertEmpty($record->data['workTiming']['activeStartedAt']);
    }

    public function test_opinion_follows_the_current_delegate_and_rejects_expired_authority(): void
    {
        $task = $this->task('OPINION', 'worker', ['employeeState'=>'received']);
        $url = '/api/r34/tasks/OPINION/handoff';
        $this->start();
        $this->loginAs('worker');
        $this->getJson($url.'-options')->assertOk()->assertJsonPath('data.teams.التصميم.managerId', 'temp')
            ->assertJsonPath('data.teams.التصميم.opinion', true);
        $this->postJson($url, ['department'=>self::DESIGN, 'version'=>1, 'requestId'=>(string) Str::uuid()])->assertOk();
        $this->assertSame('temp', $task->fresh()->employee_id);
        $this->loginAs('temp');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.followUp.stage', 'opinion')
            ->assertJsonPath('data.0.assigneeId', 'temp')->assertJsonPath('data.0.handoffAvailable', true);
        $this->getJson('/api/r19/notifications')->assertOk()
            ->assertJsonFragment(['title'=>'للاطلاع وإبداء الرأي · OPINION']);
        $this->getJson($url.'-options')->assertOk()->assertJsonPath('data.sender.id', 'worker');
        $this->travel(2)->hours();
        $this->loginAs('temp');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
        $reply = ['department'=>self::DESIGN, 'employeeId'=>'worker', 'version'=>2];
        $this->assertContains($this->postJson($url, $reply + ['requestId'=>(string) Str::uuid()])->status(), [403, 404]);
        $this->assertSame(2, $task->fresh()->version);
        $this->loginAs('lead');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.assigneeId', 'lead')
            ->assertJsonPath('data.0.followUp.opinionFrom.id', 'worker');
        $this->postJson($url, $reply + ['requestId'=>(string) Str::uuid()])->assertOk();
        $this->assertSame('worker', $task->fresh()->employee_id);
        $this->assertTrue($task->fresh()->data['returnedForRevision']);
        $this->loginAs('worker');
        $items = $this->getJson('/api/r19/notifications')->assertOk()->json('data.items');
        $this->assertSame(['OPINION'], array_column($items, 'taskId'));
        $this->assertContains('مهمة معادة للمتابعة · OPINION', array_column($items, 'title'));
    }

    public function test_opinion_can_be_forwarded_to_another_department_with_the_same_manager(): void
    {
        $row = $this->task('TWO', 'worker', ['employeeState'=>'received']);
        $url = '/api/r34/tasks/TWO/handoff';
        $this->loginAs('worker');
        $this->postJson($url, ['department'=>self::DESIGN, 'version'=>$row->version,
            'requestId'=>(string) Str::uuid()])->assertOk();
        $this->loginAs('lead');
        $this->getJson($url.'-options')->assertOk()->assertJsonPath('data.teams.التصوير.managerId', 'lead')
            ->assertJsonMissingPath('data.teams.التصميم.managerId');
        $this->postJson($url, ['department'=>'التصوير', 'version'=>$row->fresh()->version,
            'requestId'=>(string) Str::uuid()])->assertOk();
        $this->assertSame('التصوير', $row->fresh()->department);
        $this->assertSame('manager', $row->fresh()->data['assignmentMode']);
        $this->assertNull($row->fresh()->employee_id);
    }

    public function test_opinion_is_not_a_publishing_approval_or_a_distribution_request(): void
    {
        $task = $this->task('AD', 'sender', ['department'=>self::MARKETING, 'employeeState'=>'received']);
        $this->loginAs('sender');
        $url = '/api/r34/tasks/AD/handoff';
        $send = fn ($department, $employeeId = '') => $this->postJson($url, compact('department','employeeId') + [
            'version'=>$task->fresh()->version, 'requestId'=>(string) Str::uuid(),
        ]);
        $send(self::MARKETING)->assertOk();
        $this->loginAs('head');
        $this->getJson('/api/tasks/AD')->assertOk()->assertJsonPath('data.followUp.stage', 'opinion')
            ->assertJsonMissingPath('data.pendingManagerDistribution')->assertJsonMissingPath('data.canApproveForPublishing');
        $this->getJson($url.'-options')->assertOk()->assertJsonPath('data.teams.النشر.managerId', 'publisher')->assertJsonMissingPath('data.teams.النشر.approval');
        $send('النشر', 'publisher')->assertUnprocessable();
        $send('النشر')->assertOk();
        $this->assertSame('النشر', $task->fresh()->department);
        $this->assertNull($task->fresh()->employee_id);
        $this->assertTrue($task->fresh()->data['followUp']['publishingDirect']);
        $this->assertSame('sender', $task->fresh()->data['followUp']['senderId']);
        $this->assertArrayNotHasKey('marketingApprovalIntent', $task->fresh()->data);
    }

    public function test_flexible_handoff_ordinary(): void
    {
        $this->task('MOVE','sender',['department'=>self::MARKETING]);
        $this->loginAs('sender');
        $send = fn ($dept,$employee='') => $this->postJson('/api/r34/tasks/MOVE/handoff', [
            'department'=>$dept,'employeeId'=>$employee,'note'=>'ملاحظة','version'=>Task::find('MOVE')->version,'requestId'=>(string)Str::uuid()]);
        $this->getJson('/api/r34/tasks/MOVE/handoff-options')->assertOk()->assertJsonPath('data.teams.النشر.managerId','publisher')->assertJsonMissingPath('data.teams.النشر.approval');
        $send(self::DESIGN,'colleague')->assertUnprocessable();
        $send(self::DESIGN,'worker')->assertOk();
        $this->assertSame('worker', Task::find('MOVE')->employee_id);
        $send(self::DESIGN,'temp')->assertNotFound();
        $this->loginAs('worker');
        $this->getJson('/api/tasks/MOVE')->assertOk()->assertJsonPath('data.followUp.handoffFrom.id','sender');
        $send(self::MARKETING,'sender')->assertOk();
        $this->loginAs('sender');
        $send(self::DESIGN)->assertOk();
        $this->loginAs('lead');
        $send(self::DESIGN,'temp')->assertOk();
        $this->loginAs('temp');
        $send('النشر','publisher')->assertUnprocessable();
        $send('النشر')->assertOk();
        $row = Task::find('MOVE');
        $this->assertSame('النشر',$row->department);
        $this->assertSame('new',$row->data['employeeState']);
        $this->assertNull($row->employee_id);
        $this->assertSame('sender',$row->data['followUp']['senderId']);
        $this->assertTrue($row->data['followUp']['publishingDirect']);
        $this->assertArrayNotHasKey('publishingApproved',$row->data['followUp']);
    }

    public function test_marketing_delivery_decisions_and_delegation_expiry(): void
    {
        $this->delivered('DIRECT','head');
        $this->delivered('STAFF','colleague');
        foreach (['TEAM','PUBLISH','FINISH','STALE'] as $id) $this->delivered($id,'sender');
        $send = fn ($id) => $this->postJson('/api/r34/tasks/'.$id.'/approve-publishing',
            ['version'=>1,'requestId'=>(string)Str::uuid()]);
        $move = fn ($id,$employee) => $this->postJson('/api/r34/tasks/'.$id.'/follow-up', [
            'version'=>1,'command'=>'reroute','department'=>self::MARKETING,
            'employeeId'=>$employee,'requestId'=>(string)Str::uuid()]);
        $finish = fn ($id) => $this->postJson('/api/r34/tasks/'.$id.'/follow-up',
            ['version'=>1,'command'=>'manager_finish','requestId'=>(string)Str::uuid()]);
        $this->loginAs('head');
        $send('DIRECT')->assertOk();
        $this->assertSame('head', Task::findOrFail('DIRECT')->data['followUp']['senderId']);
        $this->loginAs('colleague');
        $move('STAFF','sender')->assertUnprocessable();
        $finish('STAFF')->assertForbidden();
        $send('STAFF')->assertForbidden();
        $this->start(self::MARKETING);
        $this->loginAs('sender');
        $options=$this->getJson('/api/tasks/TEAM')->assertOk()->json('data');
        $this->assertContains('manager_publish',$options['followUpActions']);
        $this->assertContains('colleague',array_column($options['followUpEmployees'],'id'));
        $this->assertNotContains('النشر',$options['followUpDestinations']);
        $move('TEAM','worker')->assertUnprocessable();
        $move('TEAM','colleague')->assertOk();
        $this->assertSame('colleague', Task::findOrFail('TEAM')->employee_id);
        $this->assertSame('colleague', Task::findOrFail('TEAM')->data['followUp']['senderId']);
        $send('PUBLISH')->assertOk();
        $this->assertSame('النشر', Task::findOrFail('PUBLISH')->department);
        $finish('FINISH')->assertOk();
        $this->assertSame('pending', Task::findOrFail('FINISH')->data['pricingStatus']);
        $this->loginAs('head');
        $this->getJson('/api/work-delegations?department='.urlencode(self::MARKETING))->assertOk()
            ->assertJsonCount(3,'data.history.0.actions');
        $this->travel(121)->minutes();
        $this->loginAs('sender');
        $finish('STALE')->assertForbidden();
        $send('STALE')->assertForbidden();
        $move('STALE','colleague')->assertUnprocessable();
    }

    public function test_marketing_delegate_approves_own_submission_without_hr_or_financial_permissions(): void
    {
        $this->task('POST', 'sender', ['department'=>self::MARKETING,'employeeState'=>'submitted',
            'marketingApprovalIntent'=>'publish']);
        $this->start(self::MARKETING);
        $this->loginAs('head');
        $this->getJson('/api/marketing/task-tracking?followUp=1')->assertForbidden();
        $approve = ['version'=>1, 'requestId'=>(string)Str::uuid()];
        $this->postJson('/api/r34/tasks/POST/approve-publishing', $approve)->assertForbidden();
        $sender = $this->loginAs('sender');
        $this->assertFalse($sender->canCreateGeneralTask());
        $this->assertFalse($sender->manages(self::MARKETING));
        $this->assertTrue(CustomerPackages::permissions($sender)['link']);
        $this->assertFalse(CustomerPackages::permissions($sender)['price']);
        $this->assertFalse(CustomerPackages::permissions($sender)['bill']);
        $this->getJson('/api/marketing/task-tracking?followUp=1')->assertOk();
        $this->getJson('/api/tasks/POST')->assertOk()->assertJsonPath('data.canApproveForPublishing', true);
        $this->postJson('/api/r34/tasks/POST/approve-publishing', $approve)->assertOk();
        $this->assertSame('النشر', Task::findOrFail('POST')->department);
        $this->loginAs('head');
        $this->getJson('/api/work-delegations?department='.urlencode(self::MARKETING))->assertOk()
            ->assertJsonPath('data.history.0.actions.0.selfApproval', true)
            ->assertJsonPath('data.history.0.actions.0.actorName', 'sender')
            ->assertJsonPath('data.history.0.actions.0.managerName', 'head');
    }
}
