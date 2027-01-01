<?php

namespace Tests\Feature;

use App\Models\{AuditEvent, Customer, Employee, Service, Task, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class TaskServicesTest extends TestCase
{
    use RefreshDatabase, \Tests\Concerns\AssignsSalesCustomers;

    private const API = '/api/r34/task-services';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function signInAs(string $id, string $employeeId, string $department, string $role): User
    {
        Employee::create([
            'id' => $employeeId, 'department' => $department, 'version' => 1,
            'data' => ['name' => $id, 'department' => $department, 'active' => true],
        ]);
        $actor = User::create([
            'id' => $id, 'name' => $id, 'username' => strtolower($id),
            'password' => 'Fixture-password-only12!', 'role_id' => $role, 'employee_id' => $employeeId,
            'department' => $department, 'active' => true, 'is_root' => false, 'must_change' => false,
            'auth_version' => 1, 'version' => 1, 'data' => [],
        ]);

        $this->actingAs($actor)->withSession(['auth_version' => 1, 'last_activity' => time()]);
        return $actor;
    }

    private function legacyTask(string $id, array $extras = []): Task
    {
        $data = $extras + [
            'title' => 'Task '.$id, 'department' => 'التصميم', 'status' => 'in_progress',
            'attachments' => [], 'workChat' => [],
        ];
        return Task::create([
            'id' => $id, 'department' => $data['department'], 'status' => $data['status'],
            'employee_id' => $data['assigneeId'] ?? null, 'data' => $data, 'version' => 1,
        ]);
    }

    private function add(string $taskId, int $version, string $requestId, array $input = [])
    {
        return $this->postJson(self::API, $input + [
            'taskId' => $taskId, '_version' => $version, 'requestId' => $requestId,
            'unitPrice' => '12.30', 'quantity' => 3, 'currency' => 'USD',
            'newService' => ['name' => 'Fixture catalog service', 'category' => 'Design', 'serviceDescription' => 'A catalog detail'],
        ]);
    }

    public function test_scoped_creator_can_add_services_atomically_without_expanding_company_task_access(): void
    {
        $actor = $this->signInAs('SCOPED-SALES', 'EMP/00496', 'المبيعات', 'role_manager');
        Customer::create(['id' => 'client-1', 'data' => ['name' => 'شركة تجريبية']]);
        $this->assignSalesCustomer($actor, 'client-1');
        $this->postJson('/api/tasks', [
            'id' => 'OWN-NEW', 'title' => 'New design task', 'department' => 'التصميم',
            'customerId' => 'client-1',
            'assignmentMode' => 'manager', 'creatorId' => 'FORGED',
        ])->assertCreated();
        $this->assertSame($actor->id, Task::findOrFail('OWN-NEW')->data['creatorId']);
        $this->legacyTask('OWN-LEGACY');
        AuditEvent::create([
            'id' => 'LEGACY-AUDIT', 'actor_id' => $actor->id, 'actor_name' => $actor->name,
            'module' => 'tasks', 'resource' => 'tasks', 'record_id' => 'OWN-LEGACY', 'action' => 'create',
            'created_at' => now(), 'message' => '',
        ]);
        $this->legacyTask('FOREIGN', ['createdBy' => $actor->name]);
        $this->legacyTask('CLOSED', ['creatorId' => $actor->id, 'status' => 'completed']);
        $this->getJson('/api/tasks/OWN-NEW')->assertNotFound();
        $this->getJson(self::API.'?taskId=OWN-NEW')->assertOk()->assertJsonCount(0, 'data.items')
            ->assertJsonPath('data.canCreateService', true);
        $this->getJson(self::API.'?taskId=OWN-LEGACY')->assertOk();
        $this->getJson(self::API.'?taskId=FOREIGN')->assertForbidden();
        $this->getJson(self::API.'?taskId=CLOSED')->assertForbidden();

        $this->getJson('/api/task-views/company')->assertForbidden();
        config(['mosh.general_task_accounts' => [$actor->id => $actor->employee_id]]);
        $list = $this->getJson('/api/task-views/company')->assertOk()->json('data');
        config(['mosh.general_task_accounts' => []]);
        $this->getJson('/api/task-views/company')->assertForbidden();
        $rows = array_column($list, null, 'id');
        $this->assertTrue($rows['OWN-NEW']['canManageTaskServices']);
        $this->assertTrue($rows['OWN-LEGACY']['canManageTaskServices']);
        $this->assertArrayNotHasKey('canManageTaskServices', $rows['FOREIGN']);
        $this->assertArrayNotHasKey('canManageTaskServices', $rows['CLOSED']);
        $this->assertArrayNotHasKey('taskServices', $rows['OWN-NEW']);

        $first = $this->add('OWN-NEW', 1, 'service-create-first')->assertCreated()
            ->assertJsonPath('data._version', 2)->assertJsonMissingPath('data.task')
            ->assertJsonPath('data.items.0.quantity', 3)->assertJsonPath('data.items.0.total', '36.90')
            ->assertJsonPath('data.service.defaultUnitPrice', '12.30')->assertJsonPath('data.service.defaultCurrency', 'USD');
        $service = $first->json('data.service.id');
        $this->add('OWN-NEW', 1, 'service-create-first')->assertCreated()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $first->json('data.items.0.id'));
        $this->add('OWN-NEW', 1, 'service-create-stale', ['newService' => ['name' => 'Must not create']])->assertConflict();
        $this->add('FOREIGN', 1, 'service-create-forbidden', ['newService' => ['name' => 'Forbidden creation']])->assertForbidden();
        $input = ['serviceId' => $service, 'newService' => null, 'quantity' => 2, 'unitPrice' => '4.05'];
        $this->add('OWN-NEW', 2, 'service-invalid-price', array_replace($input, ['unitPrice' => '1.234']))->assertUnprocessable();
        $this->add('OWN-NEW', 2, 'service-select-second', $input)->assertCreated()
            ->assertJsonPath('data.items.1.total', '8.10')->assertJsonPath('data.items.1.description', 'A catalog detail');
        $this->assertSame('12.30', Service::findOrFail($service)->data['defaultUnitPrice']);
        $this->assertSame(1, Service::count());
    }

    public function test_normal_sales_edit_returns_task_and_other_staff_cannot_read_prices_or_bypass_commands(): void
    {
        $this->signInAs('SALES-MANAGER', 'SALES-EMP', 'المبيعات', 'role_manager');
        Employee::create([
            'id' => 'ASSIGNED', 'department' => 'المبيعات', 'version' => 1,
            'data' => ['name' => 'Sales worker', 'department' => 'المبيعات', 'active' => true],
        ]);
        $task = $this->legacyTask('SALES', ['department' => 'المبيعات', 'assigneeId' => 'ASSIGNED']);
        $this->add('SALES', $task->version, 'sales-create-service')->assertCreated()
            ->assertJsonPath('data.task.id', 'SALES')
            ->assertJsonPath('data.task.taskServices.0.unitPrice', '12.30');
        $this->patchJson('/api/tasks/SALES', ['_version' => 2, 'taskServices' => []])->assertForbidden();

        // The task owner here is not a Sales reader, despite belonging to that department.
        $worker = User::create([
            'id' => 'U-ASSIGNED', 'name' => 'Sales worker', 'username' => 'assigned',
            'password' => 'Fixture-password-only12!', 'role_id' => 'role_employee',
            'employee_id' => 'ASSIGNED', 'department' => 'المبيعات', 'active' => true,
            'must_change' => false, 'auth_version' => 1, 'version' => 1,
            'data' => ['moduleOverrides' => ['sales' => ['details' => false]]],
        ]);
        $this->actingAs($worker)->withSession(['auth_version' => 1, 'last_activity' => time()]);
        // Explicit task-detail denial also removes task visibility, so opt into normal details
        // via a separate non-Sales department for the actual price-privacy assertion.
        $this->getJson(self::API.'?taskId=SALES')->assertForbidden();

        $staff = $this->signInAs('DESIGN-WORKER', 'DESIGN-ASSIGNED', 'التصميم', 'role_employee');
        $document = $task->fresh()->data;
        $document['department'] = 'التصميم';
        $document['assigneeId'] = $staff->employee_id;
        $document['assignee'] = $staff->name;
        $task->update(['department' => 'التصميم', 'employee_id' => $staff->employee_id, 'data' => $document]);
        $this->getJson('/api/tasks/SALES')->assertOk()
            ->assertJsonPath('data.taskServices.0.quantity', 3)
            ->assertJsonMissingPath('data.taskServices.0.unitPrice')->assertJsonMissingPath('data.taskServices.0.total');
        $this->getJson('/api/r34/chat?taskId=SALES')->assertOk()->assertJsonMissingPath('data.task.taskServices.0.unitPrice');
        $this->postJson('/api/r34/chat/send', ['taskId' => 'SALES', 'text' => 'Fixture update', 'requestId' => 'worker-chat-privacy'])
            ->assertOk()->assertJsonMissingPath('data.taskServices.0.unitPrice');
        $archived = $task->fresh()->data;
        $archived['status'] = 'cancelled';
        $task->update(['status' => 'cancelled', 'data' => $archived]);
        $this->getJson('/api/r34/cancelled-tasks')->assertOk()
            ->assertJsonPath('data.items.0.taskServices.0.quantity', 3)
            ->assertJsonMissingPath('data.items.0.taskServices.0.unitPrice');
    }
}

