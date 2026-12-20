<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Setting, Task, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class SocialSubtaskFlowTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/r34/social-subtasks';
    private const ID = 'TASK/REEL';
    private const MARKETING = 'التسويق';
    private const PUBLISHING = 'النشر';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $managers = [self::MARKETING => 'MARKETING', 'التصميم' => 'WALID',
            'التصوير' => 'PHOTO', 'المونتاج' => 'EDITING'];
        foreach ($managers as $department => $name) $this->account($name, $department, true);
        Setting::findOrFail('department-managers')->update(['value' => [self::PUBLISHING => 'E-MARKETING'] + array_map(fn ($name) => 'E-'.$name, $managers)]);
        foreach (['KEY', 'OTHER', 'UNLISTED'] as $name) $this->account($name, self::MARKETING);
        foreach (['FIRAS', 'SHARIF'] as $name) $this->account($name, self::PUBLISHING);
        $this->account('PARENT-OWNER', self::MARKETING);
        $this->account('DESIGNER', 'التصميم');
        $this->account('EDITOR', 'المونتاج');
        config([
            'mosh.key_account_task_accounts' => ['U-KEY' => 'E-KEY', 'U-OTHER' => 'E-OTHER'],
            'mosh.key_account_task_destinations.design.employeeId' => 'E-WALID',
            'mosh.personal_publishing_accounts' => ['U-FIRAS' => 'E-FIRAS', 'U-SHARIF' => 'E-SHARIF'],
            'mosh.publishing_calendar_accounts' => ['U-FIRAS' => 'E-FIRAS'],
        ]);
        Customer::create(['id' => 'CLIENT', 'data' => ['name' => 'Client']]);
        Task::create([
            'id' => 'PARENT', 'department' => 'التسويق', 'customer_id' => 'CLIENT', 'status' => 'in_progress',
            'employee_id' => 'E-PARENT-OWNER', 'version' => 1,
            'data' => [
                'id' => 'PARENT', 'title' => 'Social campaign', 'department' => 'التسويق', 'customer' => 'Client',
                'status' => 'in_progress', 'assigneeId' => 'E-PARENT-OWNER', 'employeeState' => 'received',
            ],
        ]);
        $this->signIn('MARKETING');
    }

    private function account(string $name, string $department, bool $manager = false): void
    {
        Employee::create([
            'id' => 'E-'.$name, 'department' => $department, 'status' => 'active',
            'data' => ['name' => $name, 'department' => $department, 'active' => true, 'employmentStatus' => 'active'],
        ]);
        User::create([
            'id' => 'U-'.$name, 'name' => $name, 'username' => strtolower($name), 'password' => 'Fixture-only-social-123!',
            'role_id' => $manager ? 'role_manager' : 'role_employee', 'employee_id' => 'E-'.$name,
            'department' => $department, 'active' => true, 'must_change' => false, 'auth_version' => 1, 'version' => 1,
            'data' => [
                'taskScope' => $manager ? 'department' : 'mine',
                'moduleOverrides' => [User::departmentApp($department) => [
                    'view' => true, 'details' => true, 'status' => true, 'edit' => $manager,
                    'assign' => $manager, 'list' => $manager,
                ]],
            ],
        ]);
    }

    private function signIn(string $name): void
    {
        $this->actingAs(User::findOrFail('U-'.$name))->withSession(['auth_version' => 1, 'last_activity' => time()]);
    }

    private function createTask(array $override = []): TestResponse
    {
        if (!isset($override['department']) && !array_key_exists('parentTaskId', $override)) {
            $override += ['socialKeyAccountIds' => [$override['assigneeId'] ?? 'E-KEY']];
        }
        return $this->postJson('/api/tasks', $override + [
            'id' => self::ID, 'parentTaskId' => 'PARENT', 'title' => 'Reel 1', 'customer' => 'Client',
            'department' => self::MARKETING, 'assignmentMode' => 'direct', 'assigneeId' => 'E-KEY', 'assignee' => 'KEY',
            'status' => 'in_progress', 'employeeState' => 'new', 'history' => [['text' => 'Brief']],
            'workChat' => [['id' => 'chat-1', 'text' => 'Use the approved script']],
        ]);
    }

    private function task(): Task
    {
        return Task::findOrFail(self::ID);
    }

    private function detail(): TestResponse
    {
        return $this->getJson(self::API.'/'.rawurlencode(self::ID));
    }

    private function command(string $command, array $params = []): TestResponse
    {
        return $this->postJson(self::API.'/'.rawurlencode(self::ID), $params + [
            'command' => $command, 'version' => $this->task()->version, 'requestId' => (string) Str::uuid(),
        ]);
    }

    private function updateTask(array $fields): TestResponse
    {
        return $this->postJson('/api/transactions', ['operations' => [[
            'resource' => 'tasks', 'id' => self::ID, 'action' => 'update',
            'version' => $this->task()->version, 'data' => $fields,
        ]]], ['Idempotency-Key' => (string) Str::uuid()]);
    }

    private function assertStage(string $stage, string $department, ?string $employeeId, string $state = 'new'): void
    {
        $task = $this->task();
        $this->assertSame('PARENT', $task->parent_id);
        $this->assertSame($stage, $task->data['socialFlow']['stage']);
        $this->assertSame($department, $task->department);
        $this->assertSame($employeeId, $task->employee_id);
        $this->assertSame($state, $task->data['employeeState']);
        $this->assertSame('in_progress', $task->status);
    }

    private function assertInbox(bool $assigned): void
    {
        $expected = $assigned ? [self::ID] : [];
        $this->assertSame($expected, $this->getJson('/api/task-views/mine')->assertOk()->json('data.*.id'));
        $this->assertSame($expected, $this->getJson('/api/communication/counts')->assertOk()->json('data.assignedTasks.*.id'));
        $notifications = $this->getJson('/api/r19/notifications')->assertOk()->json('data.items');
        $this->assertSame($expected, array_column($notifications, 'taskId'));
    }

    private function finishPublication(string $publisher, bool $pause): void
    {
        $this->updateTask(['employeeState' => 'received'])->assertOk();
        $this->postJson('/api/transactions', ['operations' => [
            ['resource' => 'tasks', 'id' => self::ID, 'action' => 'update',
                'version' => $this->task()->version, 'data' => ['employeeState' => 'working']],
            ['resource' => 'work-presence', 'id' => 'id:E-'.$publisher, 'action' => 'create',
                'data' => ['mode' => 'active', 'noWork' => false, 'pausedTaskId' => '']],
        ]], ['Idempotency-Key' => (string) Str::uuid()])->assertOk()
            ->assertJsonPath('data.changes.0.data.employeeState', 'working')
            ->assertJsonPath('data.changes.1.data.mode', 'active');
        $this->travel(3)->seconds();
        if ($pause) $this->updateTask(['employeeState' => 'paused'])->assertOk();
        $this->updateTask(['employeeState' => 'submitted'])->assertOk()
            ->assertJsonPath('data.changes.0.data.status', 'completed')
            ->assertJsonPath('data.changes.0.data.employeeState', 'finished')
            ->assertJsonPath('data.changes.0.data.completedBy', $publisher)
            ->assertJsonPath('data.changes.0.data.reviewManager', '')
            ->assertJsonPath('data.changes.0.data.workTiming.activeStartedAt', 0);
        $completed = $this->task();
        $this->assertSame('completed', $completed->status);
        $this->assertSame('U-MARKETING', $completed->data['socialFlow']['approvedBy']);
        $this->assertSame('E-'.$publisher, $completed->data['workTiming']['approvedExecutions'][0]['employeeId']);
        $this->assertContains('تم النشر وإكمال المهمة الفرعية المعتمدة.', array_column($completed->data['history'], 'text'));
        $this->getJson('/api/task-views/completed')->assertOk()
            ->assertJsonPath('data.0.id', self::ID)->assertJsonPath('data.0.reviewStatus', 'approved');
        $this->getJson('/api/communication/counts')->assertOk()->assertJsonCount(0, 'data.assignedTasks');
        $this->signIn('MARKETING');
        $this->getJson('/api/communication/counts')->assertOk()->assertJsonCount(0, 'data.assignedTasks');
    }

    public function test_older_subtask_form_preserves_an_explicit_key_account(): void
    {
        $this->createTask(['department' => 'السوشال ميديا'])->assertCreated();
        $this->assertStage('key_account', self::MARKETING, 'E-KEY');
        $this->signIn('KEY');
        $this->assertInbox(true);
        $this->signIn('OTHER');
        $this->assertInbox(false);
    }

    public function test_marketing_manager_can_distribute_the_single_incoming_subtask_to_multiple_key_accounts(): void
    {
        $this->createTask(['socialKeyAccountIds' => [], 'assigneeId' => '', 'assignee' => '', 'assignmentMode' => 'manager'])
            ->assertCreated();
        $this->assertStage('distribution', self::MARKETING, 'E-MARKETING');
        $this->signIn('KEY');
        $this->assertInbox(false);
        $this->command('distribute', ['employeeIds' => ['E-KEY']])->assertNotFound();

        $this->signIn('MARKETING');
        $this->assertInbox(true);
        $detail = $this->detail()->assertOk()->assertJsonPath('data.actions', ['distribute']);
        $this->assertEqualsCanonicalizing(['E-KEY', 'E-OTHER'], $detail->json('data.keyAccounts.*.id'));
        $this->updateTask(['employeeState' => 'working'])->assertConflict();
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertForbidden();
        foreach ([[], ['E-KEY', 'E-KEY'], ['E-KEY', 'E-SHARIF'], ['E-MARKETING'], ['E-FIRAS']] as $invalid) {
            $this->command('distribute', ['employeeIds' => $invalid])->assertUnprocessable();
        }
        $this->command('distribute', ['employeeIds' => ['E-KEY', 'E-OTHER']])->assertOk();
        $this->command('distribute', ['employeeIds' => ['E-KEY'], 'version' => $detail->json('data.version')])->assertConflict();
        $this->assertStage('key_account', self::MARKETING, 'E-KEY');
        $this->assertSame(1, Task::where('parent_id', 'PARENT')->count());
        $this->assertInbox(false);
        $this->signIn('KEY');
        $this->assertInbox(true);
        $this->command('distribute', ['employeeIds' => ['E-KEY']])->assertForbidden();
        $this->signIn('OTHER');
        $this->assertInbox(true);
        $this->command('claim')->assertOk();

        $this->signIn('MARKETING');
        $this->command('distribute', ['employeeIds' => ['E-KEY']])->assertForbidden();
        $this->signIn('OTHER');
        $this->command('review')->assertOk();
        $this->signIn('MARKETING');
        $this->assertInbox(true);
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $this->assertStage('publishing', self::PUBLISHING, 'E-FIRAS');
        $this->signIn('FIRAS');
        $this->assertInbox(true);
        $this->detail()->assertOk()->assertJsonPath('data.actions', []);
        $this->command('return', ['employeeId' => 'E-KEY'])->assertForbidden();
        $this->finishPublication('FIRAS', true);
    }

    public function test_manager_can_replace_marketing_selection_only_while_unclaimed(): void
    {
        $this->createTask(['socialKeyAccountIds' => ['E-KEY']])->assertCreated();
        $this->signIn('KEY');
        $this->assertInbox(true);
        $this->signIn('OTHER');
        $this->assertInbox(false);
        $this->signIn('MARKETING');
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['distribute']);
        $this->command('distribute', ['employeeIds' => ['E-OTHER']])->assertOk();
        $this->assertStage('key_account', self::MARKETING, 'E-OTHER');
        $this->signIn('KEY');
        $this->assertInbox(false);
        $this->detail()->assertNotFound();
        $this->signIn('OTHER');
        $this->assertInbox(true);
        $this->updateTask(['employeeState' => 'received'])->assertOk();
        $this->signIn('MARKETING');
        $this->command('distribute', ['employeeIds' => ['E-KEY']])->assertForbidden();
    }

    public function test_only_selected_key_accounts_can_pick_up_the_same_subtask_and_first_claim_is_exclusive(): void
    {
        $this->createTask(['socialKeyAccountIds' => ['E-KEY', 'E-OTHER']])->assertCreated();
        $this->assertSame(1, Task::where('parent_id', 'PARENT')->count());
        foreach (['KEY', 'OTHER', 'UNLISTED'] as $name) {
            $this->signIn($name);
            $this->assertInbox($name !== 'UNLISTED');
        }
        $this->command('claim')->assertNotFound();
        $this->signIn('KEY');
        $this->updateTask(['employeeState' => 'working'])->assertConflict();
        $this->signIn('OTHER');
        $this->assertContains('claim', $this->detail()->assertOk()->json('data.actions'));
        $this->command('claim')->assertOk();
        $this->assertStage('key_account', self::MARKETING, 'E-OTHER', 'received');
        $this->assertSame(['E-OTHER'], $this->task()->data['socialFlow']['keyAccountIds']);
        $this->signIn('KEY');
        $this->command('claim')->assertNotFound();
        $this->assertInbox(false);
        $this->signIn('OTHER');
        $this->updateTask(['employeeState' => 'working'])->assertOk();
    }

    public function test_same_subtask_moves_from_marketing_to_key_account_to_production_and_back_before_approval(): void
    {
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.canCreateSocialSubtask', true);
        $this->assertEqualsCanonicalizing(['E-KEY', 'E-OTHER'],
            $this->getJson(self::API.'/options')->assertOk()->json('data.keyAccounts.*.id'));
        $this->createTask(['socialKeyAccountIds' => ['E-KEY']])->assertCreated();
        $this->assertStage('key_account', self::MARKETING, 'E-KEY');
        $chat = $this->task()->data['workChat'];

        $this->signIn('KEY');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonFragment(['id' => self::ID]);
        $details = $this->detail()->assertOk()->assertJsonPath('data.walid.id', 'E-WALID')
            ->assertJsonPath('data.keyAccountId', 'E-KEY');
        $this->assertEqualsCanonicalizing(array_values(array_diff(\App\Support\BusinessRules::departments(), [self::PUBLISHING])), $details->json('data.departments.*.name'));
        $this->assertEqualsCanonicalizing(['route', 'review'], $details->json('data.actions'));
        $this->updateTask(['employeeState' => 'working'])->assertOk();
        $this->travel(2)->minutes();
        $route = ['department' => 'التصميم', 'employeeId' => 'E-DESIGNER', 'note' => 'Reel cover',
            'requestId' => 'social-route-1', 'version' => $this->task()->version];
        $this->command('route', $route)->assertOk()->assertJsonPath('data.id', self::ID)->assertJsonPath('data.task', null);
        $this->command('route', $route)->assertOk()->assertJsonPath('data.task', null);
        $this->assertSame($route['version'] + 1, $this->task()->version);
        $this->assertStage('production', 'التصميم', 'E-DESIGNER');
        $clock = $this->task()->data['workTiming'];
        $this->assertSame(0, $clock['activeStartedAt']);
        $this->assertSame('E-KEY', $clock['sessions'][0]['workerId']);
        $this->assertGreaterThanOrEqual(120000, $clock['totalMs']);

        $this->signIn('DESIGNER');
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['return']);
        $this->command('return', ['employeeId' => 'E-OTHER'])->assertOk();
        $this->assertStage('key_account', self::MARKETING, 'E-OTHER');
        $this->signIn('OTHER');
        $this->command('route', ['department' => 'المونتاج', 'employeeId' => 'E-EDITOR'])->assertOk();
        $this->assertStage('production', 'المونتاج', 'E-EDITOR');
        $this->signIn('EDITOR');
        $this->command('return', ['employeeId' => 'E-KEY'])->assertOk();
        $this->signIn('KEY');
        $this->command('review')->assertOk();
        $this->assertStage('approval', self::MARKETING, 'E-MARKETING');

        $this->signIn('UNLISTED');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertNotFound();
        $this->signIn('MARKETING');
        $details = $this->detail()->assertOk();
        $this->assertEqualsCanonicalizing(['E-FIRAS', 'E-SHARIF'], $details->json('data.publishers.*.id'));
        $this->command('approve', ['employeeId' => 'E-SHARIF'])->assertOk();
        $this->assertStage('publishing', self::PUBLISHING, 'E-SHARIF');
        $saved = $this->task();
        $this->assertSame('U-MARKETING', $saved->data['socialFlow']['approvedBy']);
        $this->assertSame('E-SHARIF', $saved->data['socialFlow']['publisherId']);
        $this->assertSame('CLIENT', $saved->customer_id);
        $this->assertSame($chat, $saved->data['workChat']);
        $this->assertSame($clock['sessions'], $saved->data['workTiming']['sessions']);
        $this->assertSame('Brief', $saved->data['history'][0]['text']);
        $this->assertStringContainsString('Reel cover', json_encode($saved->data['history']));
        $this->assertSame(1, Task::where('parent_id', 'PARENT')->count());
        $this->signIn('SHARIF');
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.canAccessPublishingCalendar', false);
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonFragment(['id' => self::ID]);
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonFragment(['taskId' => self::ID, 'taskEvent' => 'assignment']);
        $this->finishPublication('SHARIF', false);
    }

    public function test_each_task_department_can_receive_and_return_work_without_publishing(): void
    {
        $this->createTask()->assertCreated();
        foreach (\App\Support\BusinessRules::departments() as $index => $department) {
            if ($department === self::PUBLISHING) {
                $this->signIn('KEY');
                $this->command('route', ['department' => $department, 'employeeId' => 'E-FIRAS'])->assertUnprocessable();
                $this->command('route', ['department' => $department])->assertUnprocessable();
                continue;
            }
            $name = 'RECIPIENT'.$index;
            $this->account($name, $department);
            $this->signIn('KEY');
            $this->command('route', ['department' => $department, 'employeeId' => 'E-'.$name])->assertOk();
            $this->assertStage('production', $department, 'E-'.$name);
            $this->signIn($name);
            $this->assertInbox(true);
            $this->detail()->assertOk()->assertJsonPath('data.actions', ['return']);
            $this->command('return', ['employeeId' => 'E-KEY'])->assertOk();
            $this->assertStage('key_account', self::MARKETING, 'E-KEY');
        }
    }

    public function test_key_account_can_send_to_a_new_department_and_each_selected_employee_gets_the_task(): void
    {
        $this->account('SALE1', 'المبيعات');
        $this->account('SALE2', 'المبيعات');
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $options = collect($this->detail()->assertOk()->json('data.departments'))->keyBy('name');
        $this->assertEqualsCanonicalizing(['E-SALE1', 'E-SALE2'], array_column($options['المبيعات']['employees'], 'id'));
        $this->assertNotContains('E-FIRAS', array_column($options[self::MARKETING]['employees'], 'id'));
        $this->command('route', ['department' => 'unknown'])->assertUnprocessable();
        $this->command('route', ['department' => 'المبيعات', 'employeeIds' => ['E-SALE1', 'E-EDITOR']])->assertUnprocessable();
        $this->command('route', ['department' => 'المبيعات', 'employeeIds' => ['E-SALE1', 'E-SALE2']])->assertOk();
        $this->assertStage('production', 'المبيعات', 'E-SALE1');
        $this->signIn('SALE2');
        $this->assertInbox(true);
        $this->command('deliver')->assertOk();
        $this->signIn('SALE1');
        $this->assertInbox(true);
        $this->command('return', ['employeeId' => 'E-KEY'])->assertOk();
        $this->assertStage('key_account', self::MARKETING, 'E-KEY');
        $this->signIn('KEY');
        $this->command('route', ['department' => 'التسويق'])->assertOk();
        $this->assertStage('production', 'التسويق', null);
    }

    public function test_production_team_delivers_individually_then_returns_one_subtask_for_approval(): void
    {
        $this->account('SECOND', 'التصميم');
        $this->account('THIRD', 'التصميم');
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $ids = ['E-DESIGNER', 'E-SECOND', 'E-THIRD'];
        $this->command('route', ['department' => 'التصميم', 'employeeIds' => $ids])->assertOk();
        $this->assertStage('production', 'التصميم', 'E-DESIGNER');
        $this->assertSame($ids, $this->task()->data['socialFlow']['pendingProductionIds']);
        foreach (['DESIGNER', 'SECOND', 'THIRD'] as $name) {
            $this->signIn($name);
            $this->assertInbox(true);
            $this->detail()->assertOk()->assertJsonPath('data.actions', ['deliver']);
            $this->command('return', ['employeeId' => 'E-KEY'])->assertForbidden();
        }
        $this->signIn('WALID');
        $this->command('return', ['employeeId' => 'E-KEY'])->assertForbidden();
        $this->updateTask(['assigneeId' => 'E-THIRD'])->assertStatus(409);
        $this->signIn('SECOND');
        $this->getJson('/api/r34/chat?taskId='.rawurlencode(self::ID))->assertOk()
            ->assertJsonPath('data.canPost', true)->assertJsonPath('data.canAttach', true);
        $this->postJson('/api/r34/chat/send', ['taskId' => self::ID, 'text' => 'My draft', 'requestId' => (string) Str::uuid()])->assertOk();
        $this->command('deliver', ['note' => 'Cover done'])->assertOk();
        $this->assertInbox(false);
        $this->command('deliver')->assertNotFound();
        $this->assertSame(['E-DESIGNER','E-THIRD'], $this->task()->data['socialFlow']['pendingProductionIds']);
        $this->signIn('DESIGNER');
        $this->command('deliver')->assertOk();
        $this->assertStage('production', 'التصميم', 'E-THIRD');
        $this->signIn('THIRD');
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['return']);
        $this->command('return', ['employeeId' => 'E-KEY'])->assertOk();
        $this->assertStage('key_account', self::MARKETING, 'E-KEY');
        $this->assertArrayNotHasKey('pendingProductionIds', $this->task()->data['socialFlow']);
        $this->assertContains('My draft', array_column($this->task()->data['workChat'], 'text'));
        $this->signIn('KEY');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertForbidden();
        $this->command('review')->assertOk();
        $this->signIn('MARKETING');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $this->assertStage('publishing', self::PUBLISHING, 'E-FIRAS');
        $this->assertSame(1, Task::where('parent_id', 'PARENT')->count());
    }

    public function test_team_requires_distinct_available_people_in_the_selected_department(): void
    {
        $this->account('INACTIVE', 'التصميم');
        User::whereKey('U-INACTIVE')->update(['active' => false]);
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        foreach (['E-INACTIVE','E-DESIGNER','E-EDITOR','E-UNKNOWN'] as $id) {
            $this->command('route', ['department' => 'التصميم', 'employeeIds' => ['E-DESIGNER', $id]])->assertUnprocessable();
        }
        $this->command('route', ['department' => 'التصميم', 'employeeIds' => ['E-DESIGNER'], 'employeeId' => 'E-WALID'])->assertUnprocessable();
        $this->assertStage('key_account', self::MARKETING, 'E-KEY');
    }

    public function test_department_queue_walid_and_manager_revision_keep_the_gate_closed_until_approval(): void
    {
        $this->createTask(['socialKeyAccountIds' => ['E-KEY', 'E-OTHER']])->assertCreated();
        $this->signIn('OTHER');
        $this->command('route', ['department' => 'التصوير', 'employeeId' => ''])->assertOk();
        $this->assertStage('production', 'التصوير', null);
        $this->assertSame('E-OTHER', $this->task()->data['socialFlow']['keyAccountId']);
        $this->signIn('PHOTO');
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.taskEvent', 'distribution')->assertJsonPath('data.items.0.taskId', self::ID);
        $this->command('return', ['employeeId' => 'E-KEY'])->assertOk();
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.items', []);
        $this->signIn('KEY');
        $this->command('route', ['department' => 'التصميم', 'employeeId' => 'E-WALID'])->assertOk();
        $this->assertStage('production', 'التصميم', 'E-WALID');
        $this->signIn('WALID');
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.taskEvent', 'assignment');
        $this->command('return', ['employeeId' => 'E-KEY'])->assertOk();
        $this->signIn('KEY');
        $this->command('review')->assertOk();
        $this->signIn('MARKETING');
        $original = $this->task()->version;
        $this->command('return', ['employeeId' => 'E-KEY', 'note' => 'Revise the ending'])->assertOk();
        $this->assertStage('key_account', self::MARKETING, 'E-KEY');
        $this->signIn('KEY');
        $this->command('review')->assertOk();
        $this->signIn('MARKETING');
        $this->command('approve', ['employeeId' => 'E-FIRAS', 'version' => $original])->assertConflict();
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $this->assertStage('publishing', self::PUBLISHING, 'E-FIRAS');
        foreach (['title' => 'New title', 'description' => 'New version', 'customer' => '', 'assigneeId' => 'E-SHARIF'] as $key => $value) {
            $this->updateTask([$key => $value])->assertForbidden();
        }
    }

    public function test_permissions_and_generic_edits_cannot_skip_approval_or_change_the_publisher(): void
    {
        $this->createTask(['socialFlow' => ['stage' => 'publishing']])->assertForbidden();
        $this->createTask(['socialKeyAccountIds' => ['E-KEY', 'E-KEY']])->assertUnprocessable();
        $this->createTask(['socialKeyAccountIds' => ['E-KEY', 'E-FIRAS']])->assertUnprocessable();
        $this->createTask(['assigneeId' => 'E-FIRAS', 'assignee' => 'FIRAS'])->assertUnprocessable();
        $this->createTask()->assertCreated();
        $this->signIn('OTHER');
        $this->getJson(self::API.'/options')->assertForbidden();
        $this->detail()->assertNotFound();
        $this->command('review')->assertNotFound();
        $this->signIn('KEY');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertForbidden();
        $this->command('route', ['department' => self::MARKETING, 'employeeId' => 'E-FIRAS'])->assertUnprocessable();
        $this->command('route', ['department' => 'التصميم', 'employeeId' => 'E-EDITOR'])->assertUnprocessable();
        $this->assertStage('key_account', self::MARKETING, 'E-KEY');
        $this->command('review')->assertOk();
        $this->signIn('MARKETING');
        foreach ([
            ['department' => self::MARKETING, 'assigneeId' => 'E-FIRAS', 'assignmentMode' => 'direct'],
            ['socialFlow' => null], ['parentTaskId' => null], ['status' => 'completed'],
        ] as $patch) $this->assertContains($this->updateTask($patch)->status(), [403, 409]);
        $this->command('approve', ['employeeId' => 'E-UNLISTED'])->assertUnprocessable();
        User::findOrFail('U-SHARIF')->update(['active' => false]);
        $this->detail()->assertOk()->assertJsonPath('data.publishers.*.id', ['E-FIRAS']);
        $this->command('approve', ['employeeId' => 'E-SHARIF'])->assertUnprocessable();
        $this->assertStage('approval', self::MARKETING, 'E-MARKETING');
    }

    public function test_inactive_employees_and_replaced_managers_no_longer_qualify_for_their_old_role(): void
    {
        foreach (['E-OTHER', 'E-DESIGNER'] as $id) {
            $person = Employee::findOrFail($id);
            $person->update(['data' => ['active' => false] + $person->data]);
        }
        $this->assertEqualsCanonicalizing(['E-KEY'],
            $this->getJson(self::API.'/options')->assertOk()->json('data.keyAccounts.*.id'));
        $this->createTask(['socialKeyAccountIds' => ['E-KEY', 'E-OTHER']])->assertUnprocessable();
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $this->detail()->assertOk()->assertJsonMissing(['id' => 'E-DESIGNER']);
        $this->command('route', ['department' => 'التصميم', 'employeeId' => 'E-DESIGNER'])->assertUnprocessable();
        $this->command('review')->assertOk();

        $this->account('REPLACEMENT', self::MARKETING, true);
        $managers = Setting::findOrFail('department-managers');
        $managers->update(['value' => [self::MARKETING => 'E-REPLACEMENT'] + $managers->value]);
        $this->signIn('MARKETING');
        $this->command('approve', ['employeeId' => 'E-SHARIF'])->assertForbidden();
        $this->signIn('REPLACEMENT');
        $this->command('approve', ['employeeId' => 'E-SHARIF'])->assertOk();
        $this->assertSame('U-REPLACEMENT', $this->task()->data['socialFlow']['approvedBy']);
    }

    public function test_manager_intake_with_reserved_task_number_and_parent_history_can_be_retried(): void
    {
        $id = $this->postJson('/api/task-views/reserve', ['count' => 1])->assertSuccessful()->json('data.first');
        $title = 'ريل اليوم';
        $entry = ['text' => 'تمت إضافة مهمة فرعية: '.$title];
        $body = ['operations' => [
            ['action' => 'update', 'resource' => 'tasks', 'id' => 'PARENT', 'version' => 1, 'data' => ['history' => [$entry]]],
            ['action' => 'create', 'resource' => 'tasks', 'id' => $id, 'data' => [
                'id' => $id, 'taskNo' => sprintf('TASK/%05d', $id), 'title' => $title, 'parentTaskId' => 'PARENT',
                'department' => self::MARKETING, 'customer' => 'Client', 'assignmentMode' => 'manager',
                'assignee' => '', 'assigneeId' => '', 'socialKeyAccountIds' => [], 'employeeState' => 'new',
                'status' => 'in_progress', 'salesOrderId' => null, 'salesOrderNo' => '',
            ]],
        ]];
        $headers = ['Idempotency-Key' => 'social-subtask-'.$id];
        $receipt = $this->postJson('/api/transactions', $body, $headers)->assertOk()
            ->assertJsonPath('data.changes.1.data.socialFlow.stage', 'distribution')->json('data.transactionId');
        $this->postJson('/api/transactions', $body, $headers)->assertOk()->assertJsonPath('data.transactionId', $receipt);
        $this->assertCount(1, Task::findOrFail('PARENT')->data['history']);
        $this->assertSame(1, Task::where('parent_id', 'PARENT')->count());
        $this->signIn('MARKETING');
        $this->getJson(self::API.'/'.$id)->assertOk()->assertJsonPath('data.actions', ['distribute']);
    }

    public function test_batch_creation_returns_a_receipt_and_the_receiving_department_can_assign_its_own_staff(): void
    {
        $operations = [
            ['action' => 'update', 'resource' => 'tasks', 'id' => 'PARENT', 'version' => 1,
                'data' => ['history' => [['text' => 'Reel 1 created']]]],
            ['action' => 'create', 'resource' => 'tasks', 'id' => self::ID, 'data' => [
                'title' => 'Reel 1', 'parentTaskId' => 'PARENT', 'department' => self::MARKETING, 'customer' => 'Client',
                'assigneeId' => 'E-KEY', 'assignmentMode' => 'direct', 'socialKeyAccountIds' => ['E-KEY', 'E-OTHER'],
            ]],
        ];
        $this->postJson('/api/transactions', ['operations' => $operations], ['Idempotency-Key' => 'social-batch'])
            ->assertOk()->assertJsonPath('data.changes.1.id', self::ID)->assertJsonPath('data.changes.1.data.socialFlow.stage', 'key_account')
            ->assertJsonPath('data.changes.1.data.socialFlow.keyAccountIds', ['E-KEY', 'E-OTHER']);
        $this->signIn('OTHER');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->assertStage('production', 'التصميم', null);
        $this->signIn('WALID');
        $this->updateTask(['assigneeId' => 'E-EDITOR', 'assignmentMode' => 'manager_assigned'])->assertUnprocessable();
        $this->updateTask(['assigneeId' => 'E-DESIGNER', 'assignmentMode' => 'manager_assigned'])->assertOk();
        $this->assertStage('production', 'التصميم', 'E-DESIGNER');
        $this->signIn('DESIGNER');
        $this->updateTask(['employeeState' => 'working'])->assertOk();
        $this->updateTask(['employeeState' => 'submitted'])->assertConflict();
        $this->command('return', ['employeeId' => 'E-FIRAS'])->assertUnprocessable();
        $this->command('return', ['employeeId' => 'E-OTHER'])->assertOk();
        $this->assertStage('key_account', self::MARKETING, 'E-OTHER');
    }

    public function test_only_the_social_root_enters_manager_distribution_not_an_ordinary_subtask(): void
    {
        $this->createTask(['department' => 'التسويق', 'assignee' => 'MARKETING', 'assigneeId' => 'E-MARKETING'])
            ->assertCreated();
        $this->assertArrayNotHasKey('socialFlow', $this->task()->data);
        $this->signIn('MARKETING');
        $this->createTask(['id' => 'MAIN', 'parentTaskId' => null, 'socialMediaTask' => true])->assertCreated();
        $main = Task::findOrFail('MAIN');
        $this->assertSame('distribution', $main->data['socialFlow']['stage']);
        $this->assertSame('E-MARKETING', $main->employee_id);
    }
}
