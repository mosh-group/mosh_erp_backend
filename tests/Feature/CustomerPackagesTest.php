<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Task, User};
use App\Services\R34\Hierarchy;
use App\Support\R19Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class CustomerPackagesTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/customer-packages';
    private const PACKAGE = [
        'name' => 'إدارة الصفحة', 'customerId' => 'client-1', 'budget' => '250.50', 'currency' => 'USD',
        'targets' => ['post' => 2, 'reel' => 1, 'story' => 0], 'notes' => 'شهر كانون الأول',
        'requestId' => 'package-create-01',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Customer::create(['id' => 'client-1', 'data' => ['name' => 'شركة تجريبية', 'active' => true]]);
        Customer::create(['id' => 'client-2', 'data' => ['name' => 'شركة أخرى', 'active' => true]]);
    }

    private function login(string $department = 'الإدارة', string $role = 'role_admin', array $data = []): User
    {
        $id = 'user-'.User::count();
        $employee = Employee::create([
            'id' => 'employee-'.$id, 'department' => $department,
            'data' => ['name' => $id, 'department' => $department, 'active' => true, 'employmentStatus' => 'active'],
        ]);
        $actor = User::create([
            'id' => $id, 'name' => $id, 'username' => $id, 'employee_id' => $employee->id,
            'department' => $department, 'password' => 'Fixture-password-123!', 'role_id' => $role,
            'auth_version' => 1, 'active' => true, 'must_change' => false, 'is_root' => $role === 'app_programmer',
            'data' => $data,
        ]);
        $this->actingAs($actor)->withSession(['auth_version' => 1, 'last_activity' => time()]);
        return $actor;
    }

    private function createPackage(): string
    {
        return $this->postJson(self::API, self::PACKAGE)->assertCreated()->json('data.id');
    }

    private function task(string $id, ?string $package = null, string $type = 'reel'): array
    {
        return [
            'id' => $id, 'title' => 'إنتاج '.$id, 'department' => 'التسويق', 'customer' => 'شركة تجريبية',
            'customerId' => 'client-1', 'status' => 'in_progress', 'employeeState' => 'new',
            'assignmentMode' => 'manager', 'notes' => 'نص خاص بالمهمة',
        ] + ($package ? ['customerPackageId' => $package, 'packageItemType' => $type] : []);
    }

    private function batch(array $tasks, string $key)
    {
        return $this->postJson('/api/transactions', ['operations' => array_map(static fn ($task) => [
            'resource' => 'tasks', 'action' => 'create', 'data' => $task,
        ], $tasks)], ['Idempotency-Key' => $key]);
    }

    public function test_private_agreements_are_idempotent_and_keep_customer_identity(): void
    {
        $actor = $this->login('المبيعات', 'role_manager');
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.customerPackagePermissions',
            ['view' => true, 'create' => true, 'link' => false]);
        $id = $this->createPackage();
        $this->postJson(self::API, self::PACKAGE)->assertCreated()->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.number', 'PKG-000001')->assertJsonPath('data.customer', 'شركة تجريبية')
            ->assertJsonPath('data.createdBy', $actor->name)->assertJsonPath('data.tasks', [])
            ->assertJsonPath('data.budget', '250.50')->assertJsonPath('data.counts.reel.created', 0);
        $this->postJson(self::API, ['budget' => '511'] + self::PACKAGE)->assertConflict();
        $this->postJson(self::API, ['budget' => '000000', 'requestId' => 'second-package'] + self::PACKAGE)
            ->assertCreated()->assertJsonPath('data.number', 'PKG-000002')->assertJsonPath('data.budget', '0.00');
        $this->getJson(self::API)->assertOk()->assertJsonCount(2, 'data.items')->assertJsonMissingPath('data.items.0.tasks');
        $this->assertDatabaseCount('tasks', 0);
        $this->assertDatabaseCount('invoices', 0);
        $this->postJson('/api/tasks', $this->task('sales', $id))->assertForbidden();

        $this->login('تكنولوجيا المعلومات', 'app_programmer');
        $this->getJson('/api/settings/_mosh_private_customer_package_'.$id)->assertNotFound();
        $this->getJson('/api/bootstrap')->assertOk()->assertDontSee($id);
        $this->deleteJson('/api/customers/client-1', ['_version' => 1])->assertConflict();
        $this->patchJson('/api/customers/client-1', ['_version' => 1, 'name' => 'الاسم الجديد'])->assertOk();
        $this->getJson(self::API.'/'.$id)->assertOk()->assertJsonPath('data.customer', 'الاسم الجديد');
    }

    public function test_validation_rejects_bad_amounts_targets_and_archived_or_missing_customers(): void
    {
        $this->login();
        Customer::findOrFail('client-2')->update(['data' => ['name' => 'مؤرشف', 'active' => false]]);
        foreach ([
            ['name' => '  '], ['budget' => '-1'], ['budget' => '0.001'], ['currency' => 'OTHER'],
            ['targets' => ['post' => 0, 'reel' => 0, 'story' => 0]],
            ['targets' => ['post' => 2, 'reel' => -1, 'story' => 0]],
            ['targets' => ['post' => true, 'reel' => 1, 'story' => 0]],
            ['targets' => ['post' => 1, 'reel' => 1, 'story' => 0, 'extra' => 1]],
            ['customerId' => 'missing'], ['customerId' => 'client-2'],
        ] as $invalid) {
            $this->postJson(self::API, $invalid + self::PACKAGE)->assertUnprocessable();
        }
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.items', []);
    }

    public function test_task_creator_can_create_without_browsing_packages_or_linking_deliverables(): void
    {
        $this->login('السوشال ميديا', 'role_employee', [
            'globalOverrides' => ['createTasks' => true],
            'moduleOverrides' => ['social' => ['view' => true]],
        ]);
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.customerPackagePermissions',
            ['view' => false, 'create' => true, 'link' => false]);
        $id = $this->createPackage();
        $this->postJson(self::API, self::PACKAGE)->assertCreated()->assertJsonPath('data', ['id' => $id]);
        $this->getJson(self::API)->assertForbidden();
        $this->getJson(self::API.'/'.$id)->assertForbidden();
        $this->postJson('/api/tasks', $this->task('no-link', $id))->assertForbidden();
        $this->login('السوشال ميديا', 'role_employee', ['globalOverrides' => ['createTasks' => false]]);
        $this->postJson(self::API, self::PACKAGE)->assertForbidden();
        $this->login();
        $this->getJson(self::API)->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.id', $id);
    }

    public function test_access_depends_on_actual_department_and_task_access_is_not_extended(): void
    {
        $this->login();
        $id = $this->createPackage();
        $this->login('التسويق', 'role_manager', ['globalOverrides' => ['createTasks' => false]]);
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.customerPackagePermissions',
            ['view' => true, 'create' => false, 'link' => true]);
        $this->postJson(self::API, self::PACKAGE)->assertForbidden();
        $this->postJson('/api/tasks', $this->task('private', $id))->assertCreated();
        $this->getJson(self::API.'/'.$id)->assertOk()->assertJsonPath('data.tasks.0.canOpen', true)
            ->assertJsonPath('data.tasks.0.title', 'إنتاج private')->assertJsonMissingPath('data.tasks.0.notes');

        $this->login('المحاسبة', 'role_manager', ['globalOverrides' => ['createTasks' => false]]);
        $this->getJson(self::API.'/'.$id)->assertOk()->assertJsonPath('data.tasks.0.canOpen', false)
            ->assertJsonPath('data.tasks.0.title', '')->assertJsonPath('data.counts.reel.created', 1);
        $this->getJson('/api/tasks/private')->assertNotFound();
        $this->postJson(self::API, self::PACKAGE)->assertForbidden();
        $this->postJson('/api/tasks', $this->task('accounting', $id))->assertForbidden();
        $this->login('التصميم', 'role_admin');
        $this->getJson(self::API)->assertForbidden();
        $this->getJson(self::API.'/'.$id)->assertForbidden();
        $this->login('المبيعات', 'role_manager', ['moduleOverrides' => ['sales' => ['view' => false]]]);
        $this->getJson(self::API)->assertForbidden();
        $this->login('التسويق', 'role_manager', [
            'globalOverrides' => ['createTasks' => false], 'moduleOverrides' => ['design' => ['create' => false]],
        ]);
        $this->postJson('/api/tasks', ['department' => 'التصميم'] + $this->task('blocked', $id, 'post'))->assertForbidden();
    }

    public function test_link_is_immutable_and_quota_is_atomic_for_batches_and_retries(): void
    {
        $this->login();
        $id = $this->createPackage();
        $this->postJson('/api/tasks', $this->task('ordinary'))->assertCreated();
        $this->patchJson('/api/tasks/ordinary', ['_version' => 1, 'customerPackageId' => $id, 'packageItemType' => 'post'])
            ->assertForbidden();
        foreach ([
            ['customerId' => 'client-2'], ['customer' => 'شركة أخرى'], ['customerPackageId' => null],
            ['packageItemType' => 'video'], ['parentTaskId' => 'ordinary'], ['status' => 'completed'],
        ] as $invalid) {
            $this->postJson('/api/tasks', $invalid + $this->task('invalid', $id))->assertUnprocessable();
        }
        $this->postJson('/api/tasks', $this->task('zero', $id, 'story'))->assertConflict();
        $this->batch([$this->task('first', $id), $this->task('second', $id)], 'over-quota')->assertConflict();
        $this->assertDatabaseCount('tasks', 1);
        $this->batch([$this->task('first', $id)], 'valid-batch')->assertOk();
        $this->batch([$this->task('first', $id)], 'valid-batch')->assertOk();
        $this->postJson('/api/tasks', $this->task('second', $id))->assertConflict();
        foreach ([['customerId' => 'client-2'], ['customer' => 'شركة أخرى'], ['customerPackageId' => null],
            ['packageItemType' => 'post']] as $invalid) {
            $this->patchJson('/api/tasks/first', ['_version' => 1] + $invalid)->assertForbidden();
        }
        $this->patchJson('/api/tasks/first', ['_version' => 1, 'status' => null])->assertUnprocessable();
        $this->patchJson('/api/tasks/first', ['_version' => 1, 'status' => 'invoiced'])->assertUnprocessable();
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.items.0.counts.reel.created', 1);
    }

    public function test_same_task_is_counted_once_through_handoffs_and_only_done_after_final_approval(): void
    {
        $this->login();
        $id = $this->createPackage();
        $this->postJson('/api/tasks', $this->task('handoff', $id))->assertCreated();
        $this->patchJson('/api/tasks/handoff', ['_version' => 1, 'department' => 'التصميم'])->assertOk();
        $this->getJson(self::API.'/'.$id)->assertOk()->assertJsonCount(1, 'data.tasks')
            ->assertJsonPath('data.tasks.0.department', 'التصميم')->assertJsonPath('data.tasks.0.done', false);
        $this->patchJson('/api/tasks/handoff', ['_version' => 2, 'status' => 'awaiting_invoice'])->assertOk()
            ->assertJsonPath('data.department', 'المهمات')->assertJsonPath('data.employeeState', 'finished');
        $this->getJson(self::API.'/'.$id)->assertOk()->assertJsonPath('data.counts.reel.done', 0);
        $this->patchJson('/api/tasks/handoff', ['_version' => 3, 'status' => 'awaiting_invoice'])->assertOk();
        $this->getJson(self::API.'/'.$id)->assertOk()->assertJsonPath('data.tasks.0.id', 'handoff')
            ->assertJsonPath('data.tasks.0.done', true)->assertJsonPath('data.counts.reel', ['created' => 1, 'done' => 1]);
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_shared_distribution_and_its_children_consume_only_one_unit(): void
    {
        $this->login();
        $id = $this->createPackage();
        $root = ['sharedDistributionRoot' => true, 'sharedDistributionMode' => 'departments',
            'assignmentMode' => 'shared', 'department' => 'المهمات'] + $this->task('shared', $id);
        $child = ['parentTaskId' => 'shared', 'sharedRootTaskId' => 'shared',
            'sharedDistributionChild' => true, 'sharedNodeType' => 'department'];
        $this->batch([$root, $child + $this->task('invalid', $id, 'post')], 'invalid-child')->assertUnprocessable();
        $this->assertDatabaseCount('tasks', 0);
        $this->batch([$root, $child + $this->task('marketing'),
            ['department' => 'التصميم'] + $child + $this->task('design')], 'valid-shared')->assertOk();
        $this->getJson(self::API.'/'.$id)->assertOk()->assertJsonCount(1, 'data.tasks')
            ->assertJsonPath('data.counts.reel', ['created' => 1, 'done' => 0]);
        $this->patchJson('/api/tasks/marketing', ['_version' => 1, 'status' => 'completed'])->assertOk();
        $this->patchJson('/api/tasks/design', ['_version' => 1, 'status' => 'completed'])->assertOk();
        $this->getJson(self::API.'/'.$id)->assertOk()->assertJsonPath('data.counts.reel.done', 0);
        $this->patchJson('/api/tasks/shared', ['_version' => 1, 'status' => 'awaiting_invoice'])->assertOk();
        $this->getJson(self::API.'/'.$id)->assertOk()->assertJsonPath('data.counts.reel.done', 1);
    }

    public function test_team_approval_checks_actual_members_even_if_container_has_not_synced(): void
    {
        $this->login();
        $id = $this->createPackage();
        $root = ['sharedDistributionRoot' => true, 'assignmentMode' => 'shared',
            'department' => 'المهمات', 'sharedReady' => true] + $this->task('root', $id);
        $child = ['sharedRootTaskId' => 'root', 'sharedDistributionChild' => true];
        $container = ['parentTaskId' => 'root', 'sharedTeamContainer' => true, 'sharedNodeType' => 'department',
            'status' => 'shared_container', 'department' => 'المهمات'] + $child + $this->task('team');
        $leaf = ['parentTaskId' => 'team', 'sharedNodeType' => 'member'] + $child;
        $this->batch([$root, $container, $leaf + $this->task('one'), $leaf + $this->task('two')], 'team-deliverable')->assertOk();
        $this->patchJson('/api/tasks/one', ['_version' => 1, 'status' => 'completed'])->assertOk();
        $approval = ['_version' => 1, 'status' => 'awaiting_invoice', 'employeeState' => 'finished'];
        $this->patchJson('/api/tasks/root', $approval)->assertUnprocessable();
        $this->patchJson('/api/tasks/two', ['_version' => 1, 'status' => 'completed'])->assertOk();
        $this->login('المهمات', 'role_manager');
        $this->patchJson('/api/tasks/root', $approval)->assertOk();
        $this->login('المبيعات', 'role_manager');
        $this->getJson(self::API.'/'.$id)->assertOk()->assertJsonPath('data.counts.reel.done', 1);
    }

    public function test_normal_subtasks_do_not_transform_a_deliverable_into_a_legacy_accounting_package(): void
    {
        $this->login();
        $id = $this->createPackage();
        $this->postJson('/api/tasks', $this->task('deliverable', $id))->assertCreated();
        foreach (['script', 'shooting'] as $name) {
            $this->postJson('/api/tasks', ['parentTaskId' => 'deliverable'] + $this->task($name))->assertCreated();
        }
        foreach (['script', 'shooting'] as $name) {
            $this->patchJson('/api/tasks/'.$name, ['_version' => 1, 'status' => 'completed'])->assertOk();
        }
        $this->login('التسويق', 'role_manager', ['globalOverrides' => ['completedPackageTasksOnly' => true]]);
        $this->getJson('/api/task-views/company')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/tasks/deliverable')->assertOk()->assertJsonMissingPath('data.packageReady');
        $this->patchJson('/api/tasks/deliverable', ['_version' => 1, 'status' => 'awaiting_invoice'])
            ->assertOk()->assertJsonPath('data.outcome', 'follow_up');
        $this->getJson(self::API.'/'.$id)->assertOk()->assertJsonPath('data.counts.reel.done', 0)
            ->assertJsonPath('data.tasks.0.department', 'المهمات')->assertJsonPath('data.tasks.0.status', 'in_progress');
    }

    public function test_cancelled_work_releases_a_slot_and_restore_cannot_overbook_it(): void
    {
        $actor = $this->login();
        R19Store::put(Hierarchy::KEY, ['enabled' => true, 'generalManagerId' => $actor->employee_id], 0);
        $id = $this->createPackage();
        $this->postJson('/api/tasks', $this->task('initial', $id))->assertCreated();
        $input = ['taskId' => 'initial', 'reason' => 'تغيير الطلب'];
        $this->postJson('/api/r34/cancelled-tasks/cancel', $input + ['_version' => 1, 'requestId' => 'cancel-one'])->assertOk();
        $this->getJson(self::API.'/'.$id)->assertOk()->assertJsonPath('data.counts.reel.created', 0)
            ->assertJsonPath('data.tasks', []);
        $this->postJson('/api/tasks', $this->task('replacement', $id))->assertCreated();
        $this->postJson('/api/r34/cancelled-tasks/restore', $input + ['_version' => 2, 'requestId' => 'restore-one'])->assertConflict();
        $this->assertSame('cancelled', Task::findOrFail('initial')->status);
    }
}
