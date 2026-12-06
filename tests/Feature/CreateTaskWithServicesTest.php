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

    private function task(string|int $id, string $department, array $extras = []): array
    {
        return [
            'resource' => 'tasks', 'action' => 'create', 'id' => $id,
            'data' => $extras + [
                'title' => 'Task '.$id, 'department' => $department, 'status' => 'in_progress',
                'assignmentMode' => 'manager', 'employeeState' => 'new',
            ],
        ];
    }

    private function newLine(string $name): array
    {
        return [
            'unitPrice' => '7.25', 'currency' => 'USD', 'quantity' => 2,
            'newService' => ['name' => $name, 'category' => 'Design', 'serviceDescription' => 'Catalog detail'],
        ];
    }

    private function request(string|int $id, array $operations, string $name, string $key): array
    {
        return [
            'taskId' => $id, 'operations' => $operations,
            'serviceLines' => [$this->newLine($name)], 'requestId' => $key,
        ];
    }

    public function test_create_saves_service_catalog_and_primary_task_together_and_retries_once(): void
    {
        $this->signInAs('SCOPED-SALES', 'EMP/00496');
        Service::create(['id' => 'CATALOG', 'version' => 1, 'data' => [
            'name' => 'Existing service', 'category' => 'Design', 'serviceDescription' => 'Existing detail',
            'defaultUnitPrice' => '18.50', 'defaultCurrency' => 'USD', 'active' => true,
        ]]);
        $request = $this->request(930001, [$this->task(930001, 'التصميم')], 'A new service', 'create-task-and-services');
        $request['serviceLines'][] = ['serviceId' => 'CATALOG', 'unitPrice' => '4.30', 'quantity' => 3, 'currency' => 'EUR'];
        $first = $this->postJson(self::API, $request)->assertCreated()
            ->assertJsonPath('data.taskId', '930001')
            ->assertJsonPath('data.changes.0.resource', 'services')
            ->assertJsonPath('data.changes.0.data.defaultUnitPrice', '7.25')
            ->assertJsonPath('data.changes.1.data.outcome', 'task_created')
            ->assertJsonMissingPath('data.changes.1.data.taskServices');
        $this->postJson(self::API, $request)->assertCreated()->assertExactJson($first->json());
        $this->postJson(self::API, array_replace($request, ['serviceLines' => [$this->newLine('Different retry')]]))->assertConflict();

        $task = Task::findOrFail('930001');
        $this->assertSame(1, $task->version);
        $this->assertSame('SCOPED-SALES', $task->data['creatorId']);
        $this->assertCount(2, $task->data['taskServices']);
        $this->assertSame('14.50', $task->data['taskServices'][0]['total']);
        $this->assertSame('12.90', $task->data['taskServices'][1]['total']);
        $this->assertSame('18.50', Service::findOrFail('CATALOG')->data['defaultUnitPrice']);
        $this->assertSame(2, Service::count());
    }

    public function test_shared_create_saves_service_only_on_new_root_and_role_and_scope_failures_roll_back(): void
    {
        $this->signInAs('OTHER-SALES', 'EMP-OTHER');
        $request = $this->request(930002, [$this->task(930002, 'التصميم')], 'Unauthorised service', 'outside-actor');
        $this->postJson(self::API, $request)->assertForbidden();

        $this->signInAs('SCOPED-SALES', 'EMP/00496');
        $root = $this->task(930010, 'المهمات', [
            'assignmentMode' => 'shared', 'sharedDistributionRoot' => true,
            'sharedDistributionMode' => 'departments', 'sharedLeadDepartment' => 'التصميم',
        ]);
        $child = static fn ($department) => [
            'sharedDistributionChild' => true, 'sharedNodeType' => 'department',
            'sharedRootTaskId' => 930010, 'parentTaskId' => 930010, 'sharedDepartment' => $department,
        ];
        $bad = [$root, $this->task(930011, 'التصميم', $child('التصميم')), $this->task(930012, 'المبيعات', $child('المبيعات'))];
        $this->postJson(self::API, $this->request(930010, $bad, 'Atomic rollback', 'invalid-shared-department'))->assertForbidden();
        $this->assertSame(0, Task::count());
        $this->assertSame(0, Service::count());

        $good = [$root, $this->task(930011, 'التصميم', $child('التصميم')), $this->task(930012, 'المشتريات', $child('المشتريات'))];
        $request = $this->request(930010, $good, 'Shared catalog service', 'shared-header-key');
        unset($request['requestId']);
        $this->postJson(self::API, $request, ['Idempotency-Key' => 'shared-header-key'])->assertCreated()
            ->assertJsonPath('data.taskId', '930010')->assertJsonCount(4, 'data.changes');
        $this->assertCount(1, Task::findOrFail('930010')->data['taskServices']);
        $this->assertArrayNotHasKey('taskServices', Task::findOrFail('930011')->data);
        $this->assertArrayNotHasKey('taskServices', Task::findOrFail('930012')->data);

        $foreign = $good;
        $foreign[1]['data']['parentTaskId'] = 999;
        $this->postJson(self::API, $this->request(930010, $foreign, 'Foreign link', 'no-foreign-task-links'))->assertUnprocessable();
        $updated = $good;
        $updated[0]['action'] = 'update';
        $this->postJson(self::API, $this->request(930010, $updated, 'Existing task update', 'no-existing-task-update'))->assertUnprocessable();
        $this->postJson(self::API, $this->request(930010, $good, 'Already existing', 'existing-task-ids'))->assertConflict();
        $this->assertSame(1, Service::count());
        $this->assertSame(3, Task::count());
    }
}
