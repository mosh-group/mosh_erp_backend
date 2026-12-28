<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Invoice;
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

    public function test_archive_projects_legacy_links_only_between_visible_cancelled_tasks(): void
    {
        $parent = $this->task('private-parent');
        $child = $this->task('legacy-child');
        $child->update(['parent_id' => $parent->id, 'status' => 'cancelled',
            'data' => ['status' => 'cancelled'] + $child->data]);
        $archive = fn () => array_column($this->getJson(self::ARCHIVE)->assertOk()->json('data.items'), null, 'id');

        $this->signIn($this->generalManager);
        $this->assertArrayNotHasKey('parentTaskId', $archive()[$child->id]);
        $department = 'التصوير';
        $parent->update(['department' => $department, 'status' => 'canceled', 'data' => [
            'department' => $department, 'status' => 'canceled',
        ] + $parent->data]);
        $this->assertSame($parent->id, $archive()[$child->id]['parentTaskId']);
        $this->assertArrayNotHasKey('parentTaskId', $child->fresh()->data);

        $this->manager->update(['data' => [
            'moduleOverrides' => [User::departmentApp($department) => ['details' => false]],
        ]]);
        $this->signIn($this->manager);
        $limited = $archive();
        $this->assertArrayNotHasKey($parent->id, $limited);
        $this->assertArrayNotHasKey('parentTaskId', $limited[$child->id]);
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

    public function test_confirmed_archive_includes_only_active_descendants_and_stops_their_clocks_once(): void
    {
        $ancestor = $this->task('ancestor');
        $parent = $this->child($ancestor, 'parent');
        $sibling = $this->child($ancestor, 'sibling');
        $legacy = $this->task('column-only');
        $legacy->update(['parent_id' => $parent->id]);
        $nested = $this->child($legacy, 'document-only');
        $nested->update(['parent_id' => null]);
        $running = $this->child($parent, 'running');
        $archived = $this->child($parent, 'already-archived');
        $archived->update(['status' => 'cancelled', 'data' => [
            'status' => 'cancelled', 'cancellation' => ['reason' => 'Earlier reason'],
        ] + $archived->data]);

        $this->signIn($this->worker);
        $this->patchJson('/api/tasks/'.$running->id, [
            '_version' => $running->version, 'employeeState' => 'working',
        ])->assertOk();
        $this->travel(90)->seconds();
        $this->signIn($this->generalManager);
        $preview = $this->preview($parent);
        $children = array_column($preview['children'], null, 'id');
        $this->assertEqualsCanonicalizing([$legacy->id, $nested->id, $running->id], array_keys($children));
        $this->assertSame(1, $children[$legacy->id]['depth']);
        $this->assertSame(2, $children[$nested->id]['depth']);
        $this->assertSame($legacy->id, $children[$nested->id]['parentTaskId']);
        $this->assertSame($nested->data['title'], $children[$nested->id]['title']);
        $this->assertArrayNotHasKey('notes', $children[$nested->id]);
        $this->assertNotEmpty($preview['token']);
        $this->assertSame($parent->id, $this->preview($legacy)['parentTaskId']);
        $this->assertNull($this->preview($nested)['token']);

        $command = $this->cancelCommand($parent, $preview['token'], 'archive-tree');
        $ids = [$parent->id, $legacy->id, $nested->id, $running->id];
        $response = $this->postJson(self::ARCHIVE.'/cancel', $command)->assertOk()
            ->assertJsonPath('data.task.id', $parent->id)->json('data');
        $this->assertEqualsCanonicalizing($ids, $response['cancelledIds']);
        $after = Task::findMany($ids)->keyBy('id');
        $this->postJson(self::ARCHIVE.'/cancel', $command)->assertOk()
            ->assertJsonPath('data.cancelledIds', $response['cancelledIds']);
        $this->assertSame($parent->id, $legacy->fresh()->parent_id);
        foreach ([$parent, $legacy, $nested, $running] as $task) {
            $row = $task->fresh();
            $this->assertSame($after[$task->id]->document(), $row->document());
            $this->assertSame('cancelled', $row->status);
            $this->assertSame('cancelled', $row->data['status']);
            $this->assertOriginalTaskDetails($task->document(), $row->document());
            $this->assertSame($command['reason'], $row->data['cancellation']['reason']);
            $this->assertSame($this->generalManager->id, $row->data['cancellation']['executedById']);
        }
        $timing = $running->fresh()->data['workTiming'];
        $this->assertSame(0, $timing['activeStartedAt']);
        $this->assertSame(90000, $timing['totalMs']);
        $this->assertCount(1, $timing['sessions']);
        $events = AuditEvent::where('resource', 'task-cancellation')->where('action', 'archived')->get();
        $this->assertEqualsCanonicalizing($ids, $events->pluck('record_id')->all());
        $this->assertCount(1, $events->pluck('transaction_id')->unique());
        foreach ([$ancestor, $sibling, $archived] as $untouched) {
            $this->assertSame($untouched->document(), $untouched->fresh()->document());
        }
    }

    public function test_consent_expires_when_a_descendant_is_added_removed_or_edited(): void
    {
        $this->signIn($this->generalManager);
        $parent = $this->task('changed-parent');
        $child = $this->child($parent, 'changed-child');
        $command = fn (string $key) => $this->cancelCommand($parent, $this->preview($parent)['token'], $key);
        $detach = static fn (Task $task) => $task->update([
            'parent_id' => null, 'data' => array_diff_key($task->data, ['parentTaskId' => true]),
        ]);
        $beforeAddition = $command('before-addition');
        $nested = $this->child($child, 'added');
        $this->postJson(self::ARCHIVE.'/cancel', $beforeAddition)->assertConflict();
        $beforeRemoval = $command('before-removal');
        $detach($nested);
        $this->postJson(self::ARCHIVE.'/cancel', $beforeRemoval)->assertConflict();
        $beforeEdit = $command('before-edit');
        $child->increment('version');
        $this->postJson(self::ARCHIVE.'/cancel', $beforeEdit)->assertConflict();
        $beforeLastRemoval = $command('before-last-removal');
        $detach($child);
        $this->postJson(self::ARCHIVE.'/cancel', $beforeLastRemoval)->assertConflict();
        foreach ([$parent, $child, $nested] as $task) {
            $this->assertSame($task->document(), $task->fresh()->document());
        }
    }

    public function test_approval_displays_exact_descendants_and_uses_the_original_requester(): void
    {
        $parent = $this->task('approval-tree');
        $child = $this->child($parent, 'approval-child');
        $nested = $this->child($child, 'approval-nested');
        $this->signIn($this->manager);
        $this->postJson(self::APPROVALS, $this->requestPayload($parent))->assertConflict();
        $token = $this->preview($parent)['token'];
        $this->postJson(self::ARCHIVE.'/cancel', $this->cancelCommand($parent, $token, 'manager-direct'))
            ->assertForbidden();
        $payload = $this->requestPayload($parent) + ['cascadeToken' => $token];
        $approval = $this->postJson(self::APPROVALS, $payload)->assertCreated()->json('data');
        $this->assertEqualsCanonicalizing([$child->id, $nested->id], array_column($approval['cascadeChildren'], 'id'));
        $this->assertSame($nested->document(), $nested->fresh()->document());
        $this->signIn($this->generalManager);
        $this->getJson(self::APPROVALS)->assertOk()
            ->assertJsonPath('data.items.0.cascadeChildren', $approval['cascadeChildren']);
        $this->postJson(self::APPROVALS.'/'.$approval['id'].'/approve', [
            'requestId' => 'approve-without-preview',
        ])->assertConflict();
        $this->assertSame('in_progress', $child->fresh()->status);
        $decision = $this->postJson(self::APPROVALS.'/'.$approval['id'].'/approve', [
            'requestId' => 'approve-tree', 'confirmCascade' => true,
        ])->assertOk()->assertJsonPath('data.request.status', 'approved')->json('data');
        $this->assertEqualsCanonicalizing([$parent->id, $child->id, $nested->id], $decision['cancelledIds']);
        foreach ([$parent, $child, $nested] as $task) {
            $row = $task->fresh();
            $this->assertSame('cancelled', $row->status);
            $this->assertSame($this->manager->id, $row->data['cancellation']['requestedById']);
            $this->assertSame($this->generalManager->id, $row->data['cancellation']['executedById']);
        }
    }

    public function test_a_pending_approval_cannot_archive_a_changed_tree(): void
    {
        $parent = $this->task('pending-parent');
        $child = $this->child($parent, 'pending-child');
        $this->signIn($this->manager);
        $approvalId = $this->postJson(self::APPROVALS, $this->requestPayload($parent) + [
            'cascadeToken' => $this->preview($parent)['token'],
        ])->assertCreated()->json('data.id');
        $nested = $this->child($child, 'new-after-request');
        $this->signIn($this->generalManager);
        $this->postJson(self::APPROVALS.'/'.$approvalId.'/approve', [
            'requestId' => 'reject-changed-tree', 'confirmCascade' => true,
        ])->assertConflict();
        $this->getJson(self::APPROVALS)->assertOk()
            ->assertJsonFragment(['id' => $approvalId, 'status' => 'invalidated']);
        foreach ([$parent, $child, $nested] as $task) {
            $this->assertSame($task->document(), $task->fresh()->document());
        }
    }

    public function test_worker_cannot_obtain_cancellation_preview_or_use_manager_consent(): void
    {
        $parent = $this->task('worker-parent');
        $child = $this->child($parent, 'worker-child');
        $this->signIn($this->generalManager);
        $token = $this->preview($parent)['token'];
        $this->signIn($this->worker);
        $res = $this->getJson('/api/r34/chat?taskId='.$parent->id.'&cancellationPreview=1');
        $this->assertContains($res->status(), [200, 403]);
        $this->assertNull($res->json('data.cancellationPreview'));
        $res->assertJsonMissing(['id' => $child->id]);
        $this->postJson(self::APPROVALS, $this->requestPayload($parent) + ['cascadeToken' => $token])
            ->assertForbidden();
        $this->postJson(self::ARCHIVE.'/cancel', $this->cancelCommand($parent, $token, 'worker-archive'))
            ->assertForbidden();
    }

    public function test_manager_cannot_preview_or_request_an_archive_containing_a_private_task(): void
    {
        $parent = $this->task('visible-parent');
        $child = $this->child($parent, 'private-child');
        $department = 'التصوير';
        $photographer = $this->account('photographer', 'role_employee', $department);
        $child->update(['department' => $department, 'employee_id' => $photographer->employee_id, 'data' => [
            'department' => $department, 'assigneeId' => $photographer->employee_id,
            'assignee' => $photographer->name, 'title' => 'Private task title',
        ] + $child->data]);
        $this->manager->update(['data' => [
            'moduleOverrides' => [User::departmentApp($department) => ['details' => false]],
        ]]);
        $this->signIn($this->generalManager);
        $token = $this->preview($parent)['token'];
        $this->assertNotEmpty($token);
        $this->signIn($this->manager);
        $this->getJson('/api/r34/chat?taskId='.$child->id)->assertForbidden();
        $preview = $this->preview($parent);
        $this->assertNotEmpty($preview['blockedReason']);
        $this->assertNull($preview['token']);
        $this->assertStringNotContainsString($child->id, json_encode($preview));
        $this->assertStringNotContainsString($child->data['title'], json_encode($preview));
        $response = $this->postJson(self::APPROVALS, $this->requestPayload($parent) + ['cascadeToken' => $token]);
        $this->assertContains($response->status(), [403, 409]);
        $this->assertStringNotContainsString($child->id, $response->getContent());
        $this->getJson(self::APPROVALS)->assertOk()->assertJsonCount(0, 'data.items');
    }

    public function test_executive_code_confirms_the_same_tree_the_manager_reviewed(): void
    {
        $parent = $this->task('code-parent');
        $child = $this->child($parent, 'code-child');
        $this->signIn($this->manager);
        $payload = $this->requestPayload($parent);
        $payload['approvalMode'] = 'code';
        $payload['cascadeToken'] = $this->preview($parent)['token'];
        $approval = $this->postJson(self::APPROVALS, $payload)->assertCreated()
            ->assertJsonPath('data.cascadeChildren.0.id', $child->id)->json('data');
        $url = self::APPROVALS.'/'.$approval['id'];
        $this->signIn($this->executive);
        $code = $this->getJson($url.'/code')->assertOk()->json('data.code');
        $this->signIn($this->manager);
        $decision = $this->postJson($url.'/confirm', ['code' => $code, 'requestId' => 'confirm-code-tree', 'confirmCascade' => true])
            ->assertOk()->assertJsonPath('data.request.status', 'approved')->json('data');
        $this->assertEqualsCanonicalizing([$parent->id, $child->id], $decision['cancelledIds']);
        $this->assertSame('cancelled', $parent->fresh()->status);
        $this->assertSame('cancelled', $child->fresh()->status);
    }

    public function test_invoiced_descendant_blocks_entire_archive(): void
    {
        $parent = $this->task('invoice-parent');
        $child = $this->child($parent, 'invoice-child');
        $nested = $this->child($child, 'invoice-nested');
        $this->signIn($this->generalManager);
        $payload = $this->cancelCommand($parent, $this->preview($parent)['token'], 'invoiced-tree');
        $nested->update(['data' => ['finance21InvoiceId' => 'INV:123'] + $nested->data]);
        $this->assertNotEmpty($this->preview($parent)['blockedReason']);
        $this->postJson(self::ARCHIVE.'/cancel', $payload)->assertConflict();
        foreach ([$parent, $child, $nested] as $task) {
            $this->assertSame($task->document(), $task->fresh()->document());
        }
        $this->assertFalse(AuditEvent::where('resource', 'task-cancellation')->where('action', 'archived')->exists());
    }

    public function test_a_draft_invoice_blocks_the_group_until_the_invoice_is_cancelled(): void
    {
        $this->signIn($this->generalManager);
        $parent = $this->task('draft-parent');
        $child = $this->child($parent, 'draft-child');
        $command = $this->cancelCommand($parent, $this->preview($parent)['token'], 'draft-invoice');
        $invoice = Invoice::create(['id' => 'qa-draft', 'data' => [
            'finance21' => ['status' => 'draft', 'taskIds' => [$child->id]],
        ]]);
        $this->assertNotEmpty($this->preview($parent)['blockedReason']);
        $this->postJson(self::ARCHIVE.'/cancel', $command)->assertConflict();
        $this->assertSame($child->document(), $child->fresh()->document());
        $invoice->update(['data' => ['finance21' => ['status' => 'cancelled', 'taskIds' => [$child->id]]]]);
        $this->postJson(self::ARCHIVE.'/cancel', $command)->assertOk();
    }

    public function test_late_parent_failure_rolls_back_subtasks_and_audit_entries(): void
    {
        $this->signIn($this->generalManager);
        $parent = $this->task('rollback-parent');
        $child = $this->child($parent, 'rollback-child');
        $nested = $this->child($child, 'rollback-grandchild');
        $seen = [];
        Task::updated(function (Task $row) use ($parent, &$seen) {
            $seen[] = $row->id;
            if ($row->id === $parent->id) abort(409, 'Simulate a failed parent write.');
        });
        $this->postJson(self::ARCHIVE.'/cancel', $this->cancelCommand(
            $parent, $this->preview($parent)['token'], 'late-failure'
        ))->assertConflict();
        $this->assertSame([$nested->id, $child->id, $parent->id], $seen);
        foreach ([$parent, $child, $nested] as $task) {
            $this->assertSame($task->document(), $task->fresh()->document());
        }
        $this->assertFalse(AuditEvent::where('resource', 'task-cancellation')->where('action', 'archived')->exists());
    }

    public function test_deleted_container_is_left_intact_but_its_live_descendants_are_included(): void
    {
        $parent = $this->task('deleted-parent');
        $team = $this->child($parent, 'deleted-container');
        $member = $this->child($team, 'live-member');
        $team->update(['data' => ['deletedAt' => now()->toIso8601String()] + $team->data]);
        $this->signIn($this->generalManager);
        $preview = $this->preview($parent);
        $this->assertSame([$member->id], array_column($preview['children'], 'id'));
        $this->postJson(self::ARCHIVE.'/cancel', $this->cancelCommand(
            $parent, $preview['token'], 'cancel-through-container'
        ))->assertOk();
        $this->assertSame($team->document(), $team->fresh()->document());
        $this->assertSame('cancelled', $member->fresh()->status);
    }

    public function test_conflicting_parent_links_or_a_cycle_never_select_another_branch(): void
    {
        $this->signIn($this->generalManager);
        $parent = $this->task('links');
        $other = $this->task('unrelated');
        $child = $this->child($parent, 'conflicting');
        $command = $this->cancelCommand($parent, $this->preview($parent)['token'], 'conflicting-parents');
        $child->update(['parent_id' => $other->id]);
        foreach ([$parent, $other] as $task) {
            $this->assertNotEmpty($this->preview($task)['blockedReason']);
        }
        $this->postJson(self::ARCHIVE.'/cancel', $command)->assertConflict();
        $child->update(['parent_id' => $parent->id]);
        $parent->update(['parent_id' => $child->id]);
        $this->assertNotEmpty($this->preview($parent)['blockedReason']);
        $this->postJson(self::ARCHIVE.'/cancel', $command)->assertConflict();
        $this->assertSame('in_progress', $child->fresh()->status);
        $this->assertSame($other->document(), $other->fresh()->document());
    }

    public function test_pending_child_request_is_invalidated_only_for_the_archived_group(): void
    {
        $parent = $this->task('pending-child-root');
        $child = $this->child($parent, 'requested-child');
        $other = $this->task('other-pending');
        $this->signIn($this->manager);
        foreach ([$child, $other] as $task) $this->postJson(self::APPROVALS, $this->requestPayload($task))->assertCreated();
        $this->signIn($this->generalManager);
        $this->postJson(self::ARCHIVE.'/cancel', $this->cancelCommand(
            $parent, $this->preview($parent)['token'], 'cancel-group-pending'
        ))->assertOk();
        $this->getJson(self::APPROVALS)->assertOk()
            ->assertJsonFragment(['taskId' => $child->id, 'status' => 'invalidated'])
            ->assertJsonFragment(['taskId' => $other->id, 'status' => 'pending']);
    }

    public function test_group_request_cannot_be_approved_after_the_requester_loses_authority(): void
    {
        $parent = $this->task('revocation-root');
        $child = $this->child($parent, 'revocation-child');
        $this->signIn($this->manager);
        $approvalId = $this->postJson(self::APPROVALS, $this->requestPayload($parent) + [
            'cascadeToken' => $this->preview($parent)['token'],
        ])->assertCreated()->json('data.id');
        Setting::findOrFail('department-managers')->update(['value' => [self::DEPARTMENT => $this->worker->employee_id]]);
        $this->signIn($this->manager->fresh());
        $this->getJson(self::APPROVALS)->assertOk()->assertJsonMissingPath('data.items.0.cascadeChildren');
        $this->signIn($this->generalManager);
        $this->postJson(self::APPROVALS.'/'.$approvalId.'/approve', [
            'requestId' => 'requester-changed', 'confirmCascade' => true,
        ])->assertConflict();
        $this->assertSame($child->document(), $child->fresh()->document());
    }

    public function test_team_review_and_completed_children_archive_together_without_losing_delivery(): void
    {
        $this->signIn($this->generalManager);
        $parent = $this->task('team-root');
        $team = $this->child($parent, 'team-container');
        $team->update(['status' => 'shared_container', 'data' => [
            'status' => 'shared_container', 'sharedTeamContainer' => true, 'sharedDepartment' => self::DEPARTMENT,
        ] + $team->data]);
        $done = $this->child($team, 'team-completed');
        $done->update(['status' => 'completed', 'data' => [
            'status' => 'completed', 'employeeState' => 'finished', 'completedAt' => now()->toIso8601String(),
            'workChat' => [['id' => 'qa-chat', 'text' => 'Final delivery.']],
        ] + $done->data]);
        $review = $this->child($team, 'team-review');
        $review->update(['data' => ['employeeState' => 'submitted'] + $review->data]);
        $preview = $this->preview($parent);
        $this->assertCount(3, $preview['children']);
        $this->postJson(self::ARCHIVE.'/cancel', $this->cancelCommand(
            $parent, $preview['token'], 'team-archive'
        ))->assertOk()->assertJsonCount(4, 'data.cancelledIds');
        foreach ([$parent, $team, $done, $review] as $task) {
            $archived = $task->fresh();
            $this->assertSame('cancelled', $archived->status);
            $this->assertSame($parent->id, $archived->data['cancellation']['cascadeRootId']);
            $this->assertSame($task->data['employeeState'], $archived->data['cancellation']['priorEmployeeState']);
        }
        foreach ([$parent, $team, $done] as $task) {
            $this->postJson(self::ARCHIVE.'/restore', [
                'taskId' => $task->id, '_version' => $task->fresh()->version,
                'requestId' => 'restore-'.$task->id, 'reason' => 'Undo test cancellation.',
            ])->assertOk();
            $this->assertSame($task->status, $task->fresh()->status);
        }
        $this->assertSame('finished', $done->fresh()->data['employeeState']);
        $this->assertSame($done->data['workChat'], $done->fresh()->data['workChat']);
        $this->assertSame($done->data['completedAt'], $done->fresh()->data['completedAt']);
        $this->assertSame('cancelled', $review->fresh()->status);
    }

    private function primaryAdmin(): User
    {
        $actor = $this->account('primary', 'app_programmer', 'الإدارة');
        $actor->update(['username' => 'mosh_admin', 'is_root' => true]);
        $this->signIn($actor->refresh());
        return $actor;
    }

    public function test_primary_admin_can_cancel_and_restore_a_priced_task_only_after_versioned_confirmation(): void
    {
        $task = $this->task('priced');
        $task->update(['status' => 'awaiting_invoice', 'department' => 'المحاسبة', 'employee_id' => null,
            'data' => ['status' => 'awaiting_invoice', 'pricingStatus' => 'approved', 'department' => 'المحاسبة',
                'employeeState' => 'finished', 'assignee' => '', 'assigneeId' => ''] + $task->data]);
        $task->refresh();
        $key = '_task_pricing_'.hash('sha256', $task->id);
        $price = ['taskId' => $task->id, 'final' => ['amount' => '125.00', 'currency' => 'USD']];
        R19Store::put($key, $price, 0);
        $this->signIn($this->generalManager);
        $this->getJson('/api/r34/chat?taskId='.$task->id.'&cancellationPreview=1')->assertOk()
            ->assertJsonPath('data.canCancelDirectly', false)->assertJsonMissingPath('data.cancellationPreview');
        $another = $this->account('other-root', 'app_programmer', 'الإدارة');
        $another->update(['is_root' => true]);
        $this->signIn($another->refresh());
        $this->postJson(self::ARCHIVE.'/cancel', ['taskId' => $task->id, '_version' => $task->version,
            'reason' => 'Cancel this task.', 'requestId' => 'other-root-cancellation'])->assertForbidden();
        $this->primaryAdmin();
        $preview = $this->preview($task);
        $this->assertNotEmpty($preview['pricingWarning']);
        $this->assertEmpty($preview['children']);
        $input = $this->cancelCommand($task, $preview['token'], 'cancel-pricing');
        $this->postJson(self::ARCHIVE.'/cancel', $input)->assertConflict();
        $input['confirmPricing'] = true;
        $this->postJson(self::ARCHIVE.'/cancel', ['reason' => '  '] + $input)->assertUnprocessable();
        $this->postJson(self::ARCHIVE.'/cancel', array_diff_key($input, ['cascadeToken' => true]))->assertConflict();
        $latest = R19Store::put($key, $price + ['reason' => 'Reviewed'], 1);
        $this->postJson(self::ARCHIVE.'/cancel', $input)->assertConflict();
        $input['cascadeToken'] = $this->preview($task)['token'];
        $this->postJson(self::ARCHIVE.'/cancel', $input)->assertOk()->assertJsonPath('data.task.status', 'cancelled');
        $this->postJson(self::ARCHIVE.'/cancel', $input)->assertOk();
        $cancelled = $task->fresh();
        $this->assertTrue($cancelled->data['cancellation']['pricingConfirmed']);
        $this->assertSame('primary-admin', $cancelled->data['cancellation']['method']);
        $this->assertSame('approved', $cancelled->data['pricingStatus']);
        $this->assertSame($latest, R19Store::get($key));
        $this->getJson('/api/r34/sales-task-billing?approved=1')->assertOk()->assertJsonCount(0, 'data.items');
        $this->assertSame(1, AuditEvent::where('resource', 'task-cancellation')->where('action', 'archived')->count());
        $this->postJson(self::ARCHIVE.'/restore', ['taskId' => $task->id, '_version' => $cancelled->version,
            'requestId' => 'restore-pricing', 'reason' => 'استعادة المهمة'])->assertOk();
        $this->assertSame('awaiting_invoice', $task->fresh()->status);
        $this->assertSame('finished', $task->fresh()->data['employeeState']);
        $this->assertSame($latest, R19Store::get($key));
    }

    public function test_primary_admin_cannot_cancel_a_funded_or_invoiced_group_even_after_preview(): void
    {
        $this->primaryAdmin();
        $task = $this->task('completed');
        $task->update(['status' => 'completed', 'data' => ['status' => 'completed', 'employeeState' => 'finished',
            'pricingStatus' => 'pending'] + $task->data]);
        $child = $this->child($task, 'funding');
        $input = ['confirmPricing' => true] + $this->cancelCommand($task, $this->preview($task)['token'], 'funded-group');
        $invoice = Invoice::create(['id' => 'qa-link', 'data' => ['finance21' => ['status' => 'posted', 'pricedTaskId' => $task->id]]]);
        $this->assertNotEmpty($this->preview($task)['blockedReason']);
        $this->assertNotEmpty($this->preview($child)['blockedReason']);
        $this->postJson(self::ARCHIVE.'/cancel', $input)->assertConflict();
        $invoice->update(['data' => ['finance21' => ['status' => 'cancelled', 'pricedTaskId' => $task->id]]]);
        $this->assertNull($this->preview($task)['blockedReason']);
        R19Store::put('_mosh_private_publishing_payment_entry_test', ['taskId' => $child->id], 0);
        $this->assertNotEmpty($this->preview($task)['blockedReason']);
        $this->postJson(self::ARCHIVE.'/cancel', $input)->assertConflict();
        $this->assertSame('completed', $task->fresh()->status);
        $this->assertSame('in_progress', $child->fresh()->status);
        $this->assertFalse(AuditEvent::where('resource', 'task-cancellation')->where('action', 'archived')->exists());
    }

    public function test_primary_admin_can_cancel_completed_work_across_departments_without_losing_delivery_on_restore(): void
    {
        $this->primaryAdmin();
        $task = $this->task('completed-root');
        $task->update(['status' => 'completed', 'data' => [
            'status' => 'completed', 'employeeState' => 'finished', 'pricingStatus' => 'pending',
        ] + $task->data]);
        $child = $this->child($task, 'sales');
        $child->update(['department' => 'المبيعات', 'employee_id' => null, 'data' => [
            'department' => 'المبيعات', 'assignee' => '', 'assigneeId' => '',
        ] + $child->data]);
        $input = ['confirmPricing' => true] + $this->cancelCommand($task, $this->preview($task)['token'], 'cancel-completed');
        $this->postJson(self::ARCHIVE.'/cancel', $input)->assertOk()->assertJsonCount(2, 'data.cancelledIds');
        $this->assertSame('cancelled', $child->fresh()->status);
        $this->postJson(self::ARCHIVE.'/restore', ['taskId' => $task->id, '_version' => $task->fresh()->version,
            'reason' => 'استعادة المهمة المكتملة', 'requestId' => 'restore-completed'])->assertOk();
        $this->assertSame('completed', $task->fresh()->status);
        $this->assertSame('finished', $task->fresh()->data['employeeState']);
        $this->assertSame('pending', $task->fresh()->data['pricingStatus']);
    }

    private function child(Task $parent, string $label): Task
    {
        $child = $this->task($label);
        $child->update(['parent_id' => $parent->id, 'data' => ['parentTaskId' => $parent->id] + $child->data]);
        return $child;
    }

    private function preview(Task $task): array
    {
        return $this->getJson('/api/r34/chat?taskId='.$task->id.'&cancellationPreview=1')->assertOk()
            ->assertJsonPath('data.cancellationPreview.rootTaskId', $task->id)
            ->assertJsonPath('data.cancellationPreview.parentTaskId', $task->parent_id ?? $task->data['parentTaskId'] ?? null)
            ->json('data.cancellationPreview');
    }

    private function cancelCommand(Task $task, string $token, string $requestId): array
    {
        return [
            'taskId' => $task->id, '_version' => $task->version, 'reason' => 'Archive this task tree.',
            'cascadeToken' => $token, 'requestId' => $requestId,
        ];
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
