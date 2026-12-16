<?php

namespace Tests\Feature;

use App\Models\{Employee, Task, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class SalesTaskCreationScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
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

        $this->actingAs($actor)->withSession(['auth_version' => 1, 'last_activity' => time()]);
        return $actor;
    }

    private function task(string $id, string $department, array $extras = []): array
    {
        return $extras + [
            'id' => $id,
            'title' => 'Fixture task '.$id,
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
            'globalOverrides' => ['createTasks' => false],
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
