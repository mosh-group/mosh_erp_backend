<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Setting, Task, User};
use App\Support\Audit;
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
            'other' => 'التصميم', 'editing' => 'المونتاج'] as $id => $department) {
            Employee::create(['id' => $id, 'department' => $department, 'version' => 1,
                'data' => compact('department') + ['name' => $id, 'active' => true]]);
            User::create([
                'id' => 'u-'.$id, 'name' => $id, 'username' => 'test_'.$id, 'department' => $department,
                'role_id' => in_array($id, ['lead', 'editing'], true) ? 'role_manager' : 'role_employee',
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
        return $this->actingAs(User::findOrFail('u-'.$id))->withSession(['auth_version' => 1, 'last_activity' => time()]);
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

    private function assignTo(string $id): void
    {
        $this->patchTask('lead', ['assigneeId' => $id, 'assignmentMode' => $id === 'lead' ? 'manager_self' : 'manager_assigned'])
            ->assertOk();
        $this->patchTask($id, ['employeeState' => 'received'])->assertOk()
            ->assertJsonPath('data.followUpActions', ['request_review']);
    }

    public function test_return_before_distribution_goes_to_actual_sender_then_a_new_department_without_assign_permission(): void
    {
        $this->routeToDesign();
        $this->asUser('lead')->getJson('/api/tasks/'.rawurlencode(self::ID))->assertOk()
            ->assertJsonPath('data.followUpActions', ['return_sender']);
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

    public function test_review_corrections_then_final_approval_and_delivery_preserve_single_task_and_clock(): void
    {
        $this->routeToDesign();
        $this->assignTo('worker');
        $this->patchTask('worker', ['employeeState' => 'working'])->assertOk();
        $this->travel(2)->minutes();
        $input = ['requestId' => (string) Str::uuid(), 'version' => $this->task()->version, 'note' => 'Preview'];
        $this->act('worker', 'request_review', $input)->assertOk()->assertJsonPath('data.stage', 'review');
        $this->act('worker', 'request_review', $input)->assertOk();
        $this->assertSame('requester', $this->task()->employee_id);
        $this->asUser('worker')->getJson('/api/task-views/completed')->assertOk()->assertJsonCount(0, 'data');
        $this->assertCount(1, $this->task()->data['workChat']);
        $duration = $this->task()->data['workTiming']['totalMs'];
        $this->assertGreaterThanOrEqual(119000, $duration);
        $this->assertEmpty($this->task()->data['workTiming']['activeStartedAt']);
        $this->patchTask('requester', ['employeeState' => 'working'])->assertConflict();
        $this->act('requester', 'approve_review', ['version' => 1])->assertConflict();
        $this->act('requester', 'request_changes', ['note' => 'Change title'])->assertOk();
        $this->assertSame('worker', $this->task()->employee_id);
        $this->assertSame('Change title', $this->task()->data['followUp']['note']);
        $this->patchTask('worker', ['employeeState' => 'received'])->assertOk();
        $this->act('worker', 'request_review')->assertOk();
        $this->act('requester', 'approve_review')->assertOk()->assertJsonPath('data.stage', 'final');
        $this->assertSame('lead', $this->task()->employee_id);
        $this->asUser('worker')->getJson('/api/task-views/completed')->assertOk()->assertJsonCount(0, 'data');
        $this->asUser('lead')->getJson('/api/tasks/'.rawurlencode(self::ID))->assertOk()
            ->assertJsonMissingPath('data.pendingManagerDistribution')->assertJsonPath('data.followUpActions', ['deliver']);
        $this->patchTask('lead', ['assigneeId' => 'other'])->assertConflict();
        $this->act('lead', 'deliver')->assertOk();
        $task = $this->task();
        $this->assertSame('requester', $task->employee_id);
        $this->assertSame('delivered', $task->data['followUp']['stage']);
        $this->assertSame($duration, $task->data['workTiming']['totalMs']);
        $this->assertCount(5, $task->data['history']);
        $this->assertCount(2, $task->data['workChat']);
        $this->assertSame('u-sales', $task->data['creatorId']);
        $this->assertSame(1, Task::where('id', self::ID)->count());
        $this->asUser('worker')->getJson('/api/task-views/completed')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.employeeName', 'worker')
            ->assertJsonPath('data.0.department', 'التصميم')->assertJsonPath('data.0.reviewStatus', 'approved')
            ->assertJsonMissingPath('data.0.workChat')->assertJsonMissingPath('data.0.followUp');
        $this->asUser('other')->getJson('/api/task-views/completed')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_multiple_revision_rounds_reuse_the_task_and_only_explicit_approval_reaches_the_manager(): void
    {
        $this->routeToDesign();
        $this->assignTo('worker');
        $notes = [];
        $this->act('worker', 'request_review')->assertOk();
        foreach (range(1, 3) as $round) {
            $pending = $this->task();
            $this->assertSame('requester', $pending->employee_id);
            $this->assertSame('review', $pending->data['followUp']['stage']);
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
        $this->act('requester', 'approve_review')->assertOk();
        $this->assertSame('lead', $this->task()->employee_id);
        $this->act('lead', 'deliver')->assertOk();
        $this->assertSame('requester', $this->task()->employee_id);
        $this->assertSame($notes, array_column($this->task()->data['workChat'], 'text'));
        $this->assertCount(9, $this->task()->data['history']);
        $this->assertSame(1, Task::where('id', self::ID)->count());
    }

    public function test_generic_writes_cannot_replace_sender_or_choose_another_recipient(): void
    {
        $this->routeToDesign();
        $this->patchTask('lead', ['followUp' => ['senderId' => 'sales'], 'followUpActions' => ['deliver']])->assertOk();
        $this->assignTo('lead');
        $this->act('lead', 'request_review', ['employeeId' => 'sales'])->assertOk();
        $this->assertSame('requester', $this->task()->employee_id);
        $this->act('requester', 'request_changes')->assertOk();
        $this->assertSame('lead', $this->task()->employee_id);
        $this->asUser('lead')->getJson('/api/tasks/'.rawurlencode(self::ID))->assertOk()
            ->assertJsonMissingPath('data.pendingManagerDistribution');
    }

    public function test_direct_cross_department_creation_records_only_authenticated_employee_including_a_manager(): void
    {
        foreach (['requester', 'editing'] as $id) {
            $user = User::findOrFail('u-'.$id);
            $data = $user->data;
            $data['globalOverrides']['createTasks'] = true;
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
    }

    public function test_a_second_assignment_to_the_same_worker_is_a_follow_up_not_a_first_assignment(): void
    {
        $this->routeToDesign();
        $this->assignTo('worker');
        $this->assertFalse($this->task()->data['followUp']['repeat']);
        $this->act('worker', 'request_review')->assertOk();
        $this->act('requester', 'approve_review')->assertOk();
        $this->act('lead', 'deliver')->assertOk();
        $this->act('requester', 'reroute', ['department' => 'التصميم'])->assertOk();
        $this->assignTo('worker');
        $this->assertTrue($this->task()->data['followUp']['repeat']);
        $this->act('worker', 'request_review')->assertOk();
        $this->act('requester', 'approve_review')->assertOk();
        $this->act('lead', 'deliver')->assertOk();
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
