<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Task, User};
use App\Support\R19Notifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class NotificationTaskCustomerTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    public function test_task_notices_show_current_customer_and_task_number_in_inbox_and_acknowledgement(): void
    {
        $this->seed();
        $recipient = $this->account('recipient');
        $sender = $this->account('sender');
        $client = Customer::create(['id' => 'CUSTOMER-N214', 'version' => 1,
            'data' => ['name' => 'رولانو']]);
        $assigned = $this->assignment($sender, $recipient, 'DESIGN-N1', [
            'customerId' => $client->id, 'customer' => 'رولانو', 'taskNo' => 'TASK/00051',
        ]);
        $this->assignment($sender, $recipient, 'DESIGN-N2', ['number' => 'TASK/00052']);
        $this->assignment($sender, $recipient, 'DESIGN-N3', ['customerId' => $client->id]);

        $this->postJson('/api/auth/login', [
            'username' => $recipient->username, 'password' => 'Notice-Grouping-Test123!',
        ])->assertOk();
        $initial = $this->getJson('/api/r19/notifications')->assertOk()->assertJsonCount(3, 'data.items');
        $items = collect($initial->json('data.items'))->keyBy('taskId');
        $this->assertSame($client->id, $items[$assigned->id]['customerId']);
        $this->assertSame('رولانو', $items[$assigned->id]['customer']);
        $this->assertSame('TASK/00051', $items[$assigned->id]['taskNumber']);
        $this->assertSame('', $items['DESIGN-N2']['customerId']);
        $this->assertSame('', $items['DESIGN-N2']['customer']);
        $this->assertSame('TASK/00052', $items['DESIGN-N2']['taskNumber']);
        $this->assertSame($client->id, $items['DESIGN-N3']['customerId']);
        $this->assertSame('رولانو', $items['DESIGN-N3']['customer']);
        $this->assertSame('DESIGN-N3', $items['DESIGN-N3']['taskNumber']);

        // The delivered notification stays the same while its task's live metadata changes.
        $data = array_replace($assigned->data, ['customer' => 'رولانو الأردن', 'taskNo' => 'TASK/00101']);
        $assigned->update(['data' => $data, 'version' => 2]);
        $noticeId = $items[$assigned->id]['id'];
        $ack = $this->postJson('/api/r19/notifications/'.$noticeId.'/acknowledge', [
            'requestId' => 'notice-customer-ack-0001',
        ])->assertOk()->assertJsonPath('data.inbox.unread', 2);
        $current = collect($ack->json('data.inbox.items'))->firstWhere('id', $noticeId);
        $this->assertSame($client->id, $current['customerId']);
        $this->assertSame('رولانو الأردن', $current['customer']);
        $this->assertSame('TASK/00101', $current['taskNumber']);
        $this->assertNotEmpty($current['readAt']);

        $assigned->update(['employee_id' => $sender->employee_id,
            'data' => array_replace($data, ['assigneeId' => $sender->employee_id])]);
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonCount(2, 'data.items')
            ->assertJsonMissing(['id' => $noticeId])->assertJsonMissing(['customer' => 'رولانو الأردن']);
        $this->postJson('/api/r19/notifications/'.$noticeId.'/acknowledge', [
            'requestId' => 'notice-customer-revoked-0001',
        ])->assertNotFound();
    }

    private function account(string $key): User
    {
        $employee = Employee::create(['id' => 'EMP-'.$key, 'department' => 'التصميم',
            'data' => ['name' => $key, 'department' => 'التصميم', 'active' => true]]);

        return User::create([
            'id' => 'USR-'.$key, 'name' => $key, 'username' => 'grouping-'.$key,
            'password' => 'Notice-Grouping-Test123!', 'role_id' => 'role_employee',
            'employee_id' => $employee->id, 'department' => 'التصميم',
            'active' => true, 'is_root' => false, 'must_change' => false,
            'auth_version' => 1, 'version' => 1, 'data' => [],
        ]);
    }

    private function assignment(User $sender, User $recipient, string $id, array $metadata): Task
    {
        $data = array_merge([
            'id' => $id, 'title' => 'مهمة تصميم', 'department' => 'التصميم', 'status' => 'in_progress',
            'assigneeId' => $recipient->employee_id, 'employeeState' => 'new',
        ], $metadata);
        $task = Task::create([
            'id' => $id, 'employee_id' => $recipient->employee_id, 'department' => 'التصميم',
            'status' => 'in_progress', 'version' => 1, 'data' => $data,
        ]);
        R19Notifications::observeTaskChange($sender, null, $task->document());

        return $task;
    }
}
