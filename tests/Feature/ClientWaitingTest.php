<?php

namespace Tests\Feature;

use App\Models\{AuditEvent, Employee, Setting, Task, User, WorkPresence};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class ClientWaitingTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/task-views/client-waiting';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function account(string $id, string $department = 'التسويق'): User
    {
        Employee::create(['id' => $id, 'department' => $department, 'version' => 1,
            'data' => ['name' => $id, 'department' => $department, 'active' => true]]);
        return User::create([
            'id' => 'USR-'.$id, 'name' => $id, 'username' => strtolower($id),
            'password' => 'Fixture-waiting-password-12!', 'role_id' => 'role_employee',
            'employee_id' => $id, 'department' => $department, 'active' => true,
            'must_change' => false, 'is_root' => false, 'auth_version' => 1, 'version' => 1,
            'data' => ['taskScope' => 'mine'],
        ]);
    }

    private function loginAsEmployee(User $user): void
    {
        $this->actingAs($user->fresh())->withSession(['auth_version' => 1, 'last_activity' => time()]);
    }

    private function received(User $user, string $id, array $extra = []): Task
    {
        return Task::create([
            'id' => $id, 'department' => $user->department, 'status' => 'in_progress',
            'employee_id' => $user->employee_id, 'version' => 1,
            'data' => array_replace([
                'title' => 'منشور للعميل', 'department' => $user->department, 'status' => 'in_progress',
                'assigneeId' => $user->employee_id, 'assignee' => $user->name, 'employeeState' => 'received',
            ], $extra),
        ]);
    }

    private function mark(Task $task, bool $waiting = true): TestResponse
    {
        return $this->postJson(self::URL, ['taskId' => $task->id, 'waiting' => $waiting, 'version' => $task->version]);
    }

    private function checkIds(array $ids): void
    {
        $this->getJson(self::URL)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['success' => true, 'data' => ['taskIds' => $ids]]);
    }

    public function test_marking_a_received_package_post_is_private_idempotent_and_leaves_work_and_approval_untouched(): void
    {
        $user = $this->account('MARKETING');
        $task = $this->received($user, 'POST-1', [
            'customerPackageId' => 'PACKAGE-1',
            'socialFlow' => ['stage' => 'key_account', 'keyAccountId' => 'MARKETING', 'keyAccountIds' => ['MARKETING']],
            'workChat' => [['id' => 'MR49/receive/initial/ack']],
            'workTiming' => ['lastReceivedAt' => 12345, 'totalMs' => 6000],
        ]);
        $this->loginAsEmployee($user);
        $state = fn () => [$task->fresh()->getAttributes(), WorkPresence::count(), AuditEvent::count(),
            DB::table('transactions')->count(), DB::table('app_locks')->where('id', 'business')->value('revision')];
        $before = $state();
        $count = Setting::count();
        $this->checkIds([]);
        $this->assertSame($count, Setting::count());
        $this->mark($task)->assertOk()->assertExactJson(['success' => true, 'data' => ['taskId' => 'POST-1', 'waiting' => true]]);
        $this->mark($task)->assertOk();
        $this->checkIds(['POST-1']);
        $this->assertSame($before, $state());
        $this->assertSame($count + 1, Setting::count());
        $this->mark($task, false)->assertOk();
        $this->mark($task, false)->assertOk();
        $this->checkIds([]);
        $this->assertSame($count, Setting::count());
        $this->assertSame($before, $state());
    }

    public function test_sales_flags_survive_pausing_but_do_not_follow_a_task_to_another_employee_or_a_new_receipt(): void
    {
        $first = $this->account('FIRST', 'المبيعات');
        $second = $this->account('SECOND', 'المبيعات');
        $task = $this->received($first, '123', ['workChat' => [['id' => 'MR49/receive/initial/a']]]);
        $this->loginAsEmployee($first);
        $this->mark($task)->assertOk();
        $this->checkIds(['123']);
        $task->update(['data' => array_replace($task->data, ['employeeState' => 'working']), 'version' => 2]);
        $this->checkIds([]);
        $this->mark($task)->assertNotFound();
        $task->update(['data' => array_replace($task->data, ['employeeState' => 'paused']), 'version' => 3]);
        $this->checkIds(['123']);
        $this->loginAsEmployee($second);
        $this->checkIds([]);
        $this->mark($task)->assertNotFound();
        $task->update(['employee_id' => 'SECOND', 'data' => array_replace($task->data, ['assigneeId' => 'SECOND']), 'version' => 4]);
        $this->checkIds([]);
        $this->mark($task)->assertOk();
        $this->loginAsEmployee($first);
        $this->checkIds([]);
        $this->mark($task, false)->assertNotFound();
        $task->update(['employee_id' => 'FIRST', 'version' => 5, 'data' => array_replace($task->data, [
            'assigneeId' => 'FIRST', 'workChat' => [['id' => 'MR49/receive/initial/b']],
        ])]);
        $this->checkIds([]);
        $this->mark($task)->assertOk();
        $task->update(['status' => 'completed', 'data' => array_replace($task->data, ['status' => 'completed'])]);
        $this->checkIds([]);
        $this->mark($task)->assertNotFound();
    }

    public function test_only_current_eligible_employee_departments_can_read_or_write_even_with_root_access(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $user = $this->account('DESIGN', 'التصميم');
        $task = $this->received($user, 'DESIGN-1');
        $user->update(['department' => 'التسويق', 'role_id' => 'app_programmer', 'is_root' => true]);
        $this->loginAsEmployee($user);
        $this->getJson(self::URL)->assertForbidden();
        $this->mark($task)->assertForbidden();
        $marketing = $this->account('MKT');
        config(['mosh.personal_publishing_accounts' => [$marketing->id => $marketing->employee_id]]);
        $this->loginAsEmployee($marketing);
        $this->getJson(self::URL)->assertForbidden();
        $sales = $this->account('SALES', 'المبيعات');
        $sales->employee->update(['data' => array_merge($sales->employee->data, ['archivedAt' => '2026-11-02'])]);
        $this->loginAsEmployee($sales);
        $this->getJson(self::URL)->assertForbidden();
    }

    public function test_only_the_current_return_receipt_can_be_marked(): void
    {
        $user = $this->account('MKT');
        $this->loginAsEmployee($user);
        $chat = [['id' => 'MR49/receive/initial/a'], ['id' => 'MR49/return/second']];
        $task = $this->received($user, 'REV', ['employeeState' => 'paused', 'returnedForRevision' => true, 'workChat' => $chat]);
        $this->mark($task)->assertNotFound();
        $chat[] = ['id' => 'MR49/receive/second/b'];
        $task->update(['data' => array_replace($task->data, ['workChat' => $chat])]);
        $this->mark($task)->assertOk();
        $this->checkIds(['REV']);
        $chat[] = ['system' => true, 'text' => 'أُعيدت المهمة للتعديل'];
        $task->update(['data' => array_replace($task->data, ['workChat' => $chat])]);
        $this->checkIds([]);
        $this->mark($task)->assertNotFound();
        $chat[] = ['id' => 'MR49/receive/legacy-old/c'];
        $task->update(['data' => array_replace($task->data, ['workChat' => $chat])]);
        $this->checkIds([]);
        $this->mark($task)->assertOk();
        $this->checkIds(['REV']);
    }

    public function test_delivered_reviews_and_legacy_tasks_can_be_marked_independently_without_exposing_them_to_other_accounts(): void
    {
        $user = $this->account('SALES', 'المبيعات');
        $this->loginAsEmployee($user);
        $task = $this->received($user, 'REVIEW', ['employeeState' => 'paused', 'followUp' => [
            'stage' => 'review', 'senderId' => 'SALES', 'senderDepartment' => 'المبيعات',
            'productionDepartment' => 'التصميم', 'workerId' => 'DESIGN',
        ]]);
        $this->mark($task)->assertOk();
        $legacy = $this->received($user, 'LEGACY');
        $this->mark($legacy)->assertOk();
        $this->mark($legacy, false)->assertOk();
        $this->checkIds(['REVIEW']);
        $other = $this->account('OTHER', 'المبيعات');
        $other->update(['role_id' => 'app_programmer', 'is_root' => true]);
        $this->loginAsEmployee($other);
        $this->getJson(self::URL.'?userId='.$user->id)->assertOk()->assertJsonPath('data.taskIds', []);
        $this->mark($task)->assertNotFound();
        $row = Setting::where('id', 'like', '%client_waiting:%')->sole();
        $this->getJson('/api/settings/'.$row->id)->assertNotFound();
        $user->update(['data' => ['taskScope' => 'mine', 'moduleOverrides' => ['sales' => ['details' => false]]]]);
        $this->loginAsEmployee($user);
        $this->checkIds([]);
        $this->mark($task)->assertNotFound();
    }

    public function test_rejects_stale_invalid_and_non_received_tasks_including_break_slots_and_opinions(): void
    {
        $user = $this->account('MKT');
        $this->loginAsEmployee($user);
        $task = $this->received($user, 'PENDING');
        $body = ['taskId' => $task->id, 'waiting' => true, 'version' => 1];
        $this->postJson(self::URL, array_replace($body, ['version' => 2]))->assertConflict();
        $this->postJson(self::URL, array_replace($body, ['waiting' => 'true']))->assertUnprocessable();
        $this->postJson(self::URL, $body + ['employeeId' => 'OTHER'])->assertUnprocessable();
        WorkPresence::create(['id' => 'id:MKT', 'employee_id' => 'MKT',
            'data' => ['employeeId' => 'MKT', 'mode' => 'break', 'breakSlots' => ['PENDING']]]);
        $this->mark($task)->assertNotFound();
        foreach ([['employeeState' => 'new'], ['employeeState' => 'submitted'], ['employeeState' => 'finished'],
            ['archivedAt' => '2026-12-01'], ['deletedAt' => '2026-12-01'], ['followUp' => ['stage' => 'opinion']],
            ['socialFlow' => ['stage' => 'opinion']], ['followUp' => ['stage' => 'published']],
            ['sharedTeamContainer' => true]] as $i => $extra) {
            $this->mark($this->received($user, 'NO-'.$i, $extra))->assertNotFound();
        }
        $this->checkIds([]);
    }
}
