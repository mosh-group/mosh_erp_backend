<?php

namespace Tests\Feature;

use App\Models\{AuditEvent, Customer, Employee, Setting, Task, User};
use App\Support\{Audit, BusinessRules};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class TaskFollowUpTest extends TestCase
{
    use RefreshDatabase;

    private const ID = 'TASK/TEST-1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Customer::create(['id' => 'fixture-customer', 'data' => ['name' => 'Client']]);
        foreach (['sales' => 'المبيعات', 'requester' => 'التسويق', 'lead' => 'التصميم', 'worker' => 'التصميم',
            'other' => 'التصميم', 'editing' => 'المونتاج', 'editor' => 'المونتاج',
            'photo' => 'التصوير', 'camera' => 'التصوير'] as $id => $department) {
            Employee::create(['id' => $id, 'department' => $department, 'version' => 1,
                'data' => compact('department') + ['name' => $id, 'active' => true]]);
            User::create([
                'id' => 'u-'.$id, 'name' => $id, 'username' => 'test_'.$id, 'department' => $department,
                'role_id' => in_array($id, ['lead', 'editing', 'photo'], true) ? 'role_manager' : 'role_employee',
                'employee_id' => $id, 'password' => 'Fixture-role-worker-2026!',
                'active' => true, 'is_root' => false, 'must_change' => false, 'auth_version' => 1, 'version' => 1,
                'data' => $id === 'requester' ? ['moduleOverrides' => ['marketing' => [
                    'view' => true, 'list' => true, 'details' => true, 'edit' => true, 'assign' => true, 'status' => true,
                ]]] : [],
            ]);
        }
        User::whereIn('id', ['u-worker', 'u-other'])->update([
            'data' => json_encode(['globalOverrides' => ['personalTaskCompleted' => true]]),
        ]);
        Setting::updateOrCreate(['id' => 'department-managers'], ['version' => 1,
            'value' => ['التصميم' => 'lead', 'المونتاج' => 'editing']]);
        $task = ['id' => self::ID, 'title' => 'Fixture', 'department' => 'التسويق', 'status' => 'in_progress',
            'employeeState' => 'received', 'assignmentMode' => 'direct', 'customer' => 'Client',
            'customerId' => 'fixture-customer', 'creatorId' => 'u-sales', 'createdBy' => 'sales',
            'assigneeId' => 'requester', 'assignee' => 'requester'];
        Task::create(['id' => self::ID, 'status' => 'in_progress', 'department' => 'التسويق',
            'data' => $task, 'version' => 1, 'employee_id' => 'requester']);
    }

    private function asUser(string $id): static
    {
        return $this->actingAs(User::findOrFail('u-'.$id))->withSession(['auth_version' => 1, 'last_activity' => now()->getTimestamp()]);
    }

    private function task(): Task
    {
        return Task::findOrFail(self::ID);
    }

    private function patchTask(string $id, array $patch): TestResponse
    {
        return $this->asUser($id)->patchJson('/api/tasks/'.rawurlencode(self::ID), $patch + ['_version' => $this->task()->version]);
    }

    private function act(string $id, string $command, array $fields = []): TestResponse
    {
        return $this->asUser($id)->postJson('/api/r34/tasks/'.rawurlencode(self::ID).'/follow-up', $fields + [
            'command' => $command, 'version' => $this->task()->version, 'requestId' => (string) Str::uuid(),
        ]);
    }

    private function routeToDesign(): void
    {
        $this->patchTask('requester', ['department' => 'التصميم', 'assigneeId' => '', 'assignee' => '',
            'employeeState' => 'new', 'assignmentMode' => 'manager'])->assertOk();
        $this->assertSame('requester', $this->task()->data['followUp']['senderId']);
    }

    public function test_before_distribution_manager_can_reroute_across_departments_and_return_to_an_actual_sender(): void
    {
        $this->routeToDesign();
        $this->act('lead', 'reroute', ['department' => 'التصميم'])->assertUnprocessable();
        $this->act('lead', 'reroute', ['department' => 'المونتاج', 'note' => 'ريل وليس صورة'])->assertOk();
        $row = $this->task();
        $this->assertNull($row->employee_id);
        $this->assertSame('المونتاج', $row->department);
        $this->assertSame('lead', $row->data['followUp']['senderId']);
        $this->assertSame('ريل وليس صورة', $row->data['workChat'][0]['text']);
        $this->act('editing', 'return_sender', ['note' => 'يرجى إرفاق الفيديو'])->assertOk();
        $this->assertSame('lead', $this->task()->employee_id);
        $this->assertSame('returned', $this->task()->data['followUp']['stage']);
    }

    public function test_forwarding_a_queued_request_keeps_the_original_reviewer_for_delivery(): void
    {
        $this->routeToDesign();
        $this->act('lead', 'reroute', ['department' => 'المونتاج'])->assertOk();
        $this->assertSame('lead', $this->task()->data['followUp']['senderId']);
        $this->patchTask('editing', ['assigneeId' => 'editing', 'assignmentMode' => 'manager_self'])->assertOk()
            ->assertJsonPath('data.followUp.requiresReview', true)
            ->assertJsonPath('data.followUp.senderId', 'requester');
        $this->patchTask('editing', ['employeeState' => 'working'])->assertOk();
        $this->patchTask('editing', ['employeeState' => 'submitted'])->assertConflict();
        $this->act('editing', 'request_review')->assertOk();
        $this->assertSame('requester', $this->task()->employee_id);
        $this->assertSame('delivered', $this->task()->data['followUp']['stage']);
    }

    public function test_unassigned_task_without_sender_can_be_redirected_but_no_sender_is_invented(): void
    {
        $task = $this->task();
        $task->update(['department' => 'التصميم', 'employee_id' => null, 'data' => array_replace($task->data, [
            'department' => 'التصميم', 'employeeState' => 'new', 'assigneeId' => '', 'assignee' => '', 'assignmentMode' => 'manager',
        ])]);
        $this->asUser('lead')->getJson('/api/tasks/'.rawurlencode(self::ID))->assertOk()
            ->assertJsonPath('data.followUpActions', ['reroute'])->assertJsonPath('data.followUpDestinations', ['المونتاج']);
        $this->act('lead', 'return_sender')->assertForbidden();
        $this->act('lead', 'reroute', ['department' => 'المونتاج'])->assertOk();
        $this->assertSame('المونتاج', $this->task()->department);
        $this->assertNull($this->task()->employee_id);
    }

    public function test_every_managed_department_can_return_or_redirect_ordinary_work_before_distribution(): void
    {
        $base = $this->task()->data;
        // The store is not a receiving team. Administrative services is the legacy logistics alias.
        foreach (array_diff(BusinessRules::departments(), ['المهمات', 'الخدمات الإدارية']) as $department) {
            $source = $department === 'التسويق' ? 'المبيعات' : 'التسويق';
            $sender = $source === 'التسويق' ? 'requester' : 'sales';
            $destination = $department === 'المونتاج' ? 'التصميم' : 'المونتاج';
            Setting::findOrFail('department-managers')->update(['value' => [$department => 'lead', $destination => 'editing']]);
            $data = array_replace($base, [
                'department' => $department, 'employeeState' => 'new', 'assigneeId' => '', 'assignee' => '',
                'assignmentMode' => 'manager', 'followUp' => [
                    'stage' => 'routed', 'senderId' => $sender, 'senderName' => $sender, 'previousIds' => [$sender],
                    'senderDepartment' => $source, 'productionDepartment' => $department,
                ],
            ]);
            $incoming = ['department' => $department, 'employee_id' => null, 'data' => $data];
            $this->task()->update($incoming);
            $details = $this->asUser('lead')->getJson('/api/tasks/'.rawurlencode(self::ID));
            $this->assertSame(['return_sender', 'reroute'], $details->json('data.followUpActions'), $department.' '.$details->status());
            $this->act('lead', 'return_sender', ['note' => 'الرجاء التوضيح'])->assertOk();
            $this->assertSame($sender, $this->task()->employee_id, $department);
            $this->assertSame($source, $this->task()->department, $department);
            $this->task()->update($incoming);
            $this->act('lead', 'reroute', ['department' => $destination])->assertOk();
            $this->assertSame($destination, $this->task()->department, $department);
            $this->assertNull($this->task()->employee_id, $department);
        }
    }

    private function assignTo(string $id): void
    {
        $this->patchTask('lead', ['assigneeId' => $id, 'assignmentMode' => $id === 'lead' ? 'manager_self' : 'manager_assigned'])
            ->assertOk();
        $this->patchTask($id, ['employeeState' => 'received'])->assertOk()
            ->assertJsonPath('data.followUpActions', ['request_review', 'request_info']);
    }

    private function managerOptions(string $actor): TestResponse
    {
        return $this->asUser($actor)->getJson('/api/r34/tasks/'.rawurlencode(self::ID).'/manager-routing-options');
    }

    private function managerRoute(string $actor, array $fields): TestResponse
    {
        return $this->asUser($actor)->postJson('/api/r34/tasks/'.rawurlencode(self::ID).'/manager-routing', $fields + [
            'version' => $this->task()->version, 'requestId' => (string) Str::uuid(),
        ]);
    }

    public function test_opinion_is_available_to_each_departments_own_employee_and_the_manager_can_take_the_work(): void
    {
        $url = '/api/r34/tasks/'.rawurlencode(self::ID).'/handoff';
        $base = $this->task()->data;
        // The task store is not a team, and administrative services is a logistics alias.
        foreach (array_diff(BusinessRules::departments(), ['المهمات', 'الخدمات الإدارية']) as $department) {
            Setting::findOrFail('department-managers')->update(['value' => [$department => 'lead']]);
            $worker = Employee::findOrFail('worker');
            $worker->update(['department' => $department, 'data' => ['department' => $department] + $worker->data]);
            User::findOrFail('u-worker')->update(['department' => $department, 'data' => [
                'taskScope' => 'mine', 'moduleOverrides' => [User::departmentApp($department) => [
                    'view' => true, 'details' => true, 'status' => true,
                ]],
            ]]);
            $this->task()->update(['department' => $department, 'employee_id' => 'worker',
                'data' => ['department' => $department, 'assigneeId' => 'worker', 'assignee' => 'worker'] + $base]);
            $team = $this->asUser('worker')->getJson($url.'-options')->assertOk()->json('data.teams.'.$department);
            $this->assertTrue($team['opinion'] ?? false, $department);
            $this->assertSame('lead', $team['managerId'], $department);
            $this->postJson($url, ['department' => $department,
                'version' => $this->task()->version, 'requestId' => (string) Str::uuid()])->assertOk();
            $this->assertSame('opinion', $this->task()->data['followUp']['stage'], $department);
            $this->asUser('lead')->postJson($url, ['department' => $department, 'employeeId' => 'lead',
                'version' => $this->task()->version, 'requestId' => (string) Str::uuid()])->assertOk();
            $this->assertSame('lead', $this->task()->employee_id, $department);
            $this->assertNotSame('opinion', $this->task()->data['followUp']['stage'] ?? '', $department);
            $this->getJson('/api/tasks/'.rawurlencode(self::ID))->assertOk()
                ->assertJsonPath('data.employeeState', 'new')->assertJsonMissingPath('data.pendingManagerDistribution');
        }
    }

    public function test_opinion_round_trips_preserve_the_original_requester_and_never_start_the_managers_timer(): void
    {
        $this->routeToDesign();
        $this->assignTo('worker');
        $this->patchTask('worker', ['employeeState' => 'working'])->assertOk();
        $this->travel(2)->minutes();
        $url = '/api/r34/tasks/'.rawurlencode(self::ID).'/handoff';
        for ($round = 1; $round <= 2; ++$round) {
            $options = $this->asUser('worker')->getJson($url.'-options')->assertOk()
                ->assertJsonPath('data.teams.التصميم.opinion', true)
                ->assertJsonPath('data.teams.التصميم.managerId', 'lead')
                ->assertJsonPath('data.teams.المونتاج.managerId', 'editing');
            $this->assertFalse((bool) $options->json('data.teams.المونتاج.opinion'));
            $this->assertContains('other', $options->json('data.teams.التصميم.employees.*.id'));
            $this->assertNotContains('lead', $options->json('data.teams.التصميم.employees.*.id'));

            $request = ['department' => 'التصميم', 'version' => $this->task()->version,
                'note' => 'ما رأيك؟ '.$round, 'requestId' => (string) Str::uuid()];
            $this->postJson($url, $request)->assertOk();
            $this->postJson($url, $request)->assertOk();
            $pending = $this->task();
            $this->assertSame($request['version'] + 1, $pending->version);
            $this->assertSame('lead', $pending->employee_id);
            $this->assertSame('opinion', $pending->data['followUp']['stage']);
            $this->assertSame('worker', $pending->data['followUp']['opinionFrom']['id']);
            $this->assertEmpty($pending->data['workTiming']['activeStartedAt']);
            $this->assertSame(['worker'], array_column($pending->data['workTiming']['sessions'], 'workerId'));
            $this->asUser('lead')->getJson('/api/task-views/mine')->assertOk()
                ->assertJsonPath('data.0.id', self::ID)->assertJsonPath('data.0.handoffAvailable', true)
                ->assertJsonMissingPath('data.0.pendingManagerDistribution');
            $this->getJson($url.'-options')->assertOk()->assertJsonPath('data.sender.id', 'worker');
            foreach (['received', 'working'] as $state) {
                $this->assertContains($this->patchTask('lead', ['employeeState' => $state])->status(), [403, 409, 422]);
            }
            $this->travel(5)->minutes();
            $this->postJson($url, ['department' => 'التصميم', 'employeeId' => 'worker',
                'version' => $pending->version, 'note' => 'عدّل القياس '.$round, 'requestId' => (string) Str::uuid()])->assertOk();
            $returned = $this->task();
            $this->assertSame('worker', $returned->employee_id);
            $this->assertSame('new', $returned->data['employeeState']);
            $this->assertTrue($returned->data['returnedForRevision']);
            $this->assertSame('requester', $returned->data['followUp']['senderId']);
            $this->assertArrayNotHasKey('opinionFrom', $returned->data['followUp']);
            $this->assertContains('عدّل القياس '.$round, array_column($returned->data['workChat'], 'text'));
            $this->assertSame($pending->data['workTiming']['totalMs'], $returned->data['workTiming']['totalMs']);
            $this->patchTask('worker', ['employeeState' => 'received'])->assertOk()
                ->assertJsonPath('data.followUp.requiresReview', true);
            $this->assertEmpty($this->task()->data['workTiming']['activeStartedAt']);
        }
        $this->act('worker', 'request_review')->assertOk();
        $this->assertSame('requester', $this->task()->employee_id);
    }

    public function test_manager_routing_can_change_the_employee_before_acceptance_in_each_managed_department(): void
    {
        $base = $this->task()->data;
        foreach (array_diff(BusinessRules::departments(), ['المهمات', 'الخدمات الإدارية']) as $department) {
            Setting::findOrFail('department-managers')->update(['value' => [$department => 'lead']]);
            foreach (['worker', 'other'] as $id) {
                $employee = Employee::findOrFail($id);
                $employee->update(['department' => $department, 'data' => ['department' => $department] + $employee->data]);
                User::whereKey('u-'.$id)->update(['department' => $department]);
            }
            $data = ['department' => $department, 'employeeState' => 'new', 'assignmentMode' => 'manager_assigned',
                'assigneeId' => 'worker', 'assignee' => 'worker'] + $base;
            $this->task()->update(['department' => $department, 'employee_id' => 'worker', 'data' => $data]);
            $this->managerRoute('lead', ['employeeId' => 'other'])->assertOk();
            $this->assertSame('other', $this->task()->employee_id, $department);
            $this->assertSame($department, $this->task()->department);
        }
    }

    public function test_manager_routing_counts_only_active_assignments_in_the_current_department(): void
    {
        $this->routeToDesign();
        $this->assignTo('worker');
        foreach ([
            ['employeeState'=>'new'], ['employeeState'=>'received', 'archivedAt'=>''], ['employeeState'=>'working'],
            ['employeeState'=>'paused', 'deletedAt'=>''], ['employeeState'=>'submitted'], ['employeeState'=>'finished'],
            ['status'=>'cancelled'], ['status'=>'completed'], ['deletedAt'=>'2026-01-02'], ['archivedAt'=>'2026-01-03'],
            ['department'=>'المونتاج'],
        ] as $index => $fields) {
            $data = $fields + ['id'=>'work-'.$index, 'department'=>'التصميم', 'status'=>'in_progress',
                'employeeState'=>'new', 'assigneeId'=>'other'];
            Task::create(['id'=>$data['id'], 'department'=>$data['department'], 'status'=>$data['status'],
                'data'=>$data, 'version'=>1, 'employee_id'=>'other']);
        }
        $this->managerOptions('lead')->assertOk()->assertJsonCount(1, 'data.employees')
            ->assertJsonFragment(['id'=>'other', 'name'=>'other', 'activeCount'=>4]);
        $this->patchTask('worker', ['managerRoutingAvailable'=>true, 'employeeState'=>'working'])->assertOk()
            ->assertJsonMissingPath('data.managerRoutingAvailable');
        $this->assertArrayNotHasKey('managerRoutingAvailable', $this->task()->data);
        $this->patchTask('worker', ['history'=>[...($this->task()->data['history'] ?? []),
            ['type'=>'manager_task_routed', 'toEmployeeId'=>'other']]])->assertForbidden();
    }

    public function test_manager_routing_reassigns_running_work_once_and_preserves_time_and_review(): void
    {
        $this->routeToDesign();
        $this->assignTo('worker');
        $this->patchTask('worker', ['employeeState' => 'working'])->assertOk();
        $this->travel(2)->minutes();
        $this->asUser('lead')->getJson('/api/tasks/'.rawurlencode(self::ID))->assertOk()
            ->assertJsonPath('data.managerRoutingAvailable', true);
        $options = $this->managerOptions('lead')->assertOk()->assertJsonPath('data.id', self::ID)
            ->assertJsonPath('data.version', $this->task()->version)
            ->assertJsonFragment(['id' => 'other', 'name' => 'other', 'activeCount' => 0])->json('data');
        $this->assertNotContains('worker', array_column($options['employees'], 'id'));
        $this->assertNotContains('editor', array_column($options['employees'], 'id'));

        $input = ['version' => $options['version'], 'requestId' => (string) Str::uuid(), 'employeeId' => 'other'];
        $this->managerRoute('lead', $input)->assertOk()->assertJsonPath('data.id', self::ID)
            ->assertJsonPath('data.task.assigneeId', 'other')->assertJsonPath('data.task.employeeState', 'new');
        $this->managerRoute('lead', $input)->assertOk();
        $task = $this->task();
        $this->assertSame($options['version'] + 1, $task->version);
        $this->assertSame('other', $task->employee_id);
        $this->assertSame('التصميم', $task->department);
        $this->assertSame(1, array_count_values(array_column($task->data['history'], 'type'))['manager_task_routed']);
        $this->assertSame(['worker', 'other'], $task->data['executionRoster']['التصميم']);
        $clock = $task->data['workTiming'];
        $this->assertEmpty($clock['activeStartedAt']);
        $this->assertSame(['worker'], array_column($clock['sessions'], 'workerId'));
        $this->assertSame('reassigned', $clock['sessions'][0]['reason']);
        $this->assertGreaterThanOrEqual(119000, $clock['totalMs']);

        $this->act('worker', 'request_review')->assertNotFound();
        $this->patchTask('other', ['employeeState' => 'received'])->assertOk()
            ->assertJsonPath('data.followUp.requiresReview', true);
        $this->patchTask('other', ['employeeState' => 'submitted'])->assertConflict();
        $this->act('other', 'request_review')->assertOk();
        $this->assertSame('requester', $this->task()->employee_id);
        $this->act('requester', 'request_changes', ['note' => 'عدّل القياس'])->assertOk();
        $this->assertSame('other', $this->task()->employee_id);
        $this->assertSame($clock['totalMs'], $this->task()->data['workTiming']['totalMs']);
    }

    public function test_manager_routing_transfers_paused_work_to_the_receiving_managers_queue_for_distribution(): void
    {
        $this->routeToDesign();
        $this->assignTo('worker');
        $this->patchTask('worker', ['employeeState' => 'working'])->assertOk();
        $this->travel(1)->minute();
        $this->patchTask('worker', ['employeeState' => 'paused'])->assertOk();
        $duration = $this->task()->data['workTiming']['totalMs'];
        $this->managerOptions('lead')->assertOk()
            ->assertJsonFragment(['name' => 'المونتاج', 'manager' => 'editing', 'approval' => false]);
        $this->managerRoute('lead', ['department' => 'المونتاج'])->assertOk()
            ->assertJsonPath('data.id', self::ID)->assertJsonPath('data.task', null);
        $task = $this->task();
        $this->assertSame('المونتاج', $task->department);
        $this->assertNull($task->employee_id);
        $this->assertEmpty($task->data['assigneeId']);
        $this->assertEmpty($task->data['assignee']);
        $this->assertSame('manager', $task->data['assignmentMode']);
        $this->assertSame('new', $task->data['employeeState']);
        $this->managerRoute('lead', ['employeeId' => 'editor'])->assertForbidden();
        $this->patchTask('editing', ['assigneeId' => 'editor', 'assignmentMode' => 'manager_assigned'])->assertOk();
        $this->patchTask('editor', ['employeeState' => 'received'])->assertOk()
            ->assertJsonPath('data.followUp.requiresReview', true)
            ->assertJsonPath('data.followUp.senderId', 'requester');
        $this->act('editor', 'request_review')->assertOk();
        $this->assertSame('requester', $this->task()->employee_id);
        $this->assertSame('delivered', $this->task()->data['followUp']['stage']);
        $this->assertSame($duration, $this->task()->data['workTiming']['totalMs']);
    }

    public function test_manager_routing_revalidates_permission_version_and_destination_without_partial_writes(): void
    {
        $this->routeToDesign();
        $this->assignTo('worker');
        $version = $this->managerOptions('lead')->assertOk()->json('data.version');
        $this->patchTask('worker', ['employeeState' => 'working'])->assertOk();
        $before = $this->task()->getRawOriginal();
        $target = ['employeeId' => 'other'];
        $this->managerOptions('worker')->assertForbidden();
        $this->managerRoute('worker', $target)->assertForbidden();
        $this->managerRoute('lead', ['version' => $version] + $target)->assertConflict();
        foreach ([['employeeId' => 'worker'], ['employeeId' => 'editor'], ['department' => 'التصميم'],
            ['department' => 'التصوير'], ['department' => 'المونتاج', 'employeeId' => 'editor']] as $invalid) {
            $this->managerRoute('lead', $invalid)->assertUnprocessable();
        }
        User::whereKey('u-other')->update(['active' => false]);
        $this->managerRoute('lead', $target)->assertUnprocessable();
        $this->assertSame($before, $this->task()->getRawOriginal());
    }

    public function test_manager_routing_reassigns_corrections_without_bypassing_the_requester(): void
    {
        $this->routeToDesign();
        $this->assignTo('worker');
        $this->act('worker', 'request_review')->assertOk();
        $this->act('requester', 'request_changes', ['note' => 'غيّر الخط'])->assertOk();
        $this->managerRoute('lead', ['employeeId' => 'other'])->assertOk();
        $this->assertSame('other', $this->task()->employee_id);
        $this->patchTask('other', ['employeeState' => 'received'])->assertOk()
            ->assertJsonPath('data.followUp.stage', 'changes')
            ->assertJsonPath('data.followUp.workerId', 'other')
            ->assertJsonPath('data.followUp.note', 'غيّر الخط')
            ->assertJsonPath('data.followUp.requiresReview', true);
        $this->act('other', 'request_review')->assertOk();
        $this->assertSame('requester', $this->task()->employee_id);
        $this->assertSame('delivered', $this->task()->data['followUp']['stage']);
        $before = $this->task()->getRawOriginal();
        $this->managerRoute('lead', ['employeeId' => 'worker'])->assertForbidden();
        $this->managerRoute('lead', ['department' => 'المونتاج'])->assertForbidden();
        $this->assertSame($before, $this->task()->getRawOriginal());
    }

    public function test_manager_routing_keeps_the_requester_through_queues_and_the_existing_assignment_dialog(): void
    {
        Setting::findOrFail('department-managers')->update(['value' => [
            'التصميم'=>'lead', 'المونتاج'=>'editing', 'التسويق'=>'sales', 'النشر'=>'photo',
        ]]);
        $this->routeToDesign();
        $this->managerOptions('lead')->assertOk()->assertJsonMissing(['name'=>'النشر', 'approval'=>true]);
        $this->managerRoute('lead', ['department'=>'النشر'])->assertUnprocessable();
        $this->managerRoute('lead', ['department'=>'المونتاج'])->assertOk();
        $this->managerRoute('editing', ['department'=>'النشر'])->assertUnprocessable();
        $this->asUser('editing')->postJson('/api/r34/tasks/'.rawurlencode(self::ID).'/handoff', [
            'version'=>$this->task()->version, 'requestId'=>(string) Str::uuid(),
            'department'=>'المونتاج', 'employeeId'=>'editor',
        ])->assertOk();
        $this->patchTask('editor', ['employeeState'=>'received'])->assertOk()
            ->assertJsonPath('data.followUp.requiresReview', true)
            ->assertJsonPath('data.followUp.senderId', 'requester');
        $this->act('editor', 'request_review')->assertOk();
        $this->assertSame('requester', $this->task()->employee_id);
    }

    public function test_manager_routing_retains_current_marketer_as_the_publication_contact(): void
    {
        Setting::findOrFail('department-managers')->update(['value'=>['التسويق'=>'editing', 'النشر'=>'photo']]);
        $this->managerRoute('editing', ['department'=>'النشر'])->assertOk();
        $this->assertSame('النشر', $this->task()->department);
        $this->assertNull($this->task()->employee_id);
        $this->assertSame('requester', $this->task()->data['followUp']['senderId']);
    }

    public function test_manager_routing_to_publishing_queues_directly_and_keeps_the_marketing_contact(): void
    {
        Setting::findOrFail('department-managers')->update(['value' => [
            'التصميم' => 'lead', 'التسويق' => 'editing', 'النشر' => 'photo',
        ]]);
        $url = '/api/r34/tasks/'.rawurlencode(self::ID);
        $this->asUser('requester')->postJson($url.'/handoff', [
            'version' => $this->task()->version, 'requestId' => (string) Str::uuid(),
            'department' => 'التصميم', 'employeeId' => 'worker',
        ])->assertOk();
        $this->managerOptions('lead')->assertOk()->assertJsonFragment(['name'=>'النشر', 'manager'=>'photo', 'approval'=>false]);
        $this->managerRoute('lead', ['department'=>'النشر'])->assertOk();
        $queue = $this->task();
        $this->assertSame('النشر', $queue->department);
        $this->assertNull($queue->employee_id);
        $this->assertSame('requester', $queue->data['followUp']['senderId']);
        $this->assertTrue($queue->data['followUp']['publishingDirect']);
        $this->assertArrayNotHasKey('publishingApproved', $queue->data['followUp']);
    }

    public function test_manager_routing_follows_the_effective_manager_even_if_options_were_loaded_before_delegation(): void
    {
        $this->routeToDesign();
        $this->assignTo('worker');
        $version = $this->managerOptions('lead')->assertOk()->json('data.version');
        Setting::create(['id' => '_work_delegations', 'version' => 1,
            'value' => ['enabled' => ['التصميم' => true]]]);
        $this->asUser('lead')->postJson('/api/work-delegations', [
            'department' => 'التصميم', 'action' => 'start', 'reason' => 'meeting', 'hours' => 2,
            'delegateId' => 'other', 'requestId' => (string) Str::uuid(),
        ])->assertOk();
        $input = ['version' => $version, 'department' => 'المونتاج'];
        $this->managerRoute('lead', $input)->assertForbidden();
        $this->managerOptions('other')->assertOk()->assertJsonPath('data.version', $version);
        $this->managerRoute('other', $input)->assertOk();
        $this->assertSame('المونتاج', $this->task()->department);
        $this->assertNull($this->task()->employee_id);
    }

    private function destinationsForRequester(): array
    {
        return $this->asUser('requester')->getJson('/api/tasks/'.rawurlencode(self::ID))
            ->assertOk()->json('data.followUpEmployees') ?? [];
    }

    public function test_requester_can_route_delivered_work_to_another_department_immediately(): void
    {
        $this->routeToDesign();
        $this->assignTo('worker');
        $this->act('worker', 'request_review')->assertOk()->assertJsonPath('data.stage', 'delivered');
        $this->asUser('requester')->getJson('/api/tasks/'.rawurlencode(self::ID))->assertOk()
            ->assertJsonPath('data.followUpActions', ['request_changes', 'reroute']);
        $this->act('requester', 'reroute', ['department' => 'النشر'])->assertUnprocessable();
        $this->act('requester', 'reroute', ['department' => 'المونتاج', 'note' => 'مطلوب مقطع جديد'])->assertOk();
        $this->patchTask('editing', ['assigneeId' => 'editor', 'assignmentMode' => 'manager_assigned'])->assertOk();
        $this->patchTask('editor', ['employeeState' => 'received'])->assertOk();
        $this->act('editor', 'request_review')->assertOk()->assertJsonPath('data.stage', 'delivered');
        $task = $this->task();
        $this->assertSame('requester', $task->employee_id);
        $this->assertSame('editor', $task->data['followUp']['workerId']);
        $this->assertSame(['worker','editor'], array_column($task->data['workTiming']['approvedExecutions'], 'employeeId'));
        $this->assertSame('المونتاج', $task->data['workTiming']['approvedExecutions'][1]['department']);
        $this->act('requester', 'request_changes', ['note' => 'اختصر المقطع'])->assertOk();
        $this->assertSame('editor', $this->task()->employee_id);
    }

    public function test_worker_can_request_information_then_resume_after_other_departments_deliver(): void
    {
        $managers = Setting::findOrFail('department-managers');
        $managers->update(['value' => $managers->value + ['التصوير' => 'photo']]);
        $this->routeToDesign();
        $this->assignTo('worker');
        $this->patchTask('worker', ['employeeState' => 'working'])->assertOk();
        $this->travel(2)->minutes();
        $note = 'أحتاج الصور والفيديو';
        $input = ['note' => $note, 'requestId' => (string) Str::uuid(), 'version' => $this->task()->version];
        $this->act('worker', 'request_info', $input)->assertOk()->assertJsonPath('data.stage', 'returned');
        $this->act('worker', 'request_info', $input)->assertOk();
        $task = $this->task();
        $this->assertSame('requester', $task->employee_id);
        $this->assertSame('التسويق', $task->department);
        $this->assertSame('u-sales', $task->data['creatorId']);
        $this->assertTrue($task->data['followUp']['returnedForInfo']);
        $this->assertSame([$note], array_column($task->data['workChat'], 'text'));
        $this->assertEmpty($task->data['workTiming']['activeStartedAt']);
        $duration = $task->data['workTiming']['totalMs'];
        $this->assertEqualsWithDelta(120000, $duration, 3000);
        $this->assertSame([['id' => 'worker', 'name' => 'worker', 'department' => 'التصميم']], $this->destinationsForRequester());
        $this->travel(10)->minutes();
        $this->asUser('requester')->getJson('/api/tasks/'.rawurlencode(self::ID))->assertOk()
            ->assertJsonPath('data.followUp.requiresReview', true)->assertJsonPath('data.followUpActions', ['reroute']);
        $this->patchTask('requester', ['employeeState' => 'submitted'])->assertConflict();
        $this->patchTask('requester', ['status' => 'completed'])->assertConflict();
        $this->patchTask('requester', ['department' => 'المونتاج', 'assigneeId' => 'editor'])->assertUnprocessable();
        $this->patchTask('requester', ['department' => 'المونتاج', 'assigneeId' => '', 'assignee' => '',
            'employeeState' => 'new', 'assignmentMode' => 'manager'])->assertConflict();
        $this->act('requester', 'reroute', ['department' => 'النشر'])->assertUnprocessable();
        $this->act('requester', 'reroute', ['department' => 'التصوير', 'employeeId' => 'camera'])->assertUnprocessable();
        $target = ['department' => 'التصميم', 'employeeId' => 'worker'];
        foreach ([['التصوير', 'photo', 'camera'], ['المونتاج', 'editing', 'editor']] as [$department, $manager, $worker]) {
            $this->act('requester', 'reroute', ['department' => $department])->assertOk();
            $this->assertNull($this->task()->employee_id);
            $this->act($manager, 'reroute', $target)->assertUnprocessable();
            $this->patchTask($manager, ['assigneeId' => $worker, 'assignmentMode' => 'manager_assigned'])->assertOk();
            $this->patchTask($worker, ['employeeState' => 'received'])->assertOk();
            $this->act($worker, 'request_review')->assertOk();
            $this->act('requester', 'approve_review')->assertForbidden();
            $this->assertSame('requester', $this->task()->employee_id);
        }
        $this->assertEqualsCanonicalizing(['worker', 'editor', 'camera'], array_column($this->destinationsForRequester(), 'id'));
        $this->act('requester', 'reroute', $target + ['note' => 'الصور والفيديو جاهزين'])->assertOk();
        $task = $this->task();
        $this->assertSame('worker', $task->employee_id);
        $this->assertSame('التصميم', $task->department);
        $this->assertTrue($task->data['followUp']['repeat']);
        $this->assertSame($duration, $task->data['workTiming']['totalMs']);
        $this->assertSame([$note, 'الصور والفيديو جاهزين'], array_column($task->data['workChat'], 'text'));
        $this->assertEqualsCanonicalizing(['editor', 'camera'], array_column($task->data['workTiming']['approvedExecutions'], 'employeeId'));
        $this->patchTask('worker', ['employeeState' => 'working'])->assertOk()->assertJsonPath('data.followUp.requiresReview', true);
        $this->patchTask('worker', ['employeeState' => 'submitted'])->assertConflict();
        $this->act('worker', 'request_review')->assertOk();
        $this->assertSame('requester', $this->task()->employee_id);
        $this->assertSame('delivered', $this->task()->data['followUp']['stage']);
        $this->assertCount(1, Task::where('id', self::ID)->get());
        $this->assertCount(3, $this->destinationsForRequester());
    }

    public function test_information_request_and_direct_transfer_revalidate_sender_recipient_and_task(): void
    {
        $this->routeToDesign();
        $this->act('lead', 'request_info', ['note' => 'طلب'])->assertForbidden();
        $this->patchTask('lead', ['assigneeId' => 'worker', 'assignmentMode' => 'manager_assigned',
            'executionRoster' => ['التصميم' => ['other']],
            'followUpEmployees' => [['id' => 'other', 'name' => 'other', 'department' => 'التصميم']],
        ])->assertOk()->assertJsonMissingPath('data.executionRoster')->assertJsonMissingPath('data.followUpEmployees');
        $this->act('worker', 'request_info')->assertUnprocessable();
        $this->act('worker', 'request_info', ['note' => " \u{200b} "])->assertUnprocessable();
        $this->act('worker', 'request_info', ['note' => 'قياس', 'version' => 1])->assertConflict();
        $this->act('other', 'request_info', ['note' => 'قياس'])->assertNotFound();
        User::whereKey('u-requester')->update(['active' => false]);
        $this->act('worker', 'request_info', ['note' => 'قياس'])->assertConflict();
        $this->assertSame('worker', $this->task()->employee_id);
        User::whereKey('u-requester')->update(['active' => true]);
        $this->act('worker', 'request_info', ['note' => 'قياس'])->assertOk();
        $this->assertSame('requester', $this->task()->employee_id);
        $this->assertSame(['worker'], array_column($this->destinationsForRequester(), 'id'));
        $before = $this->task()->getRawOriginal();
        $target = ['department' => 'التصميم', 'employeeId' => 'worker'];
        $this->act('requester', 'reroute', ['version' => 1] + $target)->assertConflict();
        foreach ([['department' => 'المونتاج'], ['employeeId' => 'lead'], ['employeeId' => 'other'],
            ['employeeId' => ['worker']], ['employeeId' => 'worker', 'employeeIds' => ['other']]] as $invalid) {
            $this->act('requester', 'reroute', $invalid + $target)->assertUnprocessable();
        }
        User::whereKey('u-worker')->update(['active' => false]);
        $this->assertEmpty($this->destinationsForRequester());
        $this->act('requester', 'reroute', $target)->assertUnprocessable();
        User::whereKey('u-worker')->update(['active' => true]);
        $person = Employee::findOrFail('worker');
        $person->update(['department' => 'المونتاج', 'data' => ['department' => 'المونتاج'] + $person->data]);
        $this->assertEmpty($this->destinationsForRequester());
        $this->act('requester', 'reroute', $target)->assertUnprocessable();
        $this->act('requester', 'reroute', ['department' => 'المونتاج'] + $target)->assertUnprocessable();
        $this->assertSame($before, $this->task()->getRawOriginal());
        $this->act('requester', 'reroute', ['department' => 'التصميم'])->assertOk();
        $this->assertNull($this->task()->employee_id);
    }

    public function test_older_work_can_resume_from_the_managers_audited_assignment_only(): void
    {
        $this->routeToDesign();
        $this->assignTo('worker');
        $this->act('worker', 'request_info', ['note' => 'أحتاج القياس'])->assertOk();
        $task = $this->task();
        $data = $task->data;
        unset($data['executionRoster']);
        $task->update(['data' => $data]);
        $event = AuditEvent::where(['resource' => 'tasks', 'record_id' => self::ID,
            'after_data->assignmentMode' => 'manager_assigned', 'after_data->employeeState' => 'new'])->sole();
        $target = ['employeeId' => 'worker', 'department' => 'التصميم'];
        $event->update(['actor_id' => 'u-other']);
        $this->assertSame([], $this->destinationsForRequester());
        $this->act('requester', 'reroute', $target)->assertUnprocessable();
        $event->update(['actor_id' => 'u-lead']);
        $this->assertSame(['worker'], array_column($this->destinationsForRequester(), 'id'));
        $this->act('requester', 'reroute', $target)->assertOk();
        $this->assertSame('worker', $this->task()->employee_id);
    }

    public function test_request_for_information_after_forwarding_and_revision_goes_to_the_requester(): void
    {
        $this->routeToDesign();
        $this->act('lead', 'reroute', ['department' => 'المونتاج'])->assertOk();
        $this->act('editing', 'return_sender')->assertOk();
        $this->assertSame('lead', $this->task()->employee_id);
        $this->act('lead', 'reroute', ['department' => 'المونتاج'])->assertOk();
        $this->patchTask('editing', ['assigneeId' => 'editor', 'assignmentMode' => 'manager_assigned'])->assertOk();
        $this->patchTask('editor', ['employeeState' => 'received'])->assertOk();
        $this->act('editor', 'request_review')->assertOk();
        $this->act('requester', 'request_changes', ['note' => 'غيّر القياس'])->assertOk();
        $this->act('editor', 'request_info', ['note' => 'حدّد القياس المطلوب'])->assertOk();
        $this->assertSame('requester', $this->task()->employee_id);
        $this->assertSame(['editor'], array_column($this->destinationsForRequester(), 'id'));
        $this->act('requester', 'reroute', ['department' => 'المونتاج', 'employeeId' => 'editor'])->assertOk();
        $this->assertSame('editor', $this->task()->employee_id);
    }

    public function test_return_before_distribution_goes_to_actual_sender_then_a_new_department_without_assign_permission(): void
    {
        $this->routeToDesign();
        $this->asUser('lead')->getJson('/api/tasks/'.rawurlencode(self::ID))->assertOk()
            ->assertJsonPath('data.followUpActions', ['return_sender', 'reroute']);
        $this->act('other', 'return_sender')->assertNotFound();
        $this->asUser('lead')->postJson('/api/r34/chat/send', ['taskId' => self::ID, 'text' => 'Needs editing',
            'requestId' => (string) Str::uuid()])->assertOk();
        $this->act('lead', 'return_sender')->assertOk()->assertJsonPath('data.stage', 'returned');
        $task = $this->task();
        $this->assertSame('requester', $task->employee_id);
        $this->assertSame('Needs editing', $task->data['followUp']['note']);
        $this->assertCount(1, $task->data['workChat']);
        User::findOrFail('u-requester')->update(['data' => ['moduleOverrides' => ['marketing' => [
            'view' => true, 'list' => true, 'details' => true, 'status' => true, 'assign' => false, 'edit' => false,
        ]]]]);
        $this->act('requester', 'reroute', ['department' => 'unknown'])->assertUnprocessable();
        $this->act('requester', 'reroute', ['department' => 'المونتاج'])->assertOk();
        $task = $this->task();
        $this->assertSame('المونتاج', $task->department);
        $this->assertNull($task->employee_id);
        $this->assertSame('requester', $task->data['followUp']['senderId']);
        $this->assertSame('u-sales', $task->data['creatorId']);
        $this->act('editing', 'return_sender')->assertOk();
        $this->assertSame('requester', $this->task()->employee_id);
    }

    public function test_delivery_credits_worker_once_without_any_requester_or_manager_action(): void
    {
        $this->routeToDesign();
        $this->assignTo('worker');
        $this->patchTask('worker', ['employeeState' => 'working'])->assertOk();
        $this->travel(2)->minutes();
        $input = ['requestId' => (string) Str::uuid(), 'version' => $this->task()->version, 'note' => 'Preview'];
        $this->act('worker', 'request_review', $input)->assertOk()->assertJsonPath('data.stage', 'delivered');
        $this->act('worker', 'request_review', $input)->assertOk();
        $this->assertSame('requester', $this->task()->employee_id);
        $this->asUser('worker')->getJson('/api/task-views/completed')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/task-views/mine?withWaiting=1')->assertOk()->assertJsonCount(0, 'data.followUpWaiting');
        $this->assertCount(1, $this->task()->data['workChat']);
        $duration = $this->task()->data['workTiming']['totalMs'];
        $this->assertGreaterThanOrEqual(119000, $duration);
        $this->assertEmpty($this->task()->data['workTiming']['activeStartedAt']);
        $this->patchTask('requester', ['employeeState' => 'received'])->assertOk();
        $this->act('requester', 'request_changes', ['version' => 1])->assertConflict();
        $this->act('requester', 'request_changes', ['note' => 'Change title'])->assertOk();
        $this->assertSame('worker', $this->task()->employee_id);
        $this->assertSame('Change title', $this->task()->data['followUp']['note']);
        $this->patchTask('worker', ['employeeState' => 'received'])->assertOk();
        $this->act('worker', 'request_review')->assertOk();
        $this->asUser('requester')->getJson('/api/r19/notifications')->assertOk()->assertJsonFragment(['taskId' => self::ID]);
        $this->act('requester', 'approve_review')->assertForbidden();
        $this->act('lead', 'deliver')->assertNotFound();
        $this->asUser('lead')->getJson('/api/r19/notifications')->assertOk()->assertJsonMissing(['taskId' => self::ID]);
        $task = $this->task();
        $this->assertSame('requester', $task->employee_id);
        $this->assertSame('delivered', $task->data['followUp']['stage']);
        $this->assertSame($duration, $task->data['workTiming']['totalMs']);
        $this->assertCount(3, $task->data['history']);
        $this->assertSame('request_review', $task->data['history'][2]['command']);
        $this->assertCount(2, $task->data['workChat']);
        $this->assertSame('u-sales', $task->data['creatorId']);
        $this->assertSame(1, Task::where('id', self::ID)->count());
        $this->asUser('worker')->getJson('/api/task-views/completed')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.employeeName', 'worker')
            ->assertJsonPath('data.0.department', 'التصميم')->assertJsonPath('data.0.reviewStatus', 'approved')
            ->assertJsonMissingPath('data.0.workChat')->assertJsonMissingPath('data.0.followUp');
        $this->asUser('other')->getJson('/api/task-views/completed')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_delivery_works_without_an_available_production_manager(): void
    {
        $this->routeToDesign();
        $this->assignTo('worker');
        User::whereKey('u-lead')->update(['active' => false]);
        $this->act('worker', 'request_review')->assertOk()->assertJsonPath('data.stage', 'delivered');
        $task = $this->task();
        $this->assertSame('requester', $task->employee_id);
        $this->assertSame(['worker'], array_column($task->data['workTiming']['approvedExecutions'], 'employeeId'));
    }

    public function test_requester_can_time_follow_up_without_replacing_the_designer(): void
    {
        $this->travelTo(now()->setTime(10, 0));
        $this->routeToDesign();
        $this->assignTo('worker');
        $this->patchTask('worker', ['employeeState' => 'working'])->assertOk();
        $this->travel(2)->minutes();
        $this->act('worker', 'request_review')->assertOk();
        $before = $this->task()->data;
        $this->travel(8)->minutes(); // Waiting for the requester is not work.
        $this->patchTask('other', ['employeeState' => 'working'])->assertForbidden();
        $this->patchTask('requester', ['employeeState' => 'working'])->assertOk()
            ->assertJsonPath('data.workTiming.activeWorkerId', 'requester')
            ->assertJsonPath('data.followUp.stage', 'delivered')
            ->assertJsonPath('data.followUpActions', ['request_changes', 'reroute']);
        $this->travel(1)->minute();
        $this->patchTask('requester', ['employeeState' => 'paused'])->assertOk();
        $this->travel(4)->minutes();
        $this->patchTask('requester', ['employeeState' => 'working'])->assertOk();
        $this->travel(3)->minutes();
        $this->assertSame($before['followUp'], $this->task()->data['followUp']);
        $this->assertSame($before['history'], $this->task()->data['history']);
        $this->patchTask('requester', ['employeeState' => 'paused'])->assertOk();
        $timing = $this->task()->data['workTiming'];
        $this->assertSame(0, $timing['activeStartedAt']);
        $this->assertSame(['worker','requester','requester'], array_column($timing['sessions'], 'workerId'));
        $this->assertSame([120000,60000,180000], array_column($timing['sessions'], 'durationMs'));
        $this->assertSame(360000, $timing['totalMs']);
        $this->assertSame('delivered', $this->task()->data['followUp']['stage']);
        $this->assertSame(['worker'], array_column($this->task()->data['workTiming']['approvedExecutions'], 'employeeId'));
        $this->assertSame($timing['sessions'], $this->task()->data['workTiming']['sessions']);
    }

    public function test_distributed_execution_requires_review_even_on_generic_writes_and_reassignment(): void
    {
        $this->routeToDesign();
        $this->assignTo('worker');
        $this->patchTask('worker', ['employeeState' => 'working'])->assertOk()
            ->assertJsonPath('data.followUp.requiresReview', true);
        $this->patchTask('worker', ['employeeState' => 'submitted',
            'followUp' => ['requiresReview' => false, 'viaDistribution' => false]])->assertConflict();
        $this->patchTask('worker', ['employeeState' => 'paused'])->assertOk();
        $this->patchTask('worker', ['employeeState' => 'submitted'])->assertConflict();
        $this->patchTask('lead', ['status' => 'completed'])->assertConflict();
        $this->patchTask('lead', ['department' => 'المونتاج', 'assigneeId' => '', 'assignee' => '',
            'assignmentMode' => 'manager', 'employeeState' => 'new'])->assertConflict();
        $this->patchTask('lead', ['assigneeId' => 'other', 'employeeState' => 'new'])->assertOk();
        $this->patchTask('other', ['employeeState' => 'working'])->assertOk()->assertJsonPath('data.followUp.requiresReview', true);
        $this->patchTask('other', ['employeeState' => 'submitted'])->assertConflict();
        $this->act('other', 'request_review')->assertOk();
        $this->assertSame('requester', $this->task()->employee_id);
        $this->assertSame('other', $this->task()->data['followUp']['workerId']);
    }

    private function pendingLegacyDelivery(): void
    {
        $this->routeToDesign();
        $this->assignTo('worker');
        $this->act('worker', 'request_review')->assertOk();
        $task = $this->task();
        $data = array_replace($task->data, ['department' => 'التصميم', 'assigneeId' => 'lead', 'assignee' => 'lead']);
        $data['followUp']['stage'] = 'final';
        unset($data['workTiming']['approvedExecutions']);
        $task->update(['data' => $data, 'department' => 'التصميم', 'employee_id' => 'lead']);
    }

    public function test_legacy_pending_final_delivery_remains_actionable(): void
    {
        $this->pendingLegacyDelivery();
        $this->patchTask('lead', ['employeeState' => 'working'])->assertConflict();
        $this->patchTask('lead', ['assigneeId' => 'other'])->assertConflict();
        $this->asUser('lead')->getJson('/api/tasks/'.rawurlencode(self::ID))->assertOk()
            ->assertJsonPath('data.followUpActions', ['deliver', 'request_changes']);
        $this->act('lead', 'deliver')->assertOk()->assertJsonPath('data.stage', 'delivered');
        $this->assertSame('requester', $this->task()->employee_id);
        $this->assertSame(['worker'], array_column($this->task()->data['workTiming']['approvedExecutions'], 'employeeId'));
    }

    public function test_legacy_final_revision_returns_for_requester_delivery_only(): void
    {
        $this->pendingLegacyDelivery();
        $this->act('lead', 'request_changes', ['note' => 'عدّل القياس', 'employeeId' => 'other'])->assertOk();
        $this->assertSame('worker', $this->task()->employee_id);
        $this->assertSame('عدّل القياس', $this->task()->data['followUp']['note']);
        $this->assertEmpty($this->task()->data['workTiming']['approvedExecutions'] ?? []);
        $this->patchTask('worker', ['employeeState' => 'working'])->assertOk()
            ->assertJsonPath('data.followUp.requiresReview', true)->assertJsonPath('data.followUpActions', ['request_review', 'request_info']);
        $this->patchTask('worker', ['employeeState' => 'submitted'])->assertConflict();
        $this->act('worker', 'request_review')->assertOk();
        $this->assertSame('requester', $this->task()->employee_id);
        $this->act('lead', 'deliver')->assertNotFound();
        $this->assertSame('requester', $this->task()->employee_id);
        $this->assertCount(1, $this->task()->data['workTiming']['approvedExecutions']);
    }

    public function test_legacy_submitted_requests_can_reach_the_requester_but_cannot_be_approved_directly(): void
    {
        $this->routeToDesign();
        $this->assignTo('worker');
        $data = $this->task()->data;
        unset($data['followUp']['viaDistribution']);
        $data['employeeState'] = 'submitted';
        $this->task()->update(['data' => $data]);
        $this->asUser('worker')->getJson('/api/tasks/'.rawurlencode(self::ID))->assertOk()
            ->assertJsonPath('data.followUp.requiresReview', true)->assertJsonPath('data.followUpActions', ['request_review']);
        $this->patchTask('lead', ['employeeState' => 'finished'])->assertConflict();
        $this->act('worker', 'request_review')->assertOk();
        $this->assertSame('requester', $this->task()->employee_id);
    }

    public function test_self_assigned_manager_cannot_auto_finish_or_return_a_revision_to_self(): void
    {
        $this->routeToDesign();
        $this->assignTo('lead');
        $this->patchTask('lead', ['employeeState' => 'working'])->assertOk();
        $this->patchTask('lead', ['employeeState' => 'submitted'])->assertConflict();
        $this->act('lead', 'request_review')->assertOk();
        $this->assertSame('requester', $this->task()->employee_id);
        $this->act('lead', 'request_changes')->assertNotFound();
        $this->act('lead', 'deliver')->assertNotFound();
        $this->assertSame(['lead'], array_column($this->task()->data['workTiming']['approvedExecutions'], 'employeeId'));
    }

    public function test_transfer_to_a_named_manager_is_a_request_but_direct_creation_remains_optional(): void
    {
        $this->patchTask('requester', ['department' => 'التصميم', 'assigneeId' => 'lead',
            'employeeState' => 'new', 'assignmentMode' => 'direct'])->assertOk();
        $this->assertNull($this->task()->employee_id);
        $this->assignTo('worker');
        $this->patchTask('worker', ['employeeState' => 'working'])->assertOk()->assertJsonPath('data.followUp.requiresReview', true);
        $this->postJson('/api/transactions', ['operations' => [[
            'resource' => 'tasks', 'id' => self::ID, 'action' => 'update',
            'version' => $this->task()->version, 'data' => ['employeeState' => 'submitted'],
        ]]], ['Idempotency-Key' => 'request-review-before-completion'])->assertConflict();
        $this->act('worker', 'request_review')->assertOk();

        $user = User::findOrFail('u-requester');
        $data = $user->data;
        $data['globalOverrides']['createGeneralTasks'] = true;
        $data['moduleOverrides']['sales'] = ['view' => true, 'list' => true];
        $user->update(['data' => $data]);
        $this->asUser('requester')->postJson('/api/tasks', [
            'id' => 'created', 'title' => 'Direct', 'department' => 'التصميم', 'customerId' => 'fixture-customer',
            'status' => 'in_progress', 'employeeState' => 'new', 'assigneeId' => 'lead', 'assignmentMode' => 'direct',
        ])->assertCreated();
        $this->asUser('lead')->patchJson('/api/tasks/created', ['_version' => 1,
            'assigneeId' => 'worker', 'assignmentMode' => 'manager_assigned'])->assertOk();
        $this->asUser('worker')->patchJson('/api/tasks/created', ['_version' => 2, 'employeeState' => 'working'])
            ->assertOk()->assertJsonMissingPath('data.followUp.requiresReview');
        $this->patchJson('/api/tasks/created', ['_version' => 3, 'employeeState' => 'submitted'])->assertOk();
    }

    public function test_multiple_revision_rounds_reuse_the_same_task_and_worker(): void
    {
        $this->routeToDesign();
        $this->assignTo('worker');
        $notes = [];
        $this->act('worker', 'request_review')->assertOk();
        foreach (range(1, 3) as $round) {
            $pending = $this->task();
            $this->assertSame('requester', $pending->employee_id);
            $this->assertSame('delivered', $pending->data['followUp']['stage']);
            $this->travel(10)->minutes(); // Reviewer wait must not count as design work.
            $notes[] = $change = "تعديل رقم $round";
            $this->act('requester', 'request_changes', ['note' => $change])->assertOk();
            $this->assertSame('worker', $this->task()->employee_id);
            $this->assertSame('changes', $this->task()->data['followUp']['stage']);
            $this->assertSame($change, $this->task()->data['followUp']['note']);
            $this->patchTask('worker', ['employeeState' => 'received'])->assertOk();
            $this->patchTask('worker', ['employeeState' => 'working'])->assertOk();
            $this->travel(1)->minute();
            $notes[] = $reply = "نسخة معدلة رقم $round";
            $this->act('worker', 'request_review', ['note' => $reply])->assertOk();
            $task = $this->task();
            $this->assertSame('requester', $task->employee_id);
            $this->assertSame($notes, array_column($task->data['workChat'], 'text'));
            $this->assertEqualsWithDelta(60000 * $round, $task->data['workTiming']['totalMs'], 3000);
            $this->assertEmpty($task->data['workTiming']['activeStartedAt']);
        }
        $this->assertSame('requester', $this->task()->employee_id);
        $this->assertSame($notes, array_column($this->task()->data['workChat'], 'text'));
        $this->assertCount(7, $this->task()->data['history']);
        $this->assertSame(1, Task::where('id', self::ID)->count());
    }

    public function test_generic_writes_cannot_replace_sender_or_choose_another_recipient(): void
    {
        $this->routeToDesign();
        $this->patchTask('lead', ['followUp' => ['senderId' => 'sales'], 'followUpActions' => ['deliver']])->assertOk();
        $this->assignTo('lead');
        $this->act('lead', 'request_review', ['employeeId' => 'sales'])->assertOk();
        $this->assertSame('requester', $this->task()->employee_id);
        $this->act('requester', 'request_changes', ['note' => 'تعديل العنوان'])->assertOk();
        $this->assertSame('lead', $this->task()->employee_id);
        $this->asUser('lead')->getJson('/api/tasks/'.rawurlencode(self::ID))->assertOk()
            ->assertJsonMissingPath('data.pendingManagerDistribution');
    }

    public function test_direct_cross_department_creation_records_only_authenticated_employee_including_a_manager(): void
    {
        foreach (['requester', 'editing'] as $id) {
            $user = User::findOrFail('u-'.$id);
            $data = $user->data;
            $data['globalOverrides']['createGeneralTasks'] = true;
            $data['moduleOverrides']['sales'] = ['view' => true, 'list' => true];
            $user->update(['data' => $data]);
            $taskId = 'direct-'.$id;
            $this->asUser($id)->postJson('/api/tasks', [
                'id' => $taskId, 'title' => 'Cross department', 'department' => 'التصميم',
                'customerId' => 'fixture-customer', 'status' => 'in_progress', 'employeeState' => 'new',
                'assigneeId' => 'lead', 'assignmentMode' => 'direct', 'createdBy' => 'sales',
                'followUp' => ['senderId' => 'sales'],
            ])->assertCreated();
            $task = Task::findOrFail($taskId);
            $this->assertSame($id, $task->data['followUp']['senderId']);
            $this->assertNull($task->employee_id);
            $this->asUser('lead')->postJson('/api/r34/tasks/'.$taskId.'/follow-up', [
                'command' => 'return_sender', 'version' => $task->version, 'requestId' => (string) Str::uuid(),
            ])->assertOk();
            $this->assertSame($id, $task->fresh()->employee_id);
        }
    }

    public function test_the_distribution_action_expires_on_assignment_and_an_unavailable_sender_cannot_receive_work(): void
    {
        $this->routeToDesign();
        $queuedVersion = $this->task()->version;
        $this->assignTo('worker');
        $this->act('lead', 'return_sender', ['version' => $queuedVersion])->assertConflict();
        $this->act('lead', 'return_sender')->assertForbidden();
        User::findOrFail('u-requester')->update(['active' => false]);
        $this->act('worker', 'request_review')->assertConflict();
        $this->assertSame('worker', $this->task()->employee_id);
        $this->assertSame('received', $this->task()->data['employeeState']);
        $this->patchTask('worker', ['employeeState' => 'working'])->assertOk()
            ->assertJsonPath('data.followUp.requiresReview', true);
        $this->patchTask('worker', ['employeeState' => 'submitted'])->assertConflict();
        User::findOrFail('u-requester')->update(['active' => true]);
        $this->act('worker', 'request_review')->assertOk();
    }

    private function deliverToRequester(): void
    {
        $this->routeToDesign();
        $this->assignTo('worker');
        $this->patchTask('worker', ['employeeState' => 'working'])->assertOk();
        $this->travel(1)->minute();
        $this->act('worker', 'request_review', ['note' => 'التصميم جاهز'])->assertOk();
        $this->assertSame('requester', $this->task()->employee_id);
    }

    public function test_post_delivery_revision_returns_to_the_same_worker_and_is_delivered_directly_again(): void
    {
        $this->deliverToRequester();
        $this->asUser('worker')->getJson('/api/task-views/completed')->assertOk()->assertJsonCount(1, 'data');
        $this->asUser('requester')->getJson('/api/tasks/'.rawurlencode(self::ID))->assertOk()
            ->assertJsonPath('data.followUpActions', ['request_changes', 'reroute']);
        $this->act('other', 'request_changes', ['note' => 'عدّل اللون'])->assertNotFound();
        $this->act('requester', 'request_changes', ['version' => 1, 'note' => 'قديم'])->assertConflict();
        $this->act('requester', 'request_changes')->assertUnprocessable(); // The delivery itself cannot serve as a revision request.
        $this->act('requester', 'request_changes', ['note' => " \u{200b} ... "])->assertUnprocessable();
        $this->patchTask('requester', ['employeeState' => 'working'])->assertOk();
        $this->travel(2)->minutes();
        $input = ['note' => 'غيّر اللون', 'employeeId' => 'other', 'version' => $this->task()->version,
            'requestId' => (string) Str::uuid()];
        $this->act('requester', 'request_changes', $input)->assertOk()->assertJsonPath('data.stage', 'changes');
        $this->act('requester', 'request_changes', $input)->assertOk();
        $task = $this->task();
        $this->assertSame('worker', $task->employee_id);
        $this->assertSame('غيّر اللون', $task->data['followUp']['note']);
        $this->assertSame(['التصميم جاهز', 'غيّر اللون'], array_column($task->data['workChat'], 'text'));
        $this->assertEmpty($task->data['workTiming']['approvedExecutions']);
        $this->assertEmpty($task->data['workTiming']['activeStartedAt']);
        $this->assertSame(['worker', 'requester'], array_column($task->data['workTiming']['sessions'], 'workerId'));
        $this->asUser('worker')->getJson('/api/task-views/completed')->assertOk()->assertJsonCount(0, 'data');
        $this->patchTask('worker', ['employeeState' => 'working'])->assertOk()
            ->assertJsonPath('data.followUp.requiresReview', true);
        $this->travel(1)->minute();
        $this->patchTask('worker', ['employeeState' => 'submitted'])->assertConflict();
        $this->act('worker', 'request_review')->assertOk();
        $this->assertSame('requester', $this->task()->employee_id);
        $this->assertSame('delivered', $this->task()->data['followUp']['stage']);
        $this->assertEqualsWithDelta(240000, $this->task()->data['workTiming']['totalMs'], 3000);
        $this->assertCount(1, $this->task()->data['workTiming']['approvedExecutions']);
        $this->asUser('worker')->getJson('/api/task-views/completed')->assertOk()->assertJsonCount(1, 'data');
        $this->asUser('requester')->postJson('/api/r34/chat/send', ['taskId' => self::ID, 'text' => 'عدّل المقاس',
            'requestId' => (string) Str::uuid()])->assertOk();
        $this->act('requester', 'request_changes')->assertOk();
        $this->assertSame('عدّل المقاس', $this->task()->data['followUp']['note']);
        $this->assertCount(3, $this->task()->data['workChat']);
        $this->assertSame(1, Task::count());
    }

    public function test_post_delivery_revision_redistributes_only_if_worker_is_unavailable_and_manager_can_receive_it(): void
    {
        $this->deliverToRequester();
        User::findOrFail('u-worker')->update(['active' => false]);
        Setting::findOrFail('department-managers')->update(['value' => []]);
        $this->act('requester', 'request_changes', ['note' => 'غيّر العنوان'])->assertConflict();
        $this->assertSame('requester', $this->task()->employee_id);
        $this->assertCount(1, $this->task()->data['workTiming']['approvedExecutions']);
        Setting::findOrFail('department-managers')->update(['value' => ['التصميم' => 'lead']]);
        $this->act('requester', 'request_changes', ['note' => 'غيّر العنوان'])->assertOk()->assertJsonPath('data.stage', 'routed');
        $task = $this->task();
        $this->assertNull($task->employee_id);
        $this->assertSame('التصميم', $task->department);
        $this->assertSame('manager', $task->data['assignmentMode']);
        $this->assertSame('requester', $task->data['followUp']['senderId']);
        $this->assertSame('غيّر العنوان', $task->data['followUp']['note']);
        $this->assertArrayNotHasKey('workerId', $task->data['followUp']);
        $this->assertEmpty($task->data['workTiming']['approvedExecutions']);
        $this->assignTo('other');
        $this->patchTask('other', ['employeeState' => 'working'])->assertOk()
            ->assertJsonPath('data.followUp.requiresReview', true);
        $this->patchTask('other', ['employeeState' => 'submitted'])->assertConflict();
        $this->act('other', 'request_review')->assertOk();
        $this->assertSame('requester', $this->task()->employee_id);
        $this->assertSame(['other'], array_column($this->task()->data['workTiming']['approvedExecutions'], 'employeeId'));
    }

    public function test_post_delivery_revision_is_not_available_after_submission_or_during_another_workflow(): void
    {
        $this->deliverToRequester();
        $base = $this->task()->data;
        foreach ([['keyAccountFlow' => ['status' => 'pending']], ['status' => 'completed'], ['pricingStatus' => 'pending'],
            ['followUp' => array_replace($base['followUp'], ['productionDepartment' => 'النشر', 'publishingApproved' => true])]] as $change) {
            $this->task()->update(['data' => array_replace($base, $change)]);
            $this->act('requester', 'request_changes', ['note' => 'عدّل'])->assertForbidden();
        }
        $this->task()->update(['data' => $base]);
        $this->patchTask('requester', ['employeeState' => 'working'])->assertOk();
        $this->patchTask('requester', ['employeeState' => 'submitted'])->assertOk();
        $this->act('requester', 'request_changes', ['note' => 'تعديل'])->assertForbidden();
        $this->assertCount(1, $this->task()->data['workTiming']['approvedExecutions']);
    }

    public function test_a_second_assignment_to_the_same_worker_is_a_follow_up_not_a_first_assignment(): void
    {
        $this->routeToDesign();
        $this->assignTo('worker');
        $this->assertFalse($this->task()->data['followUp']['repeat']);
        $this->act('worker', 'request_review')->assertOk();
        $this->act('requester', 'reroute', ['department' => 'التصميم'])->assertOk();
        $this->assignTo('worker');
        $this->assertTrue($this->task()->data['followUp']['repeat']);
        $this->patchTask('worker', ['employeeState' => 'working'])->assertOk()->assertJsonPath('data.followUp.requiresReview', true);
        $this->patchTask('worker', ['employeeState' => 'submitted'])->assertConflict();
        $this->act('worker', 'request_review')->assertOk();
        $this->assertCount(1, $this->task()->data['workTiming']['approvedExecutions']);
        $this->asUser('worker')->getJson('/api/task-views/completed')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_legacy_transfer_recovers_sender_from_server_audit_not_history(): void
    {
        $task = $this->task();
        $old = $task->document();
        $next = array_replace($task->data, ['department' => 'التصميم', 'employeeState' => 'new',
            'assigneeId' => '', 'assignee' => '', 'assignmentMode' => 'manager', 'history' => [['by' => 'sales']]]);
        $task->update(['data' => $next, 'department' => 'التصميم', 'employee_id' => null, 'version' => 2]);
        $this->act('lead', 'return_sender')->assertForbidden();
        Audit::record(User::findOrFail('u-requester'), 'tasks', 'tasks', self::ID, 'update', $old, $next);
        $this->act('lead', 'return_sender')->assertOk();
        $this->assertSame('requester', $this->task()->employee_id);
    }
}
