<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Setting, Task, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class DepartmentTaskRoutingTest extends TestCase
{
    use RefreshDatabase, \Tests\Concerns\AssignsSalesCustomers;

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
            // Routing fixtures create their own tasks before testing distribution.
            'data' => ['globalOverrides' => ['createGeneralTasks' => true],
                'moduleOverrides' => ['sales' => ['view' => true, 'list' => true]]],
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

    private function legacyAssignment(string $id, array $fields = []): Task
    {
        $data = $fields + ['assigneeId' => 'manager', 'assignee' => 'manager', 'assignmentMode' => 'direct']
            + $this->task($id);
        return Task::create(['id' => $id, 'department' => $data['department'], 'status' => $data['status'],
            'employee_id' => $data['assigneeId'], 'data' => $data, 'version' => 1]);
    }

    public function test_manager_by_id_or_name_and_department_transfers_wait_for_distribution(): void
    {
        Setting::findOrFail('department-managers')->update(['value' => [
            'التصميم' => 'manager', 'التصوير' => 'manager', 'الإدارة' => 'manager',
        ]]);
        foreach (['BY-ID' => ['assigneeId' => 'manager'], 'BY-NAME' => ['assignee' => 'manager']] as $id => $selection) {
            $this->postJson('/api/tasks', $selection + ['assignmentMode' => 'direct'] + $this->task($id))
                ->assertCreated()->assertJsonPath('data.assignmentMode', 'manager')
                ->assertJsonPath('data.assigneeId', '')->assertJsonPath('data.assignee', '');
            $this->assertNull(Task::findOrFail($id)->employee_id);
        }
        $this->batch([['id' => 'BY-ID', '_version' => 1, 'department' => 'التصوير', 'assigneeId' => 'manager',
            'assignmentMode' => 'manager_assigned']])->assertOk();
        $this->patchJson('/api/tasks/BY-NAME', ['_version' => 1, 'department' => 'الإدارة',
            'assignee' => 'manager', 'assignmentMode' => 'direct'])->assertOk()->assertJsonPath('data.assigneeId', '');
        foreach (['BY-ID' => 'التصوير', 'BY-NAME' => 'الإدارة'] as $id => $department) {
            $row = Task::findOrFail($id);
            $this->assertSame($department, $row->department);
            $this->assertNull($row->employee_id);
            $this->assertSame('manager', $row->data['assignmentMode']);
        }
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonCount(2, 'data.items')
            ->assertJsonFragment(['source' => 'التصوير'])->assertJsonFragment(['source' => 'الإدارة']);
        $this->patchJson('/api/tasks/BY-ID', ['_version' => 2, 'assigneeId' => 'photo',
            'assignmentMode' => 'manager_assigned'])->assertOk()->assertJsonPath('data.assigneeId', 'photo');
        $this->patchJson('/api/tasks/BY-NAME', ['_version' => 2, 'assigneeId' => 'executive',
            'assignmentMode' => 'direct'])->assertOk()->assertJsonPath('data.assigneeId', 'executive');
    }

    public function test_only_the_effective_manager_can_choose_self_from_an_existing_queue(): void
    {
        $claim = ['assigneeId' => 'manager', 'assignmentMode' => 'manager_self'];
        $this->postJson('/api/tasks', $claim + $this->task('BYPASS'))->assertUnprocessable();
        $this->postJson('/api/tasks', $this->task('WAIT'))->assertCreated();
        $this->signIn('design', 'التصميم');
        $this->patchJson('/api/tasks/WAIT', ['_version' => 1] + $claim)->assertForbidden();
        $this->patchJson('/api/tasks/WAIT', ['_version' => 1, 'assigneeId' => 'design'] + $claim)->assertForbidden();
        $this->patchJson('/api/tasks/WAIT', ['_version' => 1, 'assigneeId' => 'manager', 'assignmentMode' => 'direct'])
            ->assertOk()->assertJsonPath('data.assigneeId', '');
        $this->actingAs(User::findOrFail('user-manager'));
        $this->patchJson('/api/tasks/WAIT', ['_version' => 2] + $claim)->assertOk()->assertJsonPath('data.assignmentMode', 'manager_self');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.id', 'WAIT');
        $this->patchJson('/api/tasks/WAIT', ['_version' => 3, 'employeeState' => 'received'])->assertOk();
    }

    public function test_supervisor_role_in_same_department_is_not_the_effective_department_manager(): void
    {
        $this->signIn('design', 'التصميم');
        $this->postJson('/api/tasks', ['assigneeId' => 'design', 'assignmentMode' => 'direct'] + $this->task('SUPERVISOR'))
            ->assertCreated()->assertJsonPath('data.assigneeId', 'design')->assertJsonMissingPath('data.pendingManagerDistribution');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.id', 'SUPERVISOR');
        $this->patchJson('/api/tasks/SUPERVISOR', ['_version' => 1, 'employeeState' => 'received'])->assertOk();
        $this->patchJson('/api/tasks/SUPERVISOR', ['_version' => 2, 'assignmentMode' => 'manager_assigned',
            'assigneeId' => 'manager', 'employeeState' => 'new'])->assertOk()
            ->assertJsonPath('data.assigneeId', '')->assertJsonPath('data.assignmentMode', 'manager');
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonCount(0, 'data.items');
        $this->actingAs(User::findOrFail('user-manager'));
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.taskEvent', 'distribution');
    }

    public function test_old_direct_design_handoff_is_distributed_without_rewriting_or_duplicating_work(): void
    {
        $old = $this->legacyAssignment('HANDOFF', ['employeeState' => 'received',
            'keyAccountFlow' => ['status' => 'tracking', 'destination' => 'design'],
            'workTiming' => ['sessions' => [['workerId' => 'sender', 'durationMs' => 900]]]]);
        $this->getJson('/api/tasks/HANDOFF')->assertOk()->assertJsonPath('data.pendingManagerDistribution', true);
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/communication/counts')->assertOk()->assertJsonCount(0, 'data.assignedTasks');
        $inbox = '/api/r19/notifications';
        $notice = $this->getJson($inbox)->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.taskEvent', 'distribution')->json('data.items.0.id');
        $this->getJson($inbox)->assertOk()->assertJsonPath('data.items.0.id', $notice);
        $this->assertSame(1, $old->fresh()->version);
        $this->patchJson('/api/tasks/HANDOFF', ['_version' => 1, 'employeeState' => 'working',
            'pendingManagerDistribution' => false])->assertConflict();
        $this->patchJson('/api/tasks/HANDOFF', ['_version' => 1, 'assigneeId' => 'manager', 'assignmentMode' => 'manager_self',
            'employeeState' => 'new', 'pendingManagerDistribution' => true])->assertOk()
            ->assertJsonPath('data.assigneeId', 'manager')->assertJsonMissingPath('data.pendingManagerDistribution');
        $this->assertArrayNotHasKey('pendingManagerDistribution', $old->fresh()->data);
        $this->assertSame('tracking', $old->fresh()->data['keyAccountFlow']['status']);
        $this->getJson($inbox)->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.id', 'HANDOFF');
        $this->getJson('/api/communication/counts')->assertOk()->assertJsonCount(1, 'data.assignedTasks');
        $this->patchJson('/api/tasks/HANDOFF', ['_version' => 2, 'employeeState' => 'working'])->assertOk();
    }

    public function test_older_assignments_are_visible_only_to_the_right_manager_and_can_go_to_a_staff_member(): void
    {
        $this->legacyAssignment('EDIT', ['assignmentMode' => 'manager_assigned']);
        $this->legacyAssignment('OLD', ['assignmentMode' => null]);
        $this->getJson('/api/tasks/EDIT')->assertOk()->assertJsonPath('data.pendingManagerDistribution', true);
        $this->getJson('/api/tasks/OLD')->assertOk()->assertJsonPath('data.pendingManagerDistribution', true);
        $this->patchJson('/api/tasks/EDIT', ['_version' => 1, 'employeeState' => 'received'])->assertConflict();
        $this->patchJson('/api/tasks/EDIT', ['_version' => 1, 'assigneeId' => 'design', 'assignmentMode' => 'manager_assigned'])
            ->assertOk()->assertJsonPath('data.assigneeId', 'design');
        $this->signIn('design', 'التصميم');
        $this->getJson('/api/tasks/OLD')->assertOk()->assertJsonMissingPath('data.pendingManagerDistribution');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', 'EDIT');
    }

    public function test_active_work_special_workflows_and_explicit_self_selections_are_not_requeued(): void
    {
        foreach ([
            ['assignmentMode' => 'manager_self'], ['employeeState' => 'working'], ['employeeState' => 'paused'],
            ['employeeState' => 'submitted'], ['origin' => 'personal-task'], ['customerPackageId' => 'pkg'],
            ['socialFlow' => ['stage' => 'production']], ['keyAccountFlow' => ['status' => 'pending']],
            ['workTiming' => ['sessions' => [['workerId' => 'manager']]]], ['workTiming' => ['totalMs' => 5000]],
            ['returnedForRevision' => true],
            ['history' => [['type' => 'admin_task_takeover', 'toEmployeeId' => 'manager']]],
        ] as $index => $fields) {
            $row = $this->legacyAssignment('SKIP-'.$index, $fields);
            $this->getJson('/api/tasks/'.$row->id)->assertOk()->assertJsonMissingPath('data.pendingManagerDistribution');
        }
        $this->legacyAssignment('RESTRICTED');
        $manager = User::findOrFail('user-manager');
        $manager->update(['data' => ['moduleOverrides' => ['design' => ['assign' => false]]]]);
        $this->actingAs($manager->fresh());
        $this->getJson('/api/tasks/RESTRICTED')->assertOk()->assertJsonMissingPath('data.pendingManagerDistribution');
    }

    public function test_department_distribution_is_independent_of_the_general_tasks_section(): void
    {
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.canOpenTasksSection', false)
            ->assertJsonPath('data.canTrackCompanyTasks', false);
        $this->getJson('/api/tasks?view=main')->assertForbidden();
        $this->getJson('/api/task-views/company')->assertForbidden();

        $this->postJson('/api/tasks', $this->task('LOCAL'))->assertCreated();
        $manager = User::findOrFail('user-manager');
        $manager->update(['data' => [...$manager->data, 'globalOverrides' => []]]);
        $this->actingAs($manager->fresh());
        $this->postJson('/api/tasks', $this->task('ANOTHER'))->assertForbidden();
        $this->patchJson('/api/tasks/LOCAL', ['_version' => 1, 'assigneeId' => 'design',
            'assignmentMode' => 'manager_assigned'])->assertOk()->assertJsonPath('data.assigneeId', 'design');
        $this->getJson('/api/tasks/LOCAL')->assertOk()->assertJsonPath('data.assigneeId', 'design');
    }

    public function test_distribution_notice_is_immediate_read_once_and_renewed_only_after_reentry(): void
    {
        $inbox = '/api/r19/notifications';
        $counts = '/api/communication/counts';
        $start = $this->getJson($counts)->assertOk()->json('data.notificationVersion');
        $this->postJson('/api/tasks', $this->task('QUEUE'))->assertCreated();
        $version = $this->getJson($counts)->assertOk()->assertJsonCount(0, 'data.assignedTasks')
            ->json('data.notificationVersion');
        $this->assertGreaterThan($start, $version);
        $first = $this->getJson($inbox)->assertOk()->assertJsonPath('data._version', $version)
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.unread', 1)
            ->assertJsonPath('data.items.0.taskEvent', 'distribution')->assertJsonPath('data.items.0.taskId', 'QUEUE')
            ->assertJsonPath('data.items.0.source', 'التصميم')->assertJsonPath('data.items.0.customer', 'شركة تجريبية')
            ->json('data.items.0');
        $this->getJson($inbox)->assertOk()->assertJsonPath('data._version', $version);
        $ack = $inbox.'/'.$first['id'].'/acknowledge';
        $this->postJson($ack, ['requestId' => 'distribution-read-01'])->assertOk()->assertJsonPath('data.inbox.unread', 0);
        $this->patchJson('/api/tasks/QUEUE', ['_version' => 1, 'title' => 'عنوان جديد'])->assertOk();
        $this->getJson($inbox)->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.unread', 0)
            ->assertJsonPath('data.items.0.id', $first['id'])->assertJsonPath('data.items.0.createdAt', $first['createdAt'])
            ->assertJsonPath('data.items.0.title', 'مهمة بانتظار التوزيع: عنوان جديد');
        $this->patchJson('/api/tasks/QUEUE', ['_version' => 2, 'department' => 'التصوير'])->assertOk();
        $this->getJson($inbox)->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.source', 'التصوير')
            ->assertJsonPath('data.unread', 1);
        $this->patchJson('/api/tasks/QUEUE', ['_version' => 3, 'department' => 'التصميم'])->assertOk();
        $second = $this->getJson($inbox)->assertOk()->assertJsonPath('data.unread', 1)
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.source', 'التصميم')->json('data');
        $this->assertNotSame($first['id'], $second['items'][0]['id']);
        $this->postJson($ack, ['requestId' => 'distribution-read-02'])->assertNotFound();
        $this->patchJson('/api/tasks/QUEUE', ['_version' => 4, 'assigneeId' => 'design', 'assignmentMode' => 'manager_assigned'])->assertOk();
        $this->assertGreaterThan($second['_version'], $this->getJson($counts)->assertOk()->json('data.notificationVersion'));
        $this->getJson($inbox)->assertOk()->assertJsonPath('data.items', []);
    }

    public function test_hr_sees_the_same_approver_for_marketing_and_publishing_without_renaming_the_employee(): void
    {
        $this->employee('lead', 'التسويق', 'اسم السجل الوظيفي');
        $this->signIn('lead', 'التسويق');
        User::findOrFail('user-lead')->update(['name' => 'اسم حساب المدير']);
        Setting::findOrFail('department-managers')->update(['value' => [
            'التسويق' => 'lead', 'النشر' => 'lead', 'التصميم' => 'manager',
        ]]);

        $this->employee('hr', 'الموارد البشرية');
        $this->signIn('hr', 'الموارد البشرية');
        $hr = User::findOrFail('user-hr');
        $hr->update(['data' => ['moduleOverrides' => ['hr' => ['view' => true, 'edit' => true]]]]);
        $this->actingAs($hr->fresh())->getJson('/api/bootstrap?section=hr&tasks=omit')->assertOk()
            ->assertJsonPath('data.state.departmentManagers.التسويق', 'lead')
            ->assertJsonPath('data.state.departmentManagers.النشر', 'lead')
            ->assertJsonMissingPath('data.state.departmentManagers.السوشال ميديا')
            ->assertJsonPath('data.departmentManagerCoverage.managerDisplayNames', ['lead' => 'اسم حساب المدير']);
        $this->assertSame('اسم السجل الوظيفي', Employee::findOrFail('lead')->data['name']);

        $hr->update(['data' => ['moduleOverrides' => ['hr' => ['view' => true, 'edit' => false]]]]);
        $this->actingAs($hr->fresh())->getJson('/api/bootstrap?section=hr&tasks=omit')->assertOk()
            ->assertJsonCount(0, 'data.departmentManagerCoverage.managerDisplayNames');
    }

    public function test_package_distribution_tracks_remaining_deliverables_for_the_effective_social_manager(): void
    {
        $inbox = '/api/r19/notifications';
        $id = (string) Str::ulid();
        Setting::create(['id' => '_mosh_private_customer_package_'.$id, 'version' => 1, 'value' => [
            'id' => $id, 'name' => 'باقة تجريبية', 'number' => 'PKG-000001', 'customerId' => 'client-1',
            'targets' => ['post' => 1, 'reel' => 1, 'story' => 0], 'createdAt' => now()->toIso8601String(),
            'budget' => '100.00', 'notes' => 'internal',
        ]]);
        $this->employee('social-manager', 'التسويق');
        $this->signIn('social-manager', 'التسويق');
        $actor = User::findOrFail('user-social-manager');
        $rights = ['view' => true, 'list' => true, 'details' => true, 'create' => true];
        $actor->update(['data' => ['moduleOverrides' => ['marketing' => $rights]]]);
        $this->actingAs($actor->fresh());
        $this->getJson($inbox)->assertOk()->assertJsonPath('data.items', []);
        Setting::findOrFail('department-managers')->update(['value' => ['التسويق' => 'social-manager']]);
        $notice = $this->getJson($inbox)->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.type', 'customer-package-distribution')
            ->assertJsonPath('data.items.0.sourceId', $id)->assertJsonPath('data.items.0.details.pendingCount', 2)
            ->assertJsonMissing(['budget' => '100.00'])->assertJsonMissing(['notes' => 'internal'])->json('data.items.0.id');
        $this->postJson($inbox.'/'.$notice.'/acknowledge', ['requestId' => 'package-read-01'])
            ->assertOk()->assertJsonPath('data.inbox.unread', 0);
        foreach (['post', 'reel'] as $type) {
            Task::create(['id' => $type, 'version' => 1, 'status' => 'in_progress', 'department' => 'التصميم',
                'employee_id' => 'design', 'data' => $this->task($type) + [
                    'assigneeId' => 'design', 'customerPackageId' => $id, 'packageItemType' => $type,
                ]]);
            if ($type === 'post') {
                $this->getJson($inbox)->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.unread', 0)
                    ->assertJsonPath('data.items.0.id', $notice)->assertJsonPath('data.items.0.details.pendingCount', 1);
            }
        }
        $this->getJson($inbox)->assertOk()->assertJsonPath('data.items', []);
        Task::findOrFail('post')->update(['status' => 'cancelled']);
        $this->getJson($inbox)->assertOk()->assertJsonPath('data.items.0.details.pendingCount', 1);
        $rights['details'] = false;
        $actor->update(['data' => ['moduleOverrides' => ['marketing' => $rights]]]);
        $this->actingAs($actor->fresh());
        $this->getJson($inbox)->assertOk()->assertJsonPath('data.items', []);
    }

    public function test_last_package_item_keeps_a_distribution_alert_when_created_by_its_own_manager(): void
    {
        $inbox = '/api/r19/notifications';
        $this->postJson('/api/tasks', $this->task('ORDINARY'))->assertCreated();
        $this->patchJson('/api/tasks/ORDINARY', ['_version' => 1, 'assigneeId' => 'manager',
            'assignmentMode' => 'manager_self'])->assertOk();
        $this->getJson($inbox)->assertOk()->assertJsonPath('data.items', []);

        $this->employee('sales', 'المبيعات');
        $this->signIn('sales', 'المبيعات');
        $this->assignSalesCustomer(auth()->user(), 'client-1');
        $id = $this->postJson('/api/customer-packages', [
            'name' => 'باقة واحدة', 'customerId' => 'client-1', 'budget' => '50.00', 'currency' => 'USD',
            'targets' => ['post' => 1, 'reel' => 0, 'story' => 0], 'requestId' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $this->employee('key', 'التسويق');
        $this->signIn('key', 'التسويق');
        config(['mosh.key_account_task_accounts' => ['user-key' => 'key']]);
        $this->employee('social-manager', 'التسويق');
        $this->signIn('social-manager', 'التسويق');
        Setting::findOrFail('department-managers')->update(['value' => [
            'النشر' => 'social-manager', 'التسويق' => 'social-manager',
        ]]);
        $this->getJson($inbox)->assertOk()->assertJsonPath('data.items.0.type', 'customer-package-distribution');
        $this->postJson('/api/tasks', $this->task('LAST', 'التسويق') + [
            'customerPackageId' => $id, 'packageItemType' => 'post',
        ])->assertCreated();
        $task = Task::findOrFail('LAST');
        $this->assertSame('distribution', $task->data['socialFlow']['stage']);
        $this->assertSame('social-manager', $task->employee_id);
        $notice = $this->getJson($inbox)->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.taskId', 'LAST')->assertJsonPath('data.items.0.taskEvent', 'assignment')
            ->assertJsonPath('data.items.0.title', 'مهمة بانتظار التوزيع: Fixture LAST')->json('data.items.0.id');
        $this->postJson($inbox.'/'.$notice.'/acknowledge', ['requestId' => (string) Str::uuid()])->assertOk();
        $this->getJson($inbox)->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $notice)->assertJsonPath('data.unread', 0);
        $this->postJson('/api/r34/social-subtasks/LAST', [
            'command' => 'distribute', 'employeeIds' => ['key'], 'version' => $task->version,
            'requestId' => (string) Str::uuid(),
        ])->assertOk();
        $this->getJson($inbox)->assertOk()->assertJsonPath('data.items', []);
        $this->actingAs(User::findOrFail('user-key'));
        $this->getJson($inbox)->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.taskId', 'LAST');
    }

    public function test_only_current_manager_with_distribution_rights_sees_existing_queue(): void
    {
        $inbox = '/api/r19/notifications';
        $this->postJson('/api/tasks', $this->task('PHOTO', 'التصوير'))->assertCreated();
        $this->postJson('/api/tasks', $this->task('DESIGN'))->assertCreated();
        $this->getJson($inbox)->assertOk()->assertJsonCount(2, 'data.items');
        $this->managers('photo');
        $this->getJson($inbox)->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.taskId', 'DESIGN');
        $this->signIn('photo', 'التصوير');
        $this->getJson($inbox)->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.taskId', 'PHOTO');
        $actor = User::findOrFail('user-photo');
        foreach (['view', 'list', 'details', 'assign'] as $permission) {
            $actor->update(['data' => ['moduleOverrides' => ['photo' => [$permission => false]]]]);
            $this->actingAs($actor->fresh());
            $this->getJson($inbox)->assertOk()->assertJsonPath('data.items', []);
        }
        $actor->update(['data' => []]);
        $this->actingAs($actor->fresh());
        $this->getJson($inbox)->assertOk()->assertJsonCount(1, 'data.items');
        $this->signIn('design', 'التصميم');
        $this->getJson($inbox)->assertOk()->assertJsonPath('data.items', []);
    }

    public function test_acting_manager_inherits_pending_work_only_during_approved_leave(): void
    {
        $inbox = '/api/r19/notifications';
        $this->postJson('/api/tasks', $this->task('BACKUP'))->assertCreated();
        $this->getJson($inbox)->assertOk()->assertJsonCount(1, 'data.items');
        $primary = User::findOrFail('user-manager');
        $lead = Employee::findOrFail('manager');
        $this->signIn('design', 'التصميم');
        $backup = User::findOrFail('user-design');
        $backup->update(['role_id' => 'role_employee', 'data' => []]);
        $this->actingAs($backup->fresh());
        Setting::create(['id' => '_hr_department_manager_backups', 'value' => ['التصميم' => 'design'], 'version' => 1]);
        $this->getJson($inbox)->assertOk()->assertJsonPath('data.items', []);
        $date = now(config('app.timezone'))->toDateString();
        $lead->update(['data' => [...$lead->data, 'leaveRecords' => [
            ['status' => 'approved', 'startDate' => $date, 'endDate' => $date],
        ]]]);
        $notice = $this->getJson($inbox)->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.taskId', 'BACKUP')->json('data.items.0.id');
        $this->actingAs($primary);
        $this->getJson($inbox)->assertOk()->assertJsonPath('data.items', []);
        $lead->update(['data' => [...$lead->data, 'leaveRecords' => []]]);
        $this->actingAs($backup->fresh());
        $this->postJson($inbox.'/'.$notice.'/acknowledge', ['requestId' => 'backup-ended-01'])->assertNotFound();
        $this->getJson($inbox)->assertOk()->assertJsonPath('data.items', []);
        $this->actingAs($primary->fresh());
        $this->getJson($inbox)->assertOk()->assertJsonPath('data.items.0.taskId', 'BACKUP');
    }

    public function test_closed_hidden_and_already_assigned_rows_do_not_create_distribution_notices(): void
    {
        foreach ([
            ['status' => 'completed'], ['status' => 'cancelled'], ['deletedAt' => '2026-01-01'],
            ['employeeState' => 'submitted'], ['employeeState' => 'finished'], ['assignee' => 'Legacy assignee'],
            ['sharedDistributionRoot' => true], ['sharedTeamContainer' => true], ['sharedNodeType' => 'team'],
            ['socialFlow' => ['stage' => 'approval']], ['origin' => 'personal-task'],
        ] as $i => $attributes) {
            $data = $attributes + $this->task('HIDDEN'.$i);
            Task::create(['id' => $data['id'], 'department' => $data['department'], 'status' => $data['status'],
                'version' => 1, 'data' => $data]);
        }
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonMissing(['taskEvent' => 'distribution']);
    }

    public function test_self_assignment_does_not_follow_the_manager_into_the_receiving_department(): void
    {
        $this->postJson('/api/tasks', $this->task('SELF'))->assertCreated();
        $this->patchJson('/api/tasks/SELF', ['_version' => 1, 'assigneeId' => 'manager',
            'assignmentMode' => 'manager_self'])->assertOk();
        $this->batch([['id' => 'SELF', '_version' => 2, 'department' => 'التصوير']])->assertStatus(422);
        $this->batch([['id' => 'SELF', '_version' => 2, 'department' => 'التصوير',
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
        $this->patchJson('/api/tasks/ASSIGNED', ['_version' => 1, 'assigneeId' => 'manager', 'assignmentMode' => 'manager_self'])->assertOk();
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
        $notices = $this->getJson('/api/r19/notifications')->assertOk()->assertJsonCount(2, 'data.items')
            ->json('data.items');
        $this->assertEqualsCanonicalizing(['DESIGN', 'PHOTO'], array_column($notices, 'taskId'));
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
