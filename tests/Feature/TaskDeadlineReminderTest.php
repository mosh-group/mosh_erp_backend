<?php

namespace Tests\Feature;

use App\Models\{Employee, Setting, Task, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

final class TaskDeadlineReminderTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        if (!$this->app->environment('testing') || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:') {
            throw new \RuntimeException('Deadline reminder tests require in-memory SQLite.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function account(string $id, string $role = 'role_employee'): User
    {
        Employee::create(['id' => $id, 'department' => 'التصميم', 'data' => [
            'name' => $id, 'department' => 'التصميم', 'active' => true, 'employmentStatus' => 'active',
        ]]);
        return User::create([
            'id' => 'USER-'.$id, 'name' => $id, 'username' => strtolower($id),
            'password' => 'Deadline-Test-Only123!', 'role_id' => $role, 'employee_id' => $id,
            'department' => 'التصميم', 'active' => true, 'is_root' => false, 'must_change' => false,
            'auth_version' => 1, 'version' => 1, 'data' => [],
        ]);
    }

    private function asAccount(User $user): void
    {
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'last_activity' => time()]);
    }

    private function task(string $id, ?string $employee, ?string $dueDate = '2026-12-06', array $extra = []): Task
    {
        $data = array_replace([
            'id' => $id, 'title' => 'Task '.$id, 'department' => 'التصميم', 'assigneeId' => $employee ?? '',
            'status' => 'in_progress', 'employeeState' => 'working', 'dueDate' => $dueDate,
        ], $extra);
        return Task::create([
            'id' => $id, 'department' => $data['department'], 'employee_id' => $employee,
            'status' => $data['status'], 'version' => 1, 'data' => $data,
        ]);
    }

    private function moveClock(string $utc): void
    {
        $this->travelTo(Carbon::parse($utc, 'UTC'));
    }

    public function test_reminder_uses_damascus_midnight_persists_receipt_and_follows_rescheduled_date(): void
    {
        $worker = $this->account('DEADLINE-EMP');
        $task = $this->task('DUE', $worker->employee_id);
        $attributes = $task->fresh()->getAttributes();
        $this->task('NO-DUE', $worker->employee_id, null);
        $this->task('PENDING-CANCELLED', $worker->employee_id, '2026-12-06', ['status' => 'cancelled']);
        $this->task('FINISHED', $worker->employee_id, '2026-12-06', ['employeeState' => 'finished']);
        $this->task('COMPLETED', $worker->employee_id, '2026-12-06', ['status' => 'completed']);
        $this->asAccount($worker);

        $this->moveClock('2026-12-05 20:59:59');
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.items', []);

        $this->moveClock('2026-12-05 21:00:00');
        $first = $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.unread', 1)
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.taskEvent', 'deadline')
            ->assertJsonPath('data.items.0.taskId', 'DUE')->assertJsonPath('data.items.0.details.dueDate', '2026-12-06')
            ->assertJsonPath('data.items.0.createdAt', '2026-12-06T00:00:00+03:00')->json('data');

        $this->moveClock('2026-12-06 09:00:00');
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data._version', $first['_version'])
            ->assertJsonPath('data.items.0.id', $first['items'][0]['id']);
        $ack = '/api/r19/notifications/'.$first['items'][0]['id'].'/acknowledge';
        $receipt = ['requestId' => 'deadline-read-0001'];
        $result = $this->postJson($ack, $receipt)->assertOk()->assertJsonPath('data.inbox.unread', 0)->json('data');
        $this->postJson($ack, $receipt)->assertOk()->assertJsonPath('data.readAt', $result['readAt']);
        $this->assertSame($attributes, $task->fresh()->getAttributes());

        $task->update(['data' => array_replace($task->data, ['dueDate' => '2026-12-07'])]);
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.items', []);
        $this->postJson($ack, ['requestId' => 'deadline-stale-0001'])->assertNotFound();

        $this->moveClock('2026-12-06 21:00:00');
        $second = $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.unread', 1)
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.details.dueDate', '2026-12-07')->json('data');
        $this->assertNotSame($first['items'][0]['id'], $second['items'][0]['id']);
    }

    public function test_unassigned_task_reminds_only_department_manager_then_tracks_reassignment_and_cancellation(): void
    {
        $worker = $this->account('DEADLINE-WORKER');
        $manager = $this->account('DEADLINE-LEAD', 'role_manager');
        Setting::updateOrCreate(['id' => 'department-managers'], ['value' => ['التصميم' => $manager->employee_id], 'version' => 1]);
        $task = $this->task('DEPT-DUE', null, '2026-12-06', ['status' => 'new', 'createdById' => $worker->id]);
        $this->moveClock('2026-12-06 12:00:00');

        $this->asAccount($worker);
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.items', []);
        $this->asAccount($manager);
        $managerNotice = $this->getJson('/api/r19/notifications')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.taskEvent', 'deadline')->json('data.items.0.id');

        $task->update(['employee_id' => $worker->employee_id, 'data' => array_replace($task->data, ['assigneeId' => $worker->employee_id])]);
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.items', []);
        $this->postJson('/api/r19/notifications/'.$managerNotice.'/acknowledge', ['requestId' => 'deadline-old-manager'])->assertNotFound();
        $this->asAccount($worker);
        $workerNotice = $this->getJson('/api/r19/notifications')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.taskEvent', 'deadline')->json('data.items.0.id');
        $this->assertNotSame($managerNotice, $workerNotice);

        $task->update(['status' => 'cancelled', 'data' => array_replace($task->data, ['status' => 'cancelled'])]);
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.items', []);
    }
}
