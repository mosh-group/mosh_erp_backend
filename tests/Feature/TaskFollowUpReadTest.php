<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Setting, Task, User};
use App\Support\{R19Notifications, TaskReadQuery};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class TaskFollowUpReadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Customer::create(['id' => 'demo-client', 'data' => ['name' => 'Demo']]);
        foreach (['worker', 'colleague', 'manager', 'sender'] as $id) {
            $department = $id === 'sender' ? 'التسويق' : 'التصميم';
            Employee::create(['id' => $id, 'department' => $department,
                'data' => ['department' => $department, 'name' => $id, 'active' => true]]);
            User::create([
                'id' => 'account-'.$id, 'username' => 'fixture_'.$id, 'name' => $id,
                'department' => $department, 'role_id' => $id === 'manager' ? 'role_manager' : 'role_employee',
                'employee_id' => $id, 'password' => 'Synthetic-password-123!', 'active' => true,
                'is_root' => false, 'must_change' => false, 'auth_version' => 1, 'version' => 1, 'data' => [],
            ]);
        }
        Setting::updateOrCreate(['id' => 'department-managers'], ['value' => ['التصميم' => 'manager'], 'version' => 1]);
    }

    private function asEmployee(string $id): User
    {
        $user = User::findOrFail('account-'.$id);
        $this->actingAs($user)->withSession(['auth_version' => 1, 'last_activity' => time()]);
        return $user;
    }

    private function handoff(string $stage, string $id = 'design-task', array $extra = []): Task
    {
        $target = match ($stage) {
            'final' => 'manager', 'changes' => 'worker', default => 'sender',
        };
        $department = $target === 'sender' ? 'التسويق' : 'التصميم';
        $data = $extra + [
            'title' => 'Artwork', 'taskNo' => 'TASK/1', 'customerId' => 'demo-client', 'customer' => 'Demo', 'department' => $department,
            'assigneeId' => $target, 'assignee' => $target, 'status' => 'in_progress', 'employeeState' => 'new',
            'assignmentMode' => 'follow_up', 'workChat' => [['text' => 'Private discussion']],
            'followUp' => [
                'stage' => $stage, 'productionDepartment' => 'التصميم', 'workerId' => 'worker', 'workerName' => 'worker',
                'senderId' => 'sender', 'senderName' => 'sender', 'senderDepartment' => 'التسويق',
                'note' => 'Private note', 'at' => '2026-01-02T10:00:00Z',
            ],
        ];
        return Task::create(['id' => $id, 'employee_id' => $target, 'department' => $department,
            'status' => $data['status'], 'version' => 2, 'data' => $data]);
    }

    public function test_worker_waiting_summary_is_separate_from_tasks_and_never_grants_access_to_reviewer_data(): void
    {
        $this->handoff('review');
        $this->asEmployee('worker');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
        $summary = $this->getJson('/api/task-views/mine?withWaiting=1')->assertOk()
            ->assertJsonCount(0, 'data.tasks')->assertJsonCount(1, 'data.followUpWaiting')
            ->assertJsonPath('data.followUpWaiting.0.departmentOnly', false)
            ->assertJsonPath('data.followUpWaiting.0.followUpWaiting', true)
            ->assertJsonPath('data.followUpWaiting.0.followUp.stage', 'review')
            ->assertJsonMissingPath('data.followUpWaiting.0.followUp.note')
            ->assertJsonMissingPath('data.followUpWaiting.0.workChat')
            ->assertJsonMissingPath('data.followUpWaiting.0._version')->json('data.followUpWaiting');
        $this->getJson('/api/bootstrap?section=dashboard&tasks=mine')->assertOk()
            ->assertJsonPath('data.state.followUpWaiting', $summary);
        $this->getJson('/api/tasks/design-task')->assertNotFound();
        $this->patchJson('/api/tasks/design-task', ['_version' => 2, 'notes' => 'not mine'])->assertForbidden();
        $this->postJson('/api/r34/chat/send', ['taskId' => 'design-task', 'text' => 'not mine',
            'requestId' => 'fixture-worker-post'])->assertForbidden();

        $this->asEmployee('manager');
        $this->getJson('/api/bootstrap?section=design')->assertOk()
            ->assertJsonPath('data.state.followUpWaiting.0.departmentOnly', true)
            ->assertJsonPath('data.state.followUpWaiting.0.assigneeId', 'worker');
        $this->asEmployee('colleague');
        $this->getJson('/api/task-views/mine?withWaiting=1')->assertOk()->assertJsonCount(0, 'data.followUpWaiting');
        $this->asEmployee('sender');
        $this->getJson('/api/task-views/mine?withWaiting=1')->assertOk()->assertJsonCount(0, 'data.followUpWaiting')
            ->assertJsonPath('data.tasks.0.id', 'design-task')->assertJsonPath('data.tasks.0.workChat.0.text', 'Private discussion')
            ->assertJsonPath('data.tasks.0.followUpActions', ['request_changes', 'approve_review']);
        $this->postJson('/api/r34/chat/send', ['taskId' => 'design-task', 'text' => 'Need a new title',
            'requestId' => 'fixture-sender-post'])->assertOk();
        $this->assertSame('Need a new title', Task::findOrFail('design-task')->data['workChat'][1]['text']);
    }

    public function test_final_decision_belongs_to_manager_and_only_active_submissions_keep_worker_waiting(): void
    {
        $this->handoff('final');
        $this->handoff('review', 'cancelled', ['status' => 'cancelled']);
        $this->handoff('review', 'deleted', ['deletedAt' => '2026-01-01']);
        $this->handoff('review', 'archived', ['archivedAt' => '2026-01-01']);
        $this->handoff('delivered', 'delivered');
        $this->handoff('changes', 'changes');
        $query = TaskReadQuery::forDatabase();
        $worker = $this->asEmployee('worker');
        $this->assertSame(['design-task'], array_column($query->followUpWaiting($worker), 'id'));
        $worker->data = ['moduleOverrides' => ['design' => ['details' => false]]];
        $this->assertSame([], $query->followUpWaiting($worker));
        $this->asEmployee('manager');
        $this->getJson('/api/task-views/mine?withWaiting=1')->assertOk()->assertJsonCount(0, 'data.followUpWaiting')
            ->assertJsonPath('data.tasks.0.id', 'design-task')->assertJsonMissingPath('data.tasks.0.pendingManagerDistribution');
    }

    public function test_review_notice_requires_action_by_original_sender_instead_of_saying_new_task(): void
    {
        $row = $this->handoff('review');
        $worker = $this->asEmployee('worker');
        R19Notifications::observeTaskChange($worker, ['id' => $row->id, 'assigneeId' => 'worker',
            'department' => 'التصميم', 'status' => 'in_progress'], $row->document());
        $this->asEmployee('sender');
        $this->getJson('/api/r19/notifications')->assertOk()
            ->assertJsonFragment(['title' => 'مطلوب مراجعتك: Artwork', 'taskEvent' => 'assignment']);
        $this->asEmployee('colleague');
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonMissing(['taskId' => 'design-task']);
    }
}
