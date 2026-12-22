<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Setting, Task, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class MarketingPublishingApprovalTest extends TestCase
{
    use RefreshDatabase;

    private const ID = 'TASK/MARKETING-POST';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Customer::create(['id' => 'client', 'data' => ['name' => 'Client']]);
        foreach (['lead' => 'التسويق', 'author' => 'التسويق', 'peer' => 'التسويق',
            'publisher' => 'النشر', 'root' => 'الإدارة'] as $id => $department) {
            if ($id !== 'root') {
                Employee::create(['id' => $id, 'department' => $department, 'version' => 1,
                    'data' => ['name' => $id, 'department' => $department, 'active' => true]]);
            }
            User::create([
                'id' => 'u-'.$id, 'name' => $id, 'username' => $id === 'root' ? 'mosh_admin' : 'test_'.$id,
                'role_id' => match ($id) {
                    'root' => 'app_programmer', 'author' => 'role_employee', default => 'role_manager',
                },
                'employee_id' => $id === 'root' ? null : $id, 'department' => $department,
                'password' => 'Marketing-test-2026!', 'active' => true, 'is_root' => $id === 'root',
                'must_change' => false, 'auth_version' => 1, 'version' => 1,
                'data' => $id === 'author' ? ['globalOverrides' => ['personalTaskCompleted' => true],
                    'moduleOverrides' => ['marketing' => ['view' => true, 'details' => true, 'status' => true]]] : [],
            ]);
        }
        Setting::updateOrCreate(['id' => 'department-managers'], [
            'version' => 1, 'value' => ['التسويق' => 'lead', 'النشر' => 'publisher'],
        ]);
    }

    private function signIn(string $id): void
    {
        $this->actingAs(User::findOrFail('u-'.$id))->withSession(['auth_version' => 1, 'last_activity' => time()]);
    }

    private function task(array $fields = []): Task
    {
        $data = $fields + ['id' => self::ID, 'title' => 'Post', 'department' => 'التسويق', 'status' => 'in_progress',
            'employeeState' => 'submitted', 'assigneeId' => 'author', 'assignee' => 'author',
            'assignmentMode' => 'manager_assigned', 'customer' => 'Client', 'customerId' => 'client',
            'creatorId' => 'u-peer', 'history' => [['text' => 'Created']],
            'workChat' => [['id' => 'original', 'text' => 'Brief']]];
        return Task::create(['id' => self::ID, 'department' => $data['department'], 'customer_id' => 'client',
            'employee_id' => $data['assigneeId'] ?: null, 'status' => $data['status'], 'data' => $data, 'version' => 1]);
    }

    private function approve(array $fields = []): TestResponse
    {
        return $this->postJson('/api/r34/tasks/'.rawurlencode(self::ID).'/approve-publishing',
            $fields + ['version' => 1, 'requestId' => (string) Str::uuid()]);
    }

    public function test_approval_preserves_the_actual_submission_and_publishing_can_return_to_the_worker(): void
    {
        $task = $this->task(['employeeState' => 'received']);
        $url = '/api/tasks/'.rawurlencode(self::ID);
        $this->signIn('author');
        $this->patchJson($url, ['_version' => 1, 'employeeState' => 'working'])->assertOk();
        $this->travel(2)->minutes();
        $this->patchJson($url, ['_version' => 2, 'employeeState' => 'submitted'])->assertOk();
        $before = $task->fresh()->data;
        $this->travel(30)->minutes();

        User::findOrFail('u-lead')->update(['data' => ['moduleOverrides' => ['marketing' => ['assign' => false]]]]);
        $this->signIn('lead');
        $this->getJson($url)->assertOk()->assertJsonPath('data.canApproveForPublishing', true);
        $request = ['version' => 3, 'requestId' => (string) Str::uuid()];
        $this->approve($request)->assertOk()->assertJsonPath('data.id', self::ID);
        $this->approve($request)->assertOk();
        $current = $task->fresh();
        $this->assertSame(4, $current->version);
        $this->assertSame('النشر', $current->department);
        $this->assertSame('in_progress', $current->status);
        $this->assertNull($current->employee_id);
        $data = $current->data;
        $this->assertSame('manager', $data['assignmentMode']);
        $this->assertSame('new', $data['employeeState']);
        $this->assertEmpty($data['assignee']);
        $this->assertEmpty($data['assigneeId']);
        $this->assertEmpty($data['socialFlow'] ?? null);
        $this->assertSame('author', $data['followUp']['senderId']);
        $this->assertSame('التسويق', $data['followUp']['senderDepartment']);
        $this->assertSame($before['workChat'], $data['workChat']);
        $this->assertSame($before['workTiming']['totalMs'], $data['workTiming']['totalMs']);
        $this->assertSame($before['workTiming']['sessions'], $data['workTiming']['sessions']);
        $this->assertSame([$before['workTiming']['confirmedExecution']], $data['workTiming']['approvedExecutions']);
        $this->assertCount(count($before['history']) + 1, $data['history']);
        $event = $data['history'][array_key_last($data['history'])];
        $this->assertSame('marketing_publishing_approval', $event['type']);
        $this->assertSame('u-lead', $event['actorId']);
        $this->assertSame('author', $event['fromEmployeeId']);
        $this->assertSame('التسويق', $event['fromDepartment']);
        $this->assertSame('النشر', $event['toDepartment']);

        $this->signIn('author');
        $this->getJson('/api/task-views/completed')->assertOk()->assertJsonPath('data.0.id', self::ID)
            ->assertJsonPath('data.0.reviewStatus', 'approved');
        $this->signIn('publisher');
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.items.0.taskEvent', 'distribution')
            ->assertJsonPath('data.items.0.taskId', self::ID)->assertJsonPath('data.items.0.source', 'النشر');
        // The marketing manager has approval but no distribution grant. The original author can still receive a return.
        $this->getJson($url)->assertOk()->assertJsonPath('data.followUpActions', ['return_sender'])
            ->assertJsonMissingPath('data.followUpDestinations');
        User::findOrFail('u-lead')->update(['data' => []]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.followUpActions', ['return_sender', 'reroute'])
            ->assertJsonPath('data.followUpDestinations', ['التسويق']);
        $this->postJson('/api/r34/tasks/'.rawurlencode(self::ID).'/follow-up', [
            'command' => 'return_sender', 'note' => 'عدّل المقاس', 'version' => 4, 'requestId' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('data.stage', 'returned');
        $returned = $task->fresh();
        $this->assertSame('author', $returned->employee_id);
        $this->assertSame('التسويق', $returned->department);
        $this->assertSame('عدّل المقاس', $returned->data['followUp']['note']);
        $this->assertSame($data['workTiming']['approvedExecutions'], $returned->data['workTiming']['approvedExecutions']);
    }

    public function test_root_can_approve_without_becoming_the_sender_even_when_one_manager_runs_both_departments(): void
    {
        Setting::findOrFail('department-managers')->update(['value' => ['التسويق' => 'lead', 'النشر' => 'lead']]);
        $task = $this->task();
        $this->signIn('root');
        $this->getJson('/api/tasks/'.rawurlencode(self::ID))->assertOk()->assertJsonPath('data.canApproveForPublishing', true);
        $this->approve()->assertOk()->assertJsonPath('data.task.department', 'النشر')
            ->assertJsonPath('data.task.followUp.senderId', 'author')
            ->assertJsonPath('data.task.workTiming.approvedExecutions.0.employeeId', 'author');
        $this->assertNull($task->fresh()->employee_id);
        $this->signIn('lead');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
        $this->patchJson('/api/tasks/'.rawurlencode(self::ID), [
            '_version' => 2, 'assignmentMode' => 'manager_self', 'assigneeId' => 'lead',
        ])->assertOk()->assertJsonPath('data.assigneeId', 'lead');
    }

    public function test_approval_checks_the_effective_manager_and_permissions_at_submission(): void
    {
        $task = $this->task();
        $this->signIn('lead');
        $this->getJson('/api/tasks/'.rawurlencode(self::ID))->assertOk()->assertJsonPath('data.canApproveForPublishing', true);
        $this->approve(['version' => 2])->assertConflict();
        User::findOrFail('u-lead')->update(['data' => ['moduleOverrides' => ['marketing' => ['approve' => false]]]]);
        foreach (['author', 'peer', 'publisher', 'lead'] as $id) {
            $this->signIn($id);
            $this->assertNotTrue($this->getJson('/api/tasks/'.rawurlencode(self::ID))->json('data.canApproveForPublishing'));
            $this->assertContains($this->approve()->status(), [403, 404], $id);
        }
        $this->assertSame(1, $task->fresh()->version);
    }

    public function test_an_unavailable_publishing_manager_does_not_consume_the_submission(): void
    {
        $task = $this->task();
        $this->signIn('lead');
        User::findOrFail('u-publisher')->update(['active' => false]);
        $this->approve()->assertConflict();
        $this->assertSame(1, $task->fresh()->version);
        $this->assertSame('submitted', $task->fresh()->data['employeeState']);
    }

    public function test_special_work_and_non_submitted_tasks_cannot_be_sent_by_this_command(): void
    {
        $task = $this->task();
        $this->signIn('root');
        foreach ([['department' => 'التصميم'], ['employeeState' => 'working'], ['employeeState' => 'finished'],
            ['assigneeId' => '', 'assignee' => ''], ['status' => 'completed'], ['status' => 'cancelled'],
            ['status' => 'awaiting_invoice'], ['archivedAt' => '2026-01-01'], ['deletedAt' => '2026-01-01'],
            ['customerPackageId' => 'package'], ['socialMediaTask' => true], ['socialFlow' => ['stage' => 'approval']],
            ['sharedDistributionRoot' => true], ['sharedDistributionChild' => true], ['sharedTeamContainer' => true],
            ['followUp' => ['stage' => 'review']], ['followUp' => ['stage' => 'final']], ['followUp' => ['stage' => 'changes']],
            ['origin' => 'personal-task'], ['parentTaskId' => 'parent'], ['keyAccountFlow' => ['status' => 'pending']],
            ['keyAccountFlow' => ['status' => 'approved']]] as $fields) {
            $data = $fields + $task->data;
            $task->fresh()->update(['data' => $data, 'department' => $data['department'],
                'status' => $data['status'], 'employee_id' => $data['assigneeId'] ?: null]);
            $this->assertSame(409, $this->approve()->status(), json_encode($fields, JSON_UNESCAPED_UNICODE));
        }
        $this->assertSame(1, $task->fresh()->version);
    }
}
