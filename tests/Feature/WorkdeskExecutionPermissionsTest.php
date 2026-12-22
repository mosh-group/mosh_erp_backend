<?php

namespace Tests\Feature;

use App\Models\{Employee, Setting, Task, User, WorkPresence};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class WorkdeskExecutionPermissionsTest extends TestCase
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
        $this->seed();
    }

    private function account(string $id, array $overrides = [], string $department = 'التصميم'): User
    {
        $employee = Employee::create([
            'id' => $id, 'department' => $department, 'version' => 1,
            'data' => ['name' => $id, 'department' => $department, 'active' => true],
        ]);
        $permissions = ['view' => true, 'details' => true, 'list' => false, 'status' => true, 'edit' => false];
        return User::create([
            'id' => 'USR-'.$id, 'name' => $id, 'username' => strtolower($id),
            'password' => 'Fixture-execution-password-12!', 'role_id' => 'role_employee',
            'employee_id' => $employee->id, 'department' => $department, 'active' => true,
            'must_change' => false, 'is_root' => false, 'auth_version' => 1, 'version' => 1,
            'data' => [
                'taskScope' => 'mine',
                'moduleOverrides' => [User::departmentApp($department) => array_replace($permissions, $overrides)],
                'globalOverrides' => ['personalTaskCreate' => true, 'personalTaskCompleted' => true],
            ],
        ]);
    }

    private function assignedTask(User $employee, array $fields = []): Task
    {
        return Task::create([
            'id' => 'WORKDESK-TEST', 'department' => 'التصميم', 'status' => 'in_progress',
            'employee_id' => $employee->employee_id, 'version' => 1,
            'data' => array_replace([
                'title' => 'Assigned work', 'department' => 'التصميم', 'status' => 'in_progress',
                'assigneeId' => $employee->employee_id, 'assignee' => $employee->name,
                'employeeState' => 'new', 'workChat' => [],
            ], $fields),
        ]);
    }

    private function signInAs(User $employee): void
    {
        $this->actingAs($employee)->withSession(['auth_version' => 1, 'last_activity' => time()]);
    }

    private function taskOperation(Task $task, array $data): array
    {
        return ['resource' => 'tasks', 'id' => $task->id, 'action' => 'update',
            'version' => $task->fresh()->version, 'data' => $data];
    }

    private function transaction(string $key, array $operations): TestResponse
    {
        return $this->postJson('/api/transactions', ['operations' => $operations], ['Idempotency-Key' => $key]);
    }

    public function test_workdesk_saves_and_confirms_assigned_task_execution_with_lists_disabled(): void
    {
        $employee = $this->account('WORKER');
        $task = $this->assignedTask($employee);
        $this->signInAs($employee);
        $this->getJson('/api/tasks')->assertOk()->assertJsonMissing(['id' => $task->id]);
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.id', $task->id)
            ->assertJsonCount(1, 'data');
        $this->getJson('/api/tasks/'.$task->id)->assertOk();

        $receive = $this->taskOperation($task, ['employeeState' => 'received',
            'workChat' => [['id' => 'MR49/receive/initial/fixture', 'kind' => 'text', 'text' => 'Received']]]);
        $this->transaction('workdesk-receive', [$receive])->assertOk()
            ->assertJsonPath('data.changes.0.id', $task->id)
            ->assertJsonPath('data.changes.0.data.employeeState', 'received')
            ->assertJsonPath('data.changes.0.data.workTiming.activeStartedAt', 0);
        $this->transaction('workdesk-receive', [$receive])->assertOk()
            ->assertJsonPath('data.changes.0.data._version', 2);
        $this->assertCount(1, $task->fresh()->data['workTiming']['receiptEvents']);

        $presenceId = 'id:'.$employee->employee_id;
        $this->transaction('workdesk-start', [
            $this->taskOperation($task, ['employeeState' => 'working']),
            ['resource' => 'work-presence', 'id' => $presenceId, 'action' => 'create',
                'data' => ['mode' => 'active', 'noWork' => false, 'pausedTaskId' => '']],
        ])->assertOk()->assertJsonPath('data.changes.0.data.employeeState', 'working')
            ->assertJsonPath('data.changes.1.data.mode', 'active');
        $this->assertNotNull(WorkPresence::find($presenceId));

        foreach (['paused', 'working', 'submitted'] as $index => $next) {
            $this->transaction('workdesk-step-'.$index, [$this->taskOperation($task, ['employeeState' => $next])])
                ->assertOk()->assertJsonPath('data.changes.0.data.employeeState', $next);
        }
        $this->getJson('/api/tasks')->assertOk()->assertJsonMissing(['id' => $task->id]);
    }

    #[TestWith(['paused', 'working'])]
    #[TestWith(['paused', 'submitted'])]
    #[TestWith(['working', 'submitted'])]
    #[TestWith(['working', 'repair'])]
    public function test_legacy_idle_flag_does_not_block_assigned_execution(string $state, string $action): void
    {
        $this->freezeTime();
        $now = now()->getTimestampMs();
        $employee = $this->account('WORKER');
        $session = ['startAt' => $now - 720000, 'endAt' => $now - 600000, 'workerId' => 'WORKER'];
        $task = $this->assignedTask($employee, ['employeeState' => $state, 'workTiming' => [
            'totalMs' => 120000, 'sessions' => [$session],
            'activeStartedAt' => $state === 'working' && $action !== 'repair' ? $now - 60000 : 0,
            'activity' => ['pendingIdle' => ['fromAt' => $now - 600000], 'warningAt' => $now - 900000, 'autoIdleCount' => 2],
        ]]);
        $this->signInAs($employee);
        $patch = $action === 'repair' ? ['workTiming' => ['_command' => 'repair_missing']] : ['employeeState' => $action];
        $this->transaction('legacy-idle-execute', [$this->taskOperation($task, $patch)])->assertOk();
        $timing = $task->fresh()->data['workTiming'];
        $this->assertNull($timing['activity']['pendingIdle']);
        $this->assertSame(0, $timing['activity']['warningAt']);
        $this->assertSame(2, $timing['activity']['autoIdleCount']);
        $this->assertSame($session, $timing['sessions'][0]);
        $this->assertSame($state === 'working' && $action === 'submitted' ? 180000 : 120000, $timing['totalMs']);
        $this->assertSame($action === 'submitted' ? 0 : $now, $timing['activeStartedAt']);
    }

    public function test_old_tab_cannot_auto_pause_but_worker_can_still_pause_manually(): void
    {
        $this->freezeTime();
        $now = now()->getTimestampMs();
        $employee = $this->account('WORKER', ['list' => true, 'edit' => true]);
        $task = $this->assignedTask($employee, ['employeeState' => 'working', 'workTiming' => [
            'totalMs' => 0, 'activeStartedAt' => $now - 630000, 'activeWorkerId' => 'WORKER',
        ]]);
        $this->signInAs($employee);
        $stale = ['warningAt' => $now - 300000, 'pendingIdle' => ['fromAt' => $now - 30000, 'detectedAt' => $now]];
        $this->transaction('legacy-auto-pause', [$this->taskOperation($task, [
            'employeeState' => 'paused', 'history' => [['by' => 'النظام', 'text' => 'تم إيقاف الوقت تلقائياً']],
            'workTiming' => ['activeStartedAt' => 0, 'totalMs' => 600000, 'activity' => $stale,
                'sessions' => [['reason' => 'auto_idle', 'endAt' => $now - 30000]]],
        ])])->assertConflict();
        $this->assertSame(1, $task->fresh()->version);
        $this->assertSame('working', $task->fresh()->data['employeeState']);
        $this->transaction('legacy-unrelated', [$this->taskOperation($task, [
            'workTiming' => ['activity' => $stale],
        ])])->assertOk();
        $this->assertNull($task->fresh()->data['workTiming']['activity']['pendingIdle'] ?? null);
        $this->assertSame(0, $task->fresh()->data['workTiming']['activity']['warningAt'] ?? 0);
        $this->transaction('legacy-manual-pause', [$this->taskOperation($task, [
            'employeeState' => 'paused', 'workTiming' => ['activity' => ['pendingIdle' => null, 'manualPauseCount' => 1]],
        ])])->assertOk()->assertJsonPath('data.changes.0.data.workTiming.totalMs', 630000)
            ->assertJsonPath('data.changes.0.data.workTiming.sessions.0.reason', 'paused')
            ->assertJsonPath('data.changes.0.data.workTiming.activity.manualPauseCount', 1);
    }

    public function test_reassignment_clears_legacy_idle_marker(): void
    {
        $worker = $this->account('WORKER');
        $this->account('OTHER');
        $manager = $this->account('MANAGER', ['list' => true, 'edit' => true, 'assign' => true]);
        $manager->update(['data' => array_replace($manager->data, ['taskScope' => 'all'])]);
        Setting::findOrFail('department-managers')->update(['value' => ['التصميم' => $manager->employee_id]]);
        $task = $this->assignedTask($worker, ['workTiming' => ['totalMs' => 600000,
            'activity' => ['pendingIdle' => ['employeeName' => 'WORKER'], 'warningAt' => 123]]]);
        $this->signInAs($manager->fresh());
        $this->transaction('legacy-idle-transfer', [$this->taskOperation($task, ['assigneeId' => 'OTHER'])])
            ->assertOk()->assertJsonPath('data.changes.0.data.workTiming.activity.pendingIdle', null)
            ->assertJsonPath('data.changes.0.data.workTiming.activity.warningAt', 0)
            ->assertJsonPath('data.changes.0.data.workTiming.totalMs', 600000);
    }

    public function test_personal_completion_survives_approval_and_follow_up_transfer(): void
    {
        $worker = $this->account('WORKER');
        $other = $this->account('OTHER');
        $manager = $this->account('MANAGER', ['dashboard' => true, 'list' => true, 'edit' => true, 'assign' => true, 'approve' => true]);
        $managerData = $manager->data;
        $managerData['taskScope'] = 'all';
        $managerData['moduleOverrides']['tasks'] = ['view' => true, 'details' => true, 'list' => true, 'edit' => true, 'assign' => true];
        $manager->update(['data' => $managerData]);
        Setting::findOrFail('department-managers')->update(['value' => ['التصميم' => $manager->employee_id]]);
        $task = $this->assignedTask($worker, ['description' => 'Not a completion history field', 'taskNo' => 'DESIGN-42']);

        $this->signInAs($worker);
        $this->getJson('/api/task-views/completed')->assertOk()->assertJsonCount(0, 'data');
        foreach (['received', 'working', 'submitted'] as $state) {
            $this->transaction('completion-'.$state, [$this->taskOperation($task, ['employeeState' => $state])])->assertOk();
        }
        $completed = $this->getJson('/api/task-views/completed')->assertOk()
            ->assertJsonPath('data.0.reviewStatus', 'submitted')->json('data.0');
        $this->assertSame([
            'id' => $task->id,
            'title' => 'Assigned work',
            'customer' => '',
            'department' => 'التصميم',
            'employeeName' => 'WORKER',
            'taskNo' => 'DESIGN-42',
            'completedAt' => $completed['completedAt'],
            'reviewStatus' => 'submitted',
        ], $completed);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $completed['completedAt']);

        $this->signInAs($other);
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/task-views/completed')->assertOk()->assertJsonCount(0, 'data');

        $this->signInAs($manager->fresh());
        $this->transaction('completion-return', [$this->taskOperation($task, [
            'employeeState' => 'paused', 'returnedForRevision' => true,
        ])])->assertOk();
        $this->signInAs($worker);
        $this->getJson('/api/task-views/completed')->assertOk()->assertJsonCount(0, 'data');
        foreach (['working', 'submitted'] as $state) {
            $this->transaction('completion-second-'.$state, [$this->taskOperation($task, [
                'employeeState' => $state, ...($state === 'submitted' ? ['returnedForRevision' => false] : []),
            ])])->assertOk();
        }

        $this->signInAs($manager->fresh());
        $this->transaction('completion-approve', [$this->taskOperation($task, [
            'status' => 'awaiting_invoice', 'employeeState' => 'finished', 'department' => 'المحاسبة',
            'closedFromDepartment' => 'التصميم', 'workTiming' => [
                'confirmedExecution' => ['employeeId' => $other->employee_id],
                'approvedExecutions' => [['employeeId' => $other->employee_id]],
            ],
        ])])->assertOk();
        $this->assertSame('المهمات', $task->fresh()->department);
        $this->assertNull($task->fresh()->employee_id);
        $this->assertSame($worker->employee_id, $task->fresh()->data['workTiming']['confirmedExecution']['employeeId']);
        $this->assertSame([$worker->employee_id], array_column($task->fresh()->data['workTiming']['approvedExecutions'], 'employeeId'));

        $this->signInAs($worker);
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/task-views/completed')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $task->id)->assertJsonPath('data.0.reviewStatus', 'approved')
            ->assertJsonPath('data.0.department', 'التصميم');

        $this->signInAs($other);
        $this->getJson('/api/task-views/completed')->assertOk()->assertJsonCount(0, 'data');

        $this->signInAs($manager->fresh());
        $this->transaction('completion-next-assignment', [$this->taskOperation($task, [
            'department' => 'التصميم', 'assigneeId' => $other->employee_id, 'employeeState' => 'new',
        ])])->assertOk();
        $this->signInAs($other);
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.id', $task->id);
        $this->transaction('completion-next-start', [$this->taskOperation($task, [
            'employeeState' => 'working',
        ])])->assertOk();
        $this->getJson('/api/task-views/completed')->assertOk()->assertJsonCount(0, 'data');

        $this->signInAs($worker);
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/task-views/completed')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $task->id)->assertJsonPath('data.0.reviewStatus', 'approved')
            ->assertJsonPath('data.0.employeeName', $worker->name);
    }

    public function test_personal_completion_uses_only_trusted_legacy_execution_evidence(): void
    {
        $worker = $this->account('WORKER');
        $other = $this->account('OTHER');
        $stamp = 1796300000000;
        $this->assignedTask($worker, ['status' => 'completed', 'employeeState' => 'finished']);
        foreach ([
            'legacy-completed' => ['status' => 'in_progress', 'employeeState' => 'finished', 'assigneeId' => '', 'workTiming' => [
                'clockVersion' => 'server-r7', 'finishedAt' => $stamp,
                'sessions' => [['workerId' => $other->employee_id, 'endAt' => $stamp - 1, 'reason' => 'paused'],
                    ['workerId' => $worker->employee_id, 'endAt' => $stamp, 'reason' => 'submitted']],
            ]],
            'canceled' => ['status' => 'cancelled', 'employeeState' => 'finished', 'assigneeId' => $worker->employee_id],
            'no-proof' => ['status' => 'completed', 'employeeState' => 'finished', 'assigneeId' => '', 'assignee' => $worker->name],
            'revoked-department' => ['status' => 'completed', 'employeeState' => 'finished', 'department' => 'المحاسبة', 'assigneeId' => $worker->employee_id],
        ] as $id => $details) {
            $data = $details + ['title' => $id, 'department' => 'التصميم'];
            Task::create(['id' => $id, 'department' => $data['department'], 'status' => $data['status'], 'data' => $data]);
        }
        $data = $worker->data;
        $data['moduleOverrides']['accounting']['details'] = false;
        $worker->update(['data' => $data]);

        $this->signInAs($worker->fresh());
        $this->getJson('/api/task-views/completed')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', 'legacy-completed')->assertJsonPath('data.0.reviewStatus', 'approved')
            ->assertJsonPath('data.1.id', 'WORKDESK-TEST')->assertJsonPath('data.1.completedAt', '');
        $this->signInAs($other);
        $this->getJson('/api/task-views/completed')->assertOk()->assertJsonCount(0, 'data');
    }

    private function legacyPersonalTask(User $employee, string $kind = 'general'): Task
    {
        $id = $kind === 'publishing' ? '9002' : '9001';
        return Task::create([
            'id' => $id, 'department' => $employee->department, 'status' => 'in_progress',
            'employee_id' => $employee->employee_id, 'version' => 1,
            'data' => [
                'id' => $id, 'taskNo' => $id, 'number' => $id, 'title' => 'Personal work',
                'origin' => 'personal-task', 'personalTaskKind' => $kind, 'creatorId' => $employee->id,
                'department' => $employee->department, 'status' => 'in_progress', 'assignmentMode' => 'direct',
                'assigneeId' => $employee->employee_id, 'assignee' => $employee->name,
                'employeeState' => 'new', 'workChat' => [],
            ],
        ]);
    }

    public function test_retired_personal_task_cannot_be_created_even_by_root_or_legacy_grants(): void
    {
        $worker = $this->account('WORKER');
        $manager = $this->account('MANAGER');
        $manager->update(['role_id' => 'role_manager']);
        $admin = $this->account('ADMIN');
        $admin->update(['role_id' => 'role_admin']);
        $root = $this->account('ROOT');
        $root->update(['role_id' => 'app_programmer', 'is_root' => true]);
        $count = Task::count();
        foreach ([$worker, $manager, $admin, $root] as $actor) {
            $this->signInAs($actor);
            $this->assertFalse($actor->globalPermission('personalTaskCreate'));
            $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.personalTaskCreate', false)
                ->assertJsonMissingPath('data.globalOverrides.personalTaskCreate')
                ->assertJsonPath('data.effectivePermissions.globals.personalTaskCreate', false);
            $this->postJson('/api/task-views/mine', ['title' => 'Old client', 'requestId' => 'old-'.$actor->id])
                ->assertForbidden();
        }
        $forged = ['title' => 'Forged', 'department' => $root->department, 'assigneeId' => $root->employee_id,
            'origin' => 'personal-task', 'personalTaskKind' => 'general'];
        $this->postJson('/api/tasks', $forged)->assertForbidden();
        $this->transaction('old-create', [['resource' => 'tasks', 'id' => 'BULK-PERSONAL', 'action' => 'create',
            'data' => $forged]])->assertForbidden();
        $this->assertSame($count, Task::count());
    }

    public function test_restricted_employee_keeps_their_old_task_and_completes_through_manager_review(): void
    {
        $worker = $this->account('PERSONAL-WORKER', ['view' => false, 'details' => false, 'status' => false, 'create' => false]);
        $other = $this->account('PERSONAL-OTHER');
        $manager = $this->account('PERSONAL-MANAGER', ['dashboard' => true, 'list' => true, 'edit' => true, 'approve' => true]);
        $manager->update(['data' => array_replace($manager->data, ['taskScope' => 'department'])]);
        Setting::findOrFail('department-managers')->update(['value' => ['التصميم' => $manager->employee_id]]);
        $ordinary = $this->assignedTask($worker);
        $this->signInAs($worker);

        $task = $this->legacyPersonalTask($worker);
        $taskId = $task->id;
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $taskId);
        $this->getJson('/api/tasks/'.$ordinary->id)->assertNotFound();
        $this->transaction('ordinary-still-denied', [$this->taskOperation($ordinary, [
            'employeeState' => 'received',
        ])])->assertForbidden();
        $this->postJson('/api/tasks', ['title' => 'Ordinary task', 'department' => 'التصميم'])->assertForbidden();

        foreach (['received', 'working', 'submitted'] as $state) {
            $this->transaction('personal-worker-'.$state, [$this->taskOperation($task, ['employeeState' => $state])])
                ->assertOk()->assertJsonPath('data.changes.0.data.employeeState', $state);
        }
        $this->getJson('/api/task-views/completed')->assertOk()->assertJsonPath('data.0.reviewStatus', 'submitted');
        $this->transaction('personal-no-self-review', [$this->taskOperation($task, [
            'status' => 'completed', 'employeeState' => 'finished',
        ])])->assertForbidden();

        $this->signInAs($other);
        $this->getJson('/api/tasks/'.$taskId)->assertNotFound();
        $this->getJson('/api/task-views/completed')->assertOk()->assertJsonCount(0, 'data');
        $this->signInAs($manager->fresh());
        foreach ([
            ['origin' => 'sales'],
            ['assigneeId' => $other->employee_id],
            ['status' => 'awaiting_invoice', 'employeeState' => 'finished'],
            ['finance21InvoiceId' => 'fake-billing-reference'],
        ] as $index => $patch) {
            $this->transaction('personal-no-rewrite-'.$index, [$this->taskOperation($task, $patch)])->assertForbidden();
        }
        $this->transaction('personal-manager-approved', [$this->taskOperation($task, [
            'status' => 'completed', 'employeeState' => 'finished',
        ])])->assertOk()->assertJsonPath('data.changes.0.data.completedBy', $manager->name)
            ->assertJsonPath('data.changes.0.data.department', 'التصميم');

        $this->signInAs($worker);
        $this->getJson('/api/task-views/completed')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.employeeName', $worker->name)->assertJsonPath('data.0.reviewStatus', 'approved');
    }

    public function test_effective_manager_closes_their_own_personal_task_without_billing(): void
    {
        $manager = $this->account('SELF-MANAGER', ['approve' => true, 'create' => true]);
        Setting::findOrFail('department-managers')->update(['value' => ['التصميم' => $manager->employee_id]]);
        $this->signInAs($manager->fresh());
        $this->postJson('/api/tasks', ['title' => 'Forged', 'department' => 'التصميم',
            'origin' => 'personal-task', 'assigneeId' => $manager->employee_id])->assertForbidden();

        $task = $this->legacyPersonalTask($manager);
        $this->transaction('self-manager-working', [$this->taskOperation($task, ['employeeState' => 'working'])])->assertOk();
        $this->transaction('self-manager-finish', [$this->taskOperation($task, ['employeeState' => 'submitted'])])
            ->assertOk()->assertJsonPath('data.changes.0.data.status', 'completed')
            ->assertJsonPath('data.changes.0.data.department', 'التصميم');
        $this->getJson('/api/task-views/completed')->assertOk()->assertJsonPath('data.0.reviewStatus', 'approved');
    }

    public function test_sharif_personal_publishing_task_completes_on_submission_without_table_access(): void
    {
        $worker = $this->account('SHARIF', ['status' => false, 'approve' => false], 'النشر');
        $firas = $this->account('FIRAS', department: 'النشر');
        $other = $this->account('OTHER-PUBLISHER', department: 'النشر');
        $differentDepartment = $this->account('DIFFERENT-DEPARTMENT');
        config([
            'mosh.publishing_calendar_accounts' => [$firas->id => $firas->employee_id],
            'mosh.personal_publishing_accounts' => [
                $firas->id => $firas->employee_id,
                $worker->id => $worker->employee_id,
                $other->id => $worker->employee_id,
                $differentDepartment->id => $differentDepartment->employee_id,
            ],
        ]);
        $fields = ['title' => 'Instagram campaign', 'personalTaskKind' => 'publishing', 'requestId' => 'publish-personal-create'];
        foreach ([$other, $differentDepartment] as $ineligible) {
            $this->signInAs($ineligible);
            $this->postJson('/api/task-views/mine', $fields)->assertForbidden();
        }

        $this->signInAs($worker);
        $this->getJson('/api/publishing-calendar/tables')->assertForbidden();
        $this->getJson('/api/auth/me')->assertOk()
            ->assertJsonPath('data.canAccessPublishingCalendar', false)
            ->assertJsonPath('data.canPublishPersonalTask', false);
        $this->postJson('/api/task-views/mine', $fields)->assertForbidden();
        $task = $this->legacyPersonalTask($worker, 'publishing');
        $taskId = $task->id;
        $this->transaction('publish-personal-start', [$this->taskOperation($task, ['employeeState' => 'working'])])->assertOk();
        $this->transaction('publish-direct-complete-denied', [$this->taskOperation($task, [
            'employeeState' => 'finished', 'status' => 'completed',
        ])])->assertForbidden();
        $this->travel(3)->seconds();
        $submit = $this->taskOperation($task, ['employeeState' => 'submitted']);
        foreach (range(1, 2) as $_attempt) {
            $this->transaction('publish-personal-submit', [$submit])->assertOk()
                ->assertJsonPath('data.changes.0.data.status', 'completed')
                ->assertJsonPath('data.changes.0.data.employeeState', 'finished')
                ->assertJsonPath('data.changes.0.data.personalTaskKind', 'publishing')
                ->assertJsonPath('data.changes.0.data.completedBy', $worker->name)
                ->assertJsonPath('data.changes.0.data.reviewManager', '')
                ->assertJsonPath('data.changes.0.data.workTiming.activeStartedAt', 0);
        }
        $timing = $task->fresh()->data['workTiming'];
        $this->assertCount(1, $timing['sessions']);
        $this->assertSame('submitted', $timing['sessions'][0]['reason']);
        $this->assertSame($worker->employee_id, $timing['approvedExecutions'][0]['employeeId']);
        $this->getJson('/api/task-views/completed')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $taskId)->assertJsonPath('data.0.reviewStatus', 'approved');

        $general = $this->legacyPersonalTask($worker);
        $this->transaction('publish-general-start', [$this->taskOperation($general, ['employeeState' => 'working'])])->assertOk();
        $this->transaction('publish-general-forgery', [$this->taskOperation($general, [
            'personalTaskKind' => 'publishing', 'employeeState' => 'submitted',
        ])])->assertForbidden();
        $this->transaction('publish-general-submit', [$this->taskOperation($general, ['employeeState' => 'submitted'])])
            ->assertOk()->assertJsonPath('data.changes.0.data.status', 'in_progress')
            ->assertJsonPath('data.changes.0.data.employeeState', 'submitted');
    }

    public function test_legacy_creation_grant_is_ignored_while_completed_list_keeps_its_own_permission(): void
    {
        $worker = $this->account('PERSONAL-WORKER-GRANTS');
        $data = $worker->data;
        $data['globalOverrides']['personalTaskCreate'] = false;
        $worker->update(['data' => $data]);
        $this->signInAs($worker->fresh());
        $fields = ['title' => 'Personal work', 'requestId' => 'personal-permission-create'];
        $this->postJson('/api/task-views/mine', $fields)->assertForbidden();
        $this->getJson('/api/task-views/completed')->assertOk();

        $data['globalOverrides'] = ['personalTaskCreate' => true, 'personalTaskCompleted' => false];
        $worker->update(['data' => $data]);
        $this->signInAs($worker->fresh());
        $this->postJson('/api/task-views/mine', $fields)->assertForbidden();
        $this->legacyPersonalTask($worker);
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/task-views/completed')->assertForbidden();
    }

    public function test_list_independent_execution_still_checks_assignee_permissions_and_operation_fields(): void
    {
        $employee = $this->account('WORKER');
        $task = $this->assignedTask($employee);
        $this->signInAs($employee);
        foreach ([
            ['title' => 'Changed task title', 'employeeState' => 'received'],
            ['history' => [['text' => 'Changed history']], 'employeeState' => 'received'],
            ['workTiming' => ['_command' => 'repair_missing', 'totalMs' => 1000]],
        ] as $index => $fields) {
            $this->transaction('workdesk-invalid-'.$index, [$this->taskOperation($task, $fields)])->assertForbidden();
        }

        $this->signInAs($this->account('NOT-ASSIGNED'));
        $receive = $this->taskOperation($task, ['employeeState' => 'received']);
        $this->transaction('workdesk-other-worker', [$receive])->assertForbidden();

        foreach (['status', 'details'] as $permission) {
            $data = $employee->data;
            $data['moduleOverrides']['design'][$permission] = false;
            $employee->update(['data' => $data]);
            $this->signInAs($employee->fresh());
            $this->transaction('workdesk-denied-'.$permission, [$receive])->assertForbidden();
            $data['moduleOverrides']['design'][$permission] = true;
            $employee->update(['data' => $data]);
        }
        $this->assertSame('new', $task->fresh()->data['employeeState']);
        $this->assertSame(1, $task->fresh()->version);
    }

    public function test_assignee_can_acknowledge_a_returned_task_without_starting_its_timer(): void
    {
        $employee = $this->account('WORKER');
        $history = [['id' => 'MR49/return/new-cycle', 'kind' => 'text', 'text' => 'Returned for revision']];
        $task = $this->assignedTask($employee, [
            'employeeState' => 'paused', 'returnedForRevision' => true, 'workChat' => $history,
        ]);
        $this->signInAs($employee);
        $receiptId = 'MR49/receive/new-cycle/fixture';
        $this->transaction('workdesk-receive-return', [$this->taskOperation($task, [
            'workChat' => [...$history, ['id' => $receiptId, 'kind' => 'text', 'text' => 'Received']],
        ])])->assertOk()->assertJsonPath('data.changes.0.data.employeeState', 'paused')
            ->assertJsonPath('data.changes.0.data.workTiming.activeStartedAt', 0)
            ->assertJsonPath('data.changes.0.data.workTiming.receiptEvents.0.id', $receiptId);
    }
}
