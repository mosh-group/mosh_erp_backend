<?php

namespace Tests\Feature;

use App\Models\{Employee, FileLink, Role, StoredFile, Task, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class TaskConversationAttachmentsTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT = '/api/r34/chat';
    private const DEPARTMENT = 'التصميم';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function employeeAccount(string $id, array $access = []): User
    {
        $employee = Employee::create([
            'id' => 'EMP-'.$id, 'department' => self::DEPARTMENT, 'version' => 1,
            'data' => ['name' => $id, 'department' => self::DEPARTMENT, 'active' => true],
        ]);

        return User::create([
            'id' => 'USR-'.$id, 'name' => $id, 'username' => strtolower($id),
            'password' => 'Fixture-task-password-12!', 'role_id' => 'role_employee',
            'employee_id' => $employee->id, 'department' => self::DEPARTMENT,
            'active' => true, 'must_change' => false, 'is_root' => false,
            'auth_version' => 1, 'version' => 1, 'data' => $access,
        ]);
    }

    private function signInAs(User $account): void
    {
        $this->actingAs($account)->withSession(['auth_version' => 1, 'last_activity' => time()]);
    }

    private function assignedTask(User $owner, string $id = 'FIXTURE-TASK', string $status = 'in_progress'): Task
    {
        return Task::create([
            'id' => $id, 'department' => self::DEPARTMENT, 'status' => $status,
            'employee_id' => $owner->employee_id, 'version' => 1,
            'data' => [
                'title' => 'Fixture task', 'department' => self::DEPARTMENT, 'status' => $status,
                'assigneeId' => $owner->employee_id, 'assignee' => $owner->name,
                'attachments' => [], 'workChat' => [],
            ],
        ]);
    }

    public function test_assignee_without_department_grant_can_send_file_and_link_in_task_conversation(): void
    {
        Storage::fake('local');
        $worker = $this->employeeAccount('TASK-WORKER');
        $task = $this->assignedTask($worker);
        $this->signInAs($worker);
        $this->assertFalse($worker->allows('design', 'attachments'));

        $this->getJson(self::CHAT.'?taskId='.$task->id)->assertOk()
            ->assertJsonPath('data.canPost', true)->assertJsonPath('data.canAttach', true);

        $key = $this->post('/api/files', [
            'file' => UploadedFile::fake()->createWithContent('handoff.txt', 'Fixture task file'),
            'kind' => 'task-chat',
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.key');

        $this->patchJson('/api/tasks/'.$task->id, [
            '_version' => 1, 'attachments' => [['key' => $key]],
        ])->assertForbidden();

        $url = 'https://example.com/review?from=task&mode=preview';
        $payload = [
            'taskId' => $task->id, 'requestId' => 'fixture-chat-file-link', 'text' => 'Handoff details',
            'files' => [$key], 'links' => [$url],
        ];
        $response = $this->postJson(self::CHAT.'/send', $payload)->assertOk()
            ->assertJsonCount(1, 'data.attachments')->assertJsonPath('data.attachments.0.key', $key)
            ->assertJsonCount(3, 'data.workChat');
        $messages = array_column($response->json('data.workChat'), null, 'kind');
        $this->assertSame($key, $messages['media']['attachmentKey']);
        $this->assertSame($url, $messages['link']['url']);
        $this->assertSame($worker->id, $messages['link']['byId']);
        $this->assertArrayNotHasKey('attachmentKey', $messages['link']);
        $this->assertDatabaseHas((new FileLink)->getTable(), [
            'file_id' => StoredFile::where('logical_key', $key)->value('id'),
            'resource' => 'tasks', 'record_id' => $task->id,
        ]);
        $this->getJson('/api/files/'.$key)->assertOk()->assertJsonPath('data.name', 'handoff.txt');

        $version = $task->fresh()->version;
        $this->postJson(self::CHAT.'/send', $payload)->assertOk()->assertJsonCount(3, 'data.workChat');
        $this->assertSame($version, $task->fresh()->version);
    }

    public function test_assignee_can_send_link_without_file_or_message_and_invalid_links_are_rejected(): void
    {
        $worker = $this->employeeAccount('LINK-WORKER');
        $task = $this->assignedTask($worker);
        $this->signInAs($worker);

        foreach (['mailto:contact@example.com', '/relative-path', 'https://example.com/'.str_repeat('a', 2048)] as $index => $url) {
            $this->postJson(self::CHAT.'/send', [
                'taskId' => $task->id, 'requestId' => 'fixture-invalid-link-'.$index, 'links' => [$url],
            ])->assertUnprocessable();
        }
        $this->assertSame([], $task->fresh()->data['workChat']);

        $this->postJson(self::CHAT.'/send', [
            'taskId' => $task->id, 'requestId' => 'fixture-link-only', 'links' => ['http://example.com/brief'],
        ])->assertOk()->assertJsonCount(0, 'data.attachments')->assertJsonCount(1, 'data.workChat')
            ->assertJsonPath('data.workChat.0.kind', 'link')
            ->assertJsonPath('data.workChat.0.url', 'http://example.com/brief');
    }

    public function test_assignee_can_use_task_chat_without_access_to_department_lists(): void
    {
        $permissions = ['view' => true, 'details' => true, 'list' => false, 'edit' => false];
        $worker = $this->employeeAccount('CHAT-ONLY-WORKER', [
            'taskScope' => 'mine',
            'moduleOverrides' => ['design' => $permissions],
        ]);
        $task = $this->assignedTask($worker);
        $this->signInAs($worker);

        $this->getJson(self::CHAT.'?taskId='.$task->id)->assertOk()->assertJsonPath('data.canPost', true);
        $messageId = $this->postJson(self::CHAT.'/send', [
            'taskId' => $task->id, 'requestId' => 'fixture-chat-details-send', 'text' => 'Handoff details',
        ])->assertOk()->assertJsonPath('data.workChat.0.text', 'Handoff details')->json('data.workChat.0.id');
        $this->postJson(self::CHAT.'/change', [
            'taskId' => $task->id, 'requestId' => 'fixture-chat-details-edit', 'messageId' => $messageId,
            'messageRevision' => 0, 'action' => 'edit', 'text' => 'Updated handoff details',
        ])->assertOk()->assertJsonPath('data.workChat.0.text', 'Updated handoff details');

        $this->getJson('/api/tasks')->assertOk()->assertJsonMissing(['id' => $task->id]);
        $this->patchJson('/api/tasks/'.$task->id, [
            '_version' => $task->fresh()->version,
            'title' => 'Changed outside chat',
        ])->assertForbidden();

        $permissions['details'] = false;
        $worker->update(['data' => ['taskScope' => 'mine', 'moduleOverrides' => ['design' => $permissions]]]);
        $this->signInAs($worker->fresh());
        $this->postJson(self::CHAT.'/send', [
            'taskId' => $task->id, 'requestId' => 'fixture-chat-denied-details', 'text' => 'Denied message',
        ])->assertForbidden();
        $this->assertCount(1, $task->fresh()->data['workChat']);
    }

    public function test_chat_links_do_not_allow_writes_to_unassigned_or_archived_tasks(): void
    {
        $owner = $this->employeeAccount('TASK-OWNER');
        $other = $this->employeeAccount('OTHER-WORKER');
        $viewer = $this->employeeAccount('TASK-VIEWER', [
            'taskScope' => 'all', 'globalOverrides' => ['viewAllTasks' => true],
        ]);
        $task = $this->assignedTask($owner);
        $archived = $this->assignedTask($owner, 'FIXTURE-ARCHIVED-TASK', 'archived_invoiced');
        $draft = ['taskId' => $task->id, 'requestId' => 'fixture-task-access', 'links' => ['https://example.com/brief']];

        $this->signInAs($other);
        $this->getJson(self::CHAT.'?taskId='.$task->id)->assertForbidden();
        $this->postJson(self::CHAT.'/send', $draft)->assertForbidden();

        $this->signInAs($viewer);
        $this->getJson(self::CHAT.'?taskId='.$task->id)->assertForbidden();
        $this->postJson(self::CHAT.'/send', $draft)->assertForbidden();

        // A separate read-only role still has its own explicit contract.
        Role::create(['id' => 'chat-observer', 'name' => 'Chat observer', 'data' => [
            'scope' => 'custom', 'taskScope' => 'department', 'modules' => ['design' => ['details' => true]],
        ]]);
        $viewer->update(['role_id' => 'chat-observer', 'data' => []]);
        $this->signInAs($viewer->fresh());
        $this->getJson(self::CHAT.'?taskId='.$task->id)->assertOk()
            ->assertJsonPath('data.canPost', false)->assertJsonPath('data.canAttach', false);
        $this->postJson(self::CHAT.'/send', $draft)->assertForbidden();

        $this->signInAs($owner);
        $this->getJson(self::CHAT.'?taskId='.$archived->id)->assertOk()
            ->assertJsonPath('data.canPost', false)->assertJsonPath('data.canAttach', false);
        $this->postJson(self::CHAT.'/send', array_replace($draft, ['taskId' => $archived->id]))->assertConflict();

        $this->assertSame([], $task->fresh()->data['workChat']);
        $this->assertSame([], $archived->fresh()->data['workChat']);
    }
}
