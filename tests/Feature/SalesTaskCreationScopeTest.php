<?php

namespace Tests\Feature;

use App\Models\{Employee, Task, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class SalesTaskCreationScopeTest extends TestCase
{
    use RefreshDatabase;

    private const TARGETS = ['التصميم', 'المشتريات', 'التسويق'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function signInAs(string $id, string $employeeId, string $username, string $department = 'المبيعات'): void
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

    public function test_creation_is_restricted_to_verified_sales_identity_and_does_not_change_other_task_edits(): void
    {
        $this->signInAs('other-sales', 'OTHER-EMPLOYEE', 'other_sales');
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.taskCreationDepartments', null);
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

        // A renamed account keeps the restriction via its linked employee ID.
        $this->signInAs('restricted-sales', 'EMP/00496', 'renamed_login');
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.taskCreationDepartments', self::TARGETS);
        foreach (self::TARGETS as $index => $department) {
            $this->postJson('/api/tasks', $this->task('ALLOWED-'.$index, $department))->assertCreated();
        }
        $this->postJson('/api/tasks', $this->task('OUTSIDE-SALES', 'المبيعات'))->assertForbidden();
        $this->postJson('/api/tasks', $this->task('OUTSIDE-CHILD', 'التصوير', ['parentTaskId' => 'EXISTING-SALES']))->assertForbidden();
        $this->postJson('/api/tasks', $this->task('ALLOWED-CHILD', 'التصميم', ['parentTaskId' => 'EXISTING-SALES']))->assertCreated();
        $this->postJson('/api/tasks', $this->task('DIRECT-ASSIGNEE', 'التصميم', [
            'assignmentMode' => 'direct',
            'assigneeId' => 'DESIGN-ASSIGNEE',
        ]))->assertForbidden();
        $this->postJson('/api/tasks', $this->task('ASSIGNEE-NAME-ONLY', 'التصميم', [
            'parentTaskId' => 'EXISTING-SALES',
            'assignee' => 'Design employee',
        ]))->assertForbidden();
        $this->patchJson('/api/tasks/EXISTING-SALES', ['_version' => 1, 'description' => 'Updated existing task'])->assertOk();

        foreach (['OUTSIDE-SALES', 'OUTSIDE-CHILD', 'DIRECT-ASSIGNEE', 'ASSIGNEE-NAME-ONLY'] as $id) {
            $this->assertDatabaseMissing('tasks', ['id' => $id]);
        }

        $this->signInAs('design-manager', 'DESIGN-MANAGER', 'design_manager', 'التصميم');
        $this->patchJson('/api/tasks/ALLOWED-0', [
            '_version' => 1,
            'assigneeId' => 'DESIGN-ASSIGNEE',
            'assignmentMode' => 'manager_assigned',
        ])->assertOk()->assertJsonPath('data.assigneeId', 'DESIGN-ASSIGNEE');
    }

    public function test_shared_batch_allows_real_routing_containers_and_rolls_back_disallowed_targets(): void
    {
        // The exact login keeps the intended scope if the identity was migrated to a different employee ID.
        $this->signInAs('migrated-sales', 'MIGRATED-EMPLOYEE', 'احمد_ديب');
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.taskCreationDepartments', self::TARGETS);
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
            $this->task('GOOD-PURCHASES', 'المشتريات', $childData('GOOD-ROOT', 'المشتريات')),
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
        ], 'denied-team-fixture')->assertForbidden();
        $this->postJson('/api/tasks', $this->task('PERSON-MEMBER', 'التصميم', array_replace($childData('GOOD-ROOT', 'التصميم'), [
            'parentTaskId' => 'GOOD-DESIGN',
            'sharedNodeType' => 'member',
        ])))->assertForbidden();

        $this->batch([
            $this->task('BAD-ROOT', 'المهمات', $rootData),
            $this->task('BAD-DESIGN', 'التصميم', $childData('BAD-ROOT', 'التصميم')),
            $this->task('BAD-SALES', 'المبيعات', $childData('BAD-ROOT', 'المبيعات')),
        ], 'denied-shared-fixture')->assertForbidden();
        $this->postJson('/api/tasks', $this->task('ORPHAN-ROOT', 'المهمات', $rootData))->assertForbidden();
        foreach (['BAD-ROOT', 'BAD-DESIGN', 'BAD-SALES', 'ORPHAN-ROOT', 'TEAM-ROOT', 'TEAM-DESIGN',
            'TEAM-PURCHASES', 'TASK-TEAM-DESIGN-1', 'TASK-TEAM-DESIGN-2', 'PERSON-MEMBER'] as $id) {
            $this->assertDatabaseMissing('tasks', ['id' => $id]);
        }
    }
}

