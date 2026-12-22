<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Setting, Task, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class AdminTaskTransferTest extends TestCase
{
    use RefreshDatabase;

    private const ID = 'TASK/TEST-STORE';
    private User $admin;
    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Customer::create(['id' => 'client', 'data' => ['name' => 'Client']]);
        Employee::create(['id' => 'lead', 'department' => 'التسويق', 'version' => 1,
            'data' => ['name' => 'Manager', 'department' => 'التسويق', 'active' => true]]);
        Setting::updateOrCreate(['id' => 'department-managers'], [
            'version' => 1, 'value' => ['التسويق' => 'lead', 'النشر' => 'lead'],
        ]);
        $attributes = ['password' => 'Test-only-password-123!', 'active' => true, 'must_change' => false,
            'auth_version' => 1, 'version' => 1, 'data' => []];
        $this->admin = User::create(['id' => 'root', 'name' => 'Admin', 'username' => 'mosh_admin',
            'role_id' => 'app_programmer', 'is_root' => true, 'department' => 'الإدارة'] + $attributes);
        $this->manager = User::create(['id' => 'manager', 'name' => 'Manager', 'username' => 'manager',
            'role_id' => 'role_manager', 'employee_id' => 'lead', 'is_root' => false, 'department' => 'التسويق'] + $attributes);
        $this->signIn($this->admin);
    }

    private function signIn(User $user): void
    {
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'last_activity' => time()]);
    }

    private function task(array $changes = []): Task
    {
        $data = $changes + ['id' => self::ID, 'title' => 'Post', 'status' => 'in_progress',
            'department' => 'المهمات', 'employeeState' => 'new', 'assignmentMode' => 'manager',
            'customer' => 'Client', 'customerId' => 'client', 'history' => [['text' => 'Created']],
            'workChat' => [['id' => 'message', 'text' => 'Original']]];
        return Task::create(['id' => self::ID, 'department' => $data['department'], 'customer_id' => 'client',
            'status' => $data['status'], 'data' => $data, 'version' => 1]);
    }

    private function send(array $overrides = []): TestResponse
    {
        return $this->postJson('/api/r34/tasks/'.rawurlencode(self::ID).'/admin-transfer', $overrides + [
            'department' => 'التسويق', 'reason' => ' متابعة التصميم ', 'version' => 1, 'requestId' => (string) Str::uuid(),
        ]);
    }

    public function test_completed_department_work_can_be_sent_to_marketing_once_without_losing_its_record(): void
    {
        $task = $this->task(['employeeState' => 'finished', 'followUpFromDepartment' => 'النشر',
            'workTiming' => ['totalMs' => 4000, 'approvedExecutions' => [['employeeId' => 'previous']]]]);
        $this->getJson('/api/task-views/family/'.rawurlencode(self::ID))->assertOk()
            ->assertJsonPath('data.0.adminTransferDestinations', ['التسويق', 'النشر']);
        $request = ['requestId' => (string) Str::uuid(), 'assigneeId' => 'lead', 'actorId' => 'spoof'];
        $this->send($request)->assertOk()->assertJsonPath('data.task.id', self::ID)
            ->assertJsonPath('data.task._version', 2)->assertJsonPath('data.task.department', 'التسويق')
            ->assertJsonPath('data.task.employeeState', 'new')->assertJsonPath('data.task.assignmentMode', 'manager')
            ->assertJsonMissingPath('data.task.adminTransferDestinations')->assertJsonMissingPath('data.task.followUpFromDepartment');
        $this->send($request)->assertOk();
        $row = $task->fresh();
        $this->assertSame(2, $row->version);
        $this->assertNull($row->employee_id);
        $this->assertSame('client', $row->customer_id);
        $this->assertSame($task->data['workChat'], $row->data['workChat']);
        $this->assertSame($task->data['workTiming']['approvedExecutions'], $row->data['workTiming']['approvedExecutions']);
        $history = $row->data['history'];
        $this->assertCount(2, $history);
        $this->assertSame('Created', $history[0]['text']);
        $this->assertSame('متابعة التصميم', $history[1]['reason']);
        $this->assertSame('المهمات', $history[1]['fromDepartment']);
        $this->assertSame('التسويق', $history[1]['toDepartment']);
        $this->assertSame($this->admin->id, $history[1]['actorId']);
        $this->assertSame($this->admin->name, $history[1]['by']);
        $this->assertNotEmpty($history[1]['time']);
        $this->signIn($this->manager);
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.taskEvent', 'distribution')->assertJsonPath('data.items.0.taskId', self::ID)
            ->assertJsonPath('data.items.0.source', 'التسويق');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
        $this->patchJson('/api/tasks/'.rawurlencode(self::ID), ['_version' => 2,
            'assignmentMode' => 'manager_self', 'assigneeId' => 'lead'])->assertOk()->assertJsonPath('data.assigneeId', 'lead');
    }

    public function test_manager_approval_returns_ordinary_publishing_work_to_the_store_before_admin_sends_it(): void
    {
        Employee::create(['id' => 'publisher', 'department' => 'النشر', 'version' => 1,
            'data' => ['name' => 'Publisher', 'department' => 'النشر', 'active' => true]]);
        $task = $this->task(['department' => 'النشر', 'employeeState' => 'submitted',
            'assignee' => 'Publisher', 'assigneeId' => 'publisher', 'assignmentMode' => 'manager_assigned']);
        $task->update(['employee_id' => 'publisher']);
        $this->signIn($this->manager);
        $this->patchJson('/api/tasks/'.rawurlencode(self::ID), [
            '_version' => 1, 'status' => 'awaiting_invoice', 'employeeState' => 'finished',
            'closedFromDepartment' => 'النشر', 'department' => 'المحاسبة',
        ])->assertOk();
        $stored = $task->fresh();
        $this->assertSame('المهمات', $stored->department);
        $this->assertSame('in_progress', $stored->status);
        $this->assertSame('النشر', $stored->data['followUpFromDepartment']);
        $this->assertSame('pending', $stored->data['pricingStatus']);
        $this->assertNull($stored->employee_id);
        $this->signIn($this->admin);
        $this->send(['version' => $stored->version])->assertOk()
            ->assertJsonPath('data.task.pricingStatus', 'open')
            ->assertJsonPath('data.task.department', 'التسويق')->assertJsonPath('data.task.employeeState', 'new')
            ->assertJsonPath('data.task.workTiming.approvedExecutions.0.employeeId', 'publisher')
            ->assertJsonPath('data.task.workTiming.approvedExecutions.0.department', 'النشر');
    }

    public function test_only_the_named_root_can_use_it_and_legacy_new_tasks_are_queued(): void
    {
        $this->task(['status' => 'new']);
        $this->signIn($this->manager);
        $this->send()->assertForbidden();
        $this->admin->update(['username' => 'other_root']);
        $this->signIn($this->admin);
        $this->getJson('/api/tasks/'.rawurlencode(self::ID))->assertOk()->assertJsonMissingPath('data.adminTransferDestinations');
        $this->send()->assertForbidden();
        $this->manager->update(['username' => 'mosh_admin']);
        $this->signIn($this->manager);
        $this->send()->assertForbidden();
        $this->manager->update(['username' => 'manager']);
        $this->admin->update(['username' => 'mosh_admin']);
        $this->signIn($this->admin);
        $this->send(['department' => 'النشر'])->assertOk()->assertJsonPath('data.task.status', 'in_progress')
            ->assertJsonPath('data.task.department', 'النشر')->assertJsonPath('data.task.assigneeId', '');
        $this->send(['version' => 2])->assertConflict();
    }

    public function test_no_stale_invalid_or_unsigned_queue_writes(): void
    {
        $task = $this->task();
        $this->send(['version' => 2])->assertConflict();
        foreach (['المهمات', 'الإدارة', 'التصوير', 'missing'] as $department) {
            $this->send(compact('department'))->assertUnprocessable();
        }
        foreach (['   ', "\u{200B}", str_repeat('س', 1001)] as $reason) {
            $this->send(compact('reason'))->assertUnprocessable();
        }
        $url = '/api/tasks/'.rawurlencode(self::ID);
        $this->patchJson($url, ['_version' => 1, 'department' => 'التسويق',
            'adminTransferDestinations' => ['التسويق']])->assertForbidden();
        $this->patchJson($url, ['_version' => 1, 'history' => [
            ['text' => 'Created'], ['type' => 'admin_task_transfer', 'actorId' => 'spoof'],
        ]])->assertForbidden();
        $this->assertSame(1, $task->fresh()->version);
    }

    public function test_manager_must_still_be_able_to_distribute_when_the_form_is_submitted(): void
    {
        $task = $this->task();
        $url = '/api/tasks/'.rawurlencode(self::ID);
        $this->getJson($url)->assertOk()->assertJsonPath('data.adminTransferDestinations', ['التسويق', 'النشر']);
        $this->manager->update(['active' => false]);
        $this->getJson($url)->assertOk()->assertJsonMissingPath('data.adminTransferDestinations');
        $this->send()->assertUnprocessable();
        $this->assertSame('المهمات', $task->fresh()->department);
    }

    public function test_no_exception_for_other_departments_or_protected_work(): void
    {
        $task = $this->task();
        foreach ([['department' => 'النشر'], ['status' => 'cancelled'], ['status' => 'completed'],
            ['status' => 'awaiting_invoice'], ['archivedAt' => '2026-01-01'], ['customerPackageId' => 'package'],
            ['socialFlow' => ['stage' => 'distribution']], ['socialMediaTask' => true], ['sharedDistributionRoot' => true],
            ['origin' => 'personal-task'], ['parentTaskId' => 'parent'], ['assigneeId' => 'lead'],
            ['employeeState' => 'submitted'], ['workTiming' => ['activeStartedAt' => 1]]] as $change) {
            $data = $change + $task->data;
            $task->fresh()->update(['department' => $data['department'], 'status' => $data['status'], 'data' => $data]);
            $this->send()->assertConflict();
        }
        $this->assertSame(1, $task->fresh()->version);
    }
}
