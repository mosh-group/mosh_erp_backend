<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Invoice, Setting, Task, User};
use App\Services\R34\Hierarchy;
use App\Support\{R19Notifications, R19Store};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AssignsSalesCustomers;
use Tests\TestCase;

final class CustomerPackagesTest extends TestCase
{
    use AssignsSalesCustomers, RefreshDatabase;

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

    private function login(string $department = 'الإدارة', string $role = 'role_admin', array $data = [], bool $assignCustomer = true): User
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
        if ($assignCustomer && $department === 'المبيعات') $this->assignSalesCustomer($actor, 'client-1');
        $this->actingAs($actor)->withSession(['auth_version' => 1, 'last_activity' => time()]);
        return $actor;
    }

    private function createPackage(array $overrides = []): string
    {
        return $this->postJson(self::API, $overrides + self::PACKAGE)->assertCreated()->json('data.id');
    }

    private function task(string $id, ?string $package = null, string $type = 'reel'): array
    {
        return [
            'id' => $id, 'title' => 'إنتاج '.$id, 'department' => 'المبيعات', 'customer' => 'شركة تجريبية',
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
            ['view' => true, 'create' => true, 'link' => false, 'pricing' => true, 'price' => true, 'bill' => false]);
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
        $this->login('النشر', 'role_employee', [
            'globalOverrides' => ['createTasks' => true],
            'moduleOverrides' => ['social' => ['view' => true]],
        ]);
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.customerPackagePermissions',
            ['view' => false, 'create' => true, 'link' => false, 'pricing' => false, 'price' => false, 'bill' => false]);
        $id = $this->createPackage();
        $this->postJson(self::API, self::PACKAGE)->assertCreated()->assertJsonPath('data', ['id' => $id]);
        $this->getJson(self::API)->assertForbidden();
        $this->getJson(self::API.'/'.$id)->assertForbidden();
        $this->postJson('/api/tasks', $this->task('no-link', $id))->assertForbidden();
        $this->login('النشر', 'role_employee', ['globalOverrides' => ['createTasks' => false]]);
        $this->postJson(self::API, self::PACKAGE)->assertForbidden();
        $this->login();
        $this->getJson(self::API)->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.id', $id);
    }

    public function test_access_depends_on_actual_department_and_task_access_is_not_extended(): void
    {
        $this->login();
        $id = $this->createPackage();
        $manager = $this->login('التسويق', 'role_manager', ['globalOverrides' => ['createTasks' => false]]);
        Setting::findOrFail('department-managers')->update(['value' => ['التسويق' => $manager->employee_id]]);
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.customerPackagePermissions',
            ['view' => true, 'create' => false, 'link' => true, 'pricing' => false, 'price' => false, 'bill' => false]);
        $this->postJson(self::API, self::PACKAGE)->assertForbidden();
        $this->postJson('/api/tasks', ['department' => 'التسويق'] + $this->task('private', $id))->assertCreated();
        $this->assertSame('distribution', Task::findOrFail('private')->data['socialFlow']['stage']);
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
        $manager = $this->login('المبيعات', 'role_manager', ['globalOverrides' => ['completedPackageTasksOnly' => true]]);
        $this->getJson('/api/task-views/company')->assertForbidden();
        config(['mosh.general_task_accounts' => [$manager->id => $manager->employee_id]]);
        $this->getJson('/api/task-views/company')->assertOk()->assertJsonPath('meta.total', 0);
        config(['mosh.general_task_accounts' => []]);
        $this->getJson('/api/tasks/deliverable')->assertOk()->assertJsonMissingPath('data.packageReady');
        $this->patchJson('/api/tasks/deliverable', ['_version' => 1, 'status' => 'awaiting_invoice'])
            ->assertOk()->assertJsonPath('data.outcome', 'follow_up');
        $this->getJson(self::API.'/'.$id)->assertOk()->assertJsonPath('data.counts.reel.done', 0)
            ->assertJsonPath('data.tasks.0.department', 'المهمات')->assertJsonPath('data.tasks.0.status', 'in_progress');
    }

    public function test_package_prices_are_exact_private_and_independent_of_actual_publication_spend(): void
    {
        $this->login('المبيعات', 'role_manager');
        $fees = ['serviceFee' => '500', 'adFee' => '1300'];
        $id = $this->postJson(self::API, $fees + ['budget' => '1000', 'customerTotal' => '0', 'adMargin' => '0'] + self::PACKAGE)
            ->assertCreated()->assertJsonPath('data.serviceFee', '500.00')->assertJsonPath('data.adFee', '1300.00')
            ->assertJsonPath('data.customerTotal', '1800.00')->assertJsonPath('data.adMargin', '300.00')
            ->assertJsonPath('data.billingStatus', 'pending')->assertJsonPath('data.version', 1)->json('data.id');
        $url = self::API.'/'.$id;
        $this->postJson($url.'/invoice-draft', ['requestId' => 'sales-unauthorized', 'version' => 1])->assertForbidden();

        $marketing = $this->login('التسويق', 'role_manager');
        $this->getJson(self::API)->assertOk()->assertJsonMissingPath('data.items.0.pricing')
            ->assertJsonMissingPath('data.items.0.serviceFee')->assertJsonMissingPath('data.items.0.customerTotal');
        $this->getJson($url)->assertOk()->assertJsonMissingPath('data.pricing')->assertJsonMissingPath('data.adFee')
            ->assertJsonMissingPath('data.adMargin')->assertJsonMissingPath('data.billingStatus');
        $this->postJson($url.'/pricing', $fees + ['version' => 1, 'requestId' => 'unauthorized-price'])->assertForbidden();

        $publisher = $this->login('النشر', 'role_employee', ['globalOverrides' => ['createTasks' => true]]);
        $this->postJson(self::API, $fees + self::PACKAGE)->assertForbidden();
        $this->getJson($url)->assertForbidden();
        $task = ['customerPackageId' => $id, 'id' => 'reel'];
        R19Store::commit($publisher, 'test-publication', ['requestId' => 'publish-reel'], fn (string $tx) =>
            \App\Support\CustomerPackages::recordPublication($publisher, $task, ['spentAmount' => '1100.42'], $tx));
        $this->assertSame(['currency' => 'USD', 'budget' => '1000.00', 'spentAmount' => '1100.42',
            'remainingAmount' => '-100.42'], \App\Support\CustomerPackages::publishingBudget($task));
        $this->actingAs($marketing)->getJson($url)->assertOk()->assertJsonMissingPath('data.adFee');
        $this->login('المحاسبة', 'role_manager');
        $this->getJson($url)->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.customerTotal', '1800.00')
            ->assertJsonPath('data.adMargin', '300.00')->assertJsonPath('data.remainingAmount', '-100.42');
        $this->postJson($url.'/pricing', $fees + ['version' => 2, 'requestId' => 'accounting-price'])->assertForbidden();
    }

    public function test_legacy_package_can_be_priced_with_validation_and_optimistic_locking(): void
    {
        $this->login();
        foreach ([['serviceFee' => '5'], ['serviceFee' => '5', 'adFee' => '250.49'], ['serviceFee' => '-1', 'adFee' => '350'],
            ['serviceFee' => '2.345', 'adFee' => '350'], ['serviceFee' => '900000000000', 'adFee' => '350'],
            ['serviceFee' => '0', 'adFee' => '0', 'budget' => '0']] as $invalid) {
            $this->postJson(self::API, $invalid + self::PACKAGE)->assertUnprocessable();
        }
        $url = self::API.'/'.$this->createPackage();
        $this->getJson($url)->assertOk()->assertJsonPath('data.billingStatus', 'unpriced');
        $fees = ['requestId' => 'set-price', 'version' => 1, 'serviceFee' => '499.98', 'adFee' => '251.02'];
        $this->postJson($url.'/pricing', $fees)->assertOk()->assertJsonPath('data.billingStatus', 'pending')
            ->assertJsonPath('data.customerTotal', '751.00')->assertJsonPath('data.adMargin', '0.52');
        $this->postJson($url.'/pricing', $fees)->assertOk()->assertJsonPath('data.version', 2);
        $this->postJson($url.'/pricing', ['requestId' => 'another-price'] + $fees)->assertConflict();
    }

    public function test_marketing_finish_preserves_the_agreement_and_automatic_billing(): void
    {
        $this->login();
        $id = $this->postJson(self::API, ['serviceFee' => '500', 'adFee' => '300',
            'targets' => ['post' => 1, 'reel' => 1, 'story' => 0]] + self::PACKAGE)->assertCreated()->json('data.id');
        $url = self::API.'/'.$id;
        foreach (['post', 'reel'] as $kind) {
            $this->postJson('/api/tasks', $this->task($kind, $id, $kind))->assertCreated();
            $this->patchJson('/api/tasks/'.$kind, ['_version' => 1, 'status' => 'completed'])->assertOk();
        }
        $before = Task::orderBy('id')->get()->toArray();
        $input = ['requestId' => 'finish-marketing', 'version' => 1];
        $accounting = $this->login('المحاسبة', 'role_manager');
        $this->getJson($url)->assertOk()->assertJsonPath('data.billingStatus', 'ready')
            ->assertJsonMissingPath('data.finishVersion')->assertJsonMissingPath('data.finishedAt');
        $this->postJson($url.'/finish', $input)->assertForbidden();
        $this->login('التسويق', 'role_employee');
        $this->postJson($url.'/finish', $input)->assertForbidden();
        $manager = $this->login('التسويق', 'role_manager');
        $this->getJson($url)->assertOk()->assertJsonMissingPath('data.finishVersion');
        $this->postJson($url.'/finish', $input)->assertForbidden();
        Setting::findOrFail('department-managers')->update(['value' => ['التسويق' => $manager->employee_id]]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.finishVersion', 1);
        $at = $this->postJson($url.'/finish', $input)->assertOk()->assertJsonPath('data.finishedBy', $manager->name)
            ->assertJsonMissingPath('data.finishVersion')->assertJsonMissingPath('data.billingStatus')
            ->assertJsonMissingPath('data.serviceFee')->assertJsonMissingPath('data.version')->json('data.finishedAt');
        $this->assertNotEmpty($at);
        $this->postJson($url.'/finish', $input)->assertOk()->assertJsonPath('data.finishedAt', $at);
        $this->postJson($url.'/finish', ['requestId' => 'finish-again', 'version' => 2])->assertConflict();
        $this->assertSame(1, \App\Models\AuditEvent::where('resource', 'customer-packages')->where('action', 'finish')->count());
        $this->assertSame($before, Task::orderBy('id')->get()->toArray());
        $this->getJson(self::API.'?archived=1')->assertOk()->assertJsonCount(0, 'data.items');
        $this->assertDatabaseCount('invoices', 0);

        $this->actingAs($accounting);
        $version = $this->getJson(self::API)->assertOk()->assertJsonPath('data.items.0.finishedAt', $at)
            ->assertJsonPath('data.items.0.billingStatus', 'ready')->json('data.items.0.version');
        $invoice = $this->postJson($url.'/invoice-draft', ['requestId' => 'finished-invoice', 'version' => $version])
            ->assertOk()->assertJsonPath('data.created', true)->json('data.invoice.id');
        $this->postJson($url.'/invoice-draft', ['requestId' => 'finished-invoice-retry', 'version' => $version])
            ->assertOk()->assertJsonPath('data.created', false)->assertJsonPath('data.invoice.id', $invoice);
        $this->assertEqualsCanonicalizing(['post', 'reel'], Invoice::findOrFail($invoice)->data['finance21']['taskIds']);
        $this->assertDatabaseCount('invoices', 1);
    }

    public function test_admin_finish_rechecks_live_targets_subtasks_and_version_without_requiring_a_price(): void
    {
        $admin = $this->login();
        $id = $this->postJson(self::API, ['targets' => ['post' => 0, 'reel' => 1, 'story' => 0]] + self::PACKAGE)
            ->assertCreated()->json('data.id');
        $url = self::API.'/'.$id;
        $input = ['requestId' => 'finish-by-admin', 'version' => 1];
        $this->getJson($url)->assertOk()->assertJsonMissingPath('data.finishVersion');
        $this->postJson($url.'/finish', $input)->assertConflict();
        $this->postJson('/api/tasks', $this->task('root', $id))->assertCreated();
        $this->postJson('/api/tasks', ['parentTaskId' => 'root'] + $this->task('child'))->assertCreated();
        foreach (['child', 'root'] as $task) {
            $this->patchJson('/api/tasks/'.$task, ['_version' => 1, 'status' => 'completed'])->assertOk();
        }
        $this->getJson($url)->assertOk()->assertJsonPath('data.finishVersion', 1);
        $this->postJson($url.'/finish', ['version' => 2] + $input)->assertConflict();
        // The child can change while the manager has an older detail page open.
        $child = Task::findOrFail('child');
        $original = $child->data;
        $child->update(['status' => 'in_progress', 'data' => ['status' => 'in_progress'] + $original]);
        $this->getJson($url)->assertOk()->assertJsonMissingPath('data.finishVersion');
        $this->postJson($url.'/finish', $input)->assertConflict();
        $child->update(['status' => 'completed', 'data' => $original]);
        $version = $this->postJson($url.'/finish', $input)->assertOk()->assertJsonPath('data.finishedBy', $admin->name)
            ->assertJsonPath('data.billingStatus', 'unpriced')->json('data.version');
        $this->postJson($url.'/pricing', ['requestId' => 'finished-price', 'version' => $version,
            'serviceFee' => '499', 'adFee' => '300'])->assertOk()->assertJsonPath('data.billingStatus', 'ready')
            ->assertJsonPath('data.finishedBy', $admin->name);
    }

    public function test_admin_can_finish_after_accounting_has_already_created_a_draft(): void
    {
        $this->login();
        $id = $this->postJson(self::API, ['serviceFee' => '100', 'adFee' => '0', 'budget' => '0',
            'targets' => ['reel' => 1, 'post' => 0, 'story' => 0]] + self::PACKAGE)->assertCreated()->json('data.id');
        $url = self::API.'/'.$id;
        $this->postJson('/api/tasks', $this->task('reel', $id))->assertCreated();
        $this->patchJson('/api/tasks/reel', ['_version' => 1, 'status' => 'completed'])->assertOk();
        $draft = $this->postJson($url.'/invoice-draft', ['requestId' => 'draft-first', 'version' => 1])
            ->assertOk()->json('data.invoice.id');
        $before = Invoice::findOrFail($draft)->data;
        $this->postJson($url.'/finish', ['requestId' => 'finish-after-draft', 'version' => 1])
            ->assertOk()->assertJsonPath('data.billingStatus', 'draft')->assertJsonPath('data.invoice.id', $draft);
        $this->assertSame($before, Invoice::findOrFail($draft)->data);
        $this->assertDatabaseCount('invoices', 1);
    }

    public function test_one_package_draft_requires_all_targets_and_every_real_task_to_be_complete(): void
    {
        $admin = $this->login();
        $fees = ['serviceFee' => '500', 'adFee' => '1300', 'budget' => '1000'];
        $id = $this->postJson(self::API, $fees + self::PACKAGE)->assertCreated()->json('data.id');
        $url = self::API.'/'.$id;
        $draft = ['requestId' => 'bill-package', 'version' => 1];
        foreach (['first' => 'post', 'second' => 'post'] as $name => $type) {
            $this->postJson('/api/tasks', $this->task($name, $id, $type))->assertCreated();
            $this->patchJson('/api/tasks/'.$name, ['_version' => 1, 'status' => 'completed'])->assertOk();
        }
        $this->postJson($url.'/invoice-draft', $draft)->assertConflict();
        $this->postJson('/api/tasks', $this->task('last', $id))->assertCreated();
        $this->postJson('/api/tasks', ['parentTaskId' => 'last'] + $this->task('child'))->assertCreated();
        $this->getJson($url)->assertOk()->assertJsonPath('data.billingStatus', 'pending');
        $this->patchJson('/api/tasks/child', ['_version' => 1, 'status' => 'completed'])->assertOk();
        $this->patchJson('/api/tasks/last', ['_version' => 1, 'status' => 'completed'])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('data.billingStatus', 'ready');
        // Simulate an old approval with a reopened child. The root's status alone is insufficient.
        $child = Task::findOrFail('child');
        $original = $child->data;
        $child->update(['status' => 'in_progress', 'data' => ['status' => 'in_progress'] + $original]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.billingStatus', 'pending');
        $this->postJson($url.'/invoice-draft', $draft)->assertConflict();
        $child->update(['status' => 'completed', 'data' => $original]);
        $this->assertDatabaseCount('invoices', 0);

        $this->login('المحاسبة', 'role_manager');
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.items.0.billingStatus', 'ready');
        $this->postJson($url.'/invoice-draft', ['version' => 2] + $draft)->assertConflict();
        $invoiceId = $this->postJson($url.'/invoice-draft', $draft)->assertOk()
            ->assertJsonPath('data.created', true)->assertJsonPath('data.invoice.status', 'draft')->json('data.invoice.id');
        $this->postJson($url.'/invoice-draft', $draft)->assertOk()->assertJsonPath('data.invoice.id', $invoiceId);
        $this->postJson($url.'/invoice-draft', ['requestId' => 'bill-package-again'] + $draft)->assertOk()
            ->assertJsonPath('data.created', false)->assertJsonPath('data.invoice.id', $invoiceId);
        $this->getJson($url)->assertOk()->assertJsonPath('data.billingStatus', 'draft')->assertJsonPath('data.invoice.id', $invoiceId);
        $this->assertDatabaseCount('invoices', 1);
        $invoice = Invoice::findOrFail($invoiceId);
        $finance = $invoice->data['finance21'];
        $this->assertSame('client-1', $invoice->customer_id);
        $this->assertSame($id, $finance['customerPackageId']);
        $this->assertEqualsCanonicalizing(['first', 'second', 'last'], $finance['taskIds']);
        $this->assertSame(180000, $finance['total']);
        $this->assertSame(['500.00', '1300.00'], array_column($finance['lines'], 'price'));
        $this->actingAs($admin);
        $this->postJson($url.'/pricing', ['requestId' => 'change-price', 'version' => 1] + $fees)->assertConflict();
        $this->postJson('/api/tasks', ['parentTaskId' => 'last'] + $this->task('late-child'))->assertConflict();
        $this->patchJson('/api/tasks/last', ['_version' => 2, 'status' => 'in_progress'])->assertConflict();
        $this->patchJson('/api/tasks/child', ['_version' => 2, 'status' => 'invoiced'])->assertConflict();
        $this->patchJson('/api/invoices/'.$invoiceId, ['_version' => 1, 'finance21' =>
            ['lines' => [['name' => 'بند', 'qty' => 1, 'price' => '1']]] + $finance])->assertConflict();
        $this->patchJson('/api/invoices/'.$invoiceId, ['_version' => 1, 'finance21' => ['status' => 'posted'] + $finance])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('data.billingStatus', 'invoiced');
        $this->postJson($url.'/invoice-draft', ['requestId' => 'bill-after-posting'] + $draft)->assertOk()
            ->assertJsonPath('data.created', false)->assertJsonPath('data.invoice.status', 'posted')
            ->assertJsonPath('data.invoice.id', $invoiceId);
        $this->assertDatabaseCount('invoices', 1);
    }

    public function test_package_billing_cannot_be_bypassed_with_a_direct_invoice_or_individual_subtask(): void
    {
        $this->login();
        $id = $this->createPackage();
        $this->postJson('/api/tasks', $this->task('root', $id))->assertCreated();
        $this->postJson('/api/tasks', ['parentTaskId' => 'root'] + $this->task('leaf'))->assertCreated();
        $date = now()->toDateString();
        $manual = ['number' => 'INV-1', 'customer' => 'شركة تجريبية', 'currency' => 'USD', 'status' => 'مسودة'];
        $finance = ['status' => 'draft', 'date' => $date, 'dueDate' => $date, 'currency' => 'USD',
            'lines' => [['name' => 'ريل', 'qty' => 1, 'price' => '50.00']]];
        $this->postJson('/api/invoices', $manual + ['finance21' => $finance + ['customerPackageId' => $id]])->assertForbidden();
        foreach (['root', 'leaf'] as $taskId) {
            $this->postJson('/api/invoices', $manual + ['finance21' => $finance + ['taskIds' => [$taskId]]])->assertConflict();
        }
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_a_cancelled_draft_releases_the_agreement_without_double_billing(): void
    {
        $this->login();
        $id = $this->postJson(self::API, ['serviceFee' => '100', 'adFee' => '0', 'budget' => '0',
            'targets' => ['reel' => 1, 'post' => 0, 'story' => 0]] + self::PACKAGE)->assertCreated()->json('data.id');
        $this->postJson('/api/tasks', $this->task('reel', $id))->assertCreated();
        $this->patchJson('/api/tasks/reel', ['_version' => 1, 'status' => 'completed'])->assertOk();
        $url = self::API.'/'.$id;
        $firstId = $this->postJson($url.'/invoice-draft', ['version' => 1, 'requestId' => 'first-draft'])
            ->assertOk()->json('data.invoice.id');
        $old = Invoice::findOrFail($firstId)->data['finance21'];
        $this->assertCount(1, $old['lines']);
        $this->patchJson('/api/invoices/'.$firstId, ['_version' => 1, 'finance21' =>
            ['status' => 'cancelled', 'cancelReason' => 'تصحيح السعر'] + $old])->assertOk();
        $this->postJson($url.'/pricing', ['requestId' => 'correct-price', 'version' => 1, 'serviceFee' => '150', 'adFee' => '0'])
            ->assertOk()->assertJsonPath('data.billingStatus', 'ready')->assertJsonPath('data.version', 2);
        $secondId = $this->postJson($url.'/invoice-draft', ['version' => 2, 'requestId' => 'second-draft'])
            ->assertOk()->json('data.invoice.id');
        $this->assertNotSame($firstId, $secondId);
        $this->assertSame(15000, Invoice::findOrFail($secondId)->data['finance21']['total']);
        $this->postJson($url.'/invoice-draft', ['version' => 2, 'requestId' => 'retry-second-draft'])
            ->assertOk()->assertJsonPath('data.created', false)->assertJsonPath('data.invoice.id', $secondId);
        $this->patchJson('/api/invoices/'.$firstId, ['_version' => 2, 'finance21' =>
            ['status' => 'posted'] + $old])->assertUnprocessable();
        $this->assertSame(1, Invoice::where('data->finance21->customerPackageId', $id)
            ->where('data->finance21->status', '!=', 'cancelled')->count());
    }

    private function reelReduction(int $target = 3): array
    {
        return [
            'requestId' => 'reduction-request', 'version' => 1, 'kind' => 'reel', 'target' => $target,
            'reason' => 'اتفق العميل مع المبيعات على تخفيض عدد الريلز.',
        ];
    }

    private function reductionReviewers(): array
    {
        $executive = $this->login();
        R19Store::put(Hierarchy::KEY, ['executiveId' => $executive->employee_id], 0);
        $primary = $this->login('الإدارة', 'app_programmer');
        $primary->update(['username' => 'mosh_admin']);
        return [$executive, $primary];
    }

    private function loginReductionManager(string $department): User
    {
        $manager = $this->login($department, 'role_manager', assignCustomer: false);
        $setting = Setting::findOrFail('department-managers');
        $setting->update(['value' => array_replace($setting->value, [$department => $manager->employee_id])]);
        return $manager;
    }

    private function pendingReductionNotices(User $actor, string $packageId): array
    {
        return array_filter(R19Notifications::inbox($actor)['items'], static fn ($item) =>
            $item['type'] === 'customer-package-reduction' && $item['sourceId'] === $packageId);
    }

    public function test_reduction_request_keeps_agreed_targets_until_review_and_requires_a_reason(): void
    {
        $this->reductionReviewers();
        $sales = $this->loginReductionManager('المبيعات');
        $url = self::API.'/'.$this->createPackage(['targets' => ['reel' => 5, 'post' => 6, 'story' => 0]]);
        $input = $this->reelReduction();
        foreach ([['reason' => '   '], ['target' => -1], ['target' => 5], ['target' => 6], ['kind' => 'video']] as $invalid) {
            $this->postJson($url.'/reductions', $invalid + $input)->assertUnprocessable();
        }
        $this->postJson($url.'/reductions', ['version' => 9] + $input)->assertConflict();
        $this->getJson($url)->assertOk()->assertJsonPath('data.targets.reel', 5)
            ->assertJsonPath('data.canRequestReduction', true);
        $this->login('المحاسبة', 'role_employee');
        $this->postJson($url.'/reductions', $input)->assertForbidden();
        $this->actingAs($sales);
        $result = $this->postJson($url.'/reductions', $input)->assertSuccessful()
            ->assertJsonPath('data.latestReduction.kind', 'reel')->assertJsonPath('data.latestReduction.from', 5)
            ->assertJsonPath('data.latestReduction.target', 3)->assertJsonPath('data.latestReduction.reason', $input['reason'])
            ->assertJsonPath('data.latestReduction.status', 'pending')->assertJsonPath('data.targets.reel', 5)
            ->assertJsonPath('data.targets.post', 6)->json('data');
        $this->postJson($url.'/reductions', $input)->assertSuccessful()->assertJsonPath('data.latestReduction.id', $result['latestReduction']['id']);
        $this->postJson($url.'/reductions', ['version' => $result['version'], 'requestId' => 'other-reduction'] + $input)
            ->assertConflict();
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.items.0.pendingReduction', true);
    }

    public function test_only_appointed_sales_and_marketing_managers_can_submit_a_reduction(): void
    {
        [$executive, $primary] = $this->reductionReviewers();
        $creator = $this->login('المبيعات', 'role_manager');
        $url = self::API.'/'.$this->createPackage(['targets' => ['reel' => 5, 'post' => 6, 'story' => 0]]);
        $sales = $this->loginReductionManager('المبيعات');
        $marketing = $this->loginReductionManager('التسويق');
        foreach ([$sales, $marketing] as $appointed) {
            $this->actingAs($appointed)->getJson($url)->assertOk()->assertJsonPath('data.canRequestReduction', true);
        }
        $notAppointed = [$creator, $primary, $executive, $this->login('التسويق', 'role_manager')];
        foreach (['المبيعات' => 'sales', 'التسويق' => 'marketing'] as $department => $module) {
            $notAppointed[] = $this->login($department, 'role_employee', [
                'globalOverrides' => ['createTasks' => true],
                'moduleOverrides' => [$module => ['view' => true, 'list' => true, 'details' => true, 'create' => true]],
            ]);
        }
        foreach ($notAppointed as $actor) {
            $this->actingAs($actor)->getJson($url)->assertOk()->assertJsonMissingPath('data.canRequestReduction');
            $this->postJson($url.'/reductions', $this->reelReduction())->assertForbidden();
        }
    }

    public function test_either_reviewer_can_decide_once_and_only_an_approval_decreases_the_target(): void
    {
        [$executive, $primary] = $this->reductionReviewers();
        $sales = $this->login('المبيعات', 'role_manager');
        $packageId = $this->createPackage(['targets' => ['reel' => 5, 'post' => 6, 'story' => 0]]);
        $url = self::API.'/'.$packageId;
        $marketing = $this->loginReductionManager('التسويق');
        $otherAdmin = $this->login();

        foreach (['reject' => $primary, 'approve' => $executive] as $choice => $reviewer) {
            $this->actingAs($marketing);
            $version = $this->getJson($url)->assertOk()->json('data.reductionVersion');
            $input = ['version' => $version, 'requestId' => 'submit-'.$choice] + $this->reelReduction();
            $result = $this->postJson($url.'/reductions', $input)->assertSuccessful()
                ->assertJsonPath('data.targets.reel', 5)->json('data');
            $decisionUrl = $url.'/reductions/'.$result['latestReduction']['id'].'/decision';
            $version = $this->actingAs($reviewer)->getJson($url)->assertOk()->json('data.reductionVersion');
            $decision = ['version' => $version, 'decision' => $choice, 'requestId' => 'review-'.$choice];
            foreach ([$marketing, $sales, $otherAdmin] as $unauthorized) {
                $this->assertCount(0, $this->pendingReductionNotices($unauthorized, $packageId));
                $this->actingAs($unauthorized)->postJson($decisionUrl, $decision)->assertForbidden();
            }
            foreach ([$primary, $executive] as $recipient) {
                $this->assertCount(1, $this->pendingReductionNotices($recipient, $packageId));
                $this->actingAs($recipient)->getJson($url)->assertOk()->assertJsonPath('data.canReviewReduction', true);
            }
            $expected = $choice === 'approve' ? 3 : 5;
            $this->actingAs($reviewer)->postJson($decisionUrl, ['version' => $version + 1] + $decision)->assertConflict();
            $this->actingAs($reviewer)->postJson($decisionUrl, $decision)->assertOk()
                ->assertJsonPath('data.latestReduction.status', $choice === 'approve' ? 'approved' : 'rejected')
                ->assertJsonPath('data.targets.reel', $expected)->assertJsonPath('data.targets.post', 6)
                ->assertJsonPath('data.targets.story', 0);
            $this->postJson($decisionUrl, $decision)->assertOk()->assertJsonPath('data.targets.reel', $expected);
            foreach ([$primary, $executive] as $recipient) {
                $this->assertCount(0, $this->pendingReductionNotices($recipient, $packageId));
            }
            $other = $reviewer->is($primary) ? $executive : $primary;
            $this->actingAs($other)->postJson($decisionUrl, ['requestId' => 'second-'.$choice] + $decision)->assertConflict();
        }
    }

    public function test_a_second_appointment_does_not_bypass_the_sales_portfolio_for_reductions(): void
    {
        $primary = $this->login('الإدارة', 'app_programmer');
        $primary->update(['username' => 'mosh_admin']);
        $id = $this->createPackage(['customerId' => 'client-2', 'targets' => ['reel' => 5, 'post' => 0, 'story' => 0]]);
        $url = self::API.'/'.$id;
        $other = $this->login('المبيعات', 'role_manager');
        Setting::findOrFail('department-managers')->update(['value' => ['التسويق' => $other->employee_id]]);
        R19Store::put(Hierarchy::KEY, ['executiveId' => $other->employee_id], 0);
        $this->postJson($url.'/reductions', $this->reelReduction())->assertNotFound();
        $this->loginReductionManager('المبيعات');
        $request = $this->postJson($url.'/reductions', $this->reelReduction())
            ->assertSuccessful()->json('data.latestReduction.id');
        $this->assertCount(0, $this->pendingReductionNotices($other, $id));
        $this->actingAs($other)->postJson($url.'/reductions/'.$request.'/decision',
            ['version' => 2, 'decision' => 'approve', 'requestId' => 'outside-portfolio'])->assertNotFound();
        $this->actingAs($primary)->getJson($url)->assertOk()->assertJsonPath('data.latestReduction.status', 'pending')
            ->assertJsonPath('data.targets.reel', 5);
    }

    public function test_only_approved_reduction_releases_the_agreed_total_for_billing(): void
    {
        [$executive, $primary] = $this->reductionReviewers();
        $sales = $this->loginReductionManager('المبيعات');
        $id = $this->createPackage(['targets' => ['reel' => 2, 'post' => 0, 'story' => 0],
            'serviceFee' => '500.25', 'adFee' => '300']);
        $url = self::API.'/'.$id;
        $this->actingAs($primary)->postJson('/api/tasks', $this->task('reel-1', $id))->assertCreated();
        $this->patchJson('/api/tasks/reel-1', ['_version' => 1, 'status' => 'completed'])->assertOk();
        $request = $this->actingAs($sales)->postJson($url.'/reductions', $this->reelReduction(1))
            ->assertSuccessful()->json('data.latestReduction.id');
        $accountant = $this->login('المحاسبة', 'role_manager');
        $outlook = fn () => $this->actingAs($accountant)->getJson('/api/sales/outlook')->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.id', $id)
            ->assertJsonPath('data.items.0.completed', 1)->assertJsonPath('data.items.0.total', '800.25');
        $outlook()->assertJsonPath('data.items.0.count', 2)->assertJsonPath('data.items.0.stage', 'in_progress');
        $this->postJson($url.'/invoice-draft', ['requestId' => 'draft-too-early', 'version' => 2])->assertConflict();
        $this->actingAs($executive)->postJson($url.'/reductions/'.$request.'/decision',
            ['version' => 2, 'decision' => 'approve', 'requestId' => 'approve-reduced-scope'])->assertOk();
        $outlook()->assertJsonPath('data.items.0.count', 1)->assertJsonPath('data.items.0.stage', 'ready');
        $this->assertDatabaseCount('invoices', 0);
        $invoice = $this->postJson($url.'/invoice-draft', ['requestId' => 'draft-reduced-scope', 'version' => 3])
            ->assertOk()->assertJsonPath('data.created', true)->json('data.invoice.id');
        $this->assertSame(80025, Invoice::findOrFail($invoice)->data['finance21']['total']);
        $outlook()->assertJsonPath('data.items.0.stage', 'draft')->assertJsonPath('data.items.0.invoice.id', $invoice);
    }

    public function test_reduction_waits_for_excess_reel_tasks_to_be_cancelled_before_approval(): void
    {
        [$executive, $primary] = $this->reductionReviewers();
        $this->loginReductionManager('المبيعات');
        $id = $this->createPackage(['targets' => ['reel' => 5, 'post' => 6, 'story' => 0]]);
        $url = self::API.'/'.$id;
        $request = $this->postJson($url.'/reductions', $this->reelReduction())->assertSuccessful()->json('data.latestReduction');
        $this->actingAs($primary);
        $tasks = array_map(fn ($n) => $this->task('reel-'.$n, $id), range(1, 4));
        $this->batch($tasks, 'four-reel-tasks')->assertOk();
        $decisionUrl = $url.'/reductions/'.$request['id'].'/decision';
        $version = $this->actingAs($executive)->getJson($url)->assertOk()->json('data.reductionVersion');
        $decision = ['version' => $version, 'decision' => 'approve', 'requestId' => 'reduce-after-review'];
        $this->postJson($decisionUrl, $decision)->assertConflict();
        $this->getJson($url)->assertOk()->assertJsonPath('data.targets.reel', 5)
            ->assertJsonPath('data.counts.reel.created', 4)->assertJsonPath('data.latestReduction.status', 'pending');
        $this->assertSame(0, Task::where('status', 'cancelled')->count());
        $this->actingAs($primary)->postJson('/api/r34/cancelled-tasks/cancel', [
            'taskId' => 'reel-4', 'reason' => 'ألغيت هذه المهمة بعد مراجعة الخطة', '_version' => 1,
            'requestId' => 'cancel-extra-reel',
        ])->assertOk();
        $this->actingAs($executive)->postJson($decisionUrl, $decision)->assertOk()
            ->assertJsonPath('data.targets.reel', 3)->assertJsonPath('data.counts.reel.created', 3)
            ->assertJsonPath('data.targets.post', 6)->assertJsonPath('data.latestReduction.status', 'approved');
        $this->actingAs($primary)->postJson('/api/tasks', $this->task('fourth-reel', $id))->assertConflict();
        $this->assertSame('cancelled', Task::findOrFail('reel-4')->status);
    }

    public function test_reduction_cannot_be_applied_if_a_package_invoice_appears_while_waiting(): void
    {
        [$executive] = $this->reductionReviewers();
        $this->loginReductionManager('المبيعات');
        $id = $this->createPackage(['targets' => ['reel' => 5, 'post' => 6, 'story' => 0]]);
        $url = self::API.'/'.$id;
        $result = $this->postJson($url.'/reductions', $this->reelReduction())->assertSuccessful()->json('data');
        $invoice = Invoice::create(['id' => 'reduction-draft', 'data' => [
            'number' => 'INV-DRAFT', 'finance21' => ['customerPackageId' => $id, 'status' => 'draft'],
        ]]);
        $before = $invoice->data;
        $decisionUrl = $url.'/reductions/'.$result['latestReduction']['id'].'/decision';
        $version = $this->actingAs($executive)->getJson($url)->assertOk()->json('data.reductionVersion');
        $this->postJson($decisionUrl, [
            'version' => $version, 'decision' => 'approve', 'requestId' => 'invoice-conflict',
        ])->assertConflict();
        $this->getJson($url)->assertOk()->assertJsonPath('data.targets.reel', 5)
            ->assertJsonPath('data.latestReduction.status', 'pending');
        $this->assertSame($before, $invoice->fresh()->data);
    }

    private function generalManager(): User
    {
        $manager = $this->login();
        R19Store::put(Hierarchy::KEY, ['generalManagerId' => $manager->employee_id], 0);
        return $manager;
    }

    private function confirmation(string $id): array
    {
        $key = $this->getJson(self::API.'/'.$id)->assertOk()->json('data.archivePreview.key');
        return ['previewKey' => $key, 'reason' => 'إيقاف الباقة', 'requestId' => 'archive-'.$id];
    }

    public function test_primary_admin_can_archive_a_priced_package_with_reason_consent_and_legacy_children(): void
    {
        $actor = $this->login('الإدارة', 'app_programmer');
        $actor->update(['username' => 'mosh_admin']);
        $id = $this->postJson(self::API, ['serviceFee' => '500', 'adFee' => '300'] + self::PACKAGE)
            ->assertCreated()->json('data.id');
        $url = self::API.'/'.$id;
        $this->postJson('/api/tasks', $this->task('primary-root', $id))->assertCreated();
        $this->postJson('/api/tasks', ['parentTaskId' => 'primary-root'] + $this->task('primary-child'))->assertCreated();
        Task::whereKey('primary-child')->update(['parent_id' => null]);
        $preview = $this->getJson($url)->assertOk()->assertJsonPath('data.archivePreview.roots', 1)
            ->assertJsonPath('data.archivePreview.branches', 1)->assertJsonPath('data.archivePreview.reasonRequired', true)
            ->json('data.archivePreview');
        $this->assertNotEmpty($preview['pricingWarning']);
        $input = ['requestId' => 'admin-package-archive', 'previewKey' => $preview['key']];
        $this->postJson($url.'/archive', $input)->assertUnprocessable();
        $input['reason'] = 'أرشفة بطلب العميل';
        $this->postJson($url.'/archive', $input)->assertConflict();
        $input['confirmPricing'] = true;
        $invoice = Invoice::create(['id' => 'admin-draft', 'data' => [
            'finance21' => ['status' => 'draft', 'customerPackageId' => $id],
        ]]);
        $this->assertNotEmpty($this->getJson($url)->assertOk()->json('data.archivePreview.blockedReason'));
        $this->postJson($url.'/archive', $input)->assertConflict();
        $this->assertSame('in_progress', Task::findOrFail('primary-child')->status);
        $invoice->update(['data' => ['finance21' => ['status' => 'cancelled', 'customerPackageId' => $id]]]);
        $this->postJson($url.'/archive', $input)->assertOk();
        $this->postJson($url.'/archive', $input)->assertOk();
        $this->getJson(self::API)->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson($url.'?archived=1')->assertOk()->assertJsonPath('data.customerTotal', '800.00')
            ->assertJsonPath('data.archive.pricingConfirmed', true)->assertJsonPath('data.archive.reason', $input['reason']);
        foreach (['primary-root', 'primary-child'] as $key) {
            $task = Task::findOrFail($key);
            $this->assertSame('cancelled', $task->status);
            $this->assertSame($id, $task->data['cancellation']['packageId']);
        }
    }

    public function test_primary_admin_cannot_archive_or_cancel_an_individual_priced_item_after_publication_spend(): void
    {
        $actor = $this->login('الإدارة', 'app_programmer');
        $actor->update(['username' => 'mosh_admin']);
        $id = $this->postJson(self::API, ['serviceFee' => '500', 'adFee' => '300'] + self::PACKAGE)
            ->assertCreated()->json('data.id');
        $this->postJson('/api/tasks', $this->task('primary-root', $id))->assertCreated();
        $input = ['confirmPricing' => true] + $this->confirmation($id);
        $previewUrl = '/api/r34/chat?taskId=primary-root&cancellationPreview=1';
        $preview = $this->getJson($previewUrl)->assertOk()->json('data.cancellationPreview');
        $this->assertNotEmpty($preview['pricingWarning']);
        $task = Task::findOrFail('primary-root');
        $task->update(['data' => ['history' => [['previousPublication' => ['spentAmount' => '2.00']]]] + $task->data]);
        $this->assertNotEmpty($this->getJson($previewUrl)->assertOk()->json('data.cancellationPreview.blockedReason'));
        $this->postJson('/api/r34/cancelled-tasks/cancel', [
            'requestId' => 'cancel-one-priced-item', 'taskId' => $task->id, '_version' => $task->version,
            'reason' => 'إلغاء بند واحد', 'confirmPricing' => true, 'cascadeToken' => $preview['token'],
        ])->assertConflict();
        $this->postJson(self::API.'/'.$id.'/archive', $input)->assertConflict();
        $this->assertSame('in_progress', $task->fresh()->status);
    }

    public function test_only_current_general_manager_can_archive_even_an_empty_package(): void
    {
        $manager = $this->generalManager();
        $id = $this->createPackage();
        $url = self::API.'/'.$id;
        $input = $this->confirmation($id);
        $this->postJson($url.'/archive', ['requestId' => 'no-preview'])->assertUnprocessable();
        $other = $this->login();
        $this->getJson($url)->assertOk()->assertJsonMissingPath('data.archivePreview');
        $this->postJson($url.'/archive', $input)->assertForbidden();
        $this->login('تكنولوجيا المعلومات', 'app_programmer');
        $this->postJson($url.'/archive', $input)->assertForbidden();
        $this->actingAs($manager);
        $this->postJson($url.'/archive', $input)->assertOk()->assertJsonPath('data.archived', true);
        $this->postJson($url.'/archive', $input)->assertOk();
        $this->getJson($url)->assertNotFound();
        $this->postJson($url.'/finish', ['requestId' => 'finish-archived', 'version' => 2])->assertNotFound();
        $this->getJson(self::API)->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson(self::API.'?archived=1')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.archive.roots', 0);
        $this->getJson($url.'?archived=1')->assertOk()->assertJsonMissingPath('data.archivePreview')
            ->assertJsonPath('data.archive.by', $manager->name)->assertJsonPath('data.archive.reason', $input['reason']);
        $this->assertSame(1, \App\Models\AuditEvent::where('resource', 'customer-packages')->where('action', 'archive')->count());
        $this->postJson('/api/tasks', $this->task('late', $id))->assertConflict();
        $this->assertDatabaseCount('customers', 2);
        $this->login('التصميم', 'role_employee');
        $this->getJson(self::API.'?archived=1')->assertForbidden();
        $this->getJson($url.'?archived=1')->assertForbidden();
    }

    public function test_package_archive_keeps_chat_files_and_cancels_the_entire_tree_including_review(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->generalManager();
        $id = $this->createPackage();
        $url = self::API.'/'.$id;
        $this->batch([
            $this->task('root', $id), $this->task('second', $id, 'post'),
            ['parentTaskId' => 'root'] + $this->task('child'),
            ['parentTaskId' => 'child'] + $this->task('leaf'),
            $this->task('separate'),
        ], 'package-family')->assertOk();
        $key = $this->post('/api/files', [
            'file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('work.txt', 'saved file'),
            'kind' => 'task-chat',
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.key');
        $this->postJson('/api/r34/chat/send', ['taskId' => 'root', 'text' => 'رسالة محفوظة', 'files' => [$key],
            'requestId' => 'package-archive-chat'])->assertOk();
        $before = Task::findOrFail('root')->data;
        $tree = Task::findOrFail('child');
        $tree->update(['data' => ['employeeState' => 'submitted'] + $tree->data]);
        $leaf = Task::findOrFail('leaf');
        $leaf->update(['data' => ['employeeState' => 'working', 'workTiming' => [
            'activeStartedAt' => now()->subMinutes(3)->getTimestampMs(), 'totalMs' => 1000,
        ]] + $leaf->data]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.archivePreview.roots', 2)
            ->assertJsonPath('data.archivePreview.branches', 2)->assertJsonPath('data.archivePreview.review', 1);
        $this->postJson($url.'/archive', $this->confirmation($id))->assertOk();
        foreach (['root', 'second', 'child', 'leaf'] as $taskId) {
            $task = Task::findOrFail($taskId);
            $this->assertSame('cancelled', $task->status);
            $this->assertSame($id, $task->data['cancellation']['packageId']);
            $this->postJson('/api/r34/cancelled-tasks/restore', ['taskId' => $taskId, 'reason' => 'استرجاع',
                '_version' => $task->version, 'requestId' => 'restore-'.$taskId])->assertConflict();
        }
        $this->assertSame('submitted', $tree->fresh()->data['cancellation']['priorEmployeeState']);
        $this->assertSame(0, $leaf->fresh()->data['workTiming']['activeStartedAt']);
        $this->assertGreaterThanOrEqual(181000, $leaf->fresh()->data['workTiming']['totalMs']);
        $after = Task::findOrFail('root')->data;
        $this->assertSame($before['attachments'], $after['attachments']);
        $this->assertSame($before['workChat'], $after['workChat']);
        $this->assertSame('in_progress', Task::findOrFail('separate')->status);
        $this->getJson('/api/r34/cancelled-tasks')->assertOk()->assertJsonCount(4, 'data.items')
            ->assertJsonPath('data.items.0.canRestore', false);
        $this->getJson('/api/files/'.rawurlencode($key))->assertOk();
    }

    public function test_package_archive_rechecks_the_preview_and_rolls_back_if_a_task_is_billed(): void
    {
        $this->generalManager();
        $id = $this->createPackage();
        $url = self::API.'/'.$id.'/archive';
        $this->postJson('/api/tasks', $this->task('root', $id))->assertCreated();
        $stale = $this->confirmation($id);
        $this->postJson('/api/tasks', ['parentTaskId' => 'root'] + $this->task('71'))->assertCreated();
        $this->postJson($url, $stale)->assertConflict();
        $input = $this->confirmation($id);
        $this->patchJson('/api/tasks/71', ['_version' => 1, 'title' => 'اسم جديد'])->assertOk();
        $this->postJson($url, $input)->assertConflict();
        $root = Task::findOrFail('root');
        $original = $root->data;
        $root->update(['data' => ['finance21ExternalInvoice' => 'external-ref'] + $original]);
        $this->postJson($url, $this->confirmation($id))->assertConflict();
        $this->assertSame('in_progress', Task::findOrFail('71')->status);
        $root->update(['data' => $original]);
        \App\Models\Invoice::create(['id' => 'draft', 'data' => ['finance21' => ['taskIds' => [71]]]]);
        $this->postJson($url, $this->confirmation($id))->assertConflict();
        $this->assertDatabaseCount('invoices', 1);
        $this->assertSame(0, Task::where('status', 'cancelled')->count());
        $this->getJson(self::API)->assertOk()->assertJsonCount(1, 'data.items');
        $this->getJson(self::API.'?archived=1')->assertOk()->assertJsonCount(0, 'data.items');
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
