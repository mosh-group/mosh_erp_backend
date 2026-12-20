<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Setting, Task, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class SocialMainFlowTest extends TestCase
{
    use RefreshDatabase;

    private const SOCIAL = 'السوشال ميديا';
    private const ID = '42';
    private const FLOW = '/api/r34/social-subtasks/'.self::ID;
    private const LEGACY = '/api/r34/key-account/tasks';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Customer::create(['id' => 'CLIENT', 'data' => ['name' => 'Client', 'active' => true]]);
        $this->account('SALES', 'المبيعات', true);
        $this->account('MANAGER', 'التسويق', true);
        $this->account('CENTRAL', 'المهمات', true);
        $this->account('DESIGNER', 'التصميم');
        $this->account('SECOND', 'التصميم');
        $this->account('EDITOR', 'المونتاج');
        foreach (['KEY', 'OTHER', 'FIRAS', 'SHARIF', 'UNLISTED'] as $name) {
            $this->account($name, self::SOCIAL);
        }
        // The marketing manager also runs social media, without changing their employment department.
        Setting::findOrFail('department-managers')->update(['value' => [
            'المبيعات' => 'E-SALES', 'التسويق' => 'E-MANAGER', self::SOCIAL => 'E-MANAGER', 'المهمات' => 'E-CENTRAL',
        ]]);
        config([
            'mosh.key_account_task_accounts' => ['U-KEY' => 'E-KEY', 'U-OTHER' => 'E-OTHER'],
            'mosh.key_account_task_destinations.publishing.employeeId' => 'E-FIRAS',
            'mosh.personal_publishing_accounts' => ['U-FIRAS' => 'E-FIRAS', 'U-SHARIF' => 'E-SHARIF'],
        ]);
        $this->loginAs('SALES');
    }

    private function account(string $name, string $department, bool $manager = false): void
    {
        Employee::create([
            'id' => 'E-'.$name, 'department' => $department, 'status' => 'active',
            'data' => ['name' => $name, 'department' => $department, 'active' => true, 'employmentStatus' => 'active'],
        ]);
        User::create([
            'id' => 'U-'.$name, 'name' => $name, 'username' => strtolower($name), 'employee_id' => 'E-'.$name,
            'password' => 'Fixture-only-social-123!', 'role_id' => $manager ? 'role_manager' : 'role_employee',
            'department' => $department, 'active' => true, 'must_change' => false, 'auth_version' => 1, 'version' => 1,
            'data' => [
                'taskScope' => $manager ? 'department' : 'mine',
                'globalOverrides' => ['createTasks' => $manager],
                'moduleOverrides' => [User::departmentApp($department) => [
                    'view' => true, 'details' => true, 'list' => $manager, 'status' => true,
                    'create' => $manager, 'edit' => $manager, 'assign' => $manager, 'approve' => $manager,
                ]],
            ],
        ]);
    }

    private function loginAs(string $name): void
    {
        $this->actingAs(User::findOrFail('U-'.$name))->withSession(['auth_version' => 1, 'last_activity' => time()]);
    }

    private function task(): Task
    {
        return Task::findOrFail(self::ID);
    }

    private function createMain(array $fields = []): void
    {
        $this->postJson('/api/tasks', $fields + [
            'id' => self::ID, 'title' => 'Post', 'customer' => 'Client', 'customerId' => 'CLIENT',
            'department' => self::SOCIAL, 'assignmentMode' => 'manager', 'assigneeId' => '', 'assignee' => '',
            'status' => 'in_progress', 'employeeState' => 'new',
        ])->assertCreated();
        $this->assertStage('distribution', 'E-MANAGER');
    }

    private function assertStage(string $stage, string $recipient, string $department = self::SOCIAL): void
    {
        $task = $this->task();
        $this->assertNull($task->parent_id);
        $this->assertSame($stage, $task->data['socialFlow']['stage'] ?? null);
        $this->assertSame('CLIENT', $task->customer_id);
        $this->assertSame('in_progress', $task->status);
        $this->assertSame($department, $task->department);
        $this->assertSame($recipient, $task->employee_id);
    }

    private function command(string $command, array $params = []): TestResponse
    {
        return $this->postJson(self::FLOW, $params + [
            'command' => $command, 'version' => $this->task()->version, 'requestId' => (string) Str::uuid(),
        ]);
    }

    private function patchTask(array $fields): TestResponse
    {
        return $this->patchJson('/api/tasks/'.self::ID, ['_version' => $this->task()->version] + $fields);
    }

    private function assertLegacyPublishingBlocked(): void
    {
        $version = $this->task()->version;
        $response = $this->postJson(self::LEGACY.'/'.self::ID, [
            'command' => 'route', 'destination' => 'publishing', 'version' => $version, 'requestId' => (string) Str::uuid(),
        ]);
        $this->assertContains($response->status(), [403, 404, 409]);
        $this->assertSame($version, $this->task()->version);
    }

    public function test_sales_task_goes_to_the_manager_and_only_the_manager_can_approve_a_publisher(): void
    {
        $this->createMain();
        $this->loginAs('MANAGER');
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.actions', ['distribute']);
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertForbidden();
        $this->command('distribute', ['employeeIds' => ['E-KEY']])->assertOk();
        $this->assertStage('key_account', 'E-KEY');
        $this->loginAs('KEY');
        $this->assertLegacyPublishingBlocked();
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertForbidden();
        $this->command('review')->assertOk();
        $this->assertStage('approval', 'E-MANAGER');
        $this->loginAs('MANAGER');
        $this->assertEqualsCanonicalizing(['E-FIRAS', 'E-SHARIF'], $this->getJson(self::FLOW)->assertOk()->json('data.publishers.*.id'));
        $this->command('approve', ['employeeId' => 'E-UNLISTED'])->assertUnprocessable();
        User::whereKey('U-SHARIF')->update(['active' => false]);
        $this->command('approve', ['employeeId' => 'E-SHARIF'])->assertUnprocessable();
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $this->assertStage('publishing', 'E-FIRAS');
        $this->assertSame('U-MANAGER', $this->task()->data['socialFlow']['approvedBy']);
    }

    public function test_client_confirmation_is_available_to_one_owner_and_never_skips_the_manager(): void
    {
        $this->createMain();
        $this->loginAs('MANAGER');
        $this->command('distribute', ['employeeIds' => ['E-KEY', 'E-OTHER']])->assertOk();
        $this->loginAs('KEY');
        $client = fn (string $command) => $this->postJson(self::LEGACY.'/'.self::ID, [
            'command' => $command, 'version' => $this->task()->version, 'requestId' => (string) Str::uuid(),
        ]);
        $client('send')->assertNotFound();
        $this->command('claim')->assertOk();
        $client('send')->assertOk()->assertJsonPath('data.socialReview', true);
        $this->command('review')->assertForbidden();
        $client('approve')->assertOk()->assertJsonPath('data.socialReview', true);
        $this->assertStage('approval', 'E-MANAGER');
        $this->assertLegacyPublishingBlocked();
        $this->loginAs('MANAGER');
        $this->command('approve', ['employeeId' => 'E-SHARIF'])->assertOk();
        $this->assertStage('publishing', 'E-SHARIF');
    }

    public function test_review_requester_can_redirect_pending_work_and_the_manager_needs_a_fresh_review(): void
    {
        $this->createMain();
        $this->loginAs('MANAGER');
        $this->command('distribute', ['employeeIds' => ['E-OTHER', 'E-KEY']])->assertOk();
        $this->loginAs('KEY');
        $this->command('review')->assertOk();
        $this->assertStage('approval', 'E-MANAGER');
        $pendingVersion = $this->task()->version;
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.socialFlow.stage', 'approval');
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.actions', ['route']);
        $this->command('review')->assertForbidden();
        $this->loginAs('OTHER');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::FLOW)->assertNotFound();

        $this->loginAs('KEY');
        $this->command('route', ['department' => 'التصميم', 'employeeIds' => ['E-DESIGNER', 'E-SECOND']])->assertOk();
        $this->assertStage('production', 'E-DESIGNER', 'التصميم');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
        $this->loginAs('MANAGER');
        $approval = ['employeeId' => 'E-FIRAS'];
        $stale = $approval + ['version' => $pendingVersion];
        $this->assertContains($this->command('approve', $stale)->status(), [404, 409]);
        $this->assertStage('production', 'E-DESIGNER', 'التصميم');
        $this->loginAs('SECOND');
        $this->command('deliver')->assertOk();
        $this->loginAs('DESIGNER');
        $this->command('return', ['employeeIds' => ['E-KEY']])->assertOk();
        $this->loginAs('MANAGER');
        $this->command('approve', $approval)->assertForbidden();
        $this->assertStage('key_account', 'E-KEY');

        $this->loginAs('KEY');
        $this->command('review')->assertOk();
        $this->loginAs('MANAGER');
        $this->command('approve', $stale)->assertConflict();
        $this->assertStage('approval', 'E-MANAGER');
        $this->command('approve', $approval)->assertOk();
        $this->assertStage('publishing', 'E-FIRAS');
    }

    public function test_package_item_keeps_one_root_across_team_delivery_return_to_multiple_people_and_billing(): void
    {
        $packageId = $this->postJson('/api/customer-packages', [
            'name' => 'Social plan', 'customerId' => 'CLIENT', 'targets' => ['post' => 1, 'reel' => 0, 'story' => 0],
            'budget' => '50.00', 'currency' => 'AED', 'requestId' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $this->loginAs('MANAGER');
        $this->createMain(['customerPackageId' => $packageId, 'packageItemType' => 'post']);
        $this->command('distribute', ['employeeIds' => ['E-KEY', 'E-OTHER']])->assertOk();
        $this->loginAs('OTHER');
        $this->command('route', ['department' => 'التصميم', 'employeeIds' => ['E-DESIGNER', 'E-EDITOR']])->assertUnprocessable();
        $this->assertStage('key_account', 'E-KEY');
        $this->command('route', ['department' => 'التصميم', 'employeeIds' => ['E-DESIGNER', 'E-SECOND']])->assertOk();
        $this->assertStage('production', 'E-DESIGNER', 'التصميم');
        $this->loginAs('SECOND');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonFragment(['title' => 'Post']);
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonFragment(['taskId' => self::ID, 'taskEvent' => 'assignment']);
        $this->command('review')->assertForbidden();
        $this->command('return', ['employeeIds' => ['E-KEY', 'E-OTHER']])->assertForbidden();
        $this->command('deliver')->assertOk();
        $this->loginAs('DESIGNER');
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.actions', ['return']);
        $this->command('review')->assertForbidden();
        $this->command('return', ['employeeIds' => ['E-KEY', 'E-SHARIF']])->assertUnprocessable();
        $this->command('return', ['employeeIds' => ['E-KEY', 'E-KEY']])->assertUnprocessable();
        $this->assertStage('production', 'E-DESIGNER', 'التصميم');
        $this->command('return', ['employeeIds' => ['E-KEY', 'E-OTHER']])->assertOk();
        $this->assertStage('key_account', 'E-KEY');
        foreach (['KEY', 'OTHER'] as $name) {
            $this->loginAs($name);
            $this->getJson('/api/task-views/mine')->assertOk()->assertJsonFragment(['title' => 'Post']);
            $this->getJson('/api/r19/notifications')->assertOk()->assertJsonFragment(['taskId' => self::ID, 'taskEvent' => 'assignment']);
            $this->assertContains('review', $this->getJson(self::FLOW)->assertOk()->json('data.actions'));
        }
        $this->command('review')->assertOk();
        $this->loginAs('MANAGER');
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonFragment(['title' => 'مهمة بانتظار اعتماد النشر: Post']);
        $this->command('approve', ['employeeId' => 'E-SHARIF'])->assertOk();
        $this->assertStage('publishing', 'E-SHARIF');
        $this->assertSame('U-MANAGER', $this->task()->data['socialFlow']['approvedBy']);
        $approvalHistory = $this->task()->data['history'];
        $this->loginAs('SHARIF');
        $this->patchTask(['employeeState' => 'received'])->assertOk();
        $this->patchTask(['employeeState' => 'working'])->assertOk();
        $this->travel(3)->seconds();
        $this->patchTask(['employeeState' => 'submitted'])->assertOk();
        $task = $this->task();
        $this->assertSame('المهمات', $task->department);
        $this->assertSame('finished', $task->data['employeeState']);
        $this->assertSame('in_progress', $task->status);
        $this->assertNull($task->employee_id);
        $this->assertSame($packageId, $task->data['customerPackageId']);
        $this->assertArrayNotHasKey('socialFlow', $task->data);
        $this->assertSame($approvalHistory, array_slice($task->data['history'], 0, count($approvalHistory)));
        $this->loginAs('CENTRAL');
        $this->patchTask(['status' => 'awaiting_invoice'])->assertOk();
        $this->loginAs('SALES');
        $this->getJson('/api/customer-packages/'.$packageId)->assertOk()->assertJsonCount(1, 'data.tasks')
            ->assertJsonPath('data.counts.post', ['created' => 1, 'done' => 1]);
        $this->assertDatabaseCount('invoices', 0);
    }

    private function createLegacy(string $state): void
    {
        Task::create([
            'id' => self::ID, 'department' => self::SOCIAL, 'status' => 'in_progress', 'employee_id' => 'E-KEY',
            'customer_id' => 'CLIENT', 'version' => 1, 'data' => [
                'id' => 42, 'taskNo' => 'TASK/00042', 'title' => 'Legacy post', 'department' => self::SOCIAL,
                'customer' => 'Client', 'customerId' => 'CLIENT', 'status' => 'in_progress', 'employeeState' => $state,
                'assigneeId' => 'E-KEY', 'assignee' => 'KEY', 'reviewManager' => $state === 'submitted' ? 'MANAGER' : '',
                'workChat' => [['id' => 'draft', 'text' => 'Original message']],
            ],
        ]);
    }

    public function test_only_the_assigned_key_account_or_manager_can_act_on_an_existing_submission(): void
    {
        $this->createLegacy('submitted');
        $this->loginAs('OTHER');
        $this->getJson(self::FLOW)->assertNotFound();
        $this->command('route', ['department' => 'التصميم', 'employeeId' => 'E-DESIGNER'])->assertNotFound();
        $this->loginAs('MANAGER');
        $actions = $this->getJson(self::FLOW)->assertOk()->json('data.actions');
        $this->assertEqualsCanonicalizing(['approve', 'return'], $actions);
        $this->assertArrayNotHasKey('socialFlow', $this->task()->data);
        $this->command('return', ['employeeIds' => ['E-OTHER', 'E-KEY']])->assertOk();
        $this->assertStage('key_account', 'E-OTHER');
        $this->assertSame('new', $this->task()->data['employeeState']);
        $this->assertEmpty($this->task()->data['reviewManager'] ?? '');
        $this->command('approve', ['employeeId' => 'E-SHARIF'])->assertForbidden();
    }

    public static function legacyStates(): array
    {
        return [['submitted'], ['new']];
    }

    #[DataProvider('legacyStates')]
    public function test_existing_assigned_social_post_can_be_transferred_without_recreating_it(string $state): void
    {
        $this->createLegacy($state);
        $this->loginAs('KEY');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.taskNo', 'TASK/00042')
            ->assertJsonPath('data.0.legacySocialStage', 'key_account');
        $this->assertLegacyPublishingBlocked();
        $actions = $this->getJson(self::FLOW)->assertOk()->json('data.actions');
        $this->assertContains('route', $actions);
        $this->assertContains('review', $actions);
        $this->assertArrayNotHasKey('socialFlow', $this->task()->data);
        $this->command('route', ['department' => 'التصميم', 'employeeId' => 'E-DESIGNER', 'version' => 2])->assertConflict();
        $this->assertSame($state, $this->task()->data['employeeState']);
        $this->assertArrayNotHasKey('socialFlow', $this->task()->data);
        $this->command('route', ['department' => 'التصميم', 'employeeId' => 'E-DESIGNER'])->assertOk();
        $this->assertStage('production', 'E-DESIGNER', 'التصميم');
        $task = $this->task();
        $this->assertSame('new', $task->data['employeeState']);
        $this->assertEmpty($task->data['reviewManager'] ?? '');
        $this->assertSame('Original message', $task->data['workChat'][0]['text']);
        $this->assertSame('TASK/00042', $task->data['taskNo']);
        $this->assertDatabaseCount('tasks', 1);
    }
}
