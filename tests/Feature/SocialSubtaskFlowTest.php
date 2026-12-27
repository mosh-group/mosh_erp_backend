<?php

namespace Tests\Feature;

use App\Models\{AuditEvent, Customer, Employee, Setting, Task, User};
use App\Support\{Audit, WorkdayReport};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class SocialSubtaskFlowTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/r34/social-subtasks';
    private const ID = 'TASK/REEL';
    private const MANAGER_ROUTING = '/api/r34/tasks/TASK%2FREEL/manager-routing';
    private const MARKETING = 'التسويق';
    private const PUBLISHING = 'النشر';
    private const MANAGER_ACTIONS = ['assign', 'return_for_info', 'reroute'];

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
        $this->account('PHOTOGRAPHER', 'التصوير');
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
        $this->actingAs(User::findOrFail('U-'.$name))->withSession(['auth_version' => 1, 'last_activity' => now()->getTimestamp()]);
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

    private function assertInbox(bool $assigned, ?string $notificationTitle = null): void
    {
        $expected = $assigned ? [self::ID] : [];
        $this->assertSame($expected, $this->getJson('/api/task-views/mine')->assertOk()->json('data.*.id'));
        $this->assertSame($expected, $this->getJson('/api/communication/counts')->assertOk()->json('data.assignedTasks.*.id'));
        $notifications = $this->getJson('/api/r19/notifications')->assertOk()->json('data.items');
        $this->assertSame($expected, array_column($notifications, 'taskId'));
        if ($notificationTitle !== null) $this->assertSame($notificationTitle, $notifications[0]['title']);
    }

    private function assignWorker(string $department, string $manager, string $worker): void
    {
        $this->assertStage('production_assignment', $department, 'E-'.$manager);
        $this->signIn($manager);
        $this->detail()->assertOk()->assertJsonPath('data.actions', self::MANAGER_ACTIONS);
        $this->command('assign', ['employeeId' => 'E-'.$worker])->assertOk();
        $this->assertStage('production', $department, 'E-'.$worker);
        $this->signIn($worker);
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['send_requester', 'send_manager', 'request_info']);
    }

    private function completeProduction(string $department, string $manager, string $requester = 'KEY'): void
    {
        $this->command('send_requester')->assertOk();
        $this->assertDelivered($department, $manager, $requester);
    }

    private function assertDelivered(string $department, string $manager, string $requester = 'KEY'): void
    {
        $this->assertStage('key_account', self::MARKETING, 'E-'.$requester);
        $this->assertSame($department, $this->task()->data['socialFlow']['deliveredProduction']['productionDepartment']);
        $this->signIn($manager);
        $this->assertInbox(false);
        $this->signIn($requester);
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['route', 'review', 'revise']);
    }

    private function finishPublication(string $publisher, bool $pause, bool $approved = true): void
    {
        $requester = substr($this->task()->data['socialFlow']['keyAccountId'], 2);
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
        $this->updateTask(['employeeState' => 'submitted'])->assertConflict();
        $this->command('publish', ['spentAmount' => '10.05'])->assertUnprocessable();
        $this->command('publish', ['spentAmount' => '10.05', 'currency' => 'USD'])->assertOk();
        $this->assertStage('published', self::MARKETING, 'E-'.$requester);
        $this->assertSame(0, $this->task()->data['workTiming']['activeStartedAt']);
        $this->command('complete')->assertNotFound();
        $this->signIn($requester);
        $this->assertInbox(true);
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['complete'])
            ->assertJsonPath('data.spentAmount', '10.05')->assertJsonMissingPath('data.packageBudget');
        $this->command('complete')->assertOk();
        $completed = $this->task();
        $this->assertSame('completed', $completed->status);
        $this->assertSame('finished', $completed->data['employeeState']);
        $this->assertSame($requester, $completed->data['completedBy']);
        $this->assertSame('U-'.$publisher, $completed->data['socialFlow']['publishedBy']);
        if ($approved) $this->assertSame('U-MARKETING', $completed->data['socialFlow']['approvedBy']);
        else $this->assertArrayNotHasKey('approvedBy', $completed->data['socialFlow']);
        $this->assertSame('E-'.$publisher, $completed->data['workTiming']['approvedExecutions'][0]['employeeId']);
        $this->assertContains('أكّد موظف التسويق النشر وأنهى المهمة.', array_column($completed->data['history'], 'text'));
        $this->assertSame('E-'.$requester, $completed->data['workTiming']['confirmedExecution']['employeeId']);
        $this->getJson('/api/task-views/completed')->assertForbidden(); // No new global history permission.
        $this->signIn($publisher);
        $this->getJson('/api/task-views/completed')->assertOk()
            ->assertJsonPath('data.0.id', self::ID)->assertJsonPath('data.0.reviewStatus', 'approved');
        $this->getJson('/api/communication/counts')->assertOk()->assertJsonCount(0, 'data.assignedTasks');
        $this->signIn('MARKETING');
        $this->getJson('/api/communication/counts')->assertOk()->assertJsonCount(0, 'data.assignedTasks');
    }

    private function distributeDesignPackage(): void
    {
        $this->account('SECOND', 'التصميم');
        $parent = Task::findOrFail('PARENT');
        $parent->update(['data' => ['customerPackageId' => (string) Str::ulid(), 'packageItemType' => 'reel'] + $parent->data]);
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->signIn('WALID');
        $this->command('assign', ['employeeIds' => ['E-DESIGNER']])->assertOk();
        $this->assertStage('production', 'التصميم', 'E-DESIGNER');
        $this->signIn('DESIGNER');
    }

    private function taskHandoff(string $department, string $employeeId = ''): TestResponse
    {
        return $this->postJson('/api/r34/tasks/'.rawurlencode(self::ID).'/handoff', [
            'department' => $department, 'employeeId' => $employeeId,
            'version' => $this->task()->version, 'requestId' => (string) Str::uuid(),
        ]);
    }

    private function requestDesignOpinion(): void
    {
        $this->distributeDesignPackage();
        $this->updateTask(['employeeState' => 'received'])->assertOk();
        $options = $this->getJson('/api/r34/tasks/'.rawurlencode(self::ID).'/handoff-options')->assertOk()
            ->assertJsonPath('data.teams.التصميم.opinion', true)
            ->assertJsonPath('data.teams.التصميم.managerId', 'E-WALID')
            ->assertJsonPath('data.teams.التصوير.managerId', 'E-PHOTO');
        $this->assertFalse((bool) $options->json('data.teams.التصوير.opinion'));
        $this->assertContains('E-SECOND', $options->json('data.teams.التصميم.employees.*.id'));
        $this->taskHandoff('التصميم', 'E-WALID')->assertUnprocessable();
        $this->taskHandoff('التصميم')->assertOk();
        $this->assertStage('opinion', 'التصميم', 'E-WALID');
        $this->signIn('WALID');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.socialFlow.opinionFrom.id', 'E-DESIGNER')
            ->assertJsonPath('data.0.handoffAvailable', true)->assertJsonMissingPath('data.0.pendingManagerDistribution');
    }

    public function test_opinion_package_reply_is_a_revision_for_its_sender_and_keeps_direct_publication(): void
    {
        $this->requestDesignOpinion();
        $this->assertContains($this->updateTask(['employeeState' => 'received'])->status(), [403, 409, 422]);
        $this->taskHandoff('التصميم', 'E-DESIGNER')->assertOk();
        $this->assertStage('production', 'التصميم', 'E-DESIGNER');
        $row = $this->task();
        $this->assertTrue($row->data['returnedForRevision']);
        $this->assertSame('E-KEY', $row->data['socialFlow']['keyAccountId']);
        $this->assertSame('Use the approved script', $row->data['workChat'][0]['text']);
        $this->signIn('DESIGNER');
        $this->updateTask(['employeeState' => 'received'])->assertOk();
        $this->taskHandoff(self::PUBLISHING, 'E-FIRAS')->assertOk();
        $this->assertStage('publishing', self::PUBLISHING, 'E-FIRAS');
        $this->assertSame('E-KEY', $this->task()->data['socialFlow']['keyAccountId']);
        $this->assertArrayNotHasKey('approvedBy', $this->task()->data['socialFlow']);
    }

    public function test_opinion_publisher_can_consult_the_manager_and_publish_for_the_original_owner(): void
    {
        $this->distributeDesignPackage();
        $id = Task::findOrFail('PARENT')->data['customerPackageId'];
        $package = Setting::create(['id'=>'_mosh_private_customer_package_'.$id, 'version'=>1, 'value'=>[
            'id'=>$id, 'customerId'=>'CLIENT', 'name'=>'Campaign', 'number'=>'PKG-01',
            'budget'=>'200.00', 'currency'=>'EUR', 'targets'=>['post'=>0, 'reel'=>1, 'story'=>0],
            'createdAt'=>now()->toIso8601String(),
        ]]);
        $this->updateTask(['employeeState'=>'received'])->assertOk();
        $this->taskHandoff(self::PUBLISHING, 'E-FIRAS')->assertOk();
        $this->signIn('FIRAS');
        $url = '/api/r34/tasks/'.rawurlencode(self::ID).'/handoff-options';
        $this->getJson($url)->assertOk()->assertJsonPath('data.teams.النشر.opinion', true);
        $this->taskHandoff(self::PUBLISHING)->assertOk();
        $this->assertStage('opinion', self::PUBLISHING, 'E-MARKETING');
        $this->signIn('MARKETING');
        $options = $this->getJson($url)->assertOk();
        $this->assertEqualsCanonicalizing(['E-FIRAS','E-SHARIF'], $options->json('data.teams.النشر.employees.*.id'));
        $this->taskHandoff('التصوير')->assertUnprocessable();
        $this->taskHandoff(self::PUBLISHING, 'E-FIRAS')->assertOk();
        $this->assertStage('publishing', self::PUBLISHING, 'E-FIRAS');
        $this->signIn('FIRAS');
        $this->command('publish', ['spentAmount'=>'10.00'])->assertOk();
        $this->assertSame('10.00', $package->fresh()->value['spentAmount']);
        $this->assertSame('E-KEY', $this->task()->employee_id);
    }

    public function test_opinion_package_manager_can_take_personal_execution_instead_of_distribution(): void
    {
        $this->requestDesignOpinion();
        $options = $this->getJson('/api/r34/tasks/'.rawurlencode(self::ID).'/handoff-options')->assertOk()
            ->assertJsonPath('data.sender.id', 'E-DESIGNER');
        $this->assertContains('E-WALID', $options->json('data.teams.التصميم.employees.*.id'));
        $this->taskHandoff('التصميم', 'E-WALID')->assertOk();
        $this->assertStage('production', 'التصميم', 'E-WALID');
        $this->assertSame('E-WALID', $this->task()->data['socialFlow']['producerId']);
        $this->updateTask(['employeeState' => 'received'])->assertOk();
        $this->updateTask(['employeeState' => 'working'])->assertOk();
        $this->command('send_requester')->assertOk();
        $this->assertStage('key_account', self::MARKETING, 'E-KEY');
    }

    public function test_opinion_package_manager_can_reassign_or_forward_to_a_different_manager_or_employee(): void
    {
        $this->requestDesignOpinion();
        $this->taskHandoff('التصميم', 'E-SECOND')->assertOk();
        $this->assertStage('production', 'التصميم', 'E-SECOND');
        $this->assertEmpty($this->task()->data['returnedForRevision']);
        $this->signIn('SECOND');
        $this->updateTask(['employeeState' => 'received'])->assertOk();
        $this->taskHandoff('التصميم')->assertOk();
        $this->signIn('WALID');
        $this->taskHandoff('التصوير')->assertOk();
        $this->assertStage('production_assignment', 'التصوير', 'E-PHOTO');
        $this->signIn('PHOTO');
        $this->command('assign', ['employeeId'=>'E-PHOTOGRAPHER'])->assertOk();
        $this->signIn('PHOTOGRAPHER');
        $this->updateTask(['employeeState'=>'received'])->assertOk();
        $this->taskHandoff('التصوير')->assertOk();
        $this->assertStage('opinion', 'التصوير', 'E-PHOTO');
        $this->signIn('PHOTO');
        $this->taskHandoff('المونتاج', 'E-EDITOR')->assertOk();
        $this->assertStage('production', 'المونتاج', 'E-EDITOR');
        $this->assertSame('E-KEY', $this->task()->data['socialFlow']['keyAccountId']);
        $this->assertArrayNotHasKey('opinionFrom', $this->task()->data['socialFlow']);
    }

    public function test_manager_routing_reassigns_work_in_progress_once_and_preserves_the_package_requester(): void
    {
        $this->distributeDesignPackage();
        $this->updateTask(['employeeState' => 'received'])->assertOk();
        $this->updateTask(['employeeState' => 'working'])->assertOk();
        $this->travel(2)->minutes();
        $before = $this->task();

        $this->signIn('WALID');
        $this->getJson('/api/tasks/'.rawurlencode(self::ID))->assertOk()->assertJsonPath('data.managerRoutingAvailable', true);
        $options = $this->getJson(self::MANAGER_ROUTING.'-options')->assertOk()
            ->assertJsonPath('data.id', self::ID)->assertJsonPath('data.version', $before->version)
            ->assertJsonStructure(['data' => ['employees' => [['id', 'name', 'activeCount']]]]);
        $this->assertContains('E-SECOND', $options->json('data.employees.*.id'));
        $this->assertNotContains('E-DESIGNER', $options->json('data.employees.*.id'));
        $this->assertNotContains('E-PHOTOGRAPHER', $options->json('data.employees.*.id'));

        $request = ['employeeId' => 'E-SECOND', 'version' => $before->version, 'requestId' => (string) Str::uuid()];
        $this->postJson(self::MANAGER_ROUTING, $request)->assertOk()->assertJsonPath('data.task.assigneeId', 'E-SECOND');
        $this->postJson(self::MANAGER_ROUTING, $request)->assertOk();
        $this->assertStage('production', 'التصميم', 'E-SECOND');
        $after = $this->task();
        $this->assertSame($before->version + 1, $after->version);
        $this->assertSame('E-KEY', $after->data['socialFlow']['keyAccountId']);
        $this->assertSame('E-SECOND', $after->data['socialFlow']['producerId']);
        $this->assertSame(['E-SECOND'], $after->data['socialFlow']['productionIds']);
        $this->assertSame(['E-DESIGNER', 'E-SECOND'], $after->data['executionRoster']['التصميم']);
        $this->assertSame($before->data['workChat'], $after->data['workChat']);
        $this->assertSame($before->data['history'], array_slice($after->data['history'], 0, count($before->data['history'])));
        $this->assertGreaterThan(count($before->data['history']), count($after->data['history']));
        $clock = $after->data['workTiming'];
        $this->assertSame(0, $clock['activeStartedAt']);
        $this->assertCount(1, $clock['sessions']);
        $this->assertSame('E-DESIGNER', $clock['sessions'][0]['workerId']);
        $this->assertGreaterThanOrEqual(120000, $clock['totalMs']);

        $this->signIn('DESIGNER');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
        $this->signIn('SECOND');
        $this->command('send_requester')->assertOk();
        $this->assertStage('key_account', self::MARKETING, 'E-KEY');
    }

    public function test_manager_routing_moves_a_received_package_to_the_other_manager_for_distribution(): void
    {
        $this->distributeDesignPackage();
        $this->updateTask(['employeeState' => 'received'])->assertOk();
        $this->signIn('WALID');
        $options = $this->getJson(self::MANAGER_ROUTING.'-options')->assertOk()
            ->assertJsonStructure(['data' => ['departments' => [['name', 'manager', 'approval']]]]);
        $this->assertContains('التصوير', $options->json('data.departments.*.name'));
        $this->assertNotContains('التصميم', $options->json('data.departments.*.name'));
        $request = ['department' => 'التصوير', 'version' => $options->json('data.version'), 'requestId' => (string) Str::uuid()];
        $this->postJson(self::MANAGER_ROUTING, $request)->assertOk()->assertJsonPath('data.id', self::ID)
            ->assertJsonPath('data.task', null);
        $this->postJson(self::MANAGER_ROUTING, $request)->assertOk()->assertJsonPath('data.task', null);
        $this->assertStage('production_assignment', 'التصوير', 'E-PHOTO');
        $this->assertSame($request['version'] + 1, $this->task()->version);
        $this->assertSame('E-KEY', $this->task()->data['socialFlow']['keyAccountId']);
        $this->assertEmpty($this->task()->data['socialFlow']['productionIds'] ?? []);
        $this->signIn('PHOTOGRAPHER');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
        $this->signIn('PHOTO');
        $this->command('assign', ['employeeIds' => ['E-PHOTOGRAPHER']])->assertOk();
        $this->assertStage('production', 'التصوير', 'E-PHOTOGRAPHER');
        $this->signIn('PHOTOGRAPHER');
        $this->command('send_requester')->assertOk();
        $this->assertStage('key_account', self::MARKETING, 'E-KEY');
    }

    public function test_manager_routing_sends_a_new_package_to_publishing_for_distribution_without_approval(): void
    {
        $this->distributeDesignPackage();
        $this->signIn('WALID');
        $options = $this->getJson(self::MANAGER_ROUTING.'-options')->assertOk()->json('data');
        $publishing = collect($options['departments'])->firstWhere('name', self::PUBLISHING);
        $this->assertNotNull($publishing);
        $this->assertFalse($publishing['approval']);
        $this->postJson(self::MANAGER_ROUTING, [
            'department' => self::PUBLISHING, 'version' => $options['version'], 'requestId' => (string) Str::uuid(),
        ])->assertOk();
        $this->assertStage('production_assignment', self::PUBLISHING, 'E-MARKETING');
        $this->assertTrue($this->task()->data['socialFlow']['publishingQueue']);
        $this->assertArrayNotHasKey('publisherId', $this->task()->data['socialFlow']);

        $this->signIn('MARKETING');
        $queue = $this->getJson(self::MANAGER_ROUTING.'-options')->assertOk();
        $this->assertContains('E-SHARIF', $queue->json('data.employees.*.id'));
        $this->postJson(self::MANAGER_ROUTING, [
            'employeeId' => 'E-SHARIF', 'version' => $queue->json('data.version'), 'requestId' => (string) Str::uuid(),
        ])->assertOk();
        $this->assertStage('publishing', self::PUBLISHING, 'E-SHARIF');
        $flow = $this->task()->data['socialFlow'];
        $this->assertSame('E-SHARIF', $flow['publisherId']);
        $this->assertSame('E-KEY', $flow['keyAccountId']);
        $this->assertArrayNotHasKey('approvedBy', $flow);
    }

    public function test_manager_routing_denies_workers_and_rejects_stale_or_invalid_destinations_without_changes(): void
    {
        $this->distributeDesignPackage();
        $before = $this->task();
        $send = fn (array $target) => $this->postJson(self::MANAGER_ROUTING,
            $target + ['version' => $before->version, 'requestId' => (string) Str::uuid()]);
        $this->getJson('/api/tasks/'.rawurlencode(self::ID))->assertOk()->assertJsonMissingPath('data.managerRoutingAvailable');
        $this->getJson(self::MANAGER_ROUTING.'-options')->assertForbidden();
        $send(['employeeId' => 'E-SECOND'])->assertForbidden();

        $this->signIn('WALID');
        $send(['employeeId' => 'E-SECOND', 'version' => $before->version - 1])->assertConflict();
        foreach ([
            ['employeeId' => 'E-DESIGNER'], ['employeeId' => 'E-PHOTOGRAPHER'], ['department' => 'التصميم'],
            ['department' => 'التصوير', 'employeeId' => 'E-PHOTOGRAPHER'],
        ] as $target) $send($target)->assertUnprocessable();
        User::whereKey('U-SECOND')->update(['active' => false]);
        $send(['employeeId' => 'E-SECOND'])->assertUnprocessable();
        $this->assertSame($before->getRawOriginal(), $this->task()->getRawOriginal());
    }

    public function test_manager_routing_uses_the_effective_delegate_for_paused_package_work(): void
    {
        $this->account('DELEGATE', 'التصميم');
        Setting::create(['id' => '_work_delegations', 'version' => 1, 'value' => ['enabled' => ['التصميم' => true]]]);
        $this->distributeDesignPackage();
        $this->updateTask(['employeeState' => 'working'])->assertOk();
        $this->travel(1)->minutes();
        $this->updateTask(['employeeState' => 'paused'])->assertOk();
        $paused = $this->task()->data['workTiming'];
        $this->signIn('WALID');
        $this->postJson('/api/work-delegations', [
            'department' => 'التصميم', 'action' => 'start', 'reason' => 'meeting', 'hours' => 2,
            'delegateId' => 'E-DELEGATE', 'requestId' => (string) Str::uuid(),
        ])->assertOk();
        $this->getJson(self::MANAGER_ROUTING.'-options')->assertForbidden();
        $this->signIn('DELEGATE');
        $options = $this->getJson(self::MANAGER_ROUTING.'-options')->assertOk();
        $this->postJson(self::MANAGER_ROUTING, [
            'employeeId' => 'E-SECOND', 'version' => $options->json('data.version'), 'requestId' => (string) Str::uuid(),
        ])->assertOk();
        $this->assertStage('production', 'التصميم', 'E-SECOND');
        $this->assertSame($paused['sessions'], $this->task()->data['workTiming']['sessions']);
        $this->assertSame($paused['totalMs'], $this->task()->data['workTiming']['totalMs']);
    }

    public function test_non_package_publishing_supports_direct_return_resend_and_completion(): void
    {
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $options = $this->getJson('/api/r34/tasks/'.rawurlencode(self::ID).'/handoff-options')->assertOk();
        $this->assertFalse((bool) $options->json('data.teams.النشر.approval'));
        $this->taskHandoff(self::PUBLISHING, 'E-UNLISTED')->assertUnprocessable();
        $this->taskHandoff(self::PUBLISHING, 'E-FIRAS')->assertOk();
        $this->assertStage('publishing', self::PUBLISHING, 'E-FIRAS');
        $this->assertSame('U-KEY', $this->task()->data['socialFlow']['directSentBy']);
        $this->assertArrayNotHasKey('approvedBy', $this->task()->data['socialFlow']);
        $this->signIn('FIRAS');
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['publish', 'publish_transfer', 'publish_return']);
        $this->command('publish_return', ['note' => 'تعديل القياس'])->assertOk();
        $this->assertStage('key_account', self::MARKETING, 'E-KEY');
        $this->assertArrayNotHasKey('directSentBy', $this->task()->data['socialFlow']);
        $this->signIn('KEY');
        $this->taskHandoff(self::PUBLISHING, 'E-SHARIF')->assertOk();
        $this->signIn('SHARIF');
        $this->finishPublication('SHARIF', true, false);
    }

    public function test_non_package_publishing_queue_assigns_without_approval(): void
    {
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $this->taskHandoff(self::PUBLISHING)->assertOk();
        $this->assertStage('production_assignment', self::PUBLISHING, 'E-MARKETING');
        $this->assertTrue($this->task()->data['socialFlow']['publishingQueue']);
        $this->signIn('MARKETING');
        $this->postJson(self::MANAGER_ROUTING, [
            'employeeId' => 'E-FIRAS', 'version' => $this->task()->version, 'requestId' => (string) Str::uuid(),
        ])->assertOk();
        $this->assertStage('publishing', self::PUBLISHING, 'E-FIRAS');
        $this->assertArrayNotHasKey('approvedBy', $this->task()->data['socialFlow']);
        $this->signIn('FIRAS');
        $this->command('publish', ['spentAmount' => '0', 'currency' => 'USD'])->assertOk();
        $this->assertStage('published', self::MARKETING, 'E-KEY');
    }

    public function test_package_publishing_queue_assigns_without_approval(): void
    {
        $parent = Task::findOrFail('PARENT');
        $parent->update(['data'=>['customerPackageId'=>(string)Str::ulid(),'packageItemType'=>'reel']+$parent->data]);
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $send = fn ($employee='') => $this->postJson('/api/r34/tasks/'.self::ID.'/handoff', [
            'department'=>'النشر','employeeId'=>$employee,'version'=>$this->task()->version,'requestId'=>(string)Str::uuid()]);
        $send()->assertOk();
        $this->assertStage('production_assignment',self::PUBLISHING,'E-MARKETING');
        $this->signIn('MARKETING');
        $send('E-DESIGNER')->assertUnprocessable();
        $send('E-SHARIF')->assertOk();
        $this->assertStage('publishing',self::PUBLISHING,'E-SHARIF');
        $this->assertSame('E-KEY',$this->task()->data['socialFlow']['keyAccountId']);
    }

    private const REOPEN = '/api/r34/tasks/TASK%2FREEL/package-reopen';
    private const REVISION = '/api/r34/tasks/TASK%2FREEL/package-revision';

    private function finishedPackage(string $status = 'completed', int $reels = 2): Setting
    {
        User::create(['id'=>'U-ADMIN', 'name'=>'Admin', 'username'=>'mosh_admin', 'password'=>Str::random(32),
            'role_id'=>'app_programmer', 'department'=>'الإدارة', 'is_root'=>true, 'active'=>true,
            'must_change'=>false, 'auth_version'=>1, 'version'=>1, 'data'=>[]]);
        $this->signIn('ADMIN');
        $id = (string) Str::ulid();
        $package = Setting::create(['id'=>'_mosh_private_customer_package_'.$id, 'version'=>1, 'value'=>[
            'id'=>$id, 'customerId'=>'CLIENT', 'name'=>'Page', 'number'=>'PKG-01',
            'budget'=>'200.00', 'spentAmount'=>'10.00', 'currency'=>'EUR', 'targets'=>['post'=>0,'reel'=>$reels,'story'=>0],
            'createdAt'=>now()->toIso8601String(),
        ]]);
        $finished = now()->subDay()->toIso8601String();
        Task::create(['id'=>self::ID,'customer_id'=>'CLIENT','status'=>$status,'department'=>'المهمات','version'=>5,
            'data'=>[
                'id'=>self::ID,'title'=>'Reel 1','customer'=>'Client','customerId'=>'CLIENT',
                'customerPackageId'=>$id,'packageItemType'=>'reel','department'=>'المهمات',
                'status'=>$status,'assigneeId'=>'','assignee'=>'','employeeState'=>'finished','assignmentMode'=>'manager',
                'history'=>[['text'=>'Previous history']],'workChat'=>[['id'=>'prior','text'=>'Previous chat']],
                'attachments'=>[['id'=>'video']], 'workTiming'=>['totalMs'=>125000,'sessions'=>[
                    ['id'=>'previous-session','workerId'=>'E-FIRAS','durationMs'=>125000],
                ],'approvedExecutions'=>[['employeeId'=>'E-FIRAS','totalSeconds'=>125]]],
            ] + ($status === 'completed' ? [
                'completedAt'=>$finished,'completedBy'=>'KEY',
                'socialFlow'=>['stage'=>'completed','keyAccountId'=>'E-KEY','publisherId'=>'E-FIRAS',
                    'publishedAt'=>$finished,'spentAmount'=>'10.00','currency'=>'EUR'],
            ] : ['followUpFromDepartment'=>'التسويق']),
        ]);
        return $package;
    }

    private function reopenInput(array $fields = []): array
    {
        return $fields + ['department'=>self::MARKETING,'employeeId'=>'E-OTHER','reason'=>'تعديل مقدمة الريل',
            'version'=>5,'requestId'=>(string) Str::uuid()];
    }

    private function revisionInput(array $fields = []): array
    {
        return $fields + ['reason'=>'طلب العميل تغيير الخاتمة','version'=>5,'requestId'=>(string) Str::uuid()];
    }

    private function signInForPackage(string $name): void
    {
        // Let the employee view packages without granting access to the unassigned task store.
        $user = User::findOrFail('U-'.$name);
        $data = $user->data;
        $data['moduleOverrides']['marketing']['list'] = true;
        $user->update(['data'=>$data]);
        $this->signIn($name);
    }

    private function assertRevisionChoice(Setting $package, bool $allowed): array
    {
        $items = $this->getJson('/api/customer-packages/'.$package->value['id'])->assertOk()->json('data.tasks');
        $item = collect($items)->firstWhere('id', self::ID);
        $this->assertNotNull($item);
        $this->assertSame($allowed, $item['canRequestRevision'] ?? false);
        if ($allowed) $this->assertSame(5, $item['version']);
        else $this->assertArrayNotHasKey('version', $item);
        foreach (['socialFlow','followUp','workChat','history','attachments','workTiming'] as $key) $this->assertArrayNotHasKey($key, $item);
        return $item;
    }

    public function test_marketing_manager_can_identify_the_completed_reel_without_opening_its_task(): void
    {
        $package = $this->finishedPackage();
        $task = $this->task();
        $task->update(['data'=>['taskNo'=>'TASK/00474'] + $task->data]);
        $this->signInForPackage('MARKETING');
        $item = $this->assertRevisionChoice($package, true);
        $this->assertTrue($item['done']);
        $this->assertFalse($item['canOpen']);
        $this->assertSame('TASK/00474', $item['taskNo']);
        $this->assertSame('Reel 1', $item['title']);
        $this->getJson('/api/tasks/'.rawurlencode(self::ID))->assertNotFound();

        $this->signInForPackage('OTHER');
        $restricted = $this->assertRevisionChoice($package, false);
        $this->assertFalse($restricted['canOpen']);
        $this->assertSame('', $restricted['title']);
    }

    public function test_completed_package_title_grant_does_not_include_other_clients_or_active_private_tasks(): void
    {
        $package = $this->finishedPackage(reels: 3);
        $base = $this->task()->data;
        foreach (['OTHER-CLIENT', 'ACTIVE'] as $id) {
            $status = $id === 'ACTIVE' ? 'in_progress' : 'completed';
            $fields = $id === 'ACTIVE'
                ? ['employeeState'=>'working', 'assigneeId'=>'E-DESIGNER', 'assignee'=>'DESIGNER', 'department'=>'التصميم']
                : ['customerId'=>'another-client'];
            Task::create(['id'=>$id, 'status'=>$status, 'department'=>$fields['department'] ?? 'المهمات',
                'data'=>['id'=>$id, 'title'=>'Private '.$id, 'status'=>$status] + $fields + $base]);
        }
        $this->signInForPackage('MARKETING');
        $tasks = $this->getJson('/api/customer-packages/'.$package->value['id'])->assertOk()->json('data.tasks');
        $rows = array_column($tasks, null, 'id');
        $this->assertSame('Reel 1', $rows[self::ID]['title']);
        foreach (['OTHER-CLIENT', 'ACTIVE'] as $id) {
            $this->assertFalse($rows[$id]['canOpen']);
            $this->assertSame('', $rows[$id]['title']);
            $this->assertSame('', $rows[$id]['assignee']);
        }
    }

    public function test_marketing_manager_reopens_only_the_same_task_once_and_preserves_publication_and_package(): void
    {
        $package = $this->finishedPackage();
        // Every slot is occupied, but one reel still needs work. The package is not complete.
        Task::create(['id'=>'SECOND','customer_id'=>'CLIENT','department'=>self::MARKETING,'status'=>'in_progress',
            'data'=>['id'=>'SECOND','title'=>'Reel 2','customer'=>'Client','customerId'=>'CLIENT',
                'customerPackageId'=>$package->value['id'],'packageItemType'=>'reel','department'=>self::MARKETING,
                'status'=>'in_progress','employeeState'=>'new','assigneeId'=>'E-OTHER','assignee'=>'OTHER']]);
        $this->signIn('MARKETING');
        $this->assertRevisionChoice($package, true);
        $this->getJson(self::REOPEN.'-options')->assertForbidden();
        $this->postJson(self::REOPEN, $this->reopenInput())->assertForbidden();

        $before = $this->task()->data;
        $body = $this->revisionInput();
        $this->postJson(self::REVISION, $body)->assertOk()->assertJsonPath('data.task.id', self::ID)
            ->assertJsonPath('data.task.assigneeId', 'E-MARKETING')->assertJsonPath('data.task._version', 6);
        $this->postJson(self::REVISION, $body)->assertOk();
        $task = $this->task();
        $this->assertSame(6, $task->version);
        $this->assertSame('in_progress', $task->status);
        $this->assertSame(self::MARKETING, $task->department);
        $this->assertSame('E-MARKETING', $task->employee_id);
        $this->assertSame('new', $task->data['employeeState']);
        $this->assertSame('key_account', $task->data['socialFlow']['stage']);
        $this->assertSame('E-MARKETING', $task->data['socialFlow']['keyAccountId']);
        $this->assertArrayNotHasKey('publishedAt', $task->data['socialFlow']);
        $this->assertArrayNotHasKey('completedAt', $task->data);
        $this->assertSame($before['history'][0], $task->data['history'][0]);
        $this->assertCount(2, $task->data['history']);
        $event = $task->data['history'][1];
        $this->assertSame('U-MARKETING', $event['actorId']);
        $this->assertSame('E-KEY', $event['previousMarketingEmployeeId']);
        $this->assertSame($body['reason'], $event['reason']);
        $this->assertSame('E-FIRAS', $event['previousPublication']['publisherId']);
        $this->assertSame('10.00', $event['previousPublication']['spentAmount']);
        $this->assertSame(['Previous chat', $body['reason']], array_column($task->data['workChat'], 'text'));
        $this->assertSame($before['attachments'], $task->data['attachments']);
        $this->assertSame($before['workTiming']['sessions'], $task->data['workTiming']['sessions']);
        $this->assertSame($package->value, $package->fresh()->value);
        $this->getJson('/api/customer-packages/'.$package->value['id'])->assertOk()
            ->assertJsonPath('data.counts.reel', ['created'=>2,'done'=>0]);
        $this->assertRevisionChoice($package, false);
        $this->assertContains(self::ID, $this->getJson('/api/task-views/mine')->assertOk()->json('data.*.id'));
        $this->updateTask(['employeeState'=>'received'])->assertOk();
        $send = fn ($department, $employee) => $this->postJson('/api/r34/tasks/'.rawurlencode(self::ID).'/handoff', [
            'department'=>$department, 'employeeId'=>$employee, 'version'=>$this->task()->version,
            'requestId'=>(string) Str::uuid(),
        ])->assertOk();
        $send('التصميم', 'E-DESIGNER');
        $this->signIn('DESIGNER');
        $this->updateTask(['employeeState'=>'received'])->assertOk();
        $this->command('send_requester')->assertOk();
        $this->assertSame('E-MARKETING', $this->task()->employee_id);
        $this->signIn('MARKETING');
        $send(self::PUBLISHING, 'E-FIRAS');
        $this->signIn('FIRAS');
        $this->command('publish', ['spentAmount'=>'0.00'])->assertOk();
        $this->signIn('MARKETING');
        $this->command('complete')->assertOk();
        $this->assertSame('10.00', $package->fresh()->value['spentAmount']);
        $this->getJson('/api/customer-packages/'.$package->value['id'])->assertOk()
            ->assertJsonPath('data.counts.reel', ['created'=>2,'done'=>1]);
        $this->postJson(self::REVISION, $this->revisionInput(['version'=>$this->task()->version]))->assertOk();
        $events = collect($this->task()->data['history'])->where('type', 'package_task_reopened');
        $this->assertCount(2, $events);
        $this->assertSame('MARKETING', $events->last()['by']);
        $this->assertNotEmpty($events->last()['time']);
    }

    public function test_package_revision_accepts_cleared_archive_fields_but_not_an_active_archive(): void
    {
        $package = $this->finishedPackage();
        $this->signIn('MARKETING');
        $task = $this->task();
        $data = $task->data;
        $data['archivedAt'] = now()->toIso8601String();
        $task->update(['data'=>$data]);
        $this->assertRevisionChoice($package, false);
        $this->postJson(self::REVISION, $this->revisionInput())->assertConflict();
        $data['archivedAt'] = $data['parentTaskId'] = $data['finance21InvoiceId'] = null;
        $task->update(['data'=>$data]);
        $this->assertRevisionChoice($package, true);
        $this->postJson(self::REVISION, $this->revisionInput())->assertOk()
            ->assertJsonPath('data.task.assigneeId', 'E-MARKETING');
    }

    public function test_package_revision_records_previous_marketing_owner_and_publication(): void
    {
        $package = $this->finishedPackage();
        $task = $this->task();
        $data = $task->data;
        $data['followUp'] = ['stage'=>'completed','marketingOwner'=>'E-OTHER','publisherId'=>'E-FIRAS',
            'publishedAt'=>$data['socialFlow']['publishedAt'],'spentAmount'=>'10.00','currency'=>'EUR'];
        unset($data['socialFlow']);
        $task->update(['data'=>$data]);
        $this->signIn('MARKETING');
        $this->assertRevisionChoice($package, true);
        $this->postJson(self::REVISION, $this->revisionInput())->assertOk()
            ->assertJsonPath('data.task.assigneeId', 'E-MARKETING');
        $saved = $this->task()->data;
        $this->assertArrayNotHasKey('followUp', $saved);
        $this->assertSame('E-MARKETING', $saved['socialFlow']['keyAccountId']);
        $this->assertSame('E-OTHER', $saved['history'][1]['previousMarketingEmployeeId']);
        $this->assertSame('E-FIRAS', $saved['history'][1]['previousPublication']['publisherId']);
    }

    public function test_package_visibility_and_previous_ownership_do_not_grant_reopening_or_a_tracking_action(): void
    {
        $package = $this->finishedPackage();
        Audit::record(User::findOrFail('U-ADMIN'), 'tasks', 'tasks', self::ID, 'update',
            ['department'=>self::MARKETING,'assigneeId'=>'E-KEY'], $this->task()->document());
        $this->signIn('KEY');
        $this->getJson('/api/customer-packages/'.$package->value['id'])->assertForbidden();
        $this->postJson(self::REVISION, $this->revisionInput())->assertForbidden();
        $this->signInForPackage('KEY');
        $this->assertRevisionChoice($package, false);
        $this->postJson(self::REVISION, $this->revisionInput())->assertForbidden();
        foreach (['KEY','MARKETING'] as $name) {
            $this->signIn($name);
            $items = $this->getJson('/api/marketing/task-tracking')->assertOk()->json('data.tasks');
            $tracked = collect($items)->firstWhere('id', self::ID);
            $this->assertNotNull($tracked);
            $this->assertArrayNotHasKey('canRequestRevision', $tracked);
            $this->assertArrayNotHasKey('version', $tracked);
        }
        $this->assertSame(5, $this->task()->version);
    }

    public function test_approved_publication_respects_revoked_manager_execution_rights(): void
    {
        $package = $this->finishedPackage();
        $task = $this->task();
        $data = $task->data;
        $data['followUp'] = ['stage'=>'completed','publishingApproved'=>true,
            'senderId'=>'E-KEY','senderDepartment'=>self::MARKETING,'productionDepartment'=>self::PUBLISHING,
            'publishedAt'=>$data['socialFlow']['publishedAt'],'publisherId'=>'E-FIRAS','publishedBy'=>'U-FIRAS'];
        unset($data['socialFlow']);
        $task->update(['data'=>$data]);
        $this->signIn('MARKETING');
        $this->assertRevisionChoice($package, true);
        $employee = User::findOrFail('U-MARKETING');
        $profile = $employee->data;
        $profile['moduleOverrides']['marketing']['status'] = false;
        $employee->update(['data'=>$profile]);
        $this->signIn('MARKETING');
        $this->assertRevisionChoice($package, false);
        $this->postJson(self::REVISION, $this->revisionInput())->assertForbidden();
        $this->assertSame(5, $this->task()->version);
    }

    public function test_marketing_does_not_receive_a_revision_action_without_recorded_publication(): void
    {
        $package = $this->finishedPackage();
        $task = $this->task();
        $data = $task->data;
        unset($data['socialFlow']['publishedAt']);
        $task->update(['data'=>$data]);
        $this->signIn('MARKETING');
        $this->assertRevisionChoice($package, false);
        $this->assertContains($this->postJson(self::REVISION, $this->revisionInput())->status(), [403, 409]);
        $this->assertSame(5, $this->task()->version);
    }

    public function test_only_the_effective_marketing_manager_can_take_another_owners_finished_package_task(): void
    {
        $package = $this->finishedPackage();
        $this->account('SECOND-MANAGER', self::MARKETING, true);
        foreach (['OTHER','SECOND-MANAGER'] as $name) {
            $this->signInForPackage($name);
            $this->assertRevisionChoice($package, false);
            $this->postJson(self::REVISION, $this->revisionInput())->assertForbidden();
        }
        foreach (['DESIGNER','FIRAS'] as $name) {
            $this->signIn($name);
            $this->postJson(self::REVISION, $this->revisionInput())->assertForbidden();
        }
        $this->assertSame(5, $this->task()->version);
        $this->signIn('MARKETING');
        $this->assertRevisionChoice($package, true);
        $this->getJson(self::REOPEN.'-options')->assertForbidden();
        $this->postJson(self::REOPEN, $this->reopenInput())->assertForbidden();
        $this->postJson(self::REVISION, $this->revisionInput())->assertOk()
            ->assertJsonPath('data.task.assigneeId', 'E-MARKETING');
        $this->assertSame('E-MARKETING', $this->task()->data['socialFlow']['keyAccountId']);
        $this->updateTask(['employeeState'=>'received'])->assertOk();
        $this->postJson('/api/r34/tasks/'.rawurlencode(self::ID).'/handoff', [
            'department'=>self::MARKETING, 'employeeId'=>'E-KEY', 'version'=>$this->task()->version,
            'requestId'=>(string) Str::uuid(),
        ])->assertOk();
        $this->signIn('KEY');
        $this->assertContains(self::ID, $this->getJson('/api/task-views/mine')->assertOk()->json('data.*.id'));
        $this->assertSame('E-KEY', $this->task()->employee_id);
    }

    public function test_package_revision_rejects_reassignment_invalid_reason_stale_versions_and_new_invoices(): void
    {
        $package = $this->finishedPackage();
        $this->signIn('MARKETING');
        $this->assertRevisionChoice($package, true);
        foreach ([['employeeId'=>'E-OTHER'], ['department'=>'التصميم'], ['reason'=>"\u{200B} "]] as $change) {
            $this->postJson(self::REVISION, $this->revisionInput($change))->assertUnprocessable();
        }
        $this->postJson(self::REVISION, $this->revisionInput(['version'=>4]))->assertConflict();
        \App\Models\Invoice::create(['id'=>'draft','data'=>['finance21'=>[
            'customerPackageId'=>$package->value['id'],'status'=>'draft',
        ]]]);
        $this->assertRevisionChoice($package, false);
        $this->postJson(self::REVISION, $this->revisionInput())->assertConflict();
        $this->assertSame(5, $this->task()->version);
    }

    public function test_full_unbilled_package_blocks_both_marketing_revision_and_admin_reopening(): void
    {
        $package = $this->finishedPackage(reels: 1);
        $this->assertDatabaseCount('invoices', 0);
        $this->signIn('MARKETING');
        $item = $this->assertRevisionChoice($package, false);
        $this->assertSame('Reel 1', $item['title']);
        $this->assertFalse($item['canOpen']);
        $this->postJson(self::REVISION, $this->revisionInput())->assertConflict();
        $this->signIn('ADMIN');
        $this->getJson(self::REOPEN.'-options')->assertConflict();
        $this->postJson(self::REOPEN, $this->reopenInput())->assertConflict();
        $this->assertSame(5, $this->task()->version);
        $this->assertSame($package->value, $package->fresh()->value);
    }

    public function test_last_post_closes_reel_revision_even_if_the_reel_version_did_not_change(): void
    {
        $package = $this->finishedPackage(reels: 1);
        $values = $package->value;
        $values['targets']['post'] = 1;
        $package->update(['value'=>$values]);
        $this->getJson(self::REOPEN.'-options')->assertOk();
        $this->signIn('MARKETING');
        $this->assertRevisionChoice($package, true);
        $input = $this->revisionInput();
        Task::create(['id'=>'POST','customer_id'=>'CLIENT','department'=>'المهمات','status'=>'completed',
            'data'=>['id'=>'POST','customerId'=>'CLIENT','customerPackageId'=>$values['id'],'packageItemType'=>'post',
                'title'=>'Post','department'=>'المهمات','status'=>'completed','employeeState'=>'finished']]);
        $this->assertRevisionChoice($package, false);
        $this->postJson(self::REVISION, $input)->assertConflict();
        $this->signIn('ADMIN');
        $this->postJson(self::REOPEN, $this->reopenInput())->assertConflict();
        $this->assertSame(5, $this->task()->version);
    }

    public function test_package_reopen_reassigns_the_same_reel_and_allows_receipt_and_completion(): void
    {
        $package = $this->finishedPackage();
        $url = '/api/customer-packages/'.$package->value['id'];
        $this->getJson($url)->assertOk()->assertJsonPath('data.counts.reel.done', 1);
        $this->getJson(self::REOPEN.'-options')->assertOk()->assertJsonPath('data.marketingEmployeeId','E-KEY')
            ->assertJsonPath('data.version',5)->assertJsonFragment(['id'=>'E-OTHER','name'=>'OTHER']);
        $body = $this->reopenInput();
        $this->postJson(self::REOPEN, $body)->assertOk()->assertJsonPath('data.task.id', self::ID)
            ->assertJsonPath('data.task.assigneeId','E-OTHER')->assertJsonPath('data.task._version',6);
        $this->postJson(self::REOPEN, $body)->assertOk();
        $task = $this->task();
        $this->assertSame(6, $task->version);
        $this->assertSame('in_progress', $task->status);
        $this->assertSame('E-OTHER', $task->employee_id);
        $this->assertSame('new', $task->data['employeeState']);
        $this->assertSame('key_account', $task->data['socialFlow']['stage']);
        $this->assertSame('E-OTHER', $task->data['socialFlow']['keyAccountId']);
        $this->assertArrayNotHasKey('completedAt', $task->data);
        $this->assertSame('Previous history', $task->data['history'][0]['text']);
        $this->assertSame('package_task_reopened', $task->data['history'][1]['type']);
        $this->assertSame('10.00', $task->data['history'][1]['previousPublication']['spentAmount']);
        $this->assertSame(['Previous chat', $body['reason']], array_column($task->data['workChat'], 'text'));
        $this->assertSame('video', $task->data['attachments'][0]['id']);
        $this->assertSame(125000, $task->data['workTiming']['totalMs']);
        $this->assertSame('previous-session', $task->data['workTiming']['sessions'][0]['id']);
        $this->assertSame(125, $task->data['workTiming']['approvedExecutions'][0]['totalSeconds']);
        $this->getJson($url)->assertOk()->assertJsonPath('data.counts.reel',['created'=>1,'done'=>0]);
        $this->assertSame('10.00', $package->fresh()->value['spentAmount']);
        $this->signIn('OTHER');
        $this->assertInbox(true);
        $this->detail()->assertOk()->assertJsonPath('data.handoffNote', $body['reason']);
        $this->updateTask(['employeeState'=>'received'])->assertOk();
        $this->postJson('/api/r34/tasks/'.self::ID.'/handoff', [
            'department'=>self::PUBLISHING,'employeeId'=>'E-FIRAS','version'=>$this->task()->version,'requestId'=>(string)Str::uuid(),
        ])->assertOk();
        $this->signIn('FIRAS');
        $this->command('publish', ['spentAmount'=>'0.00'])->assertOk();
        $this->signIn('OTHER');
        $this->command('complete')->assertOk();
        $this->signIn('ADMIN');
        $this->getJson($url)->assertOk()->assertJsonPath('data.counts.reel',['created'=>1,'done'=>1]);
        $this->assertSame('10.00', $package->fresh()->value['spentAmount']);
        $this->getJson(self::REOPEN.'-options')->assertOk()->assertJsonPath('data.marketingEmployeeId','E-OTHER');
        $this->assertSame('previous-session', $this->task()->data['workTiming']['sessions'][0]['id']);
    }

    public function test_package_reopen_requires_authority_current_version_valid_recipient_and_unbilled_agreement(): void
    {
        $package = $this->finishedPackage();
        $this->signIn('MARKETING');
        $this->getJson(self::REOPEN.'-options')->assertForbidden();
        $this->postJson(self::REOPEN, $this->reopenInput())->assertForbidden();
        $this->signIn('ADMIN');
        $this->postJson(self::REOPEN, $this->reopenInput(['reason'=>"\u{200B} "]))->assertUnprocessable();
        $this->postJson(self::REOPEN, $this->reopenInput(['version'=>4]))->assertConflict();
        $this->postJson(self::REOPEN, $this->reopenInput(['department'=>'التصميم']))->assertUnprocessable();
        $this->getJson(self::REOPEN.'-options')->assertOk();
        User::findOrFail('U-OTHER')->update(['active'=>false]);
        $this->postJson(self::REOPEN, $this->reopenInput())->assertUnprocessable();
        $invoice = \App\Models\Invoice::create(['id'=>'draft','data'=>['finance21'=>[
            'customerPackageId'=>$package->value['id'],'status'=>'draft',
        ]]]);
        $this->getJson(self::REOPEN.'-options')->assertConflict();
        $this->postJson(self::REOPEN, $this->reopenInput(['employeeId'=>'E-KEY']))->assertConflict();
        $invoice->update(['data'=>['finance21'=>['customerPackageId'=>$package->value['id'],'status'=>'posted']]]);
        $this->postJson(self::REOPEN, $this->reopenInput(['employeeId'=>'E-KEY']))->assertConflict();
        $invoice->update(['data'=>['finance21'=>['customerPackageId'=>$package->value['id'],'status'=>'cancelled']]]);
        $package->update(['value'=>['archive'=>['at'=>now()->toIso8601String()]] + $package->value]);
        $this->getJson(self::REOPEN.'-options')->assertConflict();
        $this->assertSame(5, $this->task()->version);
    }

    public function test_package_reopen_checks_legacy_invoice_links_to_the_task_and_its_children(): void
    {
        $this->finishedPackage();
        Task::create(['id'=>'71','parent_id'=>self::ID,'department'=>'التصميم','status'=>'completed',
            'data'=>['id'=>71,'parentTaskId'=>self::ID,'employeeState'=>'finished','status'=>'completed']]);
        $this->getJson(self::REOPEN.'-options')->assertOk();
        $invoice = \App\Models\Invoice::create(['id'=>'legacy','data'=>['finance21'=>['taskIds'=>[71]]]]);
        $this->getJson(self::REOPEN.'-options')->assertConflict();
        $this->postJson(self::REOPEN, $this->reopenInput())->assertConflict();
        $invoice->update(['data'=>['finance21'=>['taskIds'=>[self::ID],'status'=>'draft']]]);
        $this->postJson(self::REOPEN, $this->reopenInput())->assertConflict();
        $this->assertSame(5, $this->task()->version);
        $invoice->update(['data'=>['finance21'=>['taskIds'=>[self::ID],'status'=>'cancelled']]]);
        $this->postJson(self::REOPEN, $this->reopenInput())->assertOk();
    }

    public function test_legacy_finished_package_requires_a_marketing_contact_for_a_direct_design_revision(): void
    {
        $this->finishedPackage('in_progress');
        $this->getJson(self::REOPEN.'-options')->assertOk()->assertJsonPath('data.marketingEmployeeId', '');
        $this->updateTask(['department'=>'التصميم','assigneeId'=>'E-DESIGNER','assignee'=>'DESIGNER','employeeState'=>'new'])->assertForbidden();
        $target = ['department'=>'التصميم','employeeId'=>'E-DESIGNER'];
        $this->postJson(self::REOPEN, $this->reopenInput($target))->assertUnprocessable();
        $this->postJson(self::REOPEN, $this->reopenInput($target + ['marketingEmployeeId'=>'E-OTHER']))->assertOk();
        $this->getJson(self::REOPEN.'-options')->assertConflict();
        $this->assertSame('E-OTHER', $this->task()->data['socialFlow']['keyAccountId']);
        $this->assertArrayNotHasKey('followUpFromDepartment', $this->task()->data);
        $this->signIn('DESIGNER');
        $this->assertInbox(true);
        $this->updateTask(['employeeState'=>'received'])->assertOk();
        $this->command('send_requester')->assertOk();
        $this->assertSame('E-OTHER', $this->task()->employee_id);
    }

    public function test_package_reopen_preserves_a_legacy_publication_and_sends_to_the_chosen_publisher(): void
    {
        $package = $this->finishedPackage();
        $task = $this->task();
        $data = $task->data;
        $data['followUp'] = ['marketingOwner'=>'E-KEY'] + $data['socialFlow'];
        $data['keyAccountFlow'] = ['status'=>'approved','ownerEmployeeId'=>'E-KEY'];
        unset($data['socialFlow']);
        $task->update(['data'=>$data]);
        $this->getJson(self::REOPEN.'-options')->assertOk()->assertJsonPath('data.marketingEmployeeId','E-KEY');
        $this->postJson(self::REOPEN, $this->reopenInput([
            'department'=>self::PUBLISHING, 'employeeId'=>'E-SHARIF',
        ]))->assertOk();
        $saved = $this->task()->data;
        $this->assertArrayNotHasKey('followUp', $saved);
        $this->assertArrayNotHasKey('keyAccountFlow', $saved);
        $this->assertSame('E-FIRAS', $saved['history'][1]['previousPublication']['publisherId']);
        $this->assertSame('E-SHARIF', $saved['socialFlow']['publisherId']);
        $this->assertArrayNotHasKey('approvedBy', $saved['socialFlow']);
        $this->signIn('SHARIF');
        $this->assertInbox(true);
        $this->command('publish',['spentAmount'=>'0.00'])->assertOk();
        $this->assertSame('E-KEY', $this->task()->employee_id);
        $this->assertSame('10.00', $package->fresh()->value['spentAmount']);
    }

    public function test_package_reopen_rejects_an_ordinary_task_active_child_or_forged_event(): void
    {
        $this->finishedPackage();
        $this->getJson('/api/r34/tasks/PARENT/package-reopen-options')->assertConflict();
        $this->updateTask(['history'=>[...$this->task()->data['history'],['type'=>'package_task_reopened','text'=>'Forged']]])
            ->assertForbidden();
        Task::create(['id'=>'child','parent_id'=>self::ID,'department'=>'التصميم','status'=>'in_progress',
            'data'=>['id'=>'child','parentTaskId'=>self::ID,'employeeState'=>'working','status'=>'in_progress']]);
        $this->getJson(self::REOPEN.'-options')->assertConflict();
        $this->postJson(self::REOPEN, $this->reopenInput())->assertConflict();
        $this->assertSame(5, $this->task()->version);
    }

    public function test_flexible_handoff_package_round_trip_and_publication(): void
    {
        $package = (string) Str::ulid();
        $key = '_mosh_private_customer_package_'.$package;
        Setting::create(['id' => $key, 'version' => 1, 'value' => [
            'id' => $package, 'customerId' => 'CLIENT', 'name' => 'Page', 'number' => 'PKG-01',
            'budget' => '200.00', 'currency' => 'EUR', 'targets' => ['post' => 0, 'reel' => 1, 'story' => 0],
            'createdAt' => now()->toIso8601String(),
        ]]);
        $parent = Task::findOrFail('PARENT');
        $parent->update(['data' => ['customerPackageId' => $package, 'packageItemType' => 'reel'] + $parent->data]);
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $send = fn ($dept,$employee='') => $this->postJson('/api/r34/tasks/'.self::ID.'/handoff', [
            'department'=>$dept,'employeeId'=>$employee,'note'=>'ملاحظة','version'=>$this->task()->version,'requestId'=>(string)Str::uuid()]);
        $send('التصميم','E-DESIGNER')->assertOk();
        $this->signIn('DESIGNER');
        $send('التصوير')->assertOk();
        $this->signIn('PHOTO');
        $this->command('assign',['employeeId'=>'E-PHOTOGRAPHER'])->assertOk();
        $this->signIn('PHOTOGRAPHER');
        $this->assertSame('E-DESIGNER',$this->task()->data['socialFlow']['handoffFrom']['id']);
        $send('التصميم','E-DESIGNER')->assertOk();
        $this->signIn('DESIGNER');
        $send('النشر','E-FIRAS')->assertOk();
        $this->assertArrayNotHasKey('approvedBy',$this->task()->data['socialFlow']);
        $this->signIn('FIRAS');
        $this->detail()->assertOk()->assertJsonPath('data.currency', 'EUR');
        $this->command('publish', ['spentAmount' => '199.99'])->assertOk();
        $this->signIn('KEY');
        $this->detail()->assertOk()->assertJsonPath('data.packageBudget.remainingAmount', '0.01');
        $this->command('complete')->assertOk();
        $this->assertSame('199.99', Setting::findOrFail($key)->value['spentAmount']);
        $this->assertSame('in_progress', $parent->fresh()->status);
    }

    private function publishedPackageForHandoff(): Setting
    {
        $id = (string) Str::ulid();
        $package = Setting::create(['id' => '_mosh_private_customer_package_'.$id, 'version' => 1, 'value' => [
            'id' => $id, 'customerId' => 'CLIENT', 'name' => 'Page', 'number' => 'PKG-01',
            'budget' => '200.00', 'currency' => 'EUR', 'targets' => ['post' => 0, 'reel' => 1, 'story' => 0],
            'createdAt' => now()->toIso8601String(),
        ]]);
        $parent = Task::findOrFail('PARENT');
        $parent->update(['data' => ['customerPackageId' => $id, 'packageItemType' => 'reel'] + $parent->data]);
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $this->taskHandoff(self::PUBLISHING, 'E-FIRAS')->assertOk();
        $this->signIn('FIRAS');
        $this->command('publish', ['spentAmount' => '10.00'])->assertOk();
        $this->assertStage('published', self::MARKETING, 'E-KEY');
        $this->signIn('KEY');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.handoffAvailable', true);
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['complete']);
        return $package->fresh();
    }

    public function test_post_publication_package_delivery_can_be_confirmed_without_another_charge(): void
    {
        $package = $this->publishedPackageForHandoff();
        $original = $this->task();
        $this->signIn('MARKETING');
        $this->taskHandoff('التصميم', 'E-DESIGNER')->assertForbidden();
        $this->assertSame($original->version, $this->task()->version);
        $this->signIn('KEY');
        $this->taskHandoff('التصميم')->assertOk();
        $this->assignWorker('التصميم', 'WALID', 'DESIGNER');
        $this->command('complete')->assertForbidden();
        $this->updateTask(['employeeState' => 'received'])->assertOk();
        $this->travel(5)->minutes();
        $this->command('send_requester')->assertOk();
        $this->assertStage('published', self::MARKETING, 'E-KEY');
        $this->signIn('KEY');
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['complete'])
            ->assertJsonPath('data.spentAmount', '10.00')->assertJsonPath('data.currency', 'EUR');
        $this->command('complete', ['version' => $original->version])->assertConflict();
        $this->command('complete')->assertOk();
        $completed = $this->task();
        $this->assertSame('completed', $completed->status);
        foreach (['publishedAt', 'publishedBy', 'publisherId', 'publisherName', 'spentAmount', 'currency'] as $field) {
            $this->assertSame($original->data['socialFlow'][$field], $completed->data['socialFlow'][$field]);
        }
        $this->assertSame($original->data['workChat'], $completed->data['workChat']);
        $this->assertSame($package->version, $package->fresh()->version);
        $this->assertSame('10.00', $package->fresh()->value['spentAmount']);
        $this->assertContains('E-FIRAS', array_column($completed->data['workTiming']['approvedExecutions'], 'employeeId'));
        $this->assertContains($this->taskHandoff('التصميم', 'E-DESIGNER')->status(), [403, 404]);
    }

    public function test_post_publication_package_handoff_can_publish_again_for_only_the_extra_spend(): void
    {
        $package = $this->publishedPackageForHandoff();
        $this->taskHandoff('التصميم', 'E-DESIGNER')->assertOk();
        $this->assertStage('production', 'التصميم', 'E-DESIGNER');
        $this->signIn('DESIGNER');
        $this->taskHandoff(self::MARKETING, 'E-KEY')->assertOk();
        $this->assertStage('published', self::MARKETING, 'E-KEY');
        $this->signIn('KEY');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.handoffAvailable', true);
        $this->taskHandoff(self::PUBLISHING, 'E-SHARIF')->assertOk();
        $this->assertStage('publishing', self::PUBLISHING, 'E-SHARIF');
        $this->assertSame($package->version, $package->fresh()->version);
        $this->signIn('SHARIF');
        $this->detail()->assertOk()->assertJsonPath('data.packageBudget.remainingAmount', '190.00');
        $publish = ['spentAmount' => '2.50', 'version' => $this->task()->version, 'requestId' => (string) Str::uuid()];
        $this->command('publish', $publish)->assertOk();
        $this->command('publish', $publish)->assertOk();
        $this->assertStage('published', self::MARKETING, 'E-KEY');
        $this->signIn('KEY');
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['complete'])
            ->assertJsonPath('data.spentAmount', '2.50')->assertJsonPath('data.packageBudget.remainingAmount', '187.50');
        $this->command('complete')->assertOk();
        $completed = $this->task();
        $this->assertSame('completed', $completed->status);
        $this->assertSame('U-SHARIF', $completed->data['socialFlow']['publishedBy']);
        $this->assertSame('12.50', $package->fresh()->value['spentAmount']);
        $this->assertSame(1, Task::where('parent_id', 'PARENT')->count());
        $credited = array_column($completed->data['workTiming']['approvedExecutions'], 'employeeId');
        $this->assertContains('E-FIRAS', $credited);
        $this->assertContains('E-SHARIF', $credited);
    }

    public function test_published_subtask_uses_the_package_from_its_parent_and_only_charges_once(): void
    {
        $package = (string) Str::ulid();
        $key = '_mosh_private_customer_package_'.$package;
        Setting::create(['id' => $key, 'version' => 1, 'value' => [
            'id' => $package, 'customerId' => 'CLIENT', 'name' => 'Page', 'number' => 'PKG-01',
            'budget' => '200.00', 'currency' => 'EUR', 'targets' => ['post' => 0, 'reel' => 1, 'story' => 0],
            'createdAt' => now()->toIso8601String(),
        ]]);
        $parent = Task::findOrFail('PARENT');
        $parent->update(['data' => ['customerPackageId' => $package, 'packageItemType' => 'reel'] + $parent->data]);
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $this->command('review')->assertOk();
        $this->signIn('MARKETING');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $this->signIn('FIRAS');
        $this->detail()->assertOk()->assertJsonPath('data.currency', 'EUR');
        $this->command('publish', ['spentAmount' => '199.99'])->assertOk();
        $this->signIn('KEY');
        $this->detail()->assertOk()->assertJsonPath('data.packageBudget.remainingAmount', '0.01');
        $this->command('complete')->assertOk();
        $this->assertSame('199.99', Setting::findOrFail($key)->value['spentAmount']);
        $this->assertSame('in_progress', $parent->fresh()->status);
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

    public function test_single_recipient_can_open_and_route_their_subtask_without_access_to_the_department_or_parent(): void
    {
        $user = User::findOrFail('U-UNLISTED');
        $user->update(['data' => ['taskScope' => 'mine', 'moduleOverrides' => [
            'marketing' => ['view' => false, 'running' => false, 'details' => false, 'status' => false, 'list' => false],
            'social' => ['view' => true, 'running' => true, 'details' => true, 'status' => true, 'list' => true, 'approve' => true],
        ]]]);
        $this->createTask(['socialKeyAccountIds' => [], 'assigneeId' => '', 'assignee' => '', 'assignmentMode' => 'manager'])
            ->assertCreated();
        $this->assertContains('E-UNLISTED', $this->detail()->assertOk()->json('data.marketingEmployees.*.id'));
        $this->command('distribute', ['employeeIds' => ['E-UNLISTED']])->assertOk();
        $this->signIn('UNLISTED');
        $this->assertInbox(true);
        $this->getJson('/api/tasks/PARENT')->assertNotFound();
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['route', 'review']);
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.canExecuteMarketingAssignment', false);
        $this->updateTask(['employeeState' => 'working'])->assertForbidden();
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->assertInbox(false);
        $this->detail()->assertNotFound();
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
        $this->assertEqualsCanonicalizing(['E-KEY', 'E-OTHER', 'E-UNLISTED', 'E-PARENT-OWNER'],
            $detail->json('data.keyAccounts.*.id'));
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
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['publish', 'publish_transfer', 'publish_return']);
        $this->command('return', ['employeeId' => 'E-KEY'])->assertForbidden();
        $this->command('publish_transfer', ['employeeId' => 'E-SHARIF'])->assertOk();
        $this->assertInbox(false);
        $this->assertStage('publishing', self::PUBLISHING, 'E-SHARIF');
        $this->signIn('SHARIF');
        $this->assertInbox(true);
        $this->detail()->assertOk()->assertJsonPath('data.publishers.0.id', 'E-FIRAS');
        $this->finishPublication('SHARIF', true);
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
        $this->assertEqualsCanonicalizing(['E-KEY', 'E-OTHER', 'E-UNLISTED', 'E-PARENT-OWNER'],
            $this->getJson(self::API.'/options')->assertOk()->json('data.keyAccounts.*.id'));
        $this->createTask(['socialKeyAccountIds' => ['E-KEY']])->assertCreated();
        $this->assertStage('key_account', self::MARKETING, 'E-KEY');
        $chat = $this->task()->data['workChat'];

        $this->signIn('KEY');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonFragment(['id' => self::ID]);
        $details = $this->detail()->assertOk()->assertJsonMissingPath('data.walid')
            ->assertJsonMissingPath('data.employees')->assertJsonPath('data.keyAccountId', 'E-KEY');
        $this->assertEqualsCanonicalizing(array_values(array_diff(\App\Support\BusinessRules::departments(), [self::MARKETING, self::PUBLISHING])),
            $details->json('data.departments.*.name'));
        $directory = array_column($details->json('data.departments'), null, 'name');
        $this->assertSame(['id' => 'E-WALID', 'name' => 'WALID'], $directory['التصميم']['manager']);
        $this->assertNull($directory['المبيعات']['manager']);
        foreach ($directory as $row) $this->assertSame([], $row['employees']);
        $this->assertEqualsCanonicalizing(['route', 'review'], $details->json('data.actions'));
        $this->updateTask(['employeeState' => 'working'])->assertOk();
        $this->travel(2)->minutes();
        $route = ['department' => 'التصميم', 'note' => 'Reel cover',
            'requestId' => 'social-route-1', 'version' => $this->task()->version];
        $this->command('route', $route)->assertOk()->assertJsonPath('data.id', self::ID)->assertJsonPath('data.task', null);
        $this->command('route', $route)->assertOk()->assertJsonPath('data.task', null);
        $this->assertSame($route['version'] + 1, $this->task()->version);
        $this->assertStage('production_assignment', 'التصميم', 'E-WALID');
        $clock = $this->task()->data['workTiming'];
        $this->assertSame(0, $clock['activeStartedAt']);
        $this->assertSame('E-KEY', $clock['sessions'][0]['workerId']);
        $this->assertGreaterThanOrEqual(120000, $clock['totalMs']);

        $this->signIn('WALID');
        $this->detail()->assertOk()->assertJsonPath('data.handoffNote', 'Reel cover')
            ->assertJsonPath('data.requesterName', 'KEY')->assertJsonPath('data.producerName', '');
        $this->assignWorker('التصميم', 'WALID', 'DESIGNER');
        $this->detail()->assertOk()->assertJsonPath('data.producerName', 'DESIGNER')
            ->assertJsonMissingPath('data.handoffNote');
        $this->completeProduction('التصميم', 'WALID');
        $this->command('route', ['department' => 'المونتاج'])->assertOk();
        $this->assignWorker('المونتاج', 'EDITING', 'EDITOR');
        $this->command('send_manager')->assertOk();
        $this->assertStage('production_review', 'المونتاج', 'E-EDITING');
        $this->signIn('EDITING');
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['send_requester', 'revise']);
        $this->completeProduction('المونتاج', 'EDITING');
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

    public function test_information_requests_return_to_the_actual_sender_and_preserve_each_round_once(): void
    {
        $this->createTask(['socialKeyAccountIds' => ['E-KEY', 'E-OTHER']])->assertCreated();
        $this->signIn('OTHER');
        foreach ([
            ['التصميم', 'WALID', 'ما هي أبعاد التصميم؟'],
            ['المونتاج', 'EDITING', 'أرسل ملف الصوت'],
        ] as $round => [$department, $manager, $note]) {
            $this->command('route', ['department' => $department])->assertOk();
            $this->assertStage('production_assignment', $department, 'E-'.$manager);
            $this->signIn($manager);
            $this->detail()->assertOk()->assertJsonPath('data.requesterName', 'OTHER')
                ->assertJsonMissingPath('data.returnedForInfo')->assertJsonMissingPath('data.handoffNote');
            if ($round === 1) {
                // A reason just posted in chat must not appear twice.
                $this->postJson('/api/r34/chat/send', ['taskId' => self::ID, 'text' => $note,
                    'requestId' => (string) Str::uuid()])->assertOk();
            }
            $before = $this->task();
            $request = ['requestId' => (string) Str::uuid(), 'version' => $before->version, 'note' => $note];
            $this->command('return_for_info', $request)->assertOk()->assertJsonPath('data.id', self::ID);
            $this->command('return_for_info', $request)->assertOk();
            $this->assertStage('key_account', self::MARKETING, 'E-OTHER');
            $returned = $this->task();
            $this->assertSame($before->version + 1, $returned->version);
            $this->assertSame('CLIENT', $returned->customer_id);
            $this->assertSame(1, Task::where('parent_id', 'PARENT')->count());
            $flow = $returned->data['socialFlow'];
            $this->assertSame('E-OTHER', $flow['keyAccountId']);
            $this->assertSame(['E-OTHER'], $flow['keyAccountIds']);
            $this->assertTrue($flow['returnedForInfo']);
            $this->assertSame($note, $flow['handoffNote']);
            $this->assertArrayNotHasKey('producerId', $flow);
            $chat = $returned->data['workChat'];
            $this->assertSame($before->data['workChat'], array_slice($chat, 0, count($before->data['workChat'])));
            $this->assertCount(1, array_keys(array_column($chat, 'text'), $note, true));
            $this->assertSame('U-'.$manager, $chat[array_key_last($chat)]['byId']);
            $history = $returned->data['history'];
            $this->assertCount(count($before->data['history']) + 1, $history);
            $this->assertStringContainsString($note, $history[array_key_last($history)]['text']);

            $this->signIn('KEY');
            $this->getJson('/api/task-views/mine')->assertOk()->assertJsonMissing(['id' => self::ID]);
            $this->signIn('OTHER');
            $this->detail()->assertOk()->assertJsonPath('data.actions', ['route', 'review'])
                ->assertJsonPath('data.returnedForInfo', true)->assertJsonPath('data.handoffNote', $note);
            $this->getJson('/api/task-views/mine')->assertOk()->assertJsonFragment(['id' => self::ID]);
            $this->getJson('/api/r19/notifications')->assertOk()->assertJsonFragment([
                'taskId' => self::ID, 'title' => 'مهمة معادة للمتابعة: Reel 1', 'body' => 'سبب الإرجاع: '.$note,
            ]);
        }
        $this->command('route', ['department' => 'التصوير'])->assertOk();
        $this->assignWorker('التصوير', 'PHOTO', 'PHOTOGRAPHER');
        $this->completeProduction('التصوير', 'PHOTO', 'OTHER');
    }

    public function test_return_for_info_requires_a_reason_and_the_current_manager_before_assignment(): void
    {
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $before = $this->task()->getRawOriginal();
        $reason = ['note' => 'المقاس مطلوب'];
        foreach (['KEY', 'MARKETING', 'PHOTO', 'DESIGNER'] as $name) {
            $this->signIn($name);
            $this->assertContains($this->command('return_for_info', $reason)->status(), [403, 404], $name);
            $this->assertContains($this->command('reroute', ['department' => 'المونتاج'])->status(), [403, 404], $name);
        }
        $this->signIn('WALID');
        foreach ([[], ['department' => self::PUBLISHING], ['department' => 'التصميم'], ['department' => 'unknown'],
            ['department' => 'المونتاج', 'employeeId' => 'E-EDITOR'],
            ['department' => 'المونتاج', 'employeeIds' => ['E-EDITOR']]] as $fields) {
            $this->command('reroute', $fields)->assertUnprocessable();
        }
        foreach ([[], ['note' => '  '], ['note' => "\u{200B}"], ['note' => str_repeat('a', 1001)],
            $reason + ['employeeId' => 'E-OTHER'], $reason + ['employeeIds' => ['E-OTHER']],
            $reason + ['department' => 'المونتاج']] as $fields) {
            $this->command('return_for_info', $fields)->assertUnprocessable();
        }
        $this->command('return_for_info', $reason + ['version' => 1])->assertConflict();
        User::whereKey('U-KEY')->update(['active' => false]);
        $this->command('return_for_info', $reason)->assertConflict();
        User::whereKey('U-KEY')->update(['active' => true]);
        $this->assertSame($before, $this->task()->getRawOriginal());
        $this->command('assign', ['employeeIds' => ['E-DESIGNER']])->assertOk();
        $this->command('return_for_info', $reason)->assertForbidden();
        $this->command('reroute', ['department' => 'المونتاج'])->assertForbidden();
        $this->signIn('DESIGNER');
        $this->command('return_for_info', $reason)->assertForbidden();
        $this->command('send_manager')->assertOk();
        $this->signIn('WALID');
        $this->command('return_for_info', $reason)->assertForbidden();
        $this->command('reroute', ['department' => 'المونتاج'])->assertForbidden();
        $this->assertStage('production_review', 'التصميم', 'E-WALID');
    }

    public function test_rerouting_keeps_the_original_requester_and_returns_questions_to_the_last_sender(): void
    {
        $this->createTask(['socialKeyAccountIds' => ['E-KEY', 'E-OTHER']])->assertCreated();
        $this->signIn('OTHER');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->signIn('WALID');
        $handoff = ['department' => 'التصوير', 'note' => 'نحتاج صورة للمنتج',
            'version' => $this->task()->version, 'requestId' => (string) Str::uuid()];
        $this->command('reroute', $handoff)->assertOk();
        $this->command('reroute', $handoff)->assertOk();
        $this->assertSame($handoff['version'] + 1, $this->task()->version);
        $this->assertStage('production_assignment', 'التصوير', 'E-PHOTO');
        $this->signIn('PHOTO');
        $this->detail()->assertOk()->assertJsonPath('data.actions', self::MANAGER_ACTIONS)
            ->assertJsonPath('data.senderId', 'E-WALID')->assertJsonPath('data.senderName', 'WALID')
            ->assertJsonPath('data.senderDepartment', 'التصميم')->assertJsonPath('data.handoffNote', $handoff['note'])
            ->assertJsonPath('data.keyAccountId', 'E-OTHER')->assertJsonPath('data.requesterName', 'OTHER');
        $this->command('return_for_info', ['note' => 'ما لون الخلفية؟'])->assertOk();
        $this->assertStage('production_assignment', 'التصميم', 'E-WALID');
        $this->signIn('WALID');
        $this->detail()->assertOk()->assertJsonPath('data.returnedForInfo', true)
            ->assertJsonPath('data.handoffNote', 'ما لون الخلفية؟')->assertJsonPath('data.keyAccountId', 'E-OTHER');
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonFragment([
            'taskId' => self::ID, 'title' => 'مهمة معادة للمتابعة: Reel 1', 'body' => 'سبب الإرجاع: ما لون الخلفية؟',
        ]);
        $this->command('reroute', ['department' => 'التصوير'])->assertOk();
        $this->signIn('PHOTO');
        $this->command('reroute', ['department' => 'المونتاج'])->assertOk();
        $this->signIn('EDITING');
        $this->detail()->assertOk()->assertJsonPath('data.senderName', 'PHOTO')
            ->assertJsonPath('data.requesterName', 'OTHER')->assertJsonMissingPath('data.returnedForInfo');
        $this->assignWorker('المونتاج', 'EDITING', 'EDITOR');
        $this->completeProduction('المونتاج', 'EDITING', 'OTHER');
        $this->assertSame(1, Task::where('parent_id', 'PARENT')->count());
    }

    public function test_each_manager_hop_rechecks_its_destination_without_silently_changing_the_sender(): void
    {
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->signIn('WALID');
        $this->detail()->assertOk()->assertJsonPath('data.senderName', 'KEY');
        $queues = array_column($this->detail()->json('data.departments'), 'manager', 'name');
        $this->assertSame('E-PHOTO', $queues['التصوير']['id']);
        $this->assertSame('E-MARKETING', $queues[self::MARKETING]['id']);
        foreach (['التصميم', self::PUBLISHING, 'المهمات'] as $excluded) $this->assertArrayNotHasKey($excluded, $queues);
        User::whereKey('U-PHOTO')->update(['active' => false]);
        $this->command('reroute', ['department' => 'التصوير'])->assertUnprocessable();
        $this->command('reroute', ['department' => 'المونتاج', 'note' => 'مونتاج الفيديو'])->assertOk();
        $this->assertSame('مونتاج الفيديو', collect($this->task()->data['workChat'])->last()['text']);
        $this->signIn('EDITING');
        $this->account('REPLACEMENT', 'التصميم', true);
        $setting = Setting::findOrFail('department-managers');
        $setting->update(['value' => ['التصميم' => 'E-REPLACEMENT'] + $setting->value]);
        $this->command('return_for_info', ['note' => 'أين الملف؟'])->assertConflict();
        $this->assertStage('production_assignment', 'المونتاج', 'E-EDITING');
        $this->command('reroute', ['department' => 'التصميم'])->assertOk();
        $this->assertStage('production_assignment', 'التصميم', 'E-REPLACEMENT');
    }

    public function test_one_manager_covering_two_departments_can_redirect_but_not_return_to_self(): void
    {
        $setting = Setting::findOrFail('department-managers');
        $setting->update(['value' => ['المونتاج' => 'E-WALID'] + $setting->value]);
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->signIn('WALID');
        $this->command('reroute', ['department' => 'المونتاج'])->assertOk();
        $this->assertStage('production_assignment', 'المونتاج', 'E-WALID');
        $this->assertInbox(true);
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['assign', 'reroute']);
        $this->command('return_for_info', ['note' => 'معلومات ناقصة'])->assertForbidden();
        $this->command('assign', ['employeeIds' => ['E-DESIGNER']])->assertUnprocessable();
        $this->command('assign', ['employeeIds' => ['E-EDITOR']])->assertOk();
    }

    public function test_each_eligible_department_can_receive_and_return_work_through_its_own_manager(): void
    {
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        foreach (\App\Support\BusinessRules::departments() as $index => $department) {
            if (in_array($department, [self::PUBLISHING, self::MARKETING], true)) {
                $this->command('route', ['department' => $department])->assertUnprocessable();
                continue;
            }
            $manager = 'LEAD'.$index;
            $worker = 'RECIPIENT'.$index;
            $this->account($manager, $department, true);
            $this->account($worker, $department);
            $setting = Setting::findOrFail('department-managers');
            $setting->update(['value' => [$department => 'E-'.$manager] + $setting->value]);
            $this->command('route', ['department' => $department])->assertOk();
            $this->signIn($manager);
            $this->command('return_for_info', ['note' => 'استفسار من '.$department])->assertOk();
            $this->assertStage('key_account', self::MARKETING, 'E-KEY');
            $this->signIn('KEY');
            $this->command('route', ['department' => $department])->assertOk();
            $other = $department === 'التصميم' ? 'التصوير' : 'التصميم';
            $otherManager = $setting->value[$other];
            $this->signIn($manager);
            $this->command('reroute', ['department' => $other])->assertOk();
            $this->assertStage('production_assignment', $other, $otherManager);
            $this->signIn(substr($otherManager, 2));
            $this->command('return_for_info', ['note' => 'نحتاج المرجع'])->assertOk();
            $this->assignWorker($department, $manager, $worker);
            $this->assertInbox(true);
            $this->completeProduction($department, $manager);
        }
    }

    public function test_package_requester_can_transfer_or_revise_delivered_work_without_publishing_rights(): void
    {
        $parent = Task::findOrFail('PARENT');
        $parent->update(['data' => ['customerPackageId' => (string) Str::ulid(), 'packageItemType' => 'reel'] + $parent->data]);
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->assignWorker('التصميم', 'WALID', 'DESIGNER');
        $this->command('send_requester')->assertOk();
        $this->signIn('KEY');
        $this->detail()->assertOk()->assertJsonPath('data.packageTask', true)
            ->assertJsonPath('data.actions', ['route', 'review', 'revise']);
        $this->command('route', ['department' => 'النشر'])->assertUnprocessable();
        $this->command('route', ['department' => 'التصوير', 'note' => 'صور المنتج'])->assertOk();
        $this->assignWorker('التصوير', 'PHOTO', 'PHOTOGRAPHER');
        $this->command('send_requester')->assertOk();
        $this->signIn('KEY');
        $this->command('route', ['department' => 'التصميم', 'employeeId' => 'E-DESIGNER'])->assertOk();
        $this->signIn('DESIGNER');
        $this->command('send_requester')->assertOk();
        $this->signIn('KEY');
        $this->assertStage('key_account', self::MARKETING, 'E-KEY');
        $this->command('accept')->assertForbidden();
        $this->assertSame(0, $this->task()->data['workTiming']['activeStartedAt']);
        $this->command('revise', ['note' => 'تعديل اللون'])->assertOk();
        $this->signIn('DESIGNER');
        $this->command('send_requester')->assertOk();
        $this->signIn('KEY');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertForbidden();
        $this->command('review')->assertOk();
        $this->assertStage('approval', self::MARKETING, 'E-MARKETING');
    }

    public function test_requester_can_reach_the_first_designer_after_photography_and_editing_on_the_same_task(): void
    {
        $this->createTask(['socialKeyAccountIds' => ['E-KEY', 'E-OTHER']])->assertCreated();
        $this->signIn('OTHER');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->assignWorker('التصميم', 'WALID', 'DESIGNER');
        $this->updateTask(['employeeState' => 'working'])->assertOk();
        $this->travel(2)->minutes();
        $reason = 'أحتاج صورة للمنتج ومقطعاً قصيراً';
        $request = ['note' => $reason, 'version' => $this->task()->version, 'requestId' => (string) Str::uuid()];
        $this->command('request_info', $request)->assertOk();
        $this->command('request_info', $request)->assertOk();
        $this->assertStage('key_account', self::MARKETING, 'E-OTHER');
        $this->assertSame($request['version'] + 1, $this->task()->version);
        $paused = $this->task()->data['workTiming'];
        $this->assertSame(0, $paused['activeStartedAt']);
        $this->assertSame('E-DESIGNER', $paused['sessions'][0]['workerId']);
        $this->assertGreaterThanOrEqual(120000, $paused['totalMs']);
        $this->travel(10)->minutes();
        $this->assertInbox(false);
        $this->signIn('OTHER');
        $this->assertInbox(true, 'مهمة معادة للمتابعة: Reel 1');
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['route'])
            ->assertJsonPath('data.returnedForInfo', true)->assertJsonPath('data.handoffNote', $reason)
            ->assertJsonPath('data.transferEmployees', [['id' => 'E-DESIGNER', 'name' => 'DESIGNER', 'department' => 'التصميم']]);
        $this->command('review')->assertForbidden();
        $chat = $this->task()->data['workChat'];
        $this->assertCount(1, array_keys(array_column($chat, 'text'), $reason, true));
        $this->assertSame('U-DESIGNER', $chat[array_key_last($chat)]['byId']);

        foreach ([['التصوير', 'PHOTO', 'PHOTOGRAPHER'], ['المونتاج', 'EDITING', 'EDITOR']] as [$dept, $manager, $worker]) {
            $this->command('route', ['department' => $dept])->assertOk();
            $this->assignWorker($dept, $manager, $worker);
            $this->completeProduction($dept, $manager, 'OTHER');
        }
        $options = $this->detail()->assertOk()->assertJsonPath('data.deliveredProduction.producerId', 'E-EDITOR');
        $this->assertEqualsCanonicalizing(['E-DESIGNER', 'E-PHOTOGRAPHER', 'E-EDITOR'], $options->json('data.transferEmployees.*.id'));
        $this->assertContains('revise', $options->json('data.actions'));
        $direct = ['department' => 'التصميم', 'employeeId' => 'E-DESIGNER', 'note' => 'المواد جاهزة'];
        $this->command('route', $direct + ['version' => $request['version']])->assertConflict();
        $direct += ['version' => $this->task()->version, 'requestId' => (string) Str::uuid()];
        $this->command('route', $direct)->assertOk();
        $this->command('route', $direct)->assertOk();
        $this->assertStage('production', 'التصميم', 'E-DESIGNER');
        $this->assertSame($direct['version'] + 1, $this->task()->version);
        $this->assertSame($paused['totalMs'], $this->task()->data['workTiming']['totalMs']);
        $this->assertSame(0, $this->task()->data['workTiming']['activeStartedAt']);
        $this->assertArrayNotHasKey('deliveredProduction', $this->task()->data['socialFlow']);
        $this->signIn('DESIGNER');
        $this->assertInbox(true);
        $this->detail()->assertOk()->assertJsonPath('data.requesterName', 'OTHER')
            ->assertJsonPath('data.handoffNote', $direct['note'])->assertJsonMissingPath('data.transferEmployees');
        $this->command('send_requester')->assertOk();
        $this->signIn('OTHER');
        $this->command('accept')->assertForbidden();
        $this->detail()->assertOk()->assertJsonMissingPath('data.needsExecution');
        $this->assertDelivered('التصميم', 'WALID', 'OTHER');
        $options = $this->detail()->assertOk()->assertJsonPath('data.deliveredProduction.producerId', 'E-DESIGNER');
        $this->assertContains('review', $options->json('data.actions'));
        $this->assertEqualsCanonicalizing(['E-DESIGNER', 'E-PHOTOGRAPHER', 'E-EDITOR'], $options->json('data.transferEmployees.*.id'));
        $this->assertSame($chat, array_slice($this->task()->data['workChat'], 0, count($chat)));
        $this->assertSame(1, Task::where('parent_id', 'PARENT')->count());
        // Choosing the department explicitly must still use its queue even with a known designer.
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->assertStage('production_assignment', 'التصميم', 'E-WALID');
    }

    public function test_worker_questions_require_a_reason_and_cannot_bypass_the_requester_or_approval(): void
    {
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->signIn('WALID');
        $note = ['note' => 'أرسل المقاس'];
        $this->command('request_info', $note)->assertForbidden();
        $this->command('reroute', ['department' => 'التصوير'])->assertOk();
        $this->assignWorker('التصوير', 'PHOTO', 'PHOTOGRAPHER');
        $before = $this->task()->getRawOriginal();
        foreach ([[], ['note' => '   '], ['note' => "\u{200B}"], ['employeeId' => 'E-OTHER'] + $note,
            ['department' => 'المونتاج'] + $note, ['employeeIds' => ['E-KEY']] + $note] as $input) {
            $this->command('request_info', $input)->assertUnprocessable();
        }
        $this->signIn('PHOTO');
        $this->command('request_info', $note)->assertForbidden();
        $this->signIn('PHOTOGRAPHER');
        User::whereKey('U-KEY')->update(['active' => false]);
        $this->command('request_info', $note)->assertConflict();
        $this->assertSame($before, $this->task()->getRawOriginal());
        User::whereKey('U-KEY')->update(['active' => true]);
        $this->command('request_info', $note)->assertOk();
        $this->assertStage('key_account', self::MARKETING, 'E-KEY');
        $this->signIn('KEY');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->signIn('WALID');
        $this->command('reroute', ['department' => 'التصوير', 'employeeId' => 'E-PHOTOGRAPHER'])->assertUnprocessable();
        $this->command('return_for_info', $note)->assertOk();
        $this->signIn('KEY');
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['route']);
        $this->command('review')->assertForbidden();
        $this->command('route', ['department' => 'التصوير', 'employeeId' => 'E-PHOTOGRAPHER'])->assertOk();
        $this->assertStage('production', 'التصوير', 'E-PHOTOGRAPHER');
    }

    public function test_direct_routing_revalidates_task_membership_current_employment_and_department(): void
    {
        $this->account('SECOND', 'التصميم');
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $direct = ['department' => 'التصميم', 'employeeId' => 'E-DESIGNER'];
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->assignWorker('التصميم', 'WALID', 'DESIGNER');
        $this->completeProduction('التصميم', 'WALID');
        $this->signIn('MARKETING');
        $this->command('route', $direct)->assertForbidden();
        $this->detail()->assertOk()->assertJsonMissingPath('data.transferEmployees');
        $this->signIn('KEY');
        $this->detail()->assertOk()->assertJsonPath('data.transferEmployees.*.id', ['E-DESIGNER']);
        $before = $this->task()->getRawOriginal();
        foreach ([['employeeId' => 'E-SECOND'], ['employeeId' => 'E-WALID'], ['employeeId' => 'E-EDITOR'],
            ['department' => 'المونتاج'], ['department' => self::PUBLISHING, 'employeeId' => 'E-FIRAS'],
            ['employeeIds' => ['E-DESIGNER']]] as $invalid) {
            $this->command('route', $invalid + $direct)->assertUnprocessable();
        }
        User::whereKey('U-WALID')->update(['active' => false]);
        $this->command('route', $direct)->assertUnprocessable();
        $this->assertEmpty($this->detail()->assertOk()->json('data.transferEmployees'));
        User::whereKey('U-WALID')->update(['active' => true]);
        User::whereKey('U-DESIGNER')->update(['active' => false]);
        $this->command('route', $direct)->assertUnprocessable();
        $this->assertEmpty($this->detail()->assertOk()->json('data.transferEmployees'));
        User::whereKey('U-DESIGNER')->update(['active' => true]);
        $designer = Employee::findOrFail('E-DESIGNER');
        $designer->update(['department' => 'المونتاج', 'data' => ['department' => 'المونتاج'] + $designer->data]);
        $this->command('route', $direct)->assertUnprocessable();
        $this->command('route', ['department' => 'المونتاج'] + $direct)->assertUnprocessable();
        $this->assertEmpty($this->detail()->assertOk()->json('data.transferEmployees'));
        $this->assertSame($before, $this->task()->getRawOriginal());
    }

    public function test_unclaimed_marketing_team_must_claim_before_sending_directly_to_a_previous_worker(): void
    {
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->assignWorker('التصميم', 'WALID', 'DESIGNER');
        $this->command('request_info', ['note' => 'أرسل المقاس'])->assertOk();
        $this->signIn('MARKETING');
        $this->command('distribute', ['employeeIds' => ['E-KEY', 'E-OTHER']])->assertOk();
        $this->signIn('OTHER');
        $direct = ['department' => 'التصميم', 'employeeId' => 'E-DESIGNER'];
        $this->detail()->assertOk()->assertJsonMissingPath('data.transferEmployees');
        $this->command('route', $direct)->assertUnprocessable();
        $this->command('claim')->assertOk();
        $this->command('review')->assertForbidden();
        $this->detail()->assertOk()->assertJsonPath('data.transferEmployees.*.id', ['E-DESIGNER']);
        $this->command('route', $direct)->assertOk();
        $this->signIn('DESIGNER');
        $this->completeProduction('التصميم', 'WALID', 'OTHER');
    }

    private function assignTeamForTiming(): void
    {
        $this->travelTo(now()->setTime(10, 0));
        $this->signIn('MARKETING');
        $this->account('SECOND', 'التصميم');
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->signIn('WALID');
        $this->command('assign', ['employeeIds' => ['E-DESIGNER', 'E-SECOND']])->assertOk();
        $this->assertEmpty($this->task()->data['socialFlow']['productionTimers'] ?? []);
    }

    private function shareIntervals(string $name, ?string $date = null): array
    {
        $report = WorkdayReport::forUser(User::findOrFail('U-'.$name), $date ?? now()->toDateString());
        $this->assertSame([], $report['issues']);
        // The API returns the original intervals. The workdesk clips them to the selected company day.
        [$start, $end] = WorkdayReport::bounds($report['date'], $report['timeZone']);
        return array_map(fn ($entry) => [$entry['taskId'],
            min($end, $entry['endAt']) - max($start, $entry['startAt']), $entry['open']], $report['activities']);
    }

    public function test_break_pauses_and_resumes_only_the_callers_share_with_their_board(): void
    {
        $this->assignTeamForTiming();
        $this->signIn('DESIGNER');
        $this->command('start_share')->assertOk();
        $this->signIn('SECOND');
        Task::create(['id'=>'SLOT-T', 'employee_id'=>'E-SECOND', 'department'=>'التصميم', 'status'=>'in_progress',
            'version'=>1, 'data'=>['title'=>'Task', 'department'=>'التصميم', 'status'=>'in_progress',
                'assigneeId'=>'E-SECOND', 'assignee'=>'SECOND', 'employeeState'=>'received']]);
        $this->updateTaskOutsideTeam('SLOT-T', ['employeeState'=>'working', 'workTiming'=>['_slot'=>'focus']]);
        $order = ['SLOT-T', self::ID];
        $this->command('start_share', ['slot'=>'back', 'workOrder'=>$order])->assertOk();
        $this->travel(1)->minute();
        $this->getJson('/api/workday')->assertOk()->assertJsonPath('data.workday.workSlots', $order);
        $dispatch = function (int $version, array $data): void {
            $this->postJson('/api/transactions', ['operations'=>[[
                'resource'=>'work-presence', 'id'=>'id:E-SECOND', 'action'=>'update', 'version'=>$version, 'data'=>$data,
            ]]], ['Idempotency-Key'=>(string) Str::uuid()])->assertOk();
        };
        $dispatch(1, ['breakCommand'=>'pause', 'breakSlots'=>$order]);
        $this->travel(2)->minutes();
        $this->getJson('/api/workday')->assertOk()->assertJsonPath('data.workday.workSlots', []);
        $timers = $this->task()->data['socialFlow']['productionTimers'];
        $this->assertSame('paused', $timers['E-SECOND']['state']);
        $this->assertSame('working', $timers['E-DESIGNER']['state']);
        $dispatch(2, ['breakCommand'=>'resume']);
        $this->travel(1)->minute();
        $day = $this->getJson('/api/workday')->assertOk()->json('data.workday');
        $this->assertSame($order, $day['workSlots']);
        $this->assertSame(['task','break','task'], array_column($day['activities'], 'kind'));
        $this->assertSame([self::ID, self::ID], array_column($day['backgroundActivities'], 'taskId'));
        $this->assertSame([60000,60000], array_map(fn ($r) => $r['endAt'] - $r['startAt'], $day['backgroundActivities']));
        $this->assertSame([[self::ID, 240000, true]], $this->shareIntervals('DESIGNER'));
    }

    public function test_team_share_order_and_delivery_only_affect_the_participant_clock(): void
    {
        $this->assignTeamForTiming();
        $this->signIn('SECOND');
        Task::create(['id'=>'SLOT-T', 'employee_id'=>'E-SECOND', 'department'=>'التصميم', 'status'=>'in_progress',
            'version'=>1, 'data'=>['title'=>'Task', 'department'=>'التصميم', 'status'=>'in_progress',
                'assigneeId'=>'E-SECOND', 'assignee'=>'SECOND', 'employeeState'=>'received']]);
        $this->updateTaskOutsideTeam('SLOT-T', ['employeeState'=>'working', 'workTiming'=>['_slot'=>'focus']]);
        $this->travel(1)->minute();
        $this->command('start_share', ['slot'=>'back', 'workOrder'=>[self::ID]])->assertConflict();
        $this->command('start_share', ['slot'=>'back', 'workOrder'=>['SLOT-T', self::ID]])->assertOk()
            ->assertJsonPath('data.presence._version', 1)->assertJsonPath('data.presence.mode', 'active');
        $this->getJson('/api/workday')->assertOk()->assertJsonPath('data.workday.workSlots', ['SLOT-T', self::ID]);
        $this->travel(1)->minute();
        $this->command('pause_share')->assertOk();
        $this->command('resume_share', ['slot'=>'focus', 'workOrder'=>[self::ID, 'SLOT-T'], 'presenceVersion'=>2])->assertConflict();
        $this->command('resume_share', ['slot'=>'focus', 'workOrder'=>[self::ID, 'SLOT-T'], 'presenceVersion'=>1])->assertOk()
            ->assertJsonPath('data.presence._version', 2);
        $this->getJson('/api/workday')->assertOk()->assertJsonPath('data.workday.workSlots', [self::ID, 'SLOT-T']);
        $this->travel(1)->minute();
        $this->command('deliver')->assertOk();
        $this->getJson('/api/workday')->assertOk()->assertJsonPath('data.workday.workSlots', ['SLOT-T'])
            ->assertJsonPath('data.workday.backgroundActivities.0.taskId', self::ID)
            ->assertJsonPath('data.workday.backgroundActivities.1.taskId', 'SLOT-T');
        $this->assertSame([['SLOT-T', 120000, false], [self::ID, 60000, false], ['SLOT-T', 0, true]], $this->shareIntervals('SECOND'));
        $this->assertSame([], $this->shareIntervals('DESIGNER'));
        $this->assertSame(120000, $this->task()->data['workTiming']['totalMs']);
    }

    private function updateTaskOutsideTeam(string $id, array $data): void
    {
        $this->postJson('/api/transactions', ['operations'=>[[
            'resource'=>'tasks', 'id'=>$id, 'action'=>'update', 'version'=>1, 'data'=>$data,
        ]]], ['Idempotency-Key'=>(string) Str::uuid()])->assertOk();
    }

    public function test_direct_work_and_production_share_are_mutually_exclusive_per_employee(): void
    {
        Setting::create(['id'=>'_direct_work_settings','version'=>1,'value'=>['enabled'=>['التصميم'=>true]]]);
        $this->assignTeamForTiming();
        $this->signIn('SECOND');
        $this->postJson('/api/work-presence', ['id'=>'id:E-SECOND','mode'=>'active'])->assertCreated();
        $this->patchJson('/api/work-presence/id:E-SECOND', ['_version'=>1,'directWork'=>true])->assertOk();
        $this->command('start_share')->assertUnprocessable();
        $this->signIn('DESIGNER');
        $this->command('start_share')->assertOk();
        $this->postJson('/api/work-presence', ['id'=>'id:E-DESIGNER','mode'=>'active'])->assertCreated();
        $this->patchJson('/api/work-presence/id:E-DESIGNER', ['_version'=>1,'directWork'=>true])->assertUnprocessable();
        $this->signIn('SECOND');
        $this->patchJson('/api/work-presence/id:E-SECOND', ['_version'=>2,'directWork'=>false,
            'directWorkDetails'=>['description'=>'File review','assignedBy'=>'Lead','billable'=>false]])->assertOk();
        $this->command('start_share')->assertOk();
    }

    public function test_assigned_package_requester_can_time_review_and_request_changes_without_department_access(): void
    {
        $this->travelTo(now()->setTime(10, 0));
        $this->signIn('MARKETING');
        $this->distributeDesignPackage();
        $this->updateTask(['employeeState' => 'working'])->assertOk();
        $this->travel(3)->minutes();
        $this->command('send_requester')->assertOk();
        $this->assertStage('key_account', self::MARKETING, 'E-KEY');
        $this->travel(4)->minutes();
        $this->signIn('OTHER');
        $this->updateTask(['employeeState' => 'working'])->assertForbidden();
        $this->signIn('MARKETING');
        $this->updateTask(['employeeState' => 'working'])->assertForbidden();

        // Hidden Marketing section with the former assigned-work preset.
        User::findOrFail('U-KEY')->update(['data' => ['taskScope' => 'mine', 'moduleOverrides' => [
            'marketing' => ['view' => false, 'running' => false, 'details' => false, 'status' => false, 'list' => false],
            'social' => ['view' => true, 'running' => true, 'details' => true, 'status' => true, 'list' => false],
        ]]]);
        $this->signIn('KEY');
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.canExecuteMarketingAssignment', true);
        $this->getJson('/api/tasks/PARENT')->assertNotFound();
        $this->updateTask(['title' => 'Not a permitted edit'])->assertForbidden();
        $this->updateTask(['employeeState' => 'received'])->assertOk();
        $this->updateTask(['employeeState' => 'working', 'workChat' => [...$this->task()->data['workChat'],
            ['id' => 'MR49/start/initial/review', 'text' => 'بدء المراجعة']]])->assertOk()
            ->assertJsonPath('data.changes.0.data.workTiming.activeWorkerId', 'E-KEY')
            ->assertJsonPath('data.changes.0.data.socialFlow.stage', 'key_account');
        $this->travel(1)->minute();
        $this->assertSame([[self::ID, 60000, true]], $this->shareIntervals('KEY'));
        $this->updateTask(['employeeState' => 'submitted'])->assertConflict();
        $this->updateTask(['employeeState' => 'paused'])->assertOk();
        $this->travel(2)->minutes();
        $this->updateTask(['employeeState' => 'working'])->assertOk();
        $this->travel(2)->minutes();
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['route', 'review', 'revise']);
        $this->command('revise', ['note' => 'Change title'])->assertOk();
        $this->assertStage('production', 'التصميم', 'E-DESIGNER');
        $this->assertSame(0, $this->task()->data['workTiming']['activeStartedAt']);
        $this->assertSame(360000, $this->task()->data['workTiming']['totalMs']);
        $this->assertSame([[self::ID, 60000, false], [self::ID, 120000, false]], $this->shareIntervals('KEY'));
        $this->assertSame([[self::ID, 180000, false]], $this->shareIntervals('DESIGNER'));
        $this->getJson('/api/tasks/'.rawurlencode(self::ID))->assertNotFound();
    }

    public function test_review_only_marketing_receives_work_from_manager_without_starting_a_clock(): void
    {
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->assignWorker('التصميم', 'WALID', 'DESIGNER');
        $this->command('send_manager')->assertOk();
        $this->signIn('WALID');
        $this->updateTask(['employeeState' => 'working'])->assertConflict();
        $this->command('send_requester')->assertOk();
        $key = User::findOrFail('U-KEY');
        $profile = $key->data;
        $profile['moduleOverrides']['marketing']['status'] = false;
        $key->update(['data' => $profile]);
        $this->signIn('KEY');
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.canExecuteMarketingAssignment', false);
        $this->updateTask(['employeeState' => 'working'])->assertForbidden();
        $this->assertStage('key_account', self::MARKETING, 'E-KEY');
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['route', 'review', 'revise']);
        $this->signIn('WALID');
        $this->assertInbox(false);
        $this->assertEmpty($this->task()->data['workTiming']['sessions']);
    }

    public function test_team_share_clocks_are_independent_across_delivery_pause_and_revisions(): void
    {
        $this->assignTeamForTiming();
        $this->command('start_share')->assertForbidden();
        $this->signIn('SECOND');
        $this->command('pause_share')->assertForbidden();
        $this->command('start_share', ['employeeId' => 'E-DESIGNER'])->assertUnprocessable();
        $start = ['version' => $this->task()->version, 'requestId' => 'share-start-2'];
        $this->command('start_share', $start)->assertOk();
        $this->travel(1)->minute();
        $this->command('start_share', $start)->assertOk();
        $this->command('start_share')->assertForbidden();
        $this->assertSame([[self::ID, 60000, true]], $this->shareIntervals('SECOND'));
        $this->assertSame([], $this->shareIntervals('DESIGNER'));
        $this->signIn('DESIGNER');
        $this->command('start_share', ['version' => $start['version']])->assertConflict();
        $this->command('start_share')->assertOk();
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['deliver', 'pause_share']);
        $this->travel(2)->minutes();
        $this->command('pause_share')->assertOk();
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['deliver', 'resume_share'])
            ->assertJsonPath('data.productionTimers.E-DESIGNER.totalMs', 120000);
        $this->assertSame([[self::ID, 180000, true]], $this->shareIntervals('SECOND'));
        $this->travel(1)->minute();
        $this->command('resume_share')->assertOk();
        $this->travel(1)->minute();
        $this->command('deliver')->assertOk();
        $this->assertStage('production', 'التصميم', 'E-SECOND');
        $this->command('resume_share')->assertNotFound();
        $this->assertSame([[self::ID, 120000, false], [self::ID, 60000, false]], $this->shareIntervals('DESIGNER'));
        $this->assertSame([[self::ID, 300000, true]], $this->shareIntervals('SECOND'));
        $this->signIn('SECOND');
        $this->travel(1)->minute();
        $this->command('deliver')->assertOk();
        $this->assertStage('key_account', self::MARKETING, 'E-KEY');
        $this->assertArrayNotHasKey('productionTimers', $this->task()->data['socialFlow']);
        $this->assertSame([[self::ID, 360000, false]], $this->shareIntervals('SECOND'));
        $this->assertSame(540000, $this->task()->data['workTiming']['totalMs']);
        $this->signIn('KEY');
        $this->command('revise', ['note' => 'تعديلات', 'employeeIds' => ['E-SECOND','E-DESIGNER']])->assertOk();
        $this->signIn('SECOND');
        $this->command('start_share')->assertOk();
        $this->travel(1)->minute();
        $this->command('pause_share')->assertOk();
        $this->command('deliver')->assertOk();
        $this->signIn('DESIGNER');
        $this->command('start_share')->assertOk();
        $this->travel(2)->minutes();
        $this->command('request_info', ['note' => 'القياس؟'])->assertOk();
        $this->assertSame(720000, $this->task()->data['workTiming']['totalMs']);
        $this->assertArrayNotHasKey('productionTimers', $this->task()->data['socialFlow']);
        $this->signIn('KEY');
        $this->command('route', ['department' => 'التصميم', 'employeeId' => 'E-SECOND'])->assertOk();
        $this->signIn('SECOND');
        $this->command('start_share')->assertForbidden();
        $this->updateTask(['employeeState' => 'working'])->assertOk();
        $this->travel(1)->minute();
        $this->command('send_requester')->assertOk();
        $this->assertSame(780000, $this->task()->data['workTiming']['totalMs']);
        $this->assertCount(1, Task::where('parent_id', 'PARENT')->get());
    }

    public function test_cancellation_stops_both_shares_and_restore_never_resumes_work_or_charges_archived_time(): void
    {
        $this->assignTeamForTiming();
        Setting::updateOrCreate(['id' => \App\Services\R34\Hierarchy::KEY], [
            'version' => 1, 'value' => ['enabled' => true, 'generalManagerId' => 'E-WALID'],
        ]);
        $this->travelTo(now()->setTime(23, 58));
        $date = now()->toDateString();
        foreach (['DESIGNER', 'SECOND'] as $name) {
            $this->signIn($name);
            $this->command('start_share')->assertOk();
        }
        $this->travel(3)->minutes();
        $this->signIn('WALID');
        $input = ['taskId' => self::ID, 'reason' => 'تغيّر الطلب', '_version' => $this->task()->version, 'requestId' => 'cancel-team-clocks'];
        $this->postJson('/api/r34/cancelled-tasks/cancel', $input)->assertOk();
        $this->postJson('/api/r34/cancelled-tasks/cancel', $input)->assertOk();
        $cancelled = $this->task();
        $this->assertSame(360000, $cancelled->data['workTiming']['totalMs']);
        $this->assertCount(2, array_unique(array_column($cancelled->data['workTiming']['sessions'], 'id')));
        $this->assertSame(['paused', 'paused'], array_column($cancelled->data['socialFlow']['productionTimers'], 'state'));
        $this->travel(1)->hour();
        $this->postJson('/api/r34/cancelled-tasks/restore', ['taskId' => self::ID, 'reason' => 'عودة الطلب',
            '_version' => $cancelled->version, 'requestId' => 'restore-team-clocks'])->assertOk();
        foreach (['DESIGNER', 'SECOND'] as $name) {
            $this->assertSame([[self::ID, 120000, false]], $this->shareIntervals($name, $date));
            $this->assertSame([[self::ID, 60000, false]], $this->shareIntervals($name));
        }
        $this->signIn('SECOND');
        $this->command('resume_share')->assertOk();
        $this->travel(2)->minutes();
        $this->command('deliver')->assertOk();
        $this->assertSame(480000, $this->task()->data['workTiming']['totalMs']);
    }

    public function test_team_clock_is_protected_and_excludes_other_active_work_in_both_directions(): void
    {
        $this->assignTeamForTiming();
        $this->signIn('SECOND');
        $data = ['id' => 'OTHER-TASK', 'title' => 'Other work', 'status' => 'in_progress', 'department' => 'التصميم',
            'assigneeId' => 'E-SECOND', 'assignee' => 'SECOND', 'employeeState' => 'new', 'customerId' => 'CLIENT', 'customer' => 'Client'];
        Task::create(['id' => 'OTHER-TASK', 'department' => 'التصميم', 'customer_id' => 'CLIENT', 'status' => 'in_progress',
            'employee_id' => 'E-SECOND', 'version' => 1, 'data' => $data]);
        $ordinary = fn ($state) => $this->patchJson('/api/tasks/OTHER-TASK', [
            'employeeState' => $state, '_version' => Task::findOrFail('OTHER-TASK')->version,
        ]);
        $this->command('start_share')->assertOk();
        $ordinary('working')->assertUnprocessable();
        $this->command('pause_share')->assertOk();
        $ordinary('working')->assertOk();
        $this->command('resume_share')->assertUnprocessable();
        $this->signIn('DESIGNER');
        $this->command('start_share')->assertOk();
        $this->signIn('WALID');
        $flow = $this->task()->data['socialFlow'];
        $flow['productionTimers']['E-SECOND']['totalMs'] = 99999;
        $this->updateTask(['socialFlow' => $flow])->assertForbidden();
        $this->signIn('SECOND');
        $ordinary('paused')->assertOk();
        $this->command('resume_share')->assertOk();
    }

    public function test_legacy_single_assignment_requires_the_manager_who_held_the_queue(): void
    {
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->signIn('WALID');
        $this->command('assign', ['employeeId' => 'E-DESIGNER'])->assertOk();
        $this->signIn('DESIGNER');
        $this->command('request_info', ['note' => 'أحتاج القياس'])->assertOk();
        $this->signIn('KEY');
        $task = $this->task();
        $data = $task->data;
        unset($data['executionRoster']);
        $task->update(['data' => $data]);
        $event = AuditEvent::where(['resource' => 'tasks', 'record_id' => self::ID,
            'before_data->socialFlow->stage' => 'production_assignment', 'after_data->socialFlow->stage' => 'production'])->sole();
        $event->update(['actor_id' => 'U-OTHER']);
        $this->assertEmpty($this->detail()->assertOk()->json('data.transferEmployees'));
        $event->update(['actor_id' => 'U-WALID']);
        $this->assertSame(['E-DESIGNER'], $this->detail()->assertOk()->json('data.transferEmployees.*.id'));
    }

    public function test_legacy_transfer_choices_use_only_audited_manager_assignments_for_this_task(): void
    {
        $this->account('SECOND', 'التصميم');
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->signIn('WALID');
        $team = ['E-DESIGNER', 'E-SECOND'];
        $this->command('assign', ['employeeIds' => $team])->assertOk();
        foreach (['DESIGNER', 'SECOND'] as $name) {
            $this->signIn($name);
            $this->command('deliver')->assertOk();
        }
        $this->assertDelivered('التصميم', 'WALID');
        $task = $this->task();
        $data = $task->data;
        unset($data['executionRoster']);
        $task->update(['data' => $data]);
        $original = $this->task()->getRawOriginal();
        $event = AuditEvent::where(['resource' => 'tasks', 'record_id' => self::ID,
            'before_data->socialFlow->stage' => 'production_assignment', 'after_data->socialFlow->stage' => 'production'])->sole();
        $direct = ['employeeId' => 'E-DESIGNER', 'department' => 'التصميم'];
        foreach ([['actor_id' => 'U-OTHER'], ['record_id' => 'TASK/DIFFERENT']] as $mismatch) {
            $event->update($mismatch + ['actor_id' => 'U-WALID', 'record_id' => self::ID]);
            $this->assertEmpty($this->detail()->assertOk()->json('data.transferEmployees'));
            $this->command('route', $direct)->assertUnprocessable();
        }
        $event->update(['record_id' => self::ID]);
        $this->assertEqualsCanonicalizing($team, $this->detail()->assertOk()->json('data.transferEmployees.*.id'));
        $this->assertSame($original, $this->task()->getRawOriginal());
        $this->command('route', $direct)->assertOk();
        $this->assertStage('production', 'التصميم', 'E-DESIGNER');
    }

    public function test_marketing_must_send_the_first_request_to_the_department_manager(): void
    {
        $this->account('SALE', 'المبيعات');
        User::whereKey('U-PHOTO')->update(['active' => false]);
        User::whereKey('U-EDITING')->update(['must_change' => true]);
        $this->createTask(['executionRoster' => ['التصميم' => ['E-DESIGNER']]])->assertCreated();
        $this->signIn('KEY');
        $options = $this->detail()->assertOk();
        $this->assertEmpty($options->json('data.transferEmployees'));
        $this->assertEmpty($this->task()->data['executionRoster'] ?? []);
        $directory = array_column($options->json('data.departments'), null, 'name');
        foreach (['التصوير', 'المونتاج', 'المبيعات'] as $department) {
            $this->assertNull($directory[$department]['manager']);
            $this->assertSame([], $directory[$department]['employees']);
        }
        $before = $this->task()->getRawOriginal();
        foreach (['unknown', 'المبيعات', 'التصوير', 'المونتاج', self::PUBLISHING, self::MARKETING] as $department) {
            $this->command('route', ['department' => $department])->assertUnprocessable();
        }
        foreach (['E-WALID', 'E-DESIGNER'] as $id) {
            $this->command('route', ['department' => 'التصميم', 'employeeId' => $id])->assertUnprocessable();
            $this->command('route', ['department' => 'التصميم', 'employeeIds' => [$id]])->assertUnprocessable();
        }
        $this->assertSame($before, $this->task()->getRawOriginal());
        $this->assertStage('key_account', self::MARKETING, 'E-KEY');
    }

    public function test_each_department_manager_receives_then_assigns_execution_that_returns_to_the_requester(): void
    {
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $original = $this->task()->data;
        $managers = Setting::findOrFail('department-managers');
        $managers->update(['value' => [self::MARKETING => 'E-MARKETING', self::PUBLISHING => 'E-MARKETING']]);
        foreach (array_diff(\App\Support\BusinessRules::departments(), [self::MARKETING, self::PUBLISHING]) as $index => $department) {
            $worker = 'DIRECT'.$index;
            $manager = 'DIRECTLEAD'.$index;
            $this->account($worker, $department);
            $this->account($manager, $department, true);
            $managers->refresh()->update(['value' => [$department => 'E-'.$manager] + $managers->value]);
            $this->command('route', ['department' => $department])->assertOk();
            $this->assertStage('production_assignment', $department, 'E-'.$manager);
            $this->signIn($worker);
            $this->assertInbox(false);
            $this->command('assign', ['employeeIds' => ['E-'.$worker]])->assertNotFound();
            $this->signIn($manager);
            $this->assertInbox(true);
            $this->detail()->assertOk()->assertJsonPath('data.actions', self::MANAGER_ACTIONS)
                ->assertJsonPath('data.canAssignTeam', true);
            $this->command('assign', ['employeeIds' => ['E-'.$worker]])->assertOk();
            $this->assertStage('production', $department, 'E-'.$worker);
            $this->signIn($worker);
            $this->assertInbox(true);
            $this->detail()->assertOk()->assertJsonPath('data.actions', ['send_requester', 'send_manager', 'request_info'])
                ->assertJsonPath('data.directProduction', true)->assertJsonPath('data.requesterName', 'KEY');
            $this->command('review')->assertForbidden();
            $this->command('send_manager')->assertOk();
            $this->assertStage('production_review', $department, 'E-'.$manager);
            $this->assertInbox(false);
            $this->signIn($manager);
            $this->assertInbox(true, 'مطلوب إبداء رأيك: Reel 1');
            $this->detail()->assertOk()->assertJsonPath('data.actions', ['send_requester', 'assign']);
            $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertForbidden();
            $this->command('send_requester')->assertOk();
            $this->assertInbox(false);
            $this->assertDelivered($department, $manager);
            $this->assertInbox(true, 'تم التسليم للتسويق: Reel 1');
            $this->assertSame($original['workChat'], $this->task()->data['workChat']);
            $this->assertSame('CLIENT', $this->task()->customer_id);
            $this->assertSame(1, Task::where('parent_id', 'PARENT')->count());
        }
    }

    public function test_manager_selected_team_delivers_the_same_task_after_everyone_finishes_with_retries_and_publication_guarded(): void
    {
        $this->account('SECOND', 'التصميم');
        $this->account('THIRD', 'التصميم');
        $this->account('OUTSIDER', 'التصميم');
        $this->createTask(['socialKeyAccountIds' => ['E-KEY', 'E-OTHER']])->assertCreated();
        // The sender can be a selected Marketing colleague other than the first listed recipient.
        $this->signIn('OTHER');
        $ids = ['E-DESIGNER', 'E-SECOND', 'E-THIRD'];
        $route = ['department' => 'التصميم', 'requestId' => 'manager-route', 'version' => $this->task()->version];
        $this->command('route', $route)->assertOk();
        $this->command('route', $route)->assertOk();
        $this->assertSame($route['version'] + 1, $this->task()->version);
        $this->assertSame('E-OTHER', $this->task()->data['socialFlow']['keyAccountId']);
        $this->assertStage('production_assignment', 'التصميم', 'E-WALID');
        $this->command('assign', ['employeeIds' => $ids])->assertNotFound();
        $this->signIn('PHOTO');
        $this->command('assign', ['employeeIds' => $ids])->assertNotFound();
        $this->signIn('WALID');
        $this->assertInbox(true);
        $assignment = ['employeeIds' => $ids, 'requestId' => 'manager-team-assign', 'version' => $this->task()->version];
        $this->command('assign', $assignment)->assertOk();
        $this->command('assign', $assignment)->assertOk();
        $this->assertSame($assignment['version'] + 1, $this->task()->version);
        $this->assertSame('U-WALID', $this->task()->data['socialFlow']['assignedBy']);
        $this->assertSame($ids, $this->task()->data['socialFlow']['pendingProductionIds']);
        foreach (['DESIGNER', 'SECOND', 'THIRD'] as $name) {
            $this->signIn($name);
            $this->assertInbox(true);
            $this->detail()->assertOk()->assertJsonPath('data.actions', ['deliver', 'start_share']);
            $this->command('send_requester')->assertForbidden();
            $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertForbidden();
        }
        $this->signIn('OUTSIDER');
        $this->assertInbox(false);
        $this->command('deliver')->assertNotFound();
        $this->signIn('SECOND');
        $this->getJson('/api/r34/chat?taskId='.rawurlencode(self::ID))->assertOk()->assertJsonPath('data.canPost', true);
        $this->postJson('/api/r34/chat/send', ['taskId' => self::ID, 'text' => 'Team artwork', 'requestId' => (string) Str::uuid()])->assertOk();
        $delivery = ['requestId' => 'direct-delivery', 'version' => $this->task()->version, 'note' => 'My part is done'];
        $this->command('deliver', $delivery)->assertOk();
        $this->command('deliver', $delivery)->assertOk();
        $this->assertSame($delivery['version'] + 1, $this->task()->version);
        $this->assertInbox(false);
        $this->command('deliver')->assertNotFound();
        $this->assertSame(['E-DESIGNER', 'E-THIRD'], $this->task()->data['socialFlow']['pendingProductionIds']);
        $this->signIn('OTHER');
        $this->assertInbox(false);
        $this->signIn('DESIGNER');
        $this->command('deliver', ['version' => $delivery['version']])->assertConflict();
        $this->command('deliver')->assertOk();
        $this->assertStage('production', 'التصميم', 'E-THIRD');
        $this->signIn('THIRD');
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['deliver', 'send_manager', 'request_info', 'start_share']);
        $this->command('deliver')->assertOk();
        $this->assertInbox(false);
        $this->assertStage('key_account', self::MARKETING, 'E-OTHER');
        $this->assertSame(1, Task::where('parent_id', 'PARENT')->count());
        $this->assertArrayNotHasKey('pendingProductionIds', $this->task()->data['socialFlow']);
        $this->assertContains('Team artwork', array_column($this->task()->data['workChat'], 'text'));
        $this->signIn('KEY');
        $this->assertInbox(false);
        $this->signIn('OTHER');
        $this->assertInbox(true);
        $this->command('accept')->assertForbidden();
        $this->assertDelivered('التصميم', 'WALID', 'OTHER');
        $this->command('route', ['department' => self::PUBLISHING, 'employeeIds' => ['E-FIRAS']])->assertUnprocessable();
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertForbidden();
        $this->command('review')->assertOk();
        $this->signIn('MARKETING');
        $this->command('approve', ['employeeId' => 'E-DESIGNER'])->assertUnprocessable();
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $this->assertStage('publishing', self::PUBLISHING, 'E-FIRAS');
    }

    public function test_direct_delivery_is_idempotent_and_allows_immediate_or_timed_revisions_without_acceptance(): void
    {
        $this->travelTo(now()->setTime(10, 0));
        $this->signIn('MARKETING');
        $this->account('SECOND', 'التصميم');
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->signIn('WALID');
        $this->command('assign', ['employeeIds' => ['E-DESIGNER']])->assertOk();
        foreach (['immediate', 'timed'] as $when) {
            $this->signIn('DESIGNER');
            $request = ['version' => $this->task()->version, 'requestId' => 'direct-'.$when];
            $this->command('send_requester', $request)->assertOk();
            $this->command('send_requester', $request)->assertOk();
            $this->assertSame($request['version'] + 1, $this->task()->version);
            $this->assertInbox(false);
            $this->assertStage('key_account', self::MARKETING, 'E-KEY');
            $this->assertSame('E-DESIGNER', $this->task()->data['socialFlow']['deliveredProduction']['producerId']);
            $this->signIn('KEY');
            $this->assertInbox(true, 'تم التسليم للتسويق: Reel 1');
            $this->detail()->assertOk()->assertJsonPath('data.directProduction', true)
                ->assertJsonPath('data.actions', ['route', 'review', 'revise'])->assertJsonMissingPath('data.revisionEmployees');
            $this->command('accept')->assertForbidden();
            $this->command('finalize')->assertForbidden();
            $this->command('assign', ['employeeIds' => ['E-SECOND']])->assertForbidden();
            $this->command('send_requester')->assertForbidden();
            $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertForbidden();
            if ($when === 'timed') {
                $this->updateTask(['employeeState' => 'working'])->assertOk();
                $this->travel(30)->seconds();
            }
            $note = 'Revision requested '.$when;
            $this->command('revise', ['employeeIds' => ['E-SECOND'], 'note' => $note])->assertUnprocessable();
            $this->command('revise', ['note' => ' '])->assertUnprocessable();
            $this->command('revise', ['note' => $note])->assertOk();
            if ($when === 'timed') {
                $this->assertSame(0, $this->task()->data['workTiming']['activeStartedAt']);
                $this->assertSame([[self::ID, 30000, false]], $this->shareIntervals('KEY'));
            }
            $this->assertStage('production', 'التصميم', 'E-DESIGNER');
            $this->assertSame($note, $this->task()->data['socialFlow']['revisionNote']);
            $this->assertSame(['E-DESIGNER'], $this->task()->data['socialFlow']['productionIds']);
        }
        $this->signIn('DESIGNER');
        $this->completeProduction('التصميم', 'WALID');
        $this->assertInbox(true, 'تم التسليم للتسويق: Reel 1');
        $this->command('review')->assertOk();
        $this->assertStage('approval', self::MARKETING, 'E-MARKETING');
        $this->signIn('MARKETING');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $this->signIn('FIRAS');
        $this->command('publish', ['spentAmount' => '0.00', 'currency' => 'USD'])->assertOk();
        $this->signIn('KEY');
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['complete'])->assertJsonMissingPath('data.deliveredProduction');
        $this->command('revise', ['note' => 'Already published'])->assertForbidden();
        $this->command('complete')->assertOk();
    }

    public function test_team_revisions_reopen_only_selected_contributions_and_preserve_the_full_roster_for_later_rounds(): void
    {
        foreach (['SECOND', 'THIRD', 'OUTSIDER'] as $name) $this->account($name, 'التصميم');
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->signIn('WALID');
        $team = ['E-DESIGNER', 'E-SECOND', 'E-THIRD'];
        $this->command('assign', ['employeeIds' => $team])->assertOk();
        foreach (['DESIGNER', 'SECOND', 'THIRD'] as $name) {
            $this->signIn($name);
            $this->command('deliver')->assertOk();
        }
        $this->assertStage('key_account', self::MARKETING, 'E-KEY');
        $this->signIn('KEY');
        $this->assertInbox(true);
        $this->assertEqualsCanonicalizing([
            ['id' => 'E-DESIGNER', 'name' => 'DESIGNER'], ['id' => 'E-SECOND', 'name' => 'SECOND'],
            ['id' => 'E-THIRD', 'name' => 'THIRD'],
        ], $this->detail()->assertOk()->json('data.revisionEmployees'));
        User::whereKey('U-THIRD')->update(['active' => false]);
        $this->assertEqualsCanonicalizing(['E-DESIGNER', 'E-SECOND'], $this->detail()->assertOk()->json('data.revisionEmployees.*.id'));
        $before = $this->task()->getRawOriginal();
        $note = 'Revise the logo and the text';
        $this->command('revise', ['note' => $note])->assertUnprocessable();
        $this->command('revise', ['employeeIds' => ['E-SECOND']])->assertUnprocessable();
        foreach ([[], ['E-OUTSIDER'], ['E-WALID'], ['E-EDITOR'], ['E-SECOND', 'E-SECOND'], ['E-SECOND', 'E-THIRD']] as $ids) {
            $this->command('revise', ['note' => $note, 'employeeIds' => $ids])->assertUnprocessable();
        }
        $this->assertSame($before, $this->task()->getRawOriginal());
        User::whereKey('U-THIRD')->update(['active' => true]);
        $revision = ['note' => $note, 'employeeIds' => ['E-DESIGNER', 'E-SECOND'],
            'version' => $this->task()->version, 'requestId' => 'requester-team-revision'];
        $this->command('revise', $revision)->assertOk();
        $this->command('revise', $revision)->assertOk();
        $this->assertSame($revision['version'] + 1, $this->task()->version);
        $this->assertSame($team, $this->task()->data['socialFlow']['productionIds']);
        $this->assertSame($revision['employeeIds'], $this->task()->data['socialFlow']['pendingProductionIds']);
        $this->signIn('THIRD');
        $this->assertInbox(false);
        $this->command('deliver')->assertNotFound();
        $this->signIn('DESIGNER');
        $this->assertInbox(true, 'مطلوب تعديل: Reel 1');
        $this->detail()->assertOk()->assertJsonPath('data.revisionNote', $note);
        $this->command('send_requester')->assertForbidden();
        $this->command('deliver')->assertOk();
        $this->assertInbox(false);
        $this->assertStage('production', 'التصميم', 'E-SECOND');
        $this->signIn('SECOND');
        $this->assertInbox(true, 'مطلوب تعديل: Reel 1');
        $this->detail()->assertOk()->assertJsonPath('data.revisionNote', $note);
        $this->command('deliver')->assertOk();
        $this->assertStage('key_account', self::MARKETING, 'E-KEY');
        $this->signIn('KEY');
        $this->assertEqualsCanonicalizing($team, $this->detail()->assertOk()->json('data.revisionEmployees.*.id'));
        $this->command('revise', ['note' => 'Adjust crop'])->assertUnprocessable();
        $this->command('revise', ['note' => 'Adjust crop', 'employeeIds' => ['E-OUTSIDER']])->assertUnprocessable();
        $this->command('revise', ['note' => 'Adjust crop', 'employeeIds' => ['E-THIRD']])->assertOk();
        $this->assertStage('production', 'التصميم', 'E-THIRD');
        $this->assertSame($team, $this->task()->data['socialFlow']['productionIds']);
        $this->assertArrayNotHasKey('pendingProductionIds', $this->task()->data['socialFlow']);
        foreach (['SECOND', 'DESIGNER'] as $name) {
            $this->signIn($name);
            $this->assertInbox(false);
        }
        $this->signIn('THIRD');
        $this->assertInbox(true);
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['send_requester', 'send_manager', 'request_info'])
            ->assertJsonPath('data.revisionNote', 'Adjust crop');
        $this->command('send_requester')->assertOk();
        $this->signIn('KEY');
        $this->assertEqualsCanonicalizing($team, $this->detail()->assertOk()->json('data.revisionEmployees.*.id'));
        $this->assertDelivered('التصميم', 'WALID');
        $this->assertSame(1, Task::where('parent_id', 'PARENT')->count());
        $this->command('review')->assertOk();
    }

    public function test_only_the_actual_requester_can_reopen_an_official_delivery_until_the_next_handoff(): void
    {
        $this->account('SECOND', 'التصميم');
        $this->createTask(['socialKeyAccountIds' => ['E-KEY', 'E-OTHER']])->assertCreated();
        $this->signIn('OTHER');
        $this->command('revise', ['note' => 'Not yet delivered'])->assertForbidden();
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->assignWorker('التصميم', 'WALID', 'DESIGNER'); // Older clients send employeeId.
        $this->completeProduction('التصميم', 'WALID', 'OTHER');
        $delivered = $this->task();
        $flow = $delivered->data['socialFlow'];
        $this->assertSame('E-OTHER', $flow['keyAccountId']);
        $this->assertSame('E-DESIGNER', $flow['deliveredProduction']['producerId']);
        $this->signIn('KEY');
        $this->command('revise', ['note' => 'Not my delivery'])->assertNotFound();
        $this->signIn('MARKETING');
        $this->assertNotContains('revise', $this->detail()->assertOk()->json('data.actions'));
        $this->command('revise', ['note' => 'Manager override'])->assertForbidden();
        $flow['deliveredProduction']['producerId'] = 'E-SECOND';
        $this->updateTask(['socialFlow' => $flow])->assertForbidden();
        $this->signIn('OTHER');
        $this->command('revise', ['note' => ' '])->assertUnprocessable();
        $this->command('revise', ['note' => 'Wrong worker', 'employeeIds' => ['E-SECOND']])->assertUnprocessable();
        $this->assertSame($delivered->getRawOriginal(), $this->task()->getRawOriginal());
        foreach (['Adjust the colours', 'Move the logo'] as $note) {
            $options = $this->detail()->assertOk()->assertJsonPath('data.productionDepartment', 'التصميم')
                ->assertJsonPath('data.producerName', 'DESIGNER')->assertJsonMissingPath('data.revisionEmployees');
            $this->assertEqualsCanonicalizing(['route', 'review', 'revise'], $options->json('data.actions'));
            $request = ['note' => $note, 'requestId' => (string) Str::uuid(), 'version' => $this->task()->version];
            $this->command('revise', $request)->assertOk();
            $this->command('revise', $request)->assertOk();
            $this->assertSame($request['version'] + 1, $this->task()->version);
            $this->assertStage('production', 'التصميم', 'E-DESIGNER');
            $this->assertInbox(false);
            $this->signIn('DESIGNER');
            $this->assertInbox(true, 'مطلوب تعديل: Reel 1');
            $this->detail()->assertOk()->assertJsonPath('data.revisionNote', $note)
                ->assertJsonPath('data.requesterName', 'OTHER');
            $this->command('send_requester')->assertOk();
            $this->signIn('OTHER');
            $this->command('accept')->assertForbidden();
            $this->assertDelivered('التصميم', 'WALID', 'OTHER');
        }
        $this->assertSame(1, Task::where('parent_id', 'PARENT')->count());
        $this->assertSame($delivered->data['workChat'], $this->task()->data['workChat']);
        $this->assertSame($delivered->data['history'], array_slice($this->task()->data['history'], 0, count($delivered->data['history'])));
        $this->command('revise', ['note' => 'Stale copy', 'version' => $delivered->version])->assertConflict();
        $this->command('route', ['department' => 'المونتاج'])->assertOk();
        $this->assertArrayNotHasKey('deliveredProduction', $this->task()->data['socialFlow']);
        $this->signIn('EDITING');
        $this->command('return_for_info', ['note' => 'Missing source file'])->assertOk();
        $this->signIn('OTHER');
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['route', 'review']);
        $this->command('revise', ['note' => 'Old delivery'])->assertForbidden();
    }

    public function test_existing_requester_review_is_delivered_on_read_and_can_reopen_the_original_contribution(): void
    {
        $this->createTask()->assertCreated();
        $row = $this->task();
        $flow = ['stage' => 'requester_review', 'productionDepartment' => 'التصميم',
            'producerId' => 'E-DESIGNER', 'handoffNote' => 'Final artwork', 'needsExecution' => true]
            + $row->data['socialFlow'];
        $row->update(['data' => ['socialFlow' => $flow] + $row->data]);
        $before = $this->task()->getRawOriginal();
        $this->signIn('KEY');
        $this->detail()->assertOk()->assertJsonPath('data.stage', 'key_account')
            ->assertJsonPath('data.actions', ['route', 'review', 'revise'])
            ->assertJsonPath('data.handoffNote', 'Final artwork')
            ->assertJsonPath('data.deliveredProduction.producerId', 'E-DESIGNER')
            ->assertJsonMissingPath('data.needsExecution');
        $this->command('accept')->assertForbidden();
        $this->assertSame($before, $this->task()->getRawOriginal());
        $this->command('revise', ['note' => 'Update the background'])->assertOk();
        $this->assertStage('production', 'التصميم', 'E-DESIGNER');
    }

    public function test_delivery_from_before_roster_retention_requires_a_matching_final_approval_audit(): void
    {
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->assignWorker('التصميم', 'WALID', 'DESIGNER');
        // Reconstruct a delivery that already reached the previous manager queue.
        $row = $this->task();
        $row->update(['department' => 'التصميم', 'employee_id' => 'E-WALID', 'data' => [
            'department' => 'التصميم', 'assigneeId' => 'E-WALID', 'assignee' => 'WALID',
            'socialFlow' => ['stage' => 'production_approval'] + $row->data['socialFlow'],
        ] + $row->data]);
        $this->signIn('WALID');
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['finalize', 'revise']);
        $this->command('finalize')->assertOk();
        $this->assertStage('key_account', self::MARKETING, 'E-KEY');
        $this->signIn('KEY');

        // Reproduce a real pre-upgrade delivery, when finalize did not persist deliveredProduction.
        $task = $this->task();
        $event = AuditEvent::where(['resource' => 'tasks', 'record_id' => self::ID, 'action' => 'update',
            'actor_id' => 'U-WALID', 'before_data->socialFlow->stage' => 'production_approval'])->sole();
        $data = $task->data;
        $after = $event->after_data;
        $this->assertSame($task->version, $after['_version']);
        $this->assertSame('key_account', $after['socialFlow']['stage']);
        unset($data['socialFlow']['deliveredProduction'], $after['socialFlow']['deliveredProduction']);
        $task->update(['data' => $data]);
        $original = $this->task()->getRawOriginal();
        foreach ([['assigneeId' => 'E-OTHER'], ['department' => 'التصوير']] as $mismatch) {
            $event->update(['after_data' => $mismatch + $after]);
            $this->assertNotContains('revise', $this->detail()->assertOk()->json('data.actions'));
            $this->command('revise', ['note' => 'Unverified delivery'])->assertForbidden();
        }
        $event->update(['after_data' => $after]);
        $this->assertContains('revise', $this->detail()->assertOk()->assertJsonPath('data.producerName', 'DESIGNER')
            ->assertJsonPath('data.productionDepartment', 'التصميم')->json('data.actions'));
        $this->assertSame($original, $this->task()->getRawOriginal());
        $this->command('revise', ['note' => 'Late revision after upgrade'])->assertOk();
        $this->assertStage('production', 'التصميم', 'E-DESIGNER');
        $this->signIn('DESIGNER');
        $this->completeProduction('التصميم', 'WALID');
        $this->assertSame('E-DESIGNER', $this->task()->data['socialFlow']['deliveredProduction']['producerId']);
    }

    public function test_delivered_team_revision_rechecks_availability_and_uses_current_manager_only_when_all_are_unavailable(): void
    {
        $this->account('SECOND', 'التصميم');
        $this->account('NEW', 'التصميم');
        $this->account('NEWLEAD', 'التصميم', true);
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->signIn('WALID');
        $team = ['E-DESIGNER', 'E-SECOND'];
        $this->command('assign', ['employeeIds' => $team])->assertOk();
        foreach (['DESIGNER', 'SECOND'] as $name) {
            $this->signIn($name);
            $this->command('deliver')->assertOk();
        }
        $this->assertDelivered('التصميم', 'WALID');
        $delivered = $this->task()->data['socialFlow']['deliveredProduction'];
        $this->assertSame($team, $delivered['productionIds']);
        $this->assertTrue($delivered['directProduction']);
        $this->assertSame('U-WALID', $delivered['assignedBy']);
        $this->command('revise', ['note' => 'Both need edits', 'employeeIds' => $team])->assertOk();
        $this->assertSame($team, $this->task()->data['socialFlow']['pendingProductionIds']);
        foreach (['SECOND', 'DESIGNER'] as $name) {
            $this->signIn($name);
            $this->assertInbox(true);
            $this->command('deliver')->assertOk();
        }
        $this->assertDelivered('التصميم', 'WALID');
        $this->assertEqualsCanonicalizing($team, $this->detail()->assertOk()->json('data.revisionEmployees.*.id'));
        User::whereKey('U-SECOND')->update(['active' => false]);
        $this->detail()->assertOk()->assertJsonPath('data.revisionEmployees', [['id' => 'E-DESIGNER', 'name' => 'DESIGNER']]);
        $before = $this->task()->getRawOriginal();
        $note = 'Correct the image dimensions';
        $this->command('revise', ['note' => $note])->assertUnprocessable();
        foreach ([['E-SECOND'], ['E-NEW'], ['E-EDITOR'], ['E-DESIGNER', 'E-SECOND']] as $ids) {
            $this->command('revise', ['note' => $note, 'employeeIds' => $ids])->assertUnprocessable();
        }
        $moved = Employee::findOrFail('E-DESIGNER');
        $moved->update(['department' => 'المونتاج', 'data' => ['department' => 'المونتاج'] + $moved->data]);
        $this->detail()->assertOk()->assertJsonPath('data.reassignRevision', true);
        $this->command('revise', ['note' => $note, 'employeeIds' => ['E-DESIGNER']])->assertUnprocessable();
        $this->command('revise')->assertUnprocessable();
        $setting = Setting::findOrFail('department-managers');
        $setting->update(['value' => ['التصميم' => 'E-NEWLEAD'] + $setting->value]);
        User::whereKey('U-NEWLEAD')->update(['active' => false]);
        $this->command('revise', ['note' => $note])->assertConflict();
        $this->assertSame($before, $this->task()->getRawOriginal());
        User::whereKey('U-NEWLEAD')->update(['active' => true]);
        $this->command('revise', ['note' => $note])->assertOk();
        $this->assertStage('production_assignment', 'التصميم', 'E-NEWLEAD');
        $this->signIn('WALID');
        $this->command('assign', ['employeeIds' => ['E-NEW']])->assertForbidden();
        $this->signIn('NEWLEAD');
        $this->assertInbox(true);
        $this->detail()->assertOk()->assertJsonPath('data.revisionNote', $note)->assertJsonPath('data.requesterName', 'KEY');
        $this->command('assign', ['employeeIds' => ['E-NEW'], 'note' => 'Use the latest file'])->assertOk();
        $this->signIn('NEW');
        $this->detail()->assertOk()->assertJsonPath('data.revisionNote', $note)->assertJsonPath('data.handoffNote', 'Use the latest file');
        $this->completeProduction('التصميم', 'NEWLEAD');
        $this->detail()->assertOk()->assertJsonPath('data.producerName', 'NEW')->assertJsonMissingPath('data.revisionEmployees');
        $this->signIn('MARKETING');
        $this->command('distribute', ['employeeIds' => ['E-OTHER']])->assertOk();
        $this->signIn('OTHER');
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['route', 'review']);
        $this->command('revise', ['note' => $note])->assertForbidden();
    }

    public function test_only_the_last_contributor_can_return_to_the_current_department_manager_who_can_choose_another_employee(): void
    {
        $this->account('SECOND', 'التصميم');
        $this->account('NEWLEAD', 'التصميم', true);
        $this->createTask()->assertCreated();
        $original = $this->task()->data;
        $this->signIn('KEY');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->signIn('WALID');
        $this->command('assign', ['employeeIds' => ['E-DESIGNER', 'E-SECOND']])->assertOk();
        $this->signIn('DESIGNER');
        $before = $this->task()->getRawOriginal();
        $this->command('send_manager')->assertForbidden();
        $this->assertSame($before, $this->task()->getRawOriginal());
        $this->command('deliver')->assertOk();
        $this->command('send_manager')->assertNotFound();
        $this->signIn('SECOND');
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['deliver', 'send_manager', 'request_info', 'start_share']);

        // Resolve the current HR manager at submission, not the manager who assigned the task.
        $setting = Setting::findOrFail('department-managers');
        $setting->update(['value' => ['التصميم' => 'E-NEWLEAD'] + $setting->value]);
        User::whereKey('U-NEWLEAD')->update(['active' => false]);
        $before = $this->task()->getRawOriginal();
        $this->command('send_manager')->assertConflict();
        $this->assertSame($before, $this->task()->getRawOriginal());
        $this->assertInbox(true);
        User::whereKey('U-NEWLEAD')->update(['active' => true]);
        $accounts = User::orderBy('id')->get()->map->getRawOriginal()->all();
        $handoff = ['version' => $this->task()->version, 'requestId' => 'return-to-current-manager', 'note' => 'Ready for review'];
        $this->command('send_manager', $handoff)->assertOk();
        $this->command('send_manager', $handoff)->assertOk();
        $this->assertSame($handoff['version'] + 1, $this->task()->version);
        $this->assertStage('production_review', 'التصميم', 'E-NEWLEAD');
        $this->assertInbox(false);
        $this->assertArrayNotHasKey('pendingProductionIds', $this->task()->data['socialFlow']);
        $this->signIn('WALID');
        $this->command('send_requester')->assertForbidden();
        $this->signIn('NEWLEAD');
        $this->assertInbox(true);
        $this->detail()->assertOk()->assertJsonPath('data.producerName', 'SECOND')->assertJsonPath('data.handoffNote', 'Ready for review');
        $this->command('revise', ['note' => 'Change the colours'])->assertForbidden();
        $this->command('assign', ['employeeId' => 'E-DESIGNER', 'note' => 'Change the colours'])->assertOk();
        $this->assertStage('production', 'التصميم', 'E-DESIGNER');
        $this->assertSame(['E-DESIGNER'], $this->task()->data['socialFlow']['productionIds']);
        $this->signIn('SECOND');
        $this->assertInbox(false);
        $this->signIn('DESIGNER');
        $this->assertInbox(true);
        $this->command('send_manager')->assertOk();
        $this->signIn('NEWLEAD');
        $this->command('finalize')->assertForbidden();
        $this->completeProduction('التصميم', 'NEWLEAD');
        $this->assertInbox(true, 'تم التسليم للتسويق: Reel 1');
        $this->assertSame($original['workChat'], $this->task()->data['workChat']);
        $this->assertSame('CLIENT', $this->task()->customer_id);
        $this->assertSame(1, Task::where('parent_id', 'PARENT')->count());
        $this->assertSame($accounts, User::orderBy('id')->get()->map->getRawOriginal()->all());
    }

    public function test_review_reassignment_selects_a_new_team_and_preserves_the_original_requester_and_task_content(): void
    {
        Storage::fake('local');
        $this->account('SECOND', 'التصميم');
        $this->account('THIRD', 'التصميم');
        $this->account('INACTIVE', 'التصميم');
        User::whereKey('U-INACTIVE')->update(['active' => false]);
        $this->createTask(['socialKeyAccountIds' => ['E-KEY', 'E-OTHER']])->assertCreated();
        $this->signIn('OTHER');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->signIn('WALID');
        $this->command('assign', ['employeeIds' => ['E-DESIGNER']])->assertOk();
        $this->signIn('DESIGNER');
        $key = $this->post('/api/files', ['file' => UploadedFile::fake()->createWithContent('layout.txt', 'Approved artwork'),
            'kind' => 'task-chat'], ['Accept' => 'application/json'])->assertCreated()->json('data.key');
        $this->postJson('/api/r34/chat/send', ['taskId' => self::ID, 'text' => 'Artwork before reassignment',
            'files' => [$key], 'requestId' => 'reassignment-file'])->assertOk();
        $original = $this->task()->data;
        $this->command('send_manager')->assertOk();
        $this->command('assign', ['employeeIds' => ['E-SECOND']])->assertNotFound();
        $this->signIn('WALID');
        $data = $this->detail()->assertOk()->assertJsonPath('data.actions', ['send_requester', 'assign'])
            ->assertJsonPath('data.canAssignTeam', true)->json('data');
        $this->assertEqualsCanonicalizing(['E-DESIGNER', 'E-SECOND', 'E-THIRD'], array_column($data['employees'], 'id'));
        $before = $this->task()->getRawOriginal();
        foreach ([[], ['E-SECOND', 'E-SECOND'], ['E-PHOTOGRAPHER'], ['E-INACTIVE'], ['E-WALID'], ['E-SECOND', 'E-INACTIVE']] as $ids) {
            $this->command('assign', ['employeeIds' => $ids])->assertUnprocessable();
            $this->assertSame($before, $this->task()->getRawOriginal());
        }
        $this->command('assign')->assertUnprocessable();
        $this->assertSame($before, $this->task()->getRawOriginal());
        $assignment = ['employeeIds' => ['E-SECOND', 'E-THIRD'], 'note' => 'Split the remaining design work',
            'version' => $this->task()->version, 'requestId' => 'manager-review-reassign'];
        $this->command('assign', $assignment)->assertOk();
        $this->command('assign', $assignment)->assertOk();
        $this->assertSame($assignment['version'] + 1, $this->task()->version);
        $this->assertStage('production', 'التصميم', 'E-SECOND');
        $this->assertSame(['E-SECOND', 'E-THIRD'], $this->task()->data['socialFlow']['pendingProductionIds']);
        $this->assertArrayNotHasKey('producerId', $this->task()->data['socialFlow']);
        $this->command('assign', ['employeeIds' => ['E-DESIGNER']])->assertForbidden();
        $this->signIn('DESIGNER');
        $this->assertInbox(false);
        $this->command('send_manager')->assertNotFound();
        foreach (['SECOND', 'THIRD'] as $name) {
            $this->signIn($name);
            $this->assertInbox(true);
            $this->detail()->assertOk()->assertJsonPath('data.handoffNote', $assignment['note']);
            $this->getJson('/api/files/'.$key)->assertOk()->assertJsonPath('data.name', 'layout.txt');
        }
        $this->signIn('SECOND');
        $this->command('deliver')->assertOk();
        $this->signIn('THIRD');
        $this->command('deliver')->assertOk();
        $this->assertDelivered('التصميم', 'WALID', 'OTHER');
        $this->assertInbox(true, 'تم التسليم للتسويق: Reel 1');
        $this->assertSame($original['workChat'], $this->task()->data['workChat']);
        $this->assertSame($original['attachments'], $this->task()->data['attachments']);
        $this->assertSame('CLIENT', $this->task()->customer_id);
        $this->assertSame(1, Task::where('parent_id', 'PARENT')->count());
    }

    public function test_manager_revalidates_team_members_without_changing_accounts_and_sender_sees_no_employee_roster(): void
    {
        foreach (['INACTIVE', 'PASSWORD', 'ARCHIVED', 'DENIED', 'UNLINKED', 'MOVED'] as $name) $this->account($name, 'التصميم');
        User::whereKey('U-INACTIVE')->update(['active' => false]);
        User::whereKey('U-PASSWORD')->update(['must_change' => true]);
        User::whereKey('U-UNLINKED')->update(['employee_id' => null]);
        $person = Employee::findOrFail('E-ARCHIVED');
        $person->update(['data' => ['archivedAt' => now()->toIso8601String()] + $person->data]);
        $denied = User::findOrFail('U-DENIED');
        $denied->update(['data' => array_replace_recursive($denied->data,
            ['moduleOverrides' => [User::departmentApp('التصميم') => ['details' => false]]])]);
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $directory = array_column($this->detail()->assertOk()->json('data.departments'), null, 'name');
        $this->assertSame([], $directory['التصميم']['employees']);
        $this->assertNull($directory['المبيعات']['manager']);
        $this->assertArrayNotHasKey(self::MARKETING, $directory);
        $this->assertArrayNotHasKey(self::PUBLISHING, $directory);
        foreach (['unknown', self::MARKETING, self::PUBLISHING] as $department) {
            $this->command('route', ['department' => $department])->assertUnprocessable();
        }
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->signIn('WALID');
        $people = $this->detail()->assertOk()->json('data.employees');
        $this->assertEqualsCanonicalizing(['E-DESIGNER', 'E-MOVED'], array_column($people, 'id'));
        foreach ($people as $person) $this->assertSame(['id', 'name'], array_keys($person));
        // Eligibility is rechecked at submission, not trusted from the dialog's earlier response.
        $moved = Employee::findOrFail('E-MOVED');
        $moved->update(['department' => 'المونتاج', 'data' => ['department' => 'المونتاج'] + $moved->data]);
        $before = $this->task()->getRawOriginal();
        $accounts = User::all()->map->getRawOriginal()->all();
        foreach ([[], ['missing'], ['E-DESIGNER', 'E-DESIGNER'], ['E-DESIGNER', 'E-EDITOR'],
            ['E-INACTIVE'], ['E-PASSWORD'], ['E-ARCHIVED'], ['E-DENIED'], ['E-UNLINKED'], ['E-MOVED']] as $ids) {
            $this->command('assign', ['employeeIds' => $ids])->assertUnprocessable();
            $this->assertSame($before, $this->task()->getRawOriginal());
        }
        $this->command('assign')->assertUnprocessable();
        $this->command('assign', ['employeeIds' => ['E-DESIGNER'], 'employeeId' => 'E-DESIGNER'])->assertUnprocessable();
        $this->assertSame($accounts, User::all()->map->getRawOriginal()->all());
    }

    public function test_transfer_resolves_the_current_manager_and_only_that_manager_can_select_the_team(): void
    {
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $directory = array_column($this->detail()->assertOk()->json('data.departments'), null, 'name');
        $this->assertSame('E-WALID', $directory['التصميم']['manager']['id']);
        $this->account('NEWLEAD', 'التصميم', true);
        $setting = Setting::findOrFail('department-managers');
        $setting->update(['value' => ['التصميم' => 'E-NEWLEAD'] + $setting->value]);
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->assertStage('production_assignment', 'التصميم', 'E-NEWLEAD');
        $this->signIn('WALID');
        $this->command('assign', ['employeeIds' => ['E-DESIGNER']])->assertForbidden();
        $this->command('return_for_info', ['note' => 'استفسار'])->assertForbidden();
        $this->command('reroute', ['department' => 'التصوير'])->assertForbidden();
        $this->signIn('NEWLEAD');
        $this->assertInbox(true);
        $this->command('assign', ['employeeIds' => ['E-DESIGNER']])->assertOk();
        $this->signIn('DESIGNER');
        $this->completeProduction('التصميم', 'NEWLEAD');
    }

    public function test_preexisting_direct_single_assignment_can_still_return_to_its_original_requester(): void
    {
        $this->createTask()->assertCreated();
        $row = $this->task();
        $row->update(['department' => 'التصميم', 'employee_id' => 'E-DESIGNER', 'data' => [
            'department' => 'التصميم', 'assigneeId' => 'E-DESIGNER', 'assignee' => 'DESIGNER',
            'socialFlow' => ['stage' => 'production', 'directProduction' => true, 'producerId' => 'E-DESIGNER'] + $row->data['socialFlow'],
        ] + $row->data]);
        $this->signIn('DESIGNER');
        $this->completeProduction('التصميم', 'WALID');
        $this->detail()->assertOk()->assertJsonPath('data.producerName', 'DESIGNER');
        $this->command('revise', ['note' => 'Late correction'])->assertOk();
        $this->assertStage('production', 'التصميم', 'E-DESIGNER');
        $this->signIn('DESIGNER');
        $this->completeProduction('التصميم', 'WALID');
        User::whereKey('U-DESIGNER')->update(['active' => false]);
        $this->detail()->assertOk()->assertJsonPath('data.reassignRevision', true);
        $this->command('revise', ['note' => 'Reallocate this correction'])->assertOk();
        $this->assertStage('production_assignment', 'التصميم', 'E-WALID');
    }

    public function test_direct_last_delivery_preserves_the_task_if_the_marketing_requester_is_unavailable(): void
    {
        $this->account('SECOND', 'التصميم');
        $this->createTask()->assertCreated();
        // An assignment already made by the previous release can still finish normally.
        $row = $this->task();
        $beforeRoute = $row->document();
        $row->update(['department' => 'التصميم', 'employee_id' => 'E-DESIGNER', 'data' => [
            'department' => 'التصميم', 'assigneeId' => 'E-DESIGNER', 'assignee' => 'DESIGNER',
            'socialFlow' => ['stage' => 'production', 'directProduction' => true,
                'pendingProductionIds' => ['E-DESIGNER', 'E-SECOND']] + $row->data['socialFlow'],
        ] + $row->data]);
        \App\Support\R19Notifications::observeTaskChange(User::findOrFail('U-KEY'), $beforeRoute, $row->fresh()->document());
        $this->signIn('DESIGNER');
        $this->command('deliver')->assertOk();
        $this->signIn('SECOND');
        User::whereKey('U-KEY')->update(['active' => false]);
        $before = $this->task()->getRawOriginal();
        $this->command('deliver')->assertConflict();
        $this->assertSame($before, $this->task()->getRawOriginal());
        $this->assertInbox(true);
        User::whereKey('U-KEY')->update(['active' => true]);
        $this->command('deliver')->assertOk();
        $this->assertSame(['E-DESIGNER', 'E-SECOND'], $this->task()->data['socialFlow']['deliveredProduction']['productionIds']);
        $this->assertDelivered('التصميم', 'WALID');
    }

    public function test_legacy_direct_assignment_is_delivered_without_routing_it_to_a_replacement_manager(): void
    {
        $this->createTask()->assertCreated();
        $row = $this->task();
        $row->update(['department' => 'التصميم', 'employee_id' => 'E-WALID', 'data' => [
            'department' => 'التصميم', 'assigneeId' => 'E-WALID', 'assignee' => 'WALID',
            'socialFlow' => ['stage' => 'production'] + $row->data['socialFlow'],
        ] + $row->data]);
        $this->signIn('WALID');
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['send_requester', 'request_info']);
        $this->command('send_requester')->assertOk();
        $this->signIn('KEY');
        $this->command('revise', ['note' => 'Use a square cover'])->assertOk();
        $this->assertStage('production', 'التصميم', 'E-WALID');
        $this->signIn('WALID');
        $this->command('send_requester')->assertOk();
        $this->signIn('KEY');
        $this->detail()->assertOk()->assertJsonMissingPath('data.revisionNote');
        $this->account('REPLACEMENT', 'التصميم', true);
        $managers = Setting::findOrFail('department-managers');
        $managers->update(['value' => ['التصميم' => 'E-REPLACEMENT'] + $managers->value]);
        $this->command('accept')->assertForbidden();
        $this->assertStage('key_account', self::MARKETING, 'E-KEY');
        $this->assertSame('E-WALID', $this->task()->data['socialFlow']['deliveredProduction']['producerId']);
        $this->signIn('REPLACEMENT');
        $this->assertInbox(false);
    }

    public function test_legacy_internal_marketing_assignment_can_still_be_reviewed_without_reopening_that_route(): void
    {
        $this->createTask()->assertCreated();
        $row = $this->task();
        $row->update(['employee_id' => 'E-OTHER', 'data' => [
            'assigneeId' => 'E-OTHER', 'assignee' => 'OTHER',
            'socialFlow' => ['stage' => 'production'] + $row->data['socialFlow'],
        ] + $row->data]);
        $this->signIn('OTHER');
        $this->command('send_manager')->assertOk();
        $this->assertStage('production_review', self::MARKETING, 'E-MARKETING');
        $this->signIn('MARKETING');
        $this->completeProduction(self::MARKETING, 'MARKETING');
        $this->command('route', ['department' => self::MARKETING])->assertUnprocessable();
    }

    private function openLegacyProductionQueue(): void
    {
        $this->createTask()->assertCreated();
        $row = $this->task();
        $row->update(['department' => 'التصميم', 'employee_id' => null, 'data' => [
            'department' => 'التصميم', 'assigneeId' => '', 'assignee' => '', 'assignmentMode' => 'manager',
            'socialFlow' => ['stage' => 'production'] + $row->data['socialFlow'],
        ] + $row->data]);
        $this->signIn('WALID');
        $this->detail()->assertOk()->assertJsonPath('data.actions', self::MANAGER_ACTIONS);
    }

    public function test_unassigned_legacy_production_uses_the_same_department_assignment_step(): void
    {
        $this->openLegacyProductionQueue();
        $this->command('assign', ['employeeId' => 'E-DESIGNER'])->assertOk();
        $this->assertStage('production', 'التصميم', 'E-DESIGNER');
        $this->signIn('DESIGNER');
        $this->completeProduction('التصميم', 'WALID');
    }

    public function test_unassigned_legacy_production_can_return_for_information_without_picking_an_employee(): void
    {
        $this->openLegacyProductionQueue();
        $this->command('return_for_info', ['note' => 'أرسل الشعار'])->assertOk();
        $this->assertStage('key_account', self::MARKETING, 'E-KEY');
        $this->signIn('KEY');
        $this->detail()->assertOk()->assertJsonPath('data.returnedForInfo', true)
            ->assertJsonPath('data.handoffNote', 'أرسل الشعار');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->assignWorker('التصميم', 'WALID', 'DESIGNER');
    }

    public function test_unassigned_legacy_production_can_reroute_to_another_department_manager(): void
    {
        $this->openLegacyProductionQueue();
        $this->command('reroute', ['department' => 'التصوير'])->assertOk();
        $this->assertStage('production_assignment', 'التصوير', 'E-PHOTO');
        $this->signIn('PHOTO');
        $this->detail()->assertOk()->assertJsonPath('data.senderName', 'WALID')
            ->assertJsonPath('data.senderDepartment', 'التصميم')->assertJsonPath('data.keyAccountId', 'E-KEY');
        $this->assignWorker('التصوير', 'PHOTO', 'PHOTOGRAPHER');
        $this->completeProduction('التصوير', 'PHOTO');
    }

    public function test_preexisting_production_team_delivers_individually_and_goes_directly_to_marketing(): void
    {
        $this->account('SECOND', 'التصميم');
        $this->account('THIRD', 'التصميم');
        $this->createTask()->assertCreated();
        // Simulate a task already routed by the previous release, without reopening direct team assignment.
        $row = $this->task();
        $ids = ['E-DESIGNER', 'E-SECOND', 'E-THIRD'];
        $row->update(['department' => 'التصميم', 'employee_id' => $ids[0], 'data' => [
            'department' => 'التصميم', 'assigneeId' => $ids[0], 'assignee' => 'DESIGNER',
            'socialFlow' => ['stage' => 'production', 'pendingProductionIds' => $ids] + $row->data['socialFlow'],
        ] + $row->data]);
        $this->assertStage('production', 'التصميم', 'E-DESIGNER');
        $this->assertSame($ids, $this->task()->data['socialFlow']['pendingProductionIds']);
        foreach (['DESIGNER', 'SECOND', 'THIRD'] as $name) {
            $this->signIn($name);
            $this->getJson('/api/task-views/mine')->assertOk()->assertJsonFragment(['id' => self::ID]);
            $this->detail()->assertOk()->assertJsonPath('data.actions', ['deliver', 'start_share']);
            $this->command('send_requester')->assertForbidden();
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
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['send_requester', 'send_manager', 'request_info', 'start_share']);
        $this->completeProduction('التصميم', 'WALID');
        $this->assertArrayNotHasKey('pendingProductionIds', $this->task()->data['socialFlow']);
        $this->assertContains('My draft', array_column($this->task()->data['workChat'], 'text'));
        $this->signIn('KEY');
        $this->assertEqualsCanonicalizing($ids, $this->detail()->assertOk()->json('data.revisionEmployees.*.id'));
        $this->command('revise', ['note' => 'Update the cover', 'employeeIds' => ['E-SECOND']])->assertOk();
        $this->assertStage('production', 'التصميم', 'E-SECOND');
        $this->signIn('SECOND');
        $this->completeProduction('التصميم', 'WALID');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertForbidden();
        $this->command('review')->assertOk();
        $this->signIn('MARKETING');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $this->assertStage('publishing', self::PUBLISHING, 'E-FIRAS');
        $this->assertSame(1, Task::where('parent_id', 'PARENT')->count());
    }

    public function test_only_department_manager_assigns_one_active_employee_from_that_department(): void
    {
        $this->account('INACTIVE', 'التصميم');
        User::whereKey('U-INACTIVE')->update(['active' => false]);
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->signIn('DESIGNER');
        $this->assertInbox(false);
        $this->command('assign', ['employeeId' => 'E-DESIGNER'])->assertNotFound();
        $this->signIn('WALID');
        $this->assertInbox(true);
        $this->detail()->assertOk()->assertJsonPath('data.employees', [['id' => 'E-DESIGNER', 'name' => 'DESIGNER']]);
        foreach (['E-INACTIVE', 'E-WALID', 'E-EDITOR', 'E-UNKNOWN'] as $id) {
            $this->command('assign', ['employeeId' => $id])->assertUnprocessable();
        }
        $this->command('assign', ['employeeIds' => ['E-DESIGNER', 'E-INACTIVE']])->assertUnprocessable();
        $this->command('send_requester')->assertForbidden();
        $this->assertStage('production_assignment', 'التصميم', 'E-WALID');
        $this->assignWorker('التصميم', 'WALID', 'DESIGNER');
        $this->assertInbox(true);
        $this->command('send_requester', ['employeeId' => 'E-OTHER'])->assertUnprocessable();
        $this->command('send_manager', ['department' => 'المونتاج'])->assertUnprocessable();
        $this->command('finalize')->assertForbidden();
        $this->signIn('WALID');
        $this->command('send_requester')->assertForbidden();
    }

    public function test_one_manager_handling_two_departments_can_only_assign_staff_of_the_requested_department(): void
    {
        $setting = Setting::findOrFail('department-managers');
        $setting->update(['value' => ['المونتاج' => 'E-WALID'] + $setting->value]);
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $this->command('route', ['department' => 'المونتاج'])->assertOk();
        $this->signIn('WALID');
        $this->detail()->assertOk()->assertJsonPath('data.productionDepartment', 'المونتاج')
            ->assertJsonMissing(['id' => 'E-DESIGNER'])->assertJsonFragment(['id' => 'E-EDITOR']);
        $this->command('assign', ['employeeId' => 'E-DESIGNER'])->assertUnprocessable();
        $this->assignWorker('المونتاج', 'WALID', 'EDITOR');
        $this->completeProduction('المونتاج', 'WALID');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->signIn('WALID');
        $this->detail()->assertOk()->assertJsonPath('data.productionDepartment', 'التصميم')
            ->assertJsonMissing(['id' => 'E-EDITOR'])->assertJsonFragment(['id' => 'E-DESIGNER']);
        $this->command('assign', ['employeeId' => 'E-EDITOR'])->assertUnprocessable();
        $this->assignWorker('التصميم', 'WALID', 'DESIGNER');
        $this->completeProduction('التصميم', 'WALID');
    }

    public function test_direct_delivery_requires_an_available_requester_but_no_production_manager(): void
    {
        $this->createTask()->assertCreated();
        $this->signIn('KEY');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->assignWorker('التصميم', 'WALID', 'DESIGNER');
        User::whereKey('U-KEY')->update(['active' => false]);
        $this->command('send_requester')->assertConflict();
        $this->assertStage('production', 'التصميم', 'E-DESIGNER');
        User::whereKey('U-KEY')->update(['active' => true]);
        User::whereKey('U-WALID')->update(['active' => false]);
        $this->command('send_requester')->assertOk();
        $this->signIn('KEY');
        User::whereKey('U-DESIGNER')->update(['active' => false]);
        $this->command('revise', ['note' => 'Crop again'])->assertConflict();
        $this->assertStage('key_account', self::MARKETING, 'E-KEY');
        $this->assertSame('E-DESIGNER', $this->task()->data['socialFlow']['deliveredProduction']['producerId']);
    }

    public function test_only_the_original_requester_receives_delivery_before_marketing_manager_approval(): void
    {
        $this->createTask(['socialKeyAccountIds' => ['E-KEY', 'E-OTHER']])->assertCreated();
        $this->signIn('OTHER');
        $this->command('route', ['department' => 'التصوير'])->assertOk();
        $this->assertSame('E-OTHER', $this->task()->data['socialFlow']['keyAccountId']);
        $this->signIn('PHOTO');
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.taskEvent', 'assignment')->assertJsonPath('data.items.0.taskId', self::ID);
        $this->assignWorker('التصوير', 'PHOTO', 'PHOTOGRAPHER');
        $this->signIn('PHOTO');
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.items', []);
        $this->signIn('PHOTOGRAPHER');
        $this->completeProduction('التصوير', 'PHOTO', 'OTHER');
        $this->assertInbox(true, 'تم التسليم للتسويق: Reel 1');
        $this->signIn('KEY');
        $this->assertInbox(false);
        $this->signIn('OTHER');
        $this->command('review')->assertOk();
        $this->signIn('MARKETING');
        $original = $this->task()->version;
        $this->command('return', ['employeeId' => 'E-KEY', 'note' => 'Revise the ending'])->assertOk();
        $this->assertStage('key_account', self::MARKETING, 'E-KEY');
        $this->signIn('KEY');
        $this->detail()->assertOk()->assertJsonPath('data.actions', ['route', 'review']);
        $this->command('revise', ['note' => 'Delivery was made to another requester'])->assertForbidden();
        $this->command('review')->assertOk();
        $this->signIn('MARKETING');
        $this->command('approve', ['employeeId' => 'E-FIRAS', 'version' => $original])->assertConflict();
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $this->assertStage('publishing', self::PUBLISHING, 'E-FIRAS');
        foreach (['title' => 'New title', 'description' => 'New version', 'customer' => '', 'assigneeId' => 'E-SHARIF'] as $key => $value) {
            $this->updateTask([$key => $value])->assertForbidden();
        }
    }

    public function test_permissions_and_generic_edits_cannot_forge_a_handoff_or_change_the_publisher(): void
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
            ['socialFlow' => ['stage' => 'publishing', 'directSentBy' => 'U-KEY',
                'keyAccountId' => 'E-KEY', 'publisherId' => 'E-FIRAS']],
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
        $this->assertEqualsCanonicalizing(['E-KEY', 'E-UNLISTED', 'E-PARENT-OWNER'],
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
        $this->assertStage('production_assignment', 'التصميم', 'E-WALID');
        $this->signIn('WALID');
        $this->assertContains($this->updateTask(['assigneeId' => 'E-DESIGNER', 'assignmentMode' => 'manager_assigned'])->status(), [403, 409]);
        $this->command('assign', ['employeeId' => 'E-EDITOR'])->assertUnprocessable();
        $this->assignWorker('التصميم', 'WALID', 'DESIGNER');
        $this->updateTask(['employeeState' => 'working'])->assertOk();
        $this->updateTask(['employeeState' => 'submitted'])->assertConflict();
        $this->command('return', ['employeeId' => 'E-OTHER'])->assertForbidden();
        $this->completeProduction('التصميم', 'WALID', 'OTHER');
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
