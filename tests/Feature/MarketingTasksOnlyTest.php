<?php

namespace Tests\Feature;

use App\Models\{Employee, Setting, Task, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class MarketingTasksOnlyTest extends TestCase
{
    use RefreshDatabase;

    private const HIDDEN = [
        'taskScope' => 'mine',
        'moduleOverrides' => [
            'marketing' => ['view' => false, 'running' => false, 'list' => false, 'details' => false, 'status' => false],
            'social' => ['view' => true, 'running' => true, 'list' => false, 'details' => true, 'status' => true],
        ],
    ];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    private function signIn(array $settings = self::HIDDEN): User
    {
        $this->seed();
        Employee::create(['id' => 'staff', 'department' => 'التسويق',
            'data' => ['name' => 'Employee', 'department' => 'التسويق', 'active' => true]]);
        $user = User::create([
            'id' => 'staff-user', 'employee_id' => 'staff', 'department' => 'التسويق',
            'name' => 'Employee', 'username' => 'staff', 'password' => 'Fixture-only-employee!',
            'active' => true, 'must_change' => false, 'auth_version' => 1, 'role_id' => 'role_employee',
            'data' => $settings,
        ]);
        $this->actingAs($user)->withSession(['auth_version' => 1, 'last_activity' => time()]);
        return $user;
    }

    private function work(string $id, array $fields = []): Task
    {
        $data = $fields + ['title' => $id, 'department' => 'التسويق', 'status' => 'in_progress',
            'assigneeId' => 'staff', 'assignee' => 'Employee', 'employeeState' => 'new'];
        return Task::create(['id' => $id, 'department' => $data['department'], 'version' => 1,
            'employee_id' => $data['assigneeId'], 'status' => $data['status'], 'data' => $data]);
    }

    public function test_hidden_section_exposes_only_current_assignments_without_granting_module_access(): void
    {
        $user = $this->signIn();
        // HR has moved the employee, but the account and the directory index still carry the previous label.
        $user->update(['department' => 'السوشال ميديا']);
        Employee::whereKey('staff')->update(['department' => 'السوشال ميديا']);
        Employee::create(['id' => 'colleague', 'department' => 'التسويق',
            'data' => ['name' => 'Colleague', 'department' => 'التسويق', 'active' => true]]);
        $this->actingAs($user->fresh());
        $this->work('ordinary');
        foreach ([
            'other' => ['assigneeId' => 'colleague', 'assignee' => 'Colleague'], 'closed' => ['status' => 'completed'],
            'archived' => ['archivedAt' => now()->toIso8601String()], 'container' => ['sharedTeamContainer' => true],
            'restricted' => ['socialFlow' => ['stage' => 'production_assignment']],
        ] as $id => $fields) $this->work($id, $fields);

        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.marketingTasksOnly', true)
            ->assertJsonPath('data.effectivePermissions.modules.marketing.view', false);
        $this->getJson('/api/bootstrap?section=marketing&tasks=mine')->assertOk()
            ->assertJsonPath('data.user.marketingTasksOnly', true)
            ->assertJsonCount(1, 'data.state.salesTasks')->assertJsonPath('data.state.salesTasks.0.id', 'ordinary');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', 'ordinary');
        $this->getJson('/api/communication/counts')->assertOk()->assertJsonCount(1, 'data.assignedTasks')
            ->assertJsonPath('data.assignedTasks.0.id', 'ordinary');
        $this->getJson('/api/tasks')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/tasks/other')->assertNotFound();
        $this->getJson('/api/marketing/task-tracking')->assertForbidden();
        $this->getJson('/api/customer-packages')->assertForbidden();
        $this->patchJson('/api/tasks/ordinary', ['_version' => 1, 'title' => 'Changed'])->assertForbidden();
        $this->patchJson('/api/tasks/ordinary', ['_version' => 1, 'employeeState' => 'working'])->assertOk();
        $this->patchJson('/api/tasks/ordinary', ['_version' => 2, 'employeeState' => 'submitted',
            'marketingApprovalIntent' => 'finish'])->assertOk()->assertJsonPath('data.marketingApprovalIntent', 'finish');
        $this->getJson('/api/tasks')->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame(self::HIDDEN, $user->fresh()->data);
    }

    public function test_no_override_of_custom_denials_or_access_after_a_transfer(): void
    {
        $user = $this->signIn(['moduleOverrides' => ['marketing' => ['view' => false, 'status' => false]]]);
        $this->work('ordinary');
        $this->getJson('/api/tasks/ordinary')->assertOk();
        $this->patchJson('/api/tasks/ordinary', ['_version' => 1, 'employeeState' => 'working'])->assertForbidden();
        $employee = $user->employee;
        $employee->update(['data' => ['department' => 'التصميم'] + $employee->data]);
        $this->actingAs($user->fresh());
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.marketingTasksOnly', false);
        $this->getJson('/api/tasks/ordinary')->assertNotFound();
    }

    public function test_current_employee_gets_assigned_view_but_manager_keeps_department_navigation(): void
    {
        $user = $this->signIn([]);
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.marketingTasksOnly', true);
        Setting::findOrFail('department-managers')->update(['value' => ['التسويق' => 'staff']]);
        $this->actingAs($user->fresh());
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.marketingTasksOnly', false);
    }
}
