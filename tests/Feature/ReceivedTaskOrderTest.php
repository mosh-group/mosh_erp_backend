<?php

namespace Tests\Feature;

use App\Models\{AuditEvent, Employee, Setting, Task, User, WorkPresence};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class ReceivedTaskOrderTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/task-views/received-order';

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

    private function employee(string $id, string $department = 'التصميم'): User
    {
        Employee::create(['id' => $id, 'department' => $department, 'version' => 1,
            'data' => ['name' => $id, 'department' => $department, 'active' => true]]);
        return User::create([
            'id' => 'USR-'.$id, 'name' => $id, 'username' => strtolower($id),
            'password' => 'Fixture-Order-password-12!', 'role_id' => 'role_employee',
            'employee_id' => $id, 'department' => $department, 'active' => true,
            'must_change' => false, 'is_root' => false, 'auth_version' => 1, 'version' => 1,
            'data' => ['taskScope' => 'mine'],
        ]);
    }

    private function login(User $user): void
    {
        $this->actingAs($user->fresh())->withSession(['auth_version' => 1, 'last_activity' => time()]);
    }

    private function task(User $user, string $id, array $extra = []): Task
    {
        return Task::create(['id' => $id, 'department' => $user->department, 'status' => 'in_progress',
            'employee_id' => $user->employee_id, 'version' => 1,
            'data' => $extra + [
                'title' => 'تصميم للعميل', 'department' => $user->department, 'status' => 'in_progress',
                'assigneeId' => $user->employee_id, 'assignee' => $user->name, 'employeeState' => 'received',
            ],
        ]);
    }

    private function saveOrder(array $ids, int $version = 0): TestResponse
    {
        return $this->postJson(self::URL, ['taskIds' => $ids, 'version' => $version]);
    }

    private function expectOrder(array $ids = [], int $version = 0): void
    {
        $this->getJson(self::URL)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['success' => true, 'data' => ['taskIds' => $ids, 'version' => $version]]);
    }

    public function test_order_is_private_versioned_and_does_not_affect_tasks_timing_or_client_flags(): void
    {
        $user = $this->employee('MKT', 'التسويق');
        $this->login($user);
        $this->task($user, '11', ['customerPackageId' => 'PKG']);
        $this->task($user, '02', ['employeeState' => 'paused', 'workTiming' => ['totalMs' => 6000]]);
        $this->task($user, 'MARK-1');
        $this->postJson('/api/task-views/client-waiting', ['taskId' => '11', 'version' => 1, 'waiting' => true])->assertOk();
        $state = fn () => [DB::table('tasks')->get()->toJson(), WorkPresence::count(), AuditEvent::count(),
            DB::table('transactions')->count(), DB::table('app_locks')->where('id', 'business')->value('revision')];
        $before = $state();
        $count = Setting::count();
        $this->expectOrder();
        $this->assertSame($count, Setting::count());
        $ids = ['MARK-1', '02', '11'];
        $this->saveOrder($ids)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['success' => true, 'data' => ['taskIds' => $ids, 'version' => 1]]);
        $this->expectOrder($ids, 1);
        $this->saveOrder(array_reverse($ids))->assertConflict();
        $this->expectOrder($ids, 1);
        $this->saveOrder(array_reverse($ids), 1)->assertOk();
        $this->expectOrder(array_reverse($ids), 2);
        $this->getJson('/api/task-views/client-waiting')->assertJsonPath('data.taskIds', ['11']);
        $this->assertSame($before, $state());
        $this->assertSame($count + 1, Setting::count());
        $row = Setting::where('id', 'like', '%received_order:%')->sole();
        $this->getJson('/api/settings/'.$row->id)->assertNotFound();
    }

    public function test_order_tracks_receipt_cycles_and_omits_started_reassigned_or_completed_work(): void
    {
        $user = $this->employee('SALES', 'المبيعات');
        $this->login($user);
        $task = $this->task($user, 'SALE', ['workChat' => [['id' => 'MR49/receive/initial/a']]]);
        $review = $this->task($user, 'REVIEW', ['employeeState' => 'paused', 'followUp' => [
            'stage' => 'review', 'senderId' => 'SALES', 'senderDepartment' => 'المبيعات',
            'productionDepartment' => 'التصميم', 'workerId' => 'DESIGN',
        ]]);
        $third = $this->task($user, 'THIRD');
        $ids = ['SALE', 'THIRD', 'REVIEW'];
        $this->saveOrder($ids)->assertOk();
        $task->update(['data' => ['employeeState' => 'working'] + $task->data]);
        $this->expectOrder(['THIRD', 'REVIEW'], 1);
        $this->saveOrder($ids, 1)->assertConflict();
        $task->update(['data' => ['employeeState' => 'paused'] + $task->data]);
        $this->expectOrder($ids, 1);
        $task->update(['data' => ['returnedForRevision' => true, 'workChat' => [
            ['id' => 'MR49/return/second'], ['id' => 'MR49/receive/second/b'],
        ]] + $task->data]);
        $third->update(['data' => ['assigneeId' => 'OTHER'] + $third->data]);
        $review->update(['status' => 'completed', 'data' => ['status' => 'completed'] + $review->data]);
        $this->expectOrder([], 1);
        $this->saveOrder(['SALE'], 1)->assertOk();
        $this->expectOrder(['SALE'], 2);
        $user->update(['data' => ['taskScope' => 'mine', 'moduleOverrides' => ['sales' => ['details' => false]]]]);
        $this->login($user);
        $this->expectOrder([], 2);
        $this->saveOrder(['SALE'], 2)->assertConflict();
    }

    public function test_shared_production_order_uses_this_workers_queue_and_clock(): void
    {
        $first = $this->employee('FIRST');
        $second = $this->employee('SECOND');
        $task = $this->task($first, 'PRODUCTION', ['employeeState' => 'working', 'socialFlow' => [
            'stage' => 'production', 'pendingProductionIds' => ['FIRST', 'SECOND'],
            'productionTimers' => ['FIRST' => ['state' => 'working']],
        ]]);
        $this->task($second, 'OTHER');
        $this->login($second);
        $this->saveOrder(['PRODUCTION', 'OTHER'])->assertOk();
        $this->expectOrder(['PRODUCTION', 'OTHER'], 1);
        $this->login($first);
        $this->expectOrder();
        $this->saveOrder(['PRODUCTION'])->assertConflict();
        $data = $task->data;
        $data['socialFlow']['productionTimers']['FIRST']['state'] = 'paused';
        $task->update(['data' => $data]);
        $this->saveOrder(['PRODUCTION'])->assertOk();
        $this->expectOrder(['PRODUCTION'], 1);
        $data['socialFlow']['pendingProductionIds'] = ['FIRST'];
        $task->update(['data' => $data]);
        $this->login($second);
        $this->expectOrder(['OTHER'], 1);
    }

    public function test_rejects_other_employees_even_for_admin_and_rechecks_membership_on_read(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $first = $this->employee('FIRST');
        $second = $this->employee('SECOND');
        $this->task($first, 'OWN');
        $this->task($second, 'OTHER');
        $this->login($first);
        $this->saveOrder(['OWN'])->assertOk();
        $second->update(['role_id' => 'app_programmer', 'is_root' => true]);
        $this->login($second);
        $this->getJson(self::URL.'?employeeId=FIRST')->assertOk()->assertJsonPath('data.taskIds', []);
        $this->saveOrder(['OTHER', 'OWN'])->assertConflict();
        $this->expectOrder();
        $this->saveOrder(['OTHER'])->assertOk();
        $this->login($first);
        $this->expectOrder(['OWN'], 1);
        $first->employee->update(['data' => ['archivedAt' => '2026-11-02'] + $first->employee->data]);
        $this->login($first);
        $this->getJson(self::URL)->assertForbidden();
        $this->saveOrder(['OWN'], 1)->assertForbidden();
    }

    public function test_switching_accounts_or_relinking_a_user_cannot_pass_priorities_to_the_next_employee(): void
    {
        $first = $this->employee('FIRST');
        $root = $this->employee('ROOT', 'الإدارة');
        $root->update(['role_id' => 'app_programmer', 'is_root' => true]);
        $this->task($first, 'OWN');
        $this->login($first);
        $this->saveOrder(['OWN'])->assertOk();
        $this->getJson(self::URL, ['X-Mosh-Account' => $root->id])->assertConflict();
        $this->postJson(self::URL, ['taskIds' => [], 'version' => 1], ['X-Mosh-Account' => $root->id])->assertConflict();
        $this->expectOrder(['OWN'], 1);
        $this->login($root);
        Employee::create(['id' => 'SECOND', 'department' => 'التصميم',
            'data' => ['name' => 'SECOND', 'department' => 'التصميم', 'active' => true]]);
        $this->patchJson('/api/users/'.$first->id, ['_version' => 1, 'employeeId' => 'SECOND'])->assertOk();
        $this->login($first);
        $this->expectOrder();
        $this->saveOrder(['OWN'])->assertConflict();
        $this->task($first->fresh(), 'NEW-OWN');
        $this->saveOrder(['NEW-OWN'])->assertOk();
        $this->login($root);
        $this->deleteJson('/api/users/'.$first->id, ['_version' => 2])->assertOk();
        $this->assertFalse(Setting::where('id', 'like', '%received_order:%')->exists());
    }

    public function test_invalid_payloads_and_other_lanes_do_not_overwrite_an_order(): void
    {
        $user = $this->employee('DESIGN');
        $this->login($user);
        $this->task($user, 'D');
        $this->saveOrder(['D'])->assertOk();
        $body = ['taskIds' => ['D'], 'version' => 1];
        foreach ([['taskIds' => ['D', 'D']], ['taskIds' => [1]], ['taskIds' => ['key' => 'D']],
            ['version' => '1'], ['version' => -1], ['employeeId' => 'OTHER']] as $extra) {
            $this->postJson(self::URL, $extra + $body)->assertUnprocessable();
        }
        $this->task($user, 'HELD', ['employeeState' => 'paused']);
        WorkPresence::create(['id' => 'id:DESIGN', 'employee_id' => 'DESIGN',
            'data' => ['employeeId' => 'DESIGN', 'mode' => 'break', 'breakSlots' => ['HELD']]]);
        foreach (['HELD', 'MISSING'] as $id) $this->saveOrder(['D', $id], 1)->assertConflict();
        foreach ([['employeeState' => 'new'], ['employeeState' => 'submitted'], ['employeeState' => 'finished'],
            ['employeeState' => 'paused', 'returnedForRevision' => true], ['archivedAt' => '2026-12-01'],
            ['deletedAt' => '2026-12-01'], ['followUp' => ['stage' => 'opinion']], ['socialFlow' => ['stage' => 'opinion']],
            ['followUp' => ['stage' => 'published']], ['sharedTeamContainer' => true]] as $i => $extra) {
            $this->task($user, 'NO-'.$i, $extra);
            $this->saveOrder(['D', 'NO-'.$i], 1)->assertConflict();
        }
        $this->expectOrder(['D'], 1);
    }

    public function test_long_queue_survives_batch_boundaries_in_personal_priority_order(): void
    {
        $user = $this->employee('DESIGN');
        $this->login($user);
        $ids = [];
        for ($i = 0; $i < 275; $i++) $ids[] = $this->task($user, 'D-'.$i)->id;
        $ids = array_reverse($ids);
        $this->saveOrder($ids)->assertOk();
        $this->expectOrder($ids, 1);
    }
}
