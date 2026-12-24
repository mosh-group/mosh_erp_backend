<?php
namespace Tests\Feature;

use App\Models\{Announcement, Employee, Setting, Task, User};
use App\Support\R19Notifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class R19NotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        foreach (['1', '2'] as $number) {
            Employee::create(['id' => 'NE'.$number, 'department' => 'التصميم', 'data' => [
                'name' => 'موظف '.$number, 'department' => 'التصميم', 'active' => true,
            ]]);
            User::create(['id' => 'NU'.$number, 'name' => 'موظف '.$number, 'username' => 'notice'.$number,
                'password' => 'Notice-Password123!', 'role_id' => 'role_employee', 'employee_id' => 'NE'.$number,
                'department' => 'التصميم', 'active' => true, 'is_root' => false, 'must_change' => false,
                'auth_version' => 1, 'version' => 1, 'data' => []]);
        }
    }

    private function login(string $number = '1'): void
    {
        $this->postJson('/api/auth/login', ['username' => 'notice'.$number, 'password' => 'Notice-Password123!'])->assertOk();
    }

    private function taskRow(): Task
    {
        $task = Task::create(['id' => 'NT1', 'employee_id' => 'NE1', 'department' => 'التصميم', 'status' => 'in_progress',
            'data' => ['id' => 'NT1', 'title' => 'طلب تصميم', 'department' => 'التصميم', 'assigneeId' => 'NE1',
                'assignee' => 'موظف 1', 'status' => 'in_progress', 'employeeState' => 'new',
                'createdAt' => '2026-10-01T08:00:00+03:00', 'workChat' => [], 'workTiming' => ['totalMs' => 0, 'activeStartedAt' => 0]]]);
        // Direct fixture inserts bypass Records::change, which records the assignment at write time.
        R19Notifications::observeTaskChange(User::findOrFail('NU2'), null, $task->fresh()->document());
        return $task;
    }

    private function sharedAnnouncement(string $id): void
    {
        Announcement::create(['id' => $id, 'data' => ['id' => $id, 'title' => 'تعميم '.$id, 'message' => 'نص',
            'type' => 'announcement', 'targetType' => 'all', 'recipientIds' => ['NE1', 'NE2'],
            'active' => true, 'readBy' => [], 'readAtBy' => []]]);
    }

    public function test_read_all_persists_personal_receipts_and_leaves_the_task_and_other_account_untouched(): void
    {
        $task = $this->taskRow()->fresh();
        $before = $task->getAttributes();
        $this->sharedAnnouncement('NA1');
        $publisher = User::findOrFail('NU2');
        $publisher->update(['data' => ['globalOverrides' => ['publishAdministrativeCirculars' => true]]]);
        R19Notifications::publishCircular($publisher, ['requestId' => 'batch-circular-1',
            'title' => 'تعميم إداري', 'message' => 'لجميع الموظفين', 'days' => 1]);
        $this->login();
        $items = $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.unread', 3)->json('data.items');
        $this->assertEqualsCanonicalizing(['task', 'announcement', 'administrative-circular'], array_column($items, 'type'));
        $payload = ['requestId' => 'batch-ack-0001', 'ids' => array_column($items, 'id')];
        $endpoint = '/api/r19/notifications/acknowledge-all';
        $inbox = $this->postJson($endpoint, $payload)->assertOk()->assertJsonPath('data.inbox.unread', 0)
            ->assertJsonCount(3, 'data.inbox.items')->json('data.inbox');
        foreach ($inbox['items'] as $item) $this->assertNotEmpty($item['readAt']);
        $source = Announcement::findOrFail('NA1');
        $this->assertSame(['NE1'], $source->data['readBy']);
        $this->assertNotEmpty($source->data['readAtBy']['NE1']);

        $this->postJson($endpoint, $payload)->assertOk()->assertJsonPath('data.inbox._version', $inbox['_version']);
        $this->assertSame(1, DB::table('transactions')->where('actor_id', 'NU1')->where('idempotency_key', 'r19:batch-ack-0001')->count());
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.unread', 0);
        $this->assertSame($source->version, $source->fresh()->version);
        $this->assertSame($before, $task->fresh()->getAttributes());
        $this->postJson('/api/auth/logout')->assertOk();
        $this->login('2');
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.unread', 2)->assertJsonCount(2, 'data.items');
    }

    public function test_read_all_skips_revoked_unknown_and_already_read_items_and_does_not_consume_later_arrivals(): void
    {
        $task = $this->taskRow();
        $this->sharedAnnouncement('NA1');
        $this->sharedAnnouncement('NA2');
        $this->login();
        $items = $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.unread', 3)->json('data.items');
        $seen = collect($items)->firstWhere('sourceId', 'NA1')['id'];
        $this->postJson('/api/r19/notifications/'.$seen.'/acknowledge', ['requestId' => 'parallel-read-0001'])->assertOk();
        $source = Announcement::findOrFail('NA1');
        $original = $task->data;
        $task->update(['data' => array_replace($original, ['assigneeId' => 'NE2', 'assignee' => 'موظف 2']), 'employee_id' => 'NE2']);
        $this->sharedAnnouncement('NA3');
        $payload = ['requestId' => 'batch-ack-0002', 'ids' => [...array_column($items, 'id'), 'N19-'.str_repeat('0', 64)]];
        $this->postJson('/api/r19/notifications/acknowledge-all', $payload)->assertOk()
            ->assertJsonPath('data.inbox.unread', 1)->assertJsonCount(3, 'data.inbox.items')->assertJsonMissing(['taskId' => 'NT1']);
        $this->assertSame($source->version, $source->fresh()->version);
        $this->assertSame(['NE1'], Announcement::findOrFail('NA2')->data['readBy']);
        $this->assertSame([], Announcement::findOrFail('NA3')->data['readBy']);
        $task->update(['data' => $original, 'employee_id' => 'NE1']);
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.unread', 2);
    }

    public function test_read_all_rejects_missing_empty_or_malformed_selections_without_partial_receipts(): void
    {
        $this->taskRow();
        $this->login();
        $id = $this->getJson('/api/r19/notifications')->assertOk()->json('data.items.0.id');
        foreach ([[], ['ids' => []], ['ids' => [$id, 'not-a-notice']]] as $selection) {
            $this->postJson('/api/r19/notifications/acknowledge-all', $selection + ['requestId' => 'invalid-batch-0001'])
                ->assertUnprocessable();
        }
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.unread', 1);
    }

    public function test_pending_approval_notifies_only_department_manager_once_per_submission(): void
    {
        $manager = User::findOrFail('NU2');
        $manager->update(['data'=>['taskScope'=>'department','moduleOverrides'=>[
            'design'=>['view'=>true,'details'=>true,'approve'=>true],
        ]]]);
        Setting::updateOrCreate(['id'=>'department-managers'],['value'=>['التصميم'=>'NE2'],'version'=>1]);
        $task = $this->taskRow();
        $data = $task->data;
        $data['employeeState'] = 'submitted';
        $data['workChat'][] = ['id'=>'MR49/submit/first','kind'=>'text'];
        $task->update(['data'=>$data]);

        $this->login();
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonMissing(['taskEvent'=>'approval']);
        $this->postJson('/api/auth/logout')->assertOk();
        $this->login('2');
        $first = $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.unread',1)
            ->assertJsonPath('data.items.0.taskEvent','approval')->json('data.items.0.id');
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.items.0.id',$first)
            ->assertJsonCount(1,'data.items');

        $data['employeeState'] = 'paused';
        $task->update(['data'=>$data]);
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonCount(0,'data.items');
        $data['employeeState'] = 'submitted';
        $data['workChat'][] = ['id'=>'MR49/submit/second','kind'=>'text'];
        $task->update(['data'=>$data]);
        $second = $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.unread',1)
            ->assertJsonCount(1,'data.items')->json('data.items.0.id');
        $this->assertNotSame($first,$second);
    }

    public function test_task_notice_persists_until_ack_and_never_changes_task_clock(): void
    {
        $task = $this->taskRow()->fresh(); $before = $task->getAttributes();
        $this->login();
        $first = $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.unread', 1)->json('data');
        $id = $first['items'][0]['id'];
        $this->assertSame($before, $task->fresh()->getAttributes());
        $version = $first['_version'];
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data._version', $version)->assertJsonPath('data.unread', 1);
        // A worker's real receive/finish in another view never acknowledges the notification.
        $data = $task->data; $data['employeeState'] = 'submitted'; $data['status'] = 'completed';
        $task->update(['data' => $data, 'status' => 'completed']);
        $clock = $task->fresh()->data['workTiming'];
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.unread', 1);
        $payload = ['requestId' => 'notice-ack-0001'];
        $ack = $this->postJson('/api/r19/notifications/'.$id.'/acknowledge', $payload)->assertOk()->assertJsonPath('data.inbox.unread', 0)->json('data');
        $this->assertNotEmpty($ack['readAt']);
        $this->postJson('/api/r19/notifications/'.$id.'/acknowledge', $payload)->assertOk()->assertJsonPath('data.readAt', $ack['readAt']);
        $this->assertSame($clock, $task->fresh()->data['workTiming']);
        $this->postJson('/api/auth/logout')->assertOk(); $this->login();
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.unread', 0)->assertJsonPath('data.items.0.readAt', $ack['readAt']);
        $this->assertSame(1, DB::table('transactions')->where('actor_id', 'NU1')->where('idempotency_key', 'r19:notice-ack-0001')->count());
    }

    public function test_receipts_and_content_cannot_be_accessed_by_another_account(): void
    {
        $task = $this->taskRow(); $this->login();
        $id = $this->getJson('/api/r19/notifications')->assertOk()->json('data.items.0.id');
        $this->postJson('/api/auth/logout')->assertOk(); $this->login('2');
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.items', []);
        $this->postJson('/api/r19/notifications/'.$id.'/acknowledge', ['requestId' => 'notice-foreign-0001'])->assertNotFound();
        $this->getJson('/api/settings/r19-notifications:'.hash('sha256', 'NU1'))->assertNotFound();
        $this->withHeader('Idempotency-Key', 'notification-private-write')->postJson('/api/transactions', ['operations' => [['resource' => 'settings/r19-notifications:'.hash('sha256', 'NU1'), 'action' => 'update', 'version' => 1, 'data' => ['items' => []]]]])->assertNotFound();
        $this->flushHeaders();
        $this->postJson('/api/auth/logout')->assertOk(); $this->login();
        $data = $task->data; $data['assigneeId'] = 'NE2'; $data['assignee'] = 'موظف 2';
        $task->update(['data' => $data, 'employee_id' => 'NE2']);
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.items', []);
        $this->postJson('/api/r19/notifications/'.$id.'/acknowledge', ['requestId' => 'notice-revoked-0001'])->assertNotFound();
    }

    public function test_return_cycle_has_separate_receipt_and_retry_does_not_duplicate(): void
    {
        $task = $this->taskRow(); $this->login();
        $id = $this->getJson('/api/r19/notifications')->assertOk()->json('data.items.0.id');
        $this->postJson('/api/r19/notifications/'.$id.'/acknowledge', ['requestId' => 'notice-cycle-initial'])->assertOk();
        $d = $task->data; $d['returnedForRevision'] = true; $d['employeeState'] = 'paused';
        $d['workChat'][] = ['id' => 'MR49/return/cycle2', 'kind' => 'text', 'text' => 'المطلوب تعديله: اللون', 'time' => '2026-10-02T10:00:00+03:00'];
        $task->update(['data' => $d]);
        $response = $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.unread', 1)->json('data');
        $this->assertCount(2, $response['items']);
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonCount(2, 'data.items')->assertJsonPath('data.unread', 1);
        $return = collect($response['items'])->first(fn($n) => $n['id'] !== $id);
        $this->postJson('/api/r19/notifications/'.$return['id'].'/acknowledge', ['requestId' => 'notice-cycle-initial'])->assertConflict();
    }

    public function test_announcement_ack_is_atomic_with_original_receipt_and_archive(): void
    {
        User::create(['id' => 'NROOT', 'name' => 'مدير النظام', 'username' => 'noticeadmin',
            'password' => 'Notice-Password123!', 'role_id' => 'app_programmer', 'department' => 'الإدارة',
            'active' => true, 'is_root' => true, 'must_change' => false, 'auth_version' => 1, 'version' => 1, 'data' => []]);
        $this->postJson('/api/auth/login', ['username' => 'noticeadmin', 'password' => 'Notice-Password123!'])->assertOk();
        // Creation uses the real original workflow, including its employee archive copy.
        $this->postJson('/api/announcements', ['id' => 'NA1', 'title' => 'تعليمات اليوم', 'message' => 'نص التعميم',
            'type' => 'alert', 'targetType' => 'employee', 'targetValue' => 'NE1', 'active' => true])->assertCreated();
        $this->postJson('/api/auth/logout')->assertOk();
        $this->login();
        $id = $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.unread', 1)->json('data.items.0.id');
        $this->assertSame([], Announcement::find('NA1')->data['readBy']);
        $this->postJson('/api/r19/notifications/'.$id.'/acknowledge', ['requestId' => 'announcement-ack-0001'])->assertOk()->assertJsonPath('data.inbox.unread', 0);
        $this->assertSame(['NE1'], Announcement::find('NA1')->data['readBy']);
        $this->assertNotEmpty(Announcement::find('NA1')->data['readAtBy']['NE1']);
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.unread', 0);
        $this->postJson('/api/auth/logout')->assertOk(); $this->login('2');
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.items', []);
    }

    public function test_receipt_from_another_view_is_reconciled_before_ack_reply(): void
    {
        Announcement::create(['id' => 'NA2', 'data' => ['id' => 'NA2', 'title' => 'تعميم', 'message' => 'نص',
            'type' => 'announcement', 'targetType' => 'employee', 'targetValue' => 'NE1',
            'recipientIds' => ['NE1'], 'active' => true, 'readBy' => [], 'readAtBy' => []]]);
        $this->login();
        $id = $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.unread', 1)->json('data.items.0.id');
        $this->patchJson('/api/announcements/NA2', ['_version' => 1, 'readBy' => ['NE1'], 'readAtBy' => []])->assertOk();
        $reply = $this->postJson('/api/r19/notifications/'.$id.'/acknowledge', ['requestId' => 'parallel-view-ack-0001'])
            ->assertOk()->assertJsonPath('data.inbox.unread', 0)->json('data');
        $this->assertNotEmpty($reply['readAt']);
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.items.0.readAt', $reply['readAt']);
    }
}
