<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Setting, Task, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class DepartmentTaskRoutingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Customer::create(['id' => 'client-1', 'data' => ['name' => 'شركة تجريبية']]);
        $this->employee('manager', 'التصميم');
        $this->employee('photo', 'التصوير', 'Same Name');
        $this->employee('design', 'التصميم', 'Same Name');
        $this->employee('executive', 'الإدارة');
        $this->managers('manager');
        $this->signIn('manager', 'التصميم');
    }

    private function employee(string $id, string $department, ?string $name = null): void
    {
        Employee::create(['id' => $id, 'department' => $department, 'version' => 1,
            'data' => ['name' => $name ?? $id, 'department' => $department, 'active' => true]]);
    }

    private function managers(string $photo): void
    {
        Setting::updateOrCreate(['id' => 'department-managers'], [
            'value' => ['التصميم' => 'manager', 'التصوير' => $photo], 'version' => 1,
        ]);
    }

    private function signIn(string $id, string $department): void
    {
        $actor = User::create([
            'id' => 'user-'.$id, 'name' => $id, 'username' => 'user_'.$id, 'department' => $department,
            'role_id' => 'role_manager', 'employee_id' => $id, 'password' => 'Fixture-strong-password1',
            'active' => true, 'is_root' => false, 'must_change' => false, 'auth_version' => 1, 'version' => 1,
            'data' => ['moduleOverrides' => ['sales' => ['view' => true, 'list' => true]]],
        ]);
        $this->actingAs($actor)->withSession(['auth_version' => 1, 'last_activity' => time()]);
    }

    private function task(string $id, string $department = 'التصميم'): array
    {
        return ['id' => $id, 'title' => 'Fixture '.$id, 'department' => $department,
            'customerId' => 'client-1', 'customer' => 'شركة تجريبية',
            'status' => 'in_progress', 'employeeState' => 'new', 'assignmentMode' => 'manager'];
    }

    private function batch(array $operations)
    {
        return $this->postJson('/api/transactions', ['operations' => array_map(static fn ($op) =>
            ['resource' => 'tasks', 'action' => isset($op['_version']) ? 'update' : 'create',
                'id' => $op['id'], 'version' => $op['_version'] ?? null, 'data' => $op], $operations)],
            ['Idempotency-Key' => (string) Str::uuid()]);
    }

    public function test_self_assignment_does_not_follow_the_manager_into_the_receiving_department(): void
    {
        $this->postJson('/api/tasks', ['assigneeId' => 'manager', 'assignmentMode' => 'manager_self']
            + $this->task('SELF'))->assertCreated();
        $this->batch([['id' => 'SELF', '_version' => 1, 'department' => 'التصوير']])->assertStatus(422);
        $this->batch([['id' => 'SELF', '_version' => 1, 'department' => 'التصوير',
            'assignee' => '', 'assigneeId' => '', 'assignmentMode' => 'manager']])->assertOk();
        $task = Task::findOrFail('SELF');
        $this->assertSame('التصوير', $task->department);
        $this->assertNull($task->employee_id);
        $this->assertSame('manager', $task->data['assignmentMode']);
        $this->assertSame('', $task->data['assignee']);
    }

    public function test_same_manager_must_transfer_to_queue_then_assign_in_the_other_department(): void
    {
        $this->postJson('/api/tasks', $this->task('T'))->assertCreated();
        $this->patchJson('/api/tasks/T', ['_version' => 1, 'assigneeId' => 'photo'])->assertStatus(422);
        $this->patchJson('/api/tasks/T', ['_version' => 1, 'department' => 'التصوير', 'assigneeId' => 'photo'])->assertStatus(422);
        $this->batch([
            ['id' => 'T', '_version' => 1, 'department' => 'التصوير'],
            ['id' => 'T', '_version' => 2, 'assigneeId' => 'photo'],
        ])->assertStatus(422);
        $this->assertSame('التصميم', Task::findOrFail('T')->department);
        $this->patchJson('/api/tasks/T', ['_version' => 1, 'department' => 'التصوير', 'assignmentMode' => 'direct',
            'reviewManager' => 'old', 'returnedForRevision' => true])->assertOk()
            ->assertJsonPath('data.assignmentMode', 'manager')->assertJsonPath('data.employeeState', 'new')
            ->assertJsonPath('data.assigneeId', '')->assertJsonPath('data.reviewManager', '')
            ->assertJsonPath('data.returnedForRevision', false);
        $this->patchJson('/api/tasks/T', ['_version' => 2, 'assigneeId' => 'photo', 'assignmentMode' => 'manager_assigned'])
            ->assertOk()->assertJsonPath('data.assigneeId', 'photo');
    }

    public function test_replacing_manager_changes_eligible_assignees_without_rewriting_past_assignments(): void
    {
        foreach (['ASSIGNED', 'QUEUED'] as $id) $this->postJson('/api/tasks', $this->task($id, 'التصوير'))->assertCreated();
        $this->patchJson('/api/tasks/ASSIGNED', ['_version' => 1, 'assigneeId' => 'manager'])->assertOk();
        $this->managers('photo');
        $this->patchJson('/api/tasks/QUEUED', ['_version' => 1, 'assigneeId' => 'photo'])->assertForbidden();
        $this->signIn('photo', 'التصوير');
        $this->patchJson('/api/tasks/ASSIGNED', ['_version' => 2, 'description' => 'note'])->assertOk()
            ->assertJsonPath('data.assigneeId', 'manager');
        $this->patchJson('/api/tasks/QUEUED', ['_version' => 1, 'assigneeId' => 'manager'])->assertStatus(422);
        $this->patchJson('/api/tasks/QUEUED', ['_version' => 1, 'assigneeId' => 'photo'])->assertOk();
    }

    public function test_legacy_name_assignment_is_resolved_inside_the_task_department_only(): void
    {
        $this->postJson('/api/tasks', $this->task('NAME') + ['assignee' => 'Same Name'])->assertCreated()
            ->assertJsonPath('data.assigneeId', 'design');
        $this->employee('design-2', 'التصميم', 'Same Name');
        $this->postJson('/api/tasks', $this->task('AMBIGUOUS') + ['assignee' => 'Same Name'])->assertStatus(422);
        $this->postJson('/api/tasks', $this->task('EXACT') + ['assigneeId' => 'design-2'])->assertCreated();
    }

    public function test_administration_still_takes_a_direct_executor_and_unstaffed_departments_can_queue(): void
    {
        foreach (['ADMIN', 'QUEUE'] as $id) $this->postJson('/api/tasks', $this->task($id))->assertCreated();
        $this->batch([['id' => 'ADMIN', '_version' => 1, 'department' => 'الإدارة',
            'assignmentMode' => 'direct', 'assigneeId' => 'executive']])->assertOk();
        $this->assertSame('executive', Task::findOrFail('ADMIN')->employee_id);
        $this->batch([['id' => 'QUEUE', '_version' => 1, 'department' => 'المونتاج']])->assertOk();
        $this->assertSame('manager', Task::findOrFail('QUEUE')->data['assignmentMode']);
    }

    public function test_team_conversion_cannot_assign_members_of_another_department(): void
    {
        $this->postJson('/api/tasks', $this->task('ROOT'))->assertCreated();
        $split = function (string $department, string $employee) {
            $child = ['sharedRootTaskId' => 'ROOT', 'sharedDistributionChild' => true, 'sharedDepartment' => $department];
            return $this->batch([
                ['id' => 'ROOT', '_version' => 1, 'department' => 'المهمات', 'assignmentMode' => 'shared',
                    'sharedDistributionRoot' => true, 'sharedDistributionMode' => 'team'],
                ['parentTaskId' => 'ROOT', 'sharedNodeType' => 'department', 'sharedTeamContainer' => true,
                    'status' => 'shared_container', 'assignmentMode' => 'shared_team'] + $child + $this->task('UNIT', 'المهمات'),
                ['parentTaskId' => 'UNIT', 'sharedNodeType' => 'member', 'assigneeId' => $employee,
                    'assignmentMode' => 'manager_assigned'] + $child + $this->task('MEMBER', $department),
            ]);
        };
        $split('التصوير', 'photo')->assertStatus(422);
        $this->assertNull(Task::find('MEMBER'));
        $split('التصميم', 'design')->assertOk();
        $this->assertSame('design', Task::findOrFail('MEMBER')->employee_id);
    }

    public function test_department_split_queues_both_units_and_each_team_stays_in_its_unit(): void
    {
        $this->postJson('/api/tasks', $this->task('ROOT'))->assertCreated();
        $unit = ['parentTaskId' => 'ROOT', 'sharedNodeType' => 'department',
            'sharedDistributionChild' => true, 'sharedRootTaskId' => 'ROOT'];
        $this->batch([
            ['id' => 'ROOT', '_version' => 1, 'department' => 'المهمات', 'assignmentMode' => 'shared',
                'sharedDistributionRoot' => true, 'sharedDistributionMode' => 'departments'],
            ['sharedDepartment' => 'التصميم'] + $unit + $this->task('DESIGN'),
            ['sharedDepartment' => 'التصوير'] + $unit + $this->task('PHOTO', 'التصوير'),
        ])->assertOk();
        $this->assertNull(Task::findOrFail('PHOTO')->employee_id);
        $team = ['id' => 'DESIGN', '_version' => 1, 'department' => 'المهمات',
            'sharedTeamContainer' => true, 'status' => 'shared_container', 'assignmentMode' => 'shared_team'];
        $member = ['parentTaskId' => 'DESIGN', 'sharedNodeType' => 'member', 'assignmentMode' => 'manager_assigned'] + $unit;
        $this->batch([$team, ['sharedDepartment' => 'التصوير', 'assigneeId' => 'photo']
            + $member + $this->task('PERSON', 'التصوير')])->assertStatus(422);
        $this->batch([$team, ['sharedDepartment' => 'التصميم', 'assigneeId' => 'design']
            + $member + $this->task('PERSON')])->assertOk();
        $this->assertSame('design', Task::findOrFail('PERSON')->employee_id);
    }
}
