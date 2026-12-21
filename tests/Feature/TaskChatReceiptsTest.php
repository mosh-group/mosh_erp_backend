<?php

namespace Tests\Feature;

use App\Models\{Employee, Role, Task, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class TaskChatReceiptsTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT = '/api/r34/chat';
    private User $sender;
    private User $worker;
    private User $creator;
    private Task $task;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Role::create(['id' => 'chat-viewer', 'name' => 'Chat viewer', 'data' => [
            'scope' => 'custom', 'taskScope' => 'department', 'modules' => ['design' => ['details' => true]],
        ]]);
        $this->sender = $this->account('Sender', 'app_programmer');
        $this->worker = $this->account('Worker');
        $this->creator = $this->account('Creator', 'chat-viewer');
        $this->task = Task::create([
            'id' => 'TASK-CHAT', 'department' => 'التصميم', 'status' => 'in_progress',
            'employee_id' => $this->worker->employee_id, 'version' => 1,
            'data' => [
                'title' => 'Chat test', 'department' => 'التصميم', 'status' => 'in_progress',
                'assigneeId' => $this->worker->employee_id, 'assignee' => $this->worker->name,
                'creatorId' => $this->creator->id, 'attachments' => [], 'workChat' => [],
            ],
        ]);
    }

    private function account(string $name, string $role = 'role_employee'): User
    {
        $employee = Employee::create([
            'id' => 'EMP-'.$name, 'department' => 'التصميم', 'status' => 'active',
            'data' => ['name' => $name, 'department' => 'التصميم', 'active' => true],
        ]);
        return User::create([
            'id' => 'USR-'.$name, 'name' => $name, 'username' => strtolower($name),
            'password' => 'Fixture-task-password-12!', 'role_id' => $role,
            'employee_id' => $employee->id, 'department' => 'التصميم', 'active' => true,
            'must_change' => false, 'is_root' => $role === 'app_programmer', 'auth_version' => 1, 'data' => [],
        ]);
    }

    private function signInAs(User $user): void
    {
        $this->actingAs($user)->withSession(['auth_version' => 1, 'last_activity' => time()]);
    }

    private function sendMessage(): array
    {
        $this->signInAs($this->sender);
        $response = $this->postJson(self::CHAT.'/send', [
            'taskId' => $this->task->id, 'requestId' => 'test-chat-send', 'text' => 'First message',
        ])->assertOk()->assertJsonPath('data.workChat.0.receiptTracked', true);
        return ['id' => $response->json('data.workChat.0.id'), 'revision' => 0];
    }

    private function receipts(User $actor, array $marks = []): array
    {
        $this->signInAs($actor);
        return $this->postJson(self::CHAT.'/receipts', ['taskId' => $this->task->id] + $marks)
            ->assertOk()->json('data.receipts');
    }

    private function recipients(array $message): array
    {
        $rows = $this->receipts($this->sender);
        $this->assertCount(1, $rows);
        $this->assertSame($message['id'], $rows[0]['id']);
        $this->assertSame($message['revision'], $rows[0]['revision']);
        $this->assertCount(2, $rows[0]['recipients']);
        return array_column($rows[0]['recipients'], null, 'name');
    }

    private function unread(User $actor): array
    {
        $this->signInAs($actor);
        return $this->getJson(self::CHAT.'/receipts?taskId='.$this->task->id)
            ->assertOk()->json('data.unreadMessages');
    }

    public function test_unread_references_are_private_and_capture_the_boundary_before_reading(): void
    {
        $this->assertSame([], $this->unread($this->worker));
        $message = $this->sendMessage();
        $this->assertSame([], $this->unread($this->sender));
        $this->assertSame([], $this->unread($this->account('Observer', 'chat-viewer')));
        $this->assertSame([$message], $this->unread($this->worker));
        $this->receipts($this->worker, ['delivered' => [$message]]);
        $this->assertSame([$message], $this->unread($this->worker));
        $this->postJson(self::CHAT.'/receipts', ['taskId' => $this->task->id, 'read' => [$message]])
            ->assertOk()->assertJsonPath('data.unreadMessages', [$message])->assertJsonPath('data.receipts', []);
        $this->assertSame([], $this->unread($this->worker));
        $this->assertSame([$message], $this->unread($this->creator));
    }

    public function test_delivery_and_read_are_independent_per_recipient_and_do_not_change_the_task(): void
    {
        $message = $this->sendMessage();
        $task = $this->task->fresh()->document();
        $this->signInAs($this->worker);
        $this->getJson(self::CHAT.'?taskId='.$this->task->id)->assertOk();
        $initial = $this->recipients($message);
        $this->assertNull($initial['Worker']['deliveredAt']);
        $this->assertNull($initial['Creator']['readAt']);

        $this->assertSame([], $this->receipts($this->worker, ['delivered' => [$message]]));
        $partial = $this->recipients($message);
        $this->assertNotEmpty($partial['Worker']['deliveredAt']);
        $this->assertNull($partial['Worker']['readAt']);
        $this->assertNull($partial['Creator']['deliveredAt']);

        $this->travel(1)->minutes();
        $this->assertSame([], $this->receipts($this->creator, ['read' => [$message]]));
        $oneRead = $this->recipients($message);
        $this->assertNotEmpty($oneRead['Creator']['deliveredAt']);
        $this->assertNotEmpty($oneRead['Creator']['readAt']);
        $this->assertSame($partial['Worker'], $oneRead['Worker']);
        $this->receipts($this->worker, ['read' => [$message]]);
        $allRead = $this->recipients($message);
        $this->assertNotEmpty($allRead['Worker']['readAt']);
        $this->assertSame($partial['Worker']['deliveredAt'], $allRead['Worker']['deliveredAt']);

        $this->travel(1)->minutes();
        $this->receipts($this->worker, ['read' => [$message], 'delivered' => [$message]]);
        $this->assertSame($message, $this->sendMessage());
        $this->assertSame($allRead, $this->recipients($message));
        $this->assertSame($task, $this->task->fresh()->document());
    }

    public function test_observers_and_sender_cannot_acknowledge_for_others_and_task_permissions_apply(): void
    {
        $observer = $this->account('Observer', 'chat-viewer');
        $message = $this->sendMessage();
        $initial = $this->recipients($message);
        $this->assertSame([], $this->receipts($observer, ['read' => [$message]]));
        $this->receipts($this->sender, ['read' => [$message]]);
        $this->receipts($this->worker, ['read' => [['id' => 'MSG/unknown', 'revision' => 0]]]);
        $this->signInAs($this->account('Outsider'));
        $this->postJson(self::CHAT.'/receipts', ['taskId' => $this->task->id, 'read' => [$message]])->assertForbidden();
        $this->worker->update(['data' => ['moduleOverrides' => ['design' => ['details' => false]]]]);
        $this->signInAs($this->worker->fresh());
        $this->postJson(self::CHAT.'/deliveries', ['messages' => [
            ['taskId' => $this->task->id] + $message,
        ]])->assertOk();
        $this->assertSame($initial, $this->recipients($message));
    }

    public function test_receipt_routes_require_authentication(): void
    {
        $this->getJson(self::CHAT.'/receipts?taskId='.$this->task->id)->assertUnauthorized();
        $this->postJson(self::CHAT.'/receipts', ['taskId' => $this->task->id])->assertUnauthorized();
        $this->postJson(self::CHAT.'/deliveries', ['messages' => []])->assertUnauthorized();
    }

    public function test_background_deliveries_and_polling_never_mark_read_or_extend_idle_time(): void
    {
        $message = $this->sendMessage();
        $taskId = $this->task->id;
        $initial = $this->recipients($message);
        $idle = time() - 60;
        $this->signInAs($this->worker);
        $this->withSession(['last_activity' => $idle]);
        $this->getJson(self::CHAT.'/receipts?'.http_build_query([
            'taskId' => $taskId, 'read' => [$message], 'delivered' => [$message],
        ]))->assertOk()->assertSessionHas('last_activity', $idle)->assertJsonPath('data.receipts', []);
        $this->assertSame($initial, $this->recipients($message));

        $this->signInAs($this->worker);
        $this->withSession(['last_activity' => $idle]);
        $this->postJson(self::CHAT.'/deliveries', ['messages' => [
            ['taskId' => 'OTHER-TASK'] + $message,
            ['taskId' => $taskId] + $message,
        ]])->assertOk()->assertSessionHas('last_activity', $idle);
        $this->signInAs($this->sender);
        $response = $this->getJson(self::CHAT.'/receipts?taskId='.$taskId)->assertOk()
            ->assertJsonPath('data.receipts.0.id', $message['id']);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $after = array_column($response->json('data.receipts.0.recipients'), null, 'name');
        $this->assertNotEmpty($after['Worker']['deliveredAt']);
        $this->assertNull($after['Worker']['readAt']);
        $this->assertSame($initial['Creator'], $after['Creator']);
    }

    public function test_edits_require_fresh_receipts_and_deleted_messages_ignore_late_acknowledgements(): void
    {
        $message = $this->sendMessage();
        $this->receipts($this->worker, ['read' => [$message]]);
        $this->signInAs($this->sender);
        $change = ['taskId' => $this->task->id, 'messageId' => $message['id']];
        $edited = $this->postJson(self::CHAT.'/change', $change + [
            'requestId' => 'test-chat-edit', 'action' => 'edit', 'text' => 'Correction', 'messageRevision' => 0,
        ])->assertOk()->json('data.workChat.0');
        $this->receipts($this->worker, ['read' => [$message]]);
        $message['revision'] = 1;
        $this->assertSame([$message], $this->unread($this->worker));
        $this->assertNull($this->recipients($message)['Worker']['deliveredAt']);
        $this->receipts($this->worker, ['read' => [$message]]);
        $this->assertSame([], $this->unread($this->worker));
        $this->assertNotEmpty($this->recipients($message)['Worker']['readAt']);
        $this->signInAs($this->sender);
        $this->postJson(self::CHAT.'/change', $change + [
            'requestId' => 'test-chat-delete', 'action' => 'delete', 'messageRevision' => 1,
            'messageVersion' => $edited['editedAt'],
        ])->assertOk();
        $this->assertSame([], $this->unread($this->creator));
        $this->receipts($this->creator, ['read' => [$message]]);
        $this->assertSame([], $this->receipts($this->sender));
    }
}
