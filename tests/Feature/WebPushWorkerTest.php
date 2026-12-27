<?php

namespace Tests\Feature;

use App\Models\{Employee, Setting, Task, User, WebPushSubscription};
use App\Services\{WebPushTransport, WebPushWorker};
use App\Support\R19Notifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class WebPushWorkerTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('t', 32))]);
        $this->seed();
        $this->travelTo(Carbon::parse('2026-12-07 08:00:00', 'Asia/Damascus'));
    }

    private function account(string $id): User
    {
        Employee::create(['id' => $id, 'department' => 'التصميم', 'data' => ['name' => $id, 'active' => true]]);
        return User::create([
            'id' => 'USER-'.$id, 'name' => $id, 'username' => strtolower($id),
            'password' => 'WebPush-Test-Only123!', 'role_id' => 'role_employee', 'employee_id' => $id,
            'department' => 'التصميم', 'active' => true, 'is_root' => false, 'must_change' => false,
            'auth_version' => 1, 'version' => 1, 'data' => [],
        ]);
    }

    private function device(User $user, string $language = 'ar', bool $sound = true): WebPushSubscription
    {
        $id = (string) Str::ulid();
        $endpoint = 'https://fcm.googleapis.com/fcm/send/'.$id;
        return WebPushSubscription::create([
            'id' => $id, 'user_id' => $user->id, 'session_hash' => hash('sha256', $id),
            'endpoint_hash' => hash('sha256', $endpoint), 'endpoint' => $endpoint,
            'public_key' => 'test-key', 'auth_token' => 'test-auth', 'auth_version' => 1,
            'language' => $language, 'sound' => $sound, 'bound_at' => now()->subHours(12), 'expires_at' => now()->addHours(4),
        ]);
    }

    private function message(string $id, string $kind, User $recipient, User $sender, array $participant = []): void
    {
        $at = $participant['created_at'] ?? now();
        unset($participant['created_at']);
        DB::table('communication_messages')->insert([
            'id' => $id, 'kind' => $kind, 'thread_key' => $id, 'sender_id' => $sender->id,
            'sender_name' => $sender->name, 'subject' => 'Private subject', 'body' => 'Private body',
            'recipients' => '[]', 'attachments' => '[]', 'created_at' => $at, 'updated_at' => $at,
        ]);
        DB::table('communication_participants')->insert($participant + [
            'message_id' => $id, 'user_id' => $recipient->id, 'box' => 'inbox', 'is_sender' => false, 'read_at' => null,
        ]);
    }

    public function test_delivers_only_new_unread_authorized_events_with_private_content_omitted(): void
    {
        $recipient = $this->account('RECIPIENT');
        $sender = $this->account('SENDER');
        $device = $this->device($recipient, 'en', false);
        $this->device($sender);
        $this->message('CHAT', 'chat', $recipient, $sender);
        $this->message('MAIL', 'mail', $recipient, $sender);
        $this->message('OLD', 'chat', $recipient, $sender, ['created_at' => now()->subHours(13)]);
        $this->message('READ', 'chat', $recipient, $sender, ['read_at' => now()]);
        $this->message('TRASHED', 'mail', $recipient, $sender, ['box' => 'trash']);
        $this->message('SELF', 'mail', $sender, $sender, ['is_sender' => true]);

        $data = [
            'id' => 'PUSH-TASK', 'title' => 'Private task title', 'department' => 'التصميم',
            'assigneeId' => $recipient->employee_id, 'status' => 'new', 'dueDate' => '2026-12-07',
        ];
        Task::create([
            'id' => $data['id'], 'department' => $data['department'], 'employee_id' => $recipient->employee_id,
            'status' => 'new', 'version' => 1, 'data' => $data,
        ]);
        R19Notifications::observeTaskChange($sender, null, $data);

        $events = [];
        $transport = $this->createMock(WebPushTransport::class);
        $transport->expects($this->exactly(4))->method('send')
            ->willReturnCallback(function (WebPushSubscription $target, array $payload) use ($device, &$events) {
                $this->assertSame($device->id, $target->id);
                $this->assertSame($target->id, $payload['bindingId']);
                $this->assertTrue($payload['silent']);
                $this->assertSame('Open MOSH to view the details.', $payload['body']);
                $this->assertStringNotContainsString('Private', json_encode($payload, JSON_THROW_ON_ERROR));
                $events[$payload['kind']] = $payload['id'];
                return 'sent';
            });

        $worker = new WebPushWorker($transport);
        $this->assertSame(4, $worker->tick());
        $this->assertSame(0, $worker->tick());
        $this->assertSame('communication:chat:CHAT', $events['chat']);
        $this->assertSame('communication:mail:MAIL', $events['mail']);
        $this->assertStringStartsWith('inbox:', $events['task']);
        $this->assertStringStartsWith('inbox:', $events['deadline']);
    }

    public function test_department_queue_push_goes_to_its_manager_once_without_task_content(): void
    {
        $manager = $this->account('LEAD');
        $manager->update(['role_id' => 'role_manager']);
        Setting::findOrFail('department-managers')->update(['value' => ['التصميم' => 'LEAD']]);
        $device = $this->device($manager);
        $sender = $this->account('MEMBER');
        $this->device($sender);
        $data = ['id' => 'QUEUE', 'title' => 'Private title', 'department' => 'التصميم',
            'assigneeId' => '', 'employeeState' => 'new', 'status' => 'in_progress'];
        $task = Task::create(['id' => 'QUEUE', 'status' => 'in_progress', 'department' => 'التصميم',
            'version' => 1, 'data' => $data]);
        R19Notifications::observeTaskChange($sender, null, $task->document());
        $id = R19Notifications::inbox($manager)['items'][0]['id'];
        $transport = $this->createMock(WebPushTransport::class);
        $transport->expects($this->once())->method('send')
            ->willReturnCallback(function (WebPushSubscription $target, array $payload) use ($device, $id) {
                $this->assertSame($device->id, $target->id);
                $this->assertSame('inbox:'.$id, $payload['id']);
                $this->assertSame('task', $payload['kind']);
                $this->assertStringNotContainsString('Private', json_encode($payload, JSON_THROW_ON_ERROR));
                return 'sent';
            });
        $worker = new WebPushWorker($transport);
        $this->assertSame(1, $worker->tick());
        $this->assertSame(0, $worker->tick());
    }

    public function test_only_direct_manager_gets_one_private_primary_time_push(): void
    {
        $worker = $this->account('DESIGNER');
        $manager = $this->account('LEAD');
        $this->device($worker);
        $target = $this->device($manager);
        $worker->employee->update(['data'=>$worker->employee->data + ['directManager'=>'LEAD']]);
        Task::create(['id'=>'PRIVATE-TASK', 'employee_id'=>'DESIGNER', 'department'=>'التصميم',
            'status'=>'in_progress', 'version'=>1, 'data'=>['title'=>'Private task', 'department'=>'التصميم',
                'assigneeId'=>'DESIGNER', 'status'=>'in_progress', 'employeeState'=>'working',
                'workTiming'=>['activeStartedAt'=>now()->subHours(8)->getTimestampMs(), 'activeSlot'=>'focus']]]);
        $transport = $this->createMock(WebPushTransport::class);
        $transport->expects($this->once())->method('send')
            ->willReturnCallback(function (WebPushSubscription $device, array $payload) use ($target) {
                $this->assertSame($target->id, $device->id);
                $this->assertSame('notice', $payload['kind']);
                $this->assertSame('تجاوزت مهمة أساسية ٨ ساعات متواصلة', $payload['title']);
                $this->assertSame('افتح MOSH لعرض التفاصيل.', $payload['body']);
                $this->assertStringNotContainsString('DESIGNER', json_encode($payload));
                $this->assertStringNotContainsString('PRIVATE', strtoupper(json_encode($payload)));
                return 'sent';
            });
        $push = new WebPushWorker($transport);
        $this->assertSame(0, $push->tick());
        $this->travel(1)->second();
        $this->assertSame(1, $push->tick());
        $this->assertSame(0, $push->tick());
    }

    public function test_failed_send_is_retried_and_changed_authentication_stops_delivery(): void
    {
        $recipient = $this->account('RETRY');
        $sender = $this->account('ACTOR');
        $device = $this->device($recipient);
        $this->message('ONE', 'chat', $recipient, $sender);
        $transport = $this->createMock(WebPushTransport::class);
        $transport->expects($this->exactly(2))->method('send')->willReturn('retry', 'sent');

        $worker = new WebPushWorker($transport);
        $this->assertSame(0, $worker->tick());
        $this->assertSame(0, $worker->tick());
        $this->travel(5)->seconds();
        $this->assertSame(1, $worker->tick());
        $recipient->update(['auth_version' => 2]);
        $this->message('TWO', 'chat', $recipient, $sender);
        $this->assertSame(0, $worker->tick());
        $device->update(['expires_at' => now()->subSecond()]);
        $this->assertSame(0, $worker->tick());
        $this->assertDatabaseMissing('web_push_subscriptions', ['id' => $device->id]);
    }
}
