<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Setting, Task, User, WebPushSubscription};
use App\Services\{WebPushTransport, WebPushWorker};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class KeyAccountTaskFlowTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/r34/key-account/tasks';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Customer::create(['id' => 'TEST-KEY-CLIENT', 'version' => 1, 'data' => ['name' => 'Client']]);
        config([
            'mosh.key_account_task_accounts' => ['U-KEY' => 'E-KEY', 'U-OTHER' => 'E-OTHER'],
            'mosh.key_account_task_destinations' => [
                'design' => ['department' => 'التصميم', 'employeeId' => 'E-DESIGN', 'label' => 'Design'],
                'photo' => ['department' => 'التصوير', 'label' => 'Photography'],
            ],
        ]);
    }

    private function account(string $name, string $department = 'التسويق'): User
    {
        $employee = Employee::create([
            'id' => 'E-'.$name, 'department' => $department, 'status' => 'active',
            'data' => ['name' => $name, 'department' => $department, 'active' => true, 'employmentStatus' => 'active'],
        ]);
        return User::create([
            'id' => 'U-'.$name, 'name' => $name, 'username' => strtolower($name),
            'password' => 'Fixture-only-key-account-123!', 'role_id' => 'role_employee',
            'employee_id' => $employee->id, 'department' => $department, 'active' => true,
            'is_root' => false, 'must_change' => false, 'auth_version' => 1, 'version' => 1,
            'data' => ['taskScope' => 'mine', 'moduleOverrides' => [User::departmentApp($department) => [
                'view' => true, 'details' => true, 'status' => true, 'edit' => false, 'assign' => false, 'list' => false,
            ]]],
        ]);
    }

    private function task(string $id, User $owner, array $fields = []): Task
    {
        $data = array_replace([
            'id' => 'TASK/'.$id, 'title' => 'Task '.$id, 'department' => $owner->department,
            'status' => 'in_progress', 'employeeState' => 'new', 'customer' => 'Client',
            'assigneeId' => $owner->employee_id, 'assignee' => $owner->name, 'assignmentMode' => 'direct',
        ], $fields);
        return Task::create([
            'id' => $data['id'], 'department' => $data['department'], 'status' => $data['status'],
            'employee_id' => $data['assigneeId'], 'data' => $data, 'version' => 1,
        ]);
    }

    private function signInAs(User $user): void
    {
        $this->actingAs($user)->withSession(['auth_version' => 1, 'last_activity' => time()]);
    }

    private function command(Task $task, string $command, string $requestId, array $extra = []): TestResponse
    {
        return $this->postJson(self::API.'/'.rawurlencode($task->id), [
            'command' => $command, 'version' => $task->version, 'requestId' => $requestId, ...$extra,
        ]);
    }

    public function test_people_can_route_their_assigned_tasks_to_the_design_or_photography_inbox(): void
    {
        $owner = $this->account('KEY', 'التسويق');
        $other = $this->account('OTHER');
        $designer = $this->account('DESIGN', 'التصميم');
        $designer->update(['role_id' => 'role_manager', 'data' => []]);
        Setting::findOrFail('department-managers')->update(['value' => ['التصميم' => $designer->employee_id]]);
        $designTask = $this->task('DESIGN', $owner, ['employeeState' => 'received', 'customerId' => 'TEST-KEY-CLIENT']);
        $photoTask = $this->task('PHOTO', $owner, ['customer' => '', 'customerId' => 'TEST-KEY-CLIENT']);
        $strangerTask = $this->task('OTHER', $other);
        $this->signInAs($owner);

        $this->assertFalse($owner->allows('marketing', 'assign'));
        $this->getJson(self::API)->assertOk()->assertJsonCount(2, 'data.items')->assertJsonPath('data.pendingCount', 0)
            ->assertJsonFragment(['id' => $photoTask->id, 'customerId' => 'TEST-KEY-CLIENT', 'customer' => 'Client']);
        $this->command($strangerTask, 'route', 'key-route-other', ['destination' => 'design'])->assertNotFound();

        $this->command($designTask, 'route', 'key-route-own-design', ['destination' => 'design'])->assertOk()
            ->assertJsonPath('data.customerId', 'TEST-KEY-CLIENT')->assertJsonPath('data.customer', 'Client');
        $this->command($designTask, 'route', 'key-route-own-design', ['destination' => 'design'])->assertOk();
        $this->command($designTask, 'route', 'key-route-own-stale', ['destination' => 'photo'])->assertConflict();
        $saved = $designTask->fresh();
        $this->assertNull($saved->employee_id);
        $this->assertSame('manager', $saved->data['assignmentMode']);
        $this->assertSame('التصميم', $saved->department);
        $this->assertSame('new', $saved->data['employeeState']);
        $this->assertSame('tracking', $saved->data['keyAccountFlow']['status']);
        $this->assertSame(2, $saved->version);
        $this->command($saved, 'send', 'key-cannot-send-active-design')->assertConflict();

        $this->command($photoTask, 'route', 'key-route-own-photo', ['destination' => 'photo'])->assertOk();
        $this->assertSame('التصوير', $photoTask->fresh()->department);
        $this->assertNull($photoTask->fresh()->employee_id);
        $this->assertSame('manager', $photoTask->fresh()->data['assignmentMode']);
        $this->getJson(self::API)->assertOk()->assertJsonCount(2, 'data.items');

        $this->signInAs($designer);
        $this->getJson(self::API)->assertForbidden();
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.taskEvent', 'distribution')->assertJsonPath('data.items.0.taskId', $designTask->id);
        $this->postJson('/api/transactions', ['operations' => [[
            'resource' => 'tasks', 'id' => $designTask->id, 'action' => 'update',
            'version' => $saved->version, 'data' => ['assigneeId' => $designer->employee_id, 'assignmentMode' => 'manager_self'],
        ]]], ['Idempotency-Key' => 'key-design-self'])->assertOk();
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.id', $designTask->id);
        foreach (['received', 'working'] as $state) {
            $this->postJson('/api/transactions', ['operations' => [[
                'resource' => 'tasks', 'id' => $designTask->id, 'action' => 'update',
                'version' => $designTask->fresh()->version, 'data' => ['employeeState' => $state],
            ]]], ['Idempotency-Key' => 'key-finish-design-'.$state])->assertOk();
        }
        $this->postJson('/api/transactions', ['operations' => [[
            'resource' => 'tasks', 'id' => $designTask->id, 'action' => 'update',
            'version' => $designTask->fresh()->version, 'data' => ['employeeState' => 'submitted'],
        ]]], ['Idempotency-Key' => 'key-design-bypass'])->assertConflict();
        $follow = fn (string $action) => $this->postJson('/api/r34/tasks/'.rawurlencode($designTask->id).'/follow-up', [
            'command' => $action, 'version' => $designTask->fresh()->version, 'requestId' => (string) Str::uuid(),
        ]);
        $follow('request_review')->assertOk();
        $this->signInAs($owner);
        $this->command($designTask->fresh(), 'send', 'key-before-accept')->assertConflict();
        $follow('approve_review')->assertOk();
        $this->command($designTask->fresh(), 'send', 'key-before-delivery')->assertConflict();
        $this->signInAs($designer);
        $follow('deliver')->assertOk();
        $this->assertSame($owner->employee_id, $designTask->fresh()->employee_id);
        $this->assertSame('التسويق', $designTask->fresh()->department);
        $this->signInAs($owner);
        $this->command($designTask->fresh(), 'route', 'legacy-after-design', ['destination'=>'photo'])->assertConflict();
        $this->command($designTask->fresh(), 'send', 'key-send-after-design')->assertOk();
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.pendingCount', 1);
    }

    private function socialManager(): User
    {
        $manager = $this->account('MANAGER');
        Setting::findOrFail('department-managers')->update(['value' => ['التسويق' => $manager->employee_id, 'النشر' => $manager->employee_id]]);
        config(['mosh.personal_publishing_accounts' => ['U-PUBLISHER' => 'E-PUBLISHER']]);
        return $manager;
    }

    public function test_marketing_client_approval_keeps_the_owner_until_they_choose_a_destination(): void
    {
        $owner = $this->account('KEY', 'التسويق');
        $task = $this->task('MARKETING', $owner);
        $this->signInAs($owner);
        $this->command($task, 'send', 'marketing-send-client')->assertOk();
        $this->command($task->fresh(), 'approve', 'marketing-approve-client')->assertOk();
        $saved = $task->fresh();
        $this->assertSame($owner->employee_id, $saved->employee_id);
        $this->assertSame('key_account', $saved->data['socialFlow']['stage']);
        $this->assertSame('approved', $saved->data['keyAccountFlow']['status']);
        $this->assertArrayNotHasKey('destination', $saved->data['keyAccountFlow']);
        $this->assertArrayNotHasKey('publisherId', $saved->data['socialFlow']);
    }

    public function test_social_client_approval_enables_direct_handoff_to_publishing(): void
    {
        $owner = $this->account('KEY');
        $this->socialManager();
        $publisher = $this->account('PUBLISHER', 'النشر');
        $startedAt = now()->subMinutes(4)->getTimestampMs();
        $task = $this->task('PUBLISH', $owner, [
            'socialMediaTask' => true, 'employeeState' => 'working', 'description' => 'Original copy',
            'workTiming' => ['totalMs' => 500, 'activeStartedAt' => $startedAt, 'activeWorkerId' => $owner->employee_id],
        ]);
        $this->signInAs($owner);
        $this->command($task, 'approve', 'key-approve-before-send')->assertConflict();
        $this->command($task, 'send', 'key-send-client')->assertOk();
        $pending = $task->fresh();
        $this->assertSame('pending', $pending->data['keyAccountFlow']['status']);
        $this->assertSame('paused', $pending->data['employeeState']);
        $this->assertSame(0, $pending->data['workTiming']['activeStartedAt']);
        $this->assertCount(1, $pending->data['workTiming']['sessions']);
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.pendingCount', 1);
        $this->postJson('/api/transactions', ['operations' => [[
            'resource' => 'tasks', 'id' => $pending->id, 'action' => 'update', 'version' => $pending->version,
            'data' => ['employeeState' => 'working'],
        ]]], ['Idempotency-Key' => 'key-block-normal-resume-pending'])->assertConflict();

        $this->command($pending, 'approve', 'key-approve-client')->assertOk();
        $this->command($pending, 'approve', 'key-approve-client')->assertOk();
        $ready = $task->fresh();
        $this->assertSame($owner->employee_id, $ready->employee_id);
        $this->assertSame('key_account', $ready->data['socialFlow']['stage']);
        $this->assertSame('paused', $ready->data['employeeState']);
        $this->assertSame('approved', $ready->data['keyAccountFlow']['status']);
        $this->postJson('/api/r34/tasks/'.rawurlencode($ready->id).'/handoff', [
            'department' => 'النشر', 'employeeId' => $publisher->employee_id,
            'version' => $ready->version, 'requestId' => 'direct-publishing',
        ])->assertOk();
        $published = $task->fresh();
        $this->assertArrayNotHasKey('approvedBy', $published->data['socialFlow']);
        $this->assertSame($publisher->employee_id, $published->employee_id);
        $this->assertSame('new', $published->data['employeeState']);
        $this->assertSame('Original copy', $published->data['description']);
        $this->assertSame('Client', $published->data['customer']);
        $this->assertSame('approved', $published->data['keyAccountFlow']['status']);
        $this->assertSame($pending->data['workTiming']['sessions'], $published->data['workTiming']['sessions']);
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.pendingCount', 0);

        $this->signInAs($publisher);
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.id', $task->id);
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonFragment([
            'taskId' => $task->id, 'taskEvent' => 'assignment',
        ]);
    }

    public function test_reminders_are_private_and_refresh_the_count_after_an_hour(): void
    {
        $this->socialManager();
        $owner = $this->account('KEY');
        $other = $this->account('OTHER');
        $this->account('PUBLISHER', 'النشر');
        $taskOne = $this->task('PENDING-A', $owner);
        $taskTwo = $this->task('PENDING-B', $owner);
        $sentAt = Carbon::parse('2026-12-10 08:00:00', 'UTC');
        $this->travelTo($sentAt);
        $this->subscribe($owner);
        $this->subscribe($other);
        $pushBodies = [];
        $transport = $this->createMock(WebPushTransport::class);
        $transport->expects($this->exactly(2))->method('send')
            ->willReturnCallback(function (WebPushSubscription $device, array $payload) use ($owner, &$pushBodies): string {
                $this->assertSame($owner->id, $device->user_id);
                $this->assertSame('notice', $payload['kind']);
                $this->assertSame('Tasks awaiting client approval', $payload['title']);
                $this->assertFalse($payload['silent']);
                $pushBodies[] = $payload['body'];
                return 'sent';
            });
        $worker = new WebPushWorker($transport);
        $this->signInAs($owner);
        $this->command($taskOne, 'send', 'hourly-send-client-a')->assertOk();
        $this->command($taskTwo, 'send', 'hourly-send-client-b')->assertOk();

        $this->travelTo($sentAt->copy()->addMinutes(59));
        $this->assertSame([], $this->reminders());
        $this->assertSame(0, $worker->tick());
        $this->travelTo($sentAt->copy()->addHour());
        $first = $this->reminders();
        $this->assertCount(1, $first);
        $this->assertSame(2, $first[0]['details']['pendingCount']);
        $noticeId = $first[0]['id'];
        $this->assertSame(1, $worker->tick());
        $this->assertSame(0, $worker->tick());
        $this->signInAs($other);
        $this->assertSame([], $this->reminders());

        $this->signInAs($owner);
        $this->postJson('/api/r19/notifications/'.$noticeId.'/acknowledge', ['requestId' => 'hourly-read-first'])->assertOk();
        $this->command($taskOne->fresh(), 'approve', 'hourly-approve-first')->assertOk();
        $this->travelTo($sentAt->copy()->addMinutes(90));
        $this->assertSame([], array_values(array_filter($this->reminders(), fn ($item) => empty($item['readAt']))));

        $this->travelTo($sentAt->copy()->addHours(2));
        $next = array_values(array_filter($this->reminders(), fn ($item) => empty($item['readAt'])));
        $this->assertCount(1, $next);
        $this->assertSame(1, $next[0]['details']['pendingCount']);
        $this->assertNotSame($noticeId, $next[0]['id']);
        $this->assertSame(1, $worker->tick());
        $this->command($taskTwo->fresh(), 'approve', 'hourly-approve-second')->assertOk();
        $this->travelTo($sentAt->copy()->addHours(3));
        $this->assertSame([], array_values(array_filter($this->reminders(), fn ($item) => empty($item['readAt']))));
        $this->assertSame(0, $worker->tick());
        $this->assertSame(['Tasks awaiting client approval: 2', 'Tasks awaiting client approval: 1'], $pushBodies);
    }

    private function subscribe(User $user): void
    {
        $id = (string) Str::ulid();
        $endpoint = 'https://fcm.googleapis.com/fcm/send/'.$id;
        WebPushSubscription::create([
            'id' => $id, 'user_id' => $user->id, 'session_hash' => hash('sha256', $id),
            'endpoint_hash' => hash('sha256', $endpoint), 'endpoint' => $endpoint,
            'public_key' => 'test-key', 'auth_token' => 'test-auth', 'auth_version' => 1,
            'language' => 'en', 'sound' => true, 'bound_at' => now(), 'expires_at' => now()->addHours(4),
        ]);
    }

    private function reminders(): array
    {
        $items = $this->getJson('/api/r19/notifications')->assertOk()->json('data.items');
        return array_values(array_filter($items, fn ($item) => $item['type'] === 'key-account-client-approval'));
    }
}
