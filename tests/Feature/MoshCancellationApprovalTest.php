<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Employee;
use App\Models\Setting;
use App\Models\Task;
use App\Models\User;
use App\Services\R34\Hierarchy;
use App\Support\R19Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class MoshCancellationApprovalTest extends TestCase
{
    use RefreshDatabase;

    private const APPROVALS = '/api/r34/cancellations';
    private const ARCHIVE = '/api/r34/cancelled-tasks';
    private const DEPARTMENT = 'التصميم';

    private User $manager;
    private User $generalManager;
    private User $executive;
    private User $otherAdministrator;
    private User $worker;

    public function createApplication()
    {
        $app = parent::createApplication();
        $config = $app->make('config');
        if (
            !$app->environment('testing')
            || $config->get('database.default') !== 'sqlite'
            || $config->get('database.connections.sqlite.database') !== ':memory:'
            || $config->get('database.connections.sqlite.url')
        ) {
            throw new \RuntimeException('This test requires an isolated in-memory SQLite testing database.');
        }

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfSecond());
        $this->seed();
        Customer::create([
            'id' => 'QA-CANCEL-CUSTOMER',
            'data' => ['name' => 'Cancellation Test Customer'],
        ]);

        $this->manager = $this->account('manager', 'role_manager', self::DEPARTMENT);
        $this->generalManager = $this->account('gm', 'role_admin', 'الإدارة');
        $this->executive = $this->account('executive', 'role_employee', 'الإدارة');
        $this->otherAdministrator = $this->account('other-admin', 'role_admin', 'الإدارة');
        $this->worker = $this->account('worker', 'role_employee', self::DEPARTMENT);

        Setting::findOrFail('department-managers')->update([
            'value' => [self::DEPARTMENT => $this->manager->employee_id],
        ]);
        R19Store::put(Hierarchy::KEY, [
            'enabled' => true,
            'generalManagerId' => $this->generalManager->employee_id,
            'executiveId' => $this->executive->employee_id,
            'reportsTo' => [
                $this->manager->employee_id => $this->executive->employee_id,
                $this->executive->employee_id => $this->generalManager->employee_id,
            ],
        ], 0);
    }

    public function test_account_request_waits_for_an_independent_approver_and_replays_once(): void
    {
        $task = $this->task('approval');
        $initialDocument = $task->document();

        $this->signIn($this->worker);
        $this->postJson(self::APPROVALS, $this->requestPayload($task))
            ->assertForbidden();

        $this->signIn($this->manager);
        $approval = $this->postJson(self::APPROVALS, $this->requestPayload($task))
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.canApprove', false)
            ->assertJsonPath('data.canReject', false)
            ->assertJsonPath('data.canReadCode', false)
            ->assertJsonPath('data.approvalMode', 'account')
            ->json('data');
        $url = self::APPROVALS.'/'.$approval['id'].'/approve';

        $this->assertSame($initialDocument, $task->fresh()->document());
        $this->postJson(self::APPROVALS, $this->requestPayload($task))
            ->assertCreated()
            ->assertJsonPath('data.id', $approval['id']);
        $this->postJson($url, ['requestId' => 'approval-by-requester'])
            ->assertForbidden();

        $this->signIn($this->otherAdministrator);
        $items = $this->getJson(self::APPROVALS)->assertOk()->json('data.items');
        $this->assertNotContains($approval['id'], array_column($items, 'id'));
        $this->postJson($url, ['requestId' => 'approval-by-other-admin'])
            ->assertForbidden();

        $this->signIn($this->generalManager);
        $this->getJson(self::APPROVALS)->assertOk()
            ->assertJsonFragment(['id' => $approval['id'], 'canApprove' => true, 'canReject' => true]);

        $this->signIn($this->executive);
        $this->getJson(self::APPROVALS)->assertOk()
            ->assertJsonFragment(['id' => $approval['id'], 'canApprove' => true, 'canReject' => true]);
        $decision = $this->postJson($url, ['requestId' => 'approval-by-executive'])
            ->assertOk()->assertJsonPath('data.request.status', 'approved')->json('data.task');
        $this->assertSame($task->id, $decision['id']);
        $this->assertArrayNotHasKey('notes', $decision);

        $cancelled = $task->fresh();
        $this->assertSame('cancelled', $cancelled->status);
        $this->assertSame('cancelled', $cancelled->document()['status']);
        $this->assertOriginalTaskDetails($initialDocument, $cancelled->document());
        $this->postJson($url, ['requestId' => 'approval-by-executive'])
            ->assertOk()->assertJsonPath('data.request.status', 'approved');
        $this->assertSame($cancelled->document(), $task->fresh()->document());

        $this->signIn($this->generalManager);
        $this->postJson($url, ['requestId' => 'approval-by-general-manager-after-executive'])
            ->assertConflict();
        $this->getJson(self::ARCHIVE)->assertOk()
            ->assertJsonPath('data.canRestore', true)
            ->assertJsonFragment(['id' => $task->id, 'status' => 'cancelled']);
    }

    public function test_general_manager_can_reject_without_changing_the_task(): void
    {
        $task = $this->task('rejection');
        $initialDocument = $task->document();

        $this->signIn($this->manager);
        $approvalId = $this->postJson(self::APPROVALS, $this->requestPayload($task))
            ->assertCreated()->json('data.id');
        $url = self::APPROVALS.'/'.$approvalId;
        $payload = ['reason' => 'This work should continue.', 'requestId' => 'reject-by-gm'];

        $this->postJson($url.'/reject', $payload)->assertForbidden();

        $this->signIn($this->generalManager);
        $this->postJson($url.'/reject', $payload)->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejectReason', $payload['reason']);
        $this->assertSame($initialDocument, $task->fresh()->document());

        $this->signIn($this->executive);
        $this->postJson($url.'/approve', ['requestId' => 'approve-after-reject'])
            ->assertConflict();
        $this->assertSame($initialDocument, $task->fresh()->document());
    }

    public function test_legacy_client_can_finish_an_executive_code_request(): void
    {
        $task = $this->task('legacy-code');
        $payload = $this->requestPayload($task);
        unset($payload['approvalMode']);

        $this->signIn($this->manager);
        $approval = $this->postJson(self::APPROVALS, $payload)->assertCreated()
            ->assertJsonPath('data.canConfirm', true)
            ->assertJsonPath('data.canReadCode', false)
            ->json('data');
        $url = self::APPROVALS.'/'.$approval['id'];
        $this->getJson($url.'/code')->assertForbidden();

        $this->signIn($this->generalManager);
        $this->getJson($url.'/code')->assertForbidden();
        $this->postJson($url.'/approve', ['requestId' => 'wrong-legacy-approval-mode'])
            ->assertForbidden();

        $this->signIn($this->executive);
        $code = $this->getJson($url.'/code')->assertOk()->json('data.code');
        $this->assertMatchesRegularExpression('/^[0-9]{5}$/D', $code);

        $this->signIn($this->manager);
        $this->postJson($url.'/confirm', ['code' => $code, 'requestId' => 'confirm-legacy-code'])
            ->assertOk()->assertJsonPath('data.request.status', 'approved');
        $this->assertSame('cancelled', $task->fresh()->status);
    }

    public function test_legacy_subtask_keeps_its_parent_when_archived_and_restored(): void
    {
        $this->signIn($this->generalManager);
        $parent = $this->task('parent');
        $child = $this->task('child');
        $child->update(['parent_id' => $parent->id]);
        $command = fn (Task $task, string $key) => [
            'taskId' => $task->id, '_version' => $task->fresh()->version,
            'reason' => 'Archive test', 'requestId' => $key,
        ];

        $this->postJson(self::ARCHIVE.'/cancel', $command($parent, 'parent-first'))->assertConflict();
        $this->postJson(self::ARCHIVE.'/cancel', $command($child, 'archive-child'))->assertOk();
        $this->assertSame($parent->id, $child->fresh()->parent_id);
        $this->postJson(self::ARCHIVE.'/cancel', $command($parent, 'archive-parent'))->assertOk();
        $this->postJson(self::ARCHIVE.'/restore', $command($child, 'child-first'))->assertConflict();
        $this->postJson(self::ARCHIVE.'/restore', $command($parent, 'restore-parent'))->assertOk();
        $this->postJson(self::ARCHIVE.'/restore', $command($child, 'restore-child'))->assertOk();
        $this->assertSame($parent->id, $child->fresh()->parent_id);
        $this->getJson('/api/task-views/family/'.$parent->id)->assertOk()
            ->assertJsonFragment(['parentTaskId' => $parent->id]);
    }

    public function test_only_configured_general_manager_can_cancel_and_restore_a_running_task(): void
    {
        $task = $this->task('restore');
        $initialDocument = $task->document();

        $this->signIn($this->worker);
        $this->patchJson('/api/tasks/'.$task->id, [
            '_version' => $task->version,
            'employeeState' => 'working',
        ])->assertOk()->assertJsonPath('data.workTiming.activeStartedAt', now()->getTimestampMs());
        $this->travel(90)->seconds();
        $working = $task->fresh();

        $cancel = [
            'taskId' => $task->id,
            '_version' => $working->version,
            'reason' => 'Stop this work for review.',
            'requestId' => 'cancel-running-task',
        ];

        foreach ([$this->manager, $this->executive, $this->otherAdministrator] as $account) {
            $this->signIn($account);
            $this->postJson(self::ARCHIVE.'/cancel', $cancel)->assertForbidden();
        }

        $this->signIn($this->generalManager);
        $this->postJson(self::ARCHIVE.'/cancel', array_replace($cancel, [
            '_version' => $working->version - 1,
            'requestId' => 'cancel-stale-version',
        ]))->assertConflict();
        $this->assertSame($working->document(), $task->fresh()->document());

        $this->postJson(self::ARCHIVE.'/cancel', $cancel)->assertOk();
        $cancelled = $task->fresh();
        $cancelledDocument = $cancelled->document();
        $timing = $cancelledDocument['workTiming'];
        $this->assertSame('cancelled', $cancelled->status);
        $this->assertOriginalTaskDetails($initialDocument, $cancelledDocument);
        $this->assertSame(0, $timing['activeStartedAt']);
        $this->assertSame(90000, $timing['totalMs']);
        $this->assertCount(1, $timing['sessions']);

        $this->postJson(self::ARCHIVE.'/cancel', $cancel)->assertOk();
        $this->assertSame($cancelledDocument, $task->fresh()->document());
        $this->getJson(self::ARCHIVE)->assertOk()
            ->assertJsonPath('data.canRestore', true)
            ->assertJsonFragment(['id' => $task->id, 'status' => 'cancelled']);

        $restore = [
            'taskId' => $task->id,
            '_version' => $cancelled->version,
            'reason' => 'Work can continue again.',
            'requestId' => 'restore-running-task',
        ];
        foreach ([$this->executive, $this->otherAdministrator] as $account) {
            $this->signIn($account);
            $this->getJson(self::ARCHIVE)->assertOk()->assertJsonPath('data.canRestore', false);
            $this->postJson(self::ARCHIVE.'/restore', $restore)->assertForbidden();
        }

        $this->travel(20)->minutes();
        $this->signIn($this->generalManager);
        $this->postJson(self::ARCHIVE.'/restore', $restore)->assertOk();
        $restored = $task->fresh();
        $restoredDocument = $restored->document();
        $this->assertSame($working->status, $restored->status);
        $this->assertSame('paused', $restoredDocument['employeeState']);
        $this->assertOriginalTaskDetails($initialDocument, $restoredDocument);
        $this->assertSame(0, $restoredDocument['workTiming']['activeStartedAt']);
        $this->assertSame(90000, $restoredDocument['workTiming']['totalMs']);
        $this->assertSame($timing['sessions'], $restoredDocument['workTiming']['sessions']);

        $this->postJson(self::ARCHIVE.'/restore', $restore)->assertOk();
        $this->assertSame($restoredDocument, $task->fresh()->document());
        $archive = $this->getJson(self::ARCHIVE)->assertOk()->json('data.items');
        $this->assertNotContains($task->id, array_column($archive, 'id'));

        $this->signIn($this->worker);
        $this->patchJson('/api/tasks/'.$task->id, [
            '_version' => $restored->version,
            'employeeState' => 'working',
        ])->assertOk()
            ->assertJsonPath('data.workTiming.activeStartedAt', now()->getTimestampMs())
            ->assertJsonPath('data.workTiming.totalMs', 90000);
    }

    private function account(string $label, string $role, string $department): User
    {
        $employee = Employee::create([
            'id' => 'QA-CANCEL-EMP-'.$label,
            'department' => $department,
            'data' => [
                'name' => 'QA '.$label,
                'department' => $department,
                'active' => true,
                'employmentStatus' => 'active',
            ],
        ]);

        return User::create([
            'id' => 'qa-cancel-user-'.$label,
            'name' => $employee->data['name'],
            'username' => 'qa_cancel_'.$label,
            'role_id' => $role,
            'employee_id' => $employee->id,
            'department' => $department,
            'password' => 'Local-Synthetic-QA-only-password!',
            'active' => true,
            'is_root' => false,
            'must_change' => false,
            'data' => [],
        ])->refresh();
    }

    private function task(string $label): Task
    {
        $id = 'QA-CANCEL-TASK-'.$label;
        return Task::create([
            'id' => $id,
            'status' => 'in_progress',
            'department' => self::DEPARTMENT,
            'employee_id' => $this->worker->employee_id,
            'customer_id' => 'QA-CANCEL-CUSTOMER',
            'data' => [
                'id' => $id,
                'title' => 'Cancellation Test Task',
                'customer' => 'Cancellation Test Customer',
                'customerId' => 'QA-CANCEL-CUSTOMER',
                'status' => 'in_progress',
                'employeeState' => 'new',
                'department' => self::DEPARTMENT,
                'assigneeId' => $this->worker->employee_id,
                'assignee' => $this->worker->name,
                'description' => 'Preserve the task description.',
                'notes' => 'Preserve the task notes.',
            ],
        ])->refresh();
    }

    private function requestPayload(Task $task): array
    {
        return [
            'taskId' => $task->id,
            'reason' => 'The task is no longer needed.',
            'requestId' => 'request-'.$task->id,
            'approvalMode' => 'account',
        ];
    }

    private function signIn(User $user): void
    {
        $this->actingAs($user)->withSession([
            'auth_version' => $user->auth_version,
            'last_activity' => time(),
        ]);
    }

    private function assertOriginalTaskDetails(array $before, array $after): void
    {
        foreach (['id', 'title', 'department', 'assigneeId', 'customer', 'customerId', 'description', 'notes'] as $field) {
            $this->assertSame($before[$field], $after[$field], $field);
        }
    }
}
