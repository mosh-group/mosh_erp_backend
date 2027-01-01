<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Quotation, Task, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AssignsSalesCustomers;
use Tests\TestCase;

final class SalesTaskCreationScopeTest extends TestCase
{
    use AssignsSalesCustomers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Customer::create(['id' => 'client-1', 'data' => ['name' => 'شركة تجريبية']]);
    }

    private function signInAs(string $id, string $employeeId, string $username, string $department = 'المبيعات'): User
    {
        Employee::create([
            'id' => $employeeId,
            'department' => $department,
            'version' => 1,
            'data' => ['name' => 'Fixture Sales', 'department' => $department, 'active' => true],
        ]);
        $actor = User::create([
            'id' => $id,
            'name' => 'Fixture Sales',
            'username' => $username,
            'password' => 'Fixture-strong-password1',
            'role_id' => 'role_manager',
            'employee_id' => $employeeId,
            'department' => $department,
            'active' => true,
            'is_root' => false,
            'must_change' => false,
            'auth_version' => 1,
            'version' => 1,
            'data' => [],
        ]);

        if ($department === 'المبيعات') $this->assignSalesCustomer($actor, 'client-1');
        $this->actingAs($actor)->withSession(['auth_version' => 1, 'last_activity' => time()]);
        return $actor;
    }

    private function task(string $id, string $department, array $extras = []): array
    {
        return $extras + [
            'id' => $id,
            'title' => 'Fixture task '.$id,
            'customerId' => 'client-1',
            'customer' => 'شركة تجريبية',
            'department' => $department,
            'status' => 'in_progress',
            'assignmentMode' => 'manager',
            'employeeState' => 'new',
        ];
    }

    private function batch(array $tasks, string $requestId)
    {
        return $this->postJson('/api/transactions', [
            'operations' => array_map(fn (array $task) => [
                'resource' => 'tasks',
                'action' => 'create',
                'id' => $task['id'],
                'data' => $task,
            ], $tasks),
        ], ['Idempotency-Key' => $requestId]);
    }

    public function test_new_tasks_need_a_registered_customer_for_direct_and_distributed_creation(): void
    {
        $this->signInAs('other-sales', 'OTHER-EMPLOYEE', 'other_sales');
        Customer::create(['id' => 'inactive', 'data' => ['name' => 'شركة مؤرشفة', 'active' => false]]);
        $base = ['id' => 'ROOT', 'title' => 'Design', 'department' => 'التصميم', 'status' => 'in_progress'];
        foreach ([[], ['customer' => '   '], ['customer' => 'Unknown'], ['customerId' => 'missing'],
            ['customerId' => 'client-1', 'customer' => 'Wrong name'], ['customerId' => 'inactive']] as $fields) {
            $this->postJson('/api/tasks', $base + $fields)->assertUnprocessable();
        }
        $this->batch([$this->task('FIRST', 'التصميم'), $base + ['sharedDistributionRoot' => true]],
            'missing-client-batch')->assertUnprocessable()->assertJsonPath('message', 'اختر العميل قبل إنشاء المهمة.');
        $this->assertSame(0, Task::count());

        $this->postJson('/api/tasks', $base + ['customerId' => 'client-1'])->assertCreated();
        $this->postJson('/api/tasks', ['id' => 'NAME', 'customer' => 'شركة تجريبية'] + $base)->assertCreated();
        foreach (['ROOT', 'NAME'] as $id) {
            $task = Task::findOrFail($id);
            $this->assertSame('client-1', $task->customer_id);
            $this->assertSame('client-1', $task->data['customerId']);
            $this->assertSame('شركة تجريبية', $task->data['customer']);
        }
    }

    public function test_order_client_is_retained_and_legacy_tasks_still_accept_edits_and_subtasks(): void
    {
        $actor = $this->signInAs('other-sales', 'OTHER-EMPLOYEE', 'other_sales');
        $actor->update(['data' => ['globalOverrides' => ['createGeneralTasks' => false]]]);
        Quotation::create(['id' => 'ORDER', 'customer_id' => 'client-1', 'data' => ['status' => 'order', 'customer' => 'شركة تجريبية']]);
        $base = ['title' => 'Design', 'department' => 'المبيعات', 'status' => 'in_progress'];
        $this->postJson('/api/tasks', $base + ['id' => 'ORDER-TASK', 'salesOrderId' => 'ORDER'])->assertCreated();
        $this->assertSame('شركة تجريبية', Task::findOrFail('ORDER-TASK')->data['customer']);
        $this->postJson('/api/tasks', $base + ['salesOrderId' => 'ORDER', 'customer' => 'Different'])->assertUnprocessable();
        Quotation::create(['id' => 'DRAFT', 'customer_id' => 'client-1', 'data' => ['status' => 'draft', 'customer' => 'شركة تجريبية']]);
        $this->postJson('/api/tasks', $base + ['salesOrderId' => 'DRAFT'])->assertUnprocessable();

        Task::create(['id' => 'LEGACY', 'version' => 1, 'data' => $base, 'department' => 'المبيعات', 'status' => 'in_progress']);
        $this->patchJson('/api/tasks/LEGACY', ['_version' => 1, 'description' => 'With no customer'])->assertOk();
        $this->postJson('/api/tasks', $base + ['id' => 'CHILD', 'parentTaskId' => 'LEGACY'])->assertCreated();
    }

    public function test_department_create_permission_and_legacy_checkbox_cannot_start_a_standalone_task(): void
    {
        $actor = $this->signInAs('designer', 'DESIGNER', 'designer', 'التصميم');
        $data = ['globalOverrides' => ['createTasks' => true],
            'moduleOverrides' => ['sales' => ['view' => true, 'list' => true]]];
        $actor->update(['data' => $data]);
        $this->assertTrue($actor->allows('design', 'create'));
        $task = $this->task('DIRECT', 'التصميم');
        $this->postJson('/api/tasks', $task)->assertForbidden();
        $this->batch([$task], 'standalone-creation-denied')->assertForbidden();
        $this->assertSame(0, Task::count());
        $data['globalOverrides']['createGeneralTasks'] = true;
        $actor->update(['data' => $data]);
        $this->postJson('/api/tasks', $task)->assertCreated();
    }

    public function test_selecting_a_customer_by_id_cannot_disclose_an_inaccessible_client(): void
    {
        $this->signInAs('design-manager', 'DESIGN-MANAGER', 'design_manager', 'التصميم');
        $this->getJson('/api/customers')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/tasks', ['title' => 'Design', 'department' => 'التصميم', 'customerId' => 'client-1'])
            ->assertForbidden()->assertJsonMissing(['customer' => 'شركة تجريبية']);
        $this->assertSame(0, Task::count());
    }

    public function test_sales_users_share_the_standard_creation_flow_without_sharing_billing_rights(): void
    {
        $this->signInAs('other-sales', 'OTHER-EMPLOYEE', 'other_sales');
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.taskCreationDepartments', null)
            ->assertJsonPath('data.canBillSalesTasks', false);
        $this->postJson('/api/tasks', $this->task('EXISTING-SALES', 'المبيعات', [
            'assignmentMode' => 'direct',
            'assigneeId' => 'OTHER-EMPLOYEE',
        ]))->assertCreated();
        $this->assertSame('OTHER-EMPLOYEE', Task::findOrFail('EXISTING-SALES')->employee_id);
        Employee::create([
            'id' => 'DESIGN-ASSIGNEE',
            'department' => 'التصميم',
            'version' => 1,
            'data' => ['name' => 'Design employee', 'department' => 'التصميم', 'active' => true],
        ]);

        $this->signInAs('delegated-sales', 'EMP/00496', 'renamed_login');
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.taskCreationDepartments', null)
            ->assertJsonPath('data.canBillSalesTasks', true);
        $this->postJson('/api/tasks', $this->task('CENTRAL', 'المهمات'))->assertCreated();
        $this->postJson('/api/tasks', $this->task('SALES', 'المبيعات'))->assertCreated();
        $this->postJson('/api/tasks', $this->task('PHOTO-CHILD', 'التصوير', ['parentTaskId' => 'SALES']))->assertCreated();
        $this->postJson('/api/tasks', $this->task('DESIGN', 'التصميم'))->assertCreated();
        $this->postJson('/api/tasks', $this->task('DIRECT-ASSIGNEE', 'التصميم', [
            'assignmentMode' => 'direct',
            'assigneeId' => 'DESIGN-ASSIGNEE',
        ]))->assertCreated();
        $direct = Task::findOrFail('DIRECT-ASSIGNEE');
        $this->assertSame('DESIGN-ASSIGNEE', $direct->employee_id);
        $this->assertArrayNotHasKey('taskServices', $direct->data);
        $this->patchJson('/api/tasks/EXISTING-SALES', ['_version' => 1, 'description' => 'Updated existing task'])->assertOk();

        $this->signInAs('design-manager', 'DESIGN-MANAGER', 'design_manager', 'التصميم');
        $this->patchJson('/api/tasks/DESIGN', [
            '_version' => 1,
            'assigneeId' => 'DESIGN-ASSIGNEE',
            'assignmentMode' => 'manager_assigned',
        ])->assertOk()->assertJsonPath('data.assigneeId', 'DESIGN-ASSIGNEE');
    }

    public function test_sales_can_send_to_multiple_departments_and_teams_with_the_standard_transaction(): void
    {
        $this->signInAs('migrated-sales', 'MIGRATED-EMPLOYEE', 'احمد_ديب');
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.taskCreationDepartments', null);
        $rootData = [
            'sharedDistributionRoot' => true,
            'sharedDistributionMode' => 'departments',
            'sharedLeadDepartment' => 'التصميم',
            'assignmentMode' => 'shared',
        ];
        $childData = static fn ($root, $department) => [
            'parentTaskId' => $root,
            'sharedRootTaskId' => $root,
            'sharedDistributionChild' => true,
            'sharedNodeType' => 'department',
            'sharedDepartment' => $department,
        ];
        $designTeam = [];
        foreach (['TEAM-DESIGN-1', 'TEAM-DESIGN-2'] as $memberId) {
            Employee::create([
                'id' => $memberId,
                'department' => 'التصميم',
                'version' => 1,
                'data' => ['name' => $memberId, 'department' => 'التصميم', 'active' => true],
            ]);
            $designTeam[] = $this->task('TASK-'.$memberId, 'التصميم', array_replace($childData('TEAM-ROOT', 'التصميم'), [
                'parentTaskId' => 'TEAM-DESIGN',
                'sharedNodeType' => 'member',
                'assigneeId' => $memberId,
                'assignmentMode' => 'manager_assigned',
            ]));
        }
        $this->batch([
            $this->task('GOOD-ROOT', 'المهمات', $rootData),
            $this->task('GOOD-DESIGN', 'التصميم', $childData('GOOD-ROOT', 'التصميم')),
            $this->task('GOOD-PHOTO', 'التصوير', $childData('GOOD-ROOT', 'التصوير')),
        ], 'allowed-shared-fixture')->assertOk();
        $this->assertSame('المهمات', Task::findOrFail('GOOD-ROOT')->department);
        $this->assertSame('التصميم', Task::findOrFail('GOOD-DESIGN')->department);
        $this->assertNull(Task::findOrFail('GOOD-DESIGN')->employee_id);

        $this->batch([
            $this->task('TEAM-ROOT', 'المهمات', $rootData),
            $this->task('TEAM-DESIGN', 'المهمات', $childData('TEAM-ROOT', 'التصميم') + [
                'sharedTeamContainer' => true,
                'status' => 'shared_container',
                'assignmentMode' => 'shared_team',
            ]),
            ...$designTeam,
            $this->task('TEAM-PURCHASES', 'المشتريات', $childData('TEAM-ROOT', 'المشتريات')),
        ], 'standard-team-fixture')->assertOk();
        $this->assertSame('التصوير', Task::findOrFail('GOOD-PHOTO')->department);
        foreach (['TEAM-DESIGN-1', 'TEAM-DESIGN-2'] as $memberId) {
            $this->assertSame($memberId, Task::findOrFail('TASK-'.$memberId)->employee_id);
        }
    }

    public function test_billing_access_does_not_override_task_creation_permissions(): void
    {
        $actor = $this->signInAs('delegated-sales', 'EMP/00496', 'renamed_login');
        $actor->update(['data' => [
            'globalOverrides' => ['createGeneralTasks' => false],
            'moduleOverrides' => ['photo' => ['create' => false]],
        ]]);
        $this->assertTrue($actor->canBillSalesTasks());
        $this->postJson('/api/tasks', $this->task('UNAUTHORIZED', 'التصوير'))->assertForbidden();
        $this->batch([
            $this->task('OWN', 'المبيعات'),
            $this->task('UNAUTHORIZED-CHILD', 'التصوير'),
        ], 'denied-create-fixture')->assertForbidden();
        $this->assertSame(0, Task::count());
    }
}
