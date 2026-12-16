<?php

namespace Tests\Feature;

use App\Models\{Employee, Service, Task, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class CreateTaskWithServicesTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/r34/task-services/create-task';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function signInAs(string $id, string $employeeId): void
    {
        Employee::create([
            'id' => $employeeId, 'department' => 'المبيعات', 'version' => 1,
            'data' => ['name' => $id, 'department' => 'المبيعات', 'active' => true],
        ]);
        $actor = User::create([
            'id' => $id, 'name' => $id, 'username' => strtolower($id),
            'password' => 'Fixture-password-only12!', 'role_id' => 'role_manager', 'employee_id' => $employeeId,
            'department' => 'المبيعات', 'active' => true, 'is_root' => false, 'must_change' => false,
            'auth_version' => 1, 'version' => 1, 'data' => [],
        ]);

        $this->actingAs($actor)->withSession(['auth_version' => 1, 'last_activity' => time()]);
    }

    public function test_old_service_drafts_are_rejected_without_writing_a_task_or_catalog_item(): void
    {
        $this->signInAs('SCOPED-SALES', 'EMP/00496');
        $draft = [
            'taskId' => '930001',
            'requestId' => 'old-sales-task-draft',
            'operations' => [[
                'resource' => 'tasks', 'action' => 'create', 'id' => '930001',
                'data' => ['title' => 'Test task', 'department' => 'التصميم', 'assignmentMode' => 'manager'],
            ]],
            'serviceLines' => [[
                'unitPrice' => '7.25', 'currency' => 'USD', 'quantity' => 2,
                'newService' => ['name' => 'Catalog service'],
            ]],
        ];

        $this->postJson(self::API, $draft)->assertGone();
        $this->assertSame(0, Task::count());
        $this->assertSame(0, Service::count());
    }

    public function test_general_creation_cannot_inject_services_directly_or_through_a_batch(): void
    {
        $this->signInAs('SCOPED-SALES', 'EMP/00496');
        $task = [
            'id' => '930002', 'title' => 'Test task', 'department' => 'التصميم',
            'taskServices' => [['name' => 'Service', 'unitPrice' => '12.30', 'currency' => 'USD', 'quantity' => 1]],
        ];
        $this->postJson('/api/tasks', $task)->assertForbidden();
        $this->postJson('/api/transactions', ['operations' => [[
            'resource' => 'tasks', 'action' => 'create', 'id' => $task['id'], 'data' => $task,
        ]]], ['Idempotency-Key' => 'sales-task-service-injection'])->assertForbidden();
        $this->assertSame(0, Task::count());
    }
}
