<?php

namespace Tests\Feature;

use App\Models\{Employee, Task, User};
use App\Support\R19Notifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class SocialHandoffNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    private function account(string $name, string $department): User
    {
        $employee = Employee::create([
            'id' => 'E-'.$name, 'department' => $department, 'status' => 'active',
            'data' => compact('name', 'department') + ['active' => true, 'employmentStatus' => 'active'],
        ]);

        return User::create([
            'id' => 'U-'.$name, 'username' => $name, 'name' => $name, 'department' => $department,
            'employee_id' => $employee->id, 'role_id' => $name === 'manager' ? 'role_manager' : 'role_employee',
            'password' => 'Handoff-Fixture-123!', 'active' => true, 'must_change' => false,
            'auth_version' => 1, 'version' => 1, 'data' => [],
        ]);
    }

    public function test_each_handoff_sends_one_actionable_notice_only_to_the_next_recipient(): void
    {
        $this->seed();
        $requester = $this->account('requester', 'التسويق');
        $manager = $this->account('manager', 'التصميم');
        $worker = $this->account('worker', 'التصميم');
        $steps = [
            ['production_assignment', $manager, 'اختر موظفاً'],
            ['production', $worker, 'بعد التنفيذ'],
            ['production_review', $manager, 'لموظف التسويق'],
            ['key_account', $requester, 'متابعته أو طلب تعديل'],
            ['production', $worker, 'ملاحظات التعديل', 'تعديل الألوان'],
            ['key_account', $requester, 'متابعته أو طلب تعديل'],
        ];
        foreach ([false, true] as $urgent) {
            $id = $urgent ? 'social-urgent' : 'social-normal';
            $sender = $requester;
            $previous = null;
            $items = fn (User $user) => collect(R19Notifications::inbox($user)['items'])->where('taskId', $id);
            foreach ($steps as $index => $step) {
                [$stage, $recipient, $action] = $step;
                $flow = ['stage' => $stage, 'keyAccountId' => $requester->employee_id];
                if ($stage !== 'key_account') $flow['productionDepartment'] = 'التصميم';
                if (!in_array($stage, ['production_assignment', 'key_account'], true)) $flow['producerId'] = $worker->employee_id;
                if ($stage === 'key_account') $flow['deliveredProduction'] = [
                    'producerId' => $worker->employee_id, 'productionDepartment' => 'التصميم'];
                if (isset($step[3])) $flow['revisionNote'] = $step[3];
                $task = Task::updateOrCreate(['id' => $id], [
                    'department' => $recipient->department, 'employee_id' => $recipient->employee_id,
                    'status' => 'in_progress', 'version' => $index + 1, 'data' => [
                        'title' => 'تصميم منشور', 'department' => $recipient->department, 'status' => 'in_progress',
                        'assigneeId' => $recipient->employee_id, 'employeeState' => 'new', 'socialFlow' => $flow,
                        'isUrgent' => $urgent, 'urgentUpdatedAt' => now()->subDay()->toIso8601String(),
                    ],
                ])->document();
                R19Notifications::observeTaskChange($sender, $previous, $task);
                $this->assertCount(0, $items($sender), $stage);
                $notice = $items($recipient)->sole();
                $this->assertSame('assignment', $notice['taskEvent']);
                $this->assertSame([$recipient->employee_id], $notice['recipientIds']);
                $this->assertSame($urgent, $notice['urgent']);
                $this->assertStringContainsString($action, $notice['body']);
                $this->assertStringContainsString('تصميم منشور', $notice['title']);
                $this->assertSame($notice['id'], $items($recipient)->sole()['id']);
                $previous = $task;
                $sender = $recipient;
            }
            // Changing urgency later must still create its own attention event.
            $row = Task::findOrFail($id);
            $row->update(['data' => [
                'isUrgent' => true, 'urgentUpdatedAt' => now()->addMinute()->toIso8601String(),
            ] + $row->data]);
            $this->assertEqualsCanonicalizing(['urgent', 'assignment'], $items($requester)->pluck('taskEvent')->all());
        }
    }
}
