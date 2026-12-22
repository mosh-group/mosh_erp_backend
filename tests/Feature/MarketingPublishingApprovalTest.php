<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Setting, Task, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class MarketingPublishingApprovalTest extends TestCase
{
    use RefreshDatabase;

    private const ID = 'TASK/MARKETING-POST';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Customer::create(['id' => 'client', 'data' => ['name' => 'Client']]);
        foreach (['lead' => 'التسويق', 'author' => 'التسويق', 'peer' => 'التسويق',
            'publisher' => 'النشر', 'operator' => 'النشر', 'colleague' => 'النشر', 'editor' => 'التسويق',
            'designer' => 'التصميم', 'root' => 'الإدارة'] as $id => $department) {
            $worker = in_array($id, ['author', 'operator', 'colleague', 'editor'], true);
            if ($id !== 'root') {
                Employee::create(['id' => $id, 'department' => $department, 'version' => 1,
                    'data' => ['name' => $id, 'department' => $department, 'active' => true]]);
            }
            User::create([
                'id' => 'u-'.$id, 'name' => $id, 'username' => $id === 'root' ? 'mosh_admin' : 'test_'.$id,
                'role_id' => $id === 'root' ? 'app_programmer' : ($worker ? 'role_employee' : 'role_manager'),
                'employee_id' => $id === 'root' ? null : $id, 'department' => $department,
                'password' => 'Marketing-test-2026!', 'active' => true, 'is_root' => $id === 'root',
                'must_change' => false, 'auth_version' => 1, 'version' => 1,
                'data' => $worker
                    ? ['globalOverrides' => ['personalTaskCompleted' => true],
                        'moduleOverrides' => [User::departmentApp($department) => [
                            'view' => true, 'details' => true, 'status' => true, 'assign' => false, 'edit' => false,
                        ]]]
                    : [],
            ]);
        }
        Setting::updateOrCreate(['id' => 'department-managers'], [
            'version' => 1, 'value' => ['التسويق' => 'lead', 'النشر' => 'publisher'],
        ]);
    }

    private function signIn(string $id): void
    {
        $this->actingAs(User::findOrFail('u-'.$id))->withSession(['auth_version' => 1, 'last_activity' => time()]);
    }

    private function task(array $fields = []): Task
    {
        $data = $fields + ['id' => self::ID, 'title' => 'Post', 'department' => 'التسويق', 'status' => 'in_progress',
            'employeeState' => 'submitted', 'assigneeId' => 'author', 'assignee' => 'author',
            'assignmentMode' => 'manager_assigned', 'customer' => 'Client', 'customerId' => 'client',
            'creatorId' => 'u-peer', 'history' => [['text' => 'Created']],
            'workChat' => [['id' => 'original', 'text' => 'Brief']]];
        return Task::create(['id' => self::ID, 'department' => $data['department'], 'customer_id' => 'client',
            'employee_id' => $data['assigneeId'] ?: null, 'status' => $data['status'], 'data' => $data, 'version' => 1]);
    }

    private function approve(array $fields = []): TestResponse
    {
        return $this->postJson('/api/r34/tasks/'.rawurlencode(self::ID).'/approve-publishing',
            $fields + ['version' => 1, 'requestId' => (string) Str::uuid()]);
    }

    private function distributedPublishingTask(): Task
    {
        Setting::findOrFail('department-managers')->update(['value' => [
            'التسويق' => 'lead', 'النشر' => 'publisher', 'التصميم' => 'designer',
        ]]);
        $task = $this->task();
        $this->signIn('lead');
        $this->approve()->assertOk();
        $this->signIn('publisher');
        $this->patchJson('/api/tasks/'.rawurlencode(self::ID), [
            '_version' => 2, 'assignmentMode' => 'manager_assigned', 'assigneeId' => 'operator',
        ])->assertOk()->assertJsonPath('data.assigneeId', 'operator');
        $this->signIn('operator');
        return $task->fresh();
    }

    private function followUp(array $fields): TestResponse
    {
        return $this->postJson('/api/r34/tasks/'.rawurlencode(self::ID).'/follow-up', $fields + [
            'command' => 'publish_return', 'version' => 3, 'requestId' => (string) Str::uuid(),
        ]);
    }

    #[TestWith(['new'])]
    #[TestWith(['received'])]
    #[TestWith(['working'])]
    #[TestWith(['paused'])]
    public function test_assigned_publishing_employee_can_return_the_same_task_to_its_author(string $state): void
    {
        $task = $this->distributedPublishingTask();
        $url = '/api/tasks/'.rawurlencode(self::ID);
        $version = $task->version;
        $states = ['new', 'received', 'working', 'paused'];
        foreach (array_slice($states, 1, array_search($state, $states, true)) as $step) {
            $this->patchJson($url, ['_version' => $version++, 'employeeState' => $step])->assertOk();
        }
        $details = $this->getJson($url)->assertOk()->assertJsonPath('data.employeeState', $state);
        $this->assertContains('publish_return', $details->json('data.followUpActions') ?? []);
        $options = $this->getJson('/api/r34/tasks/'.rawurlencode(self::ID).'/publish-return-options')
            ->assertOk()->assertJsonPath('data.id', self::ID)->assertJsonPath('data.version', $version)
            ->assertJsonPath('data.senderId', 'author')->json('data.marketingEmployees');
        $this->assertContains(['id' => 'author', 'name' => 'author'], $options);
        $this->assertContains(['id' => 'editor', 'name' => 'editor'], $options);
        $this->assertContains(['id' => 'lead', 'name' => 'lead'], $options);
        foreach ($options as $person) {
            $this->assertEqualsCanonicalizing(['id', 'name'], array_keys($person));
            $this->assertNotContains($person['id'], ['operator', 'publisher', 'designer']);
        }

        $request = ['version' => $version, 'requestId' => (string) Str::uuid(), 'note' => 'قياس الفيديو غير مناسب'];
        $this->followUp($request)->assertOk()->assertJsonPath('data.id', self::ID)->assertJsonPath('data.stage', 'returned');
        $this->followUp($request)->assertOk();
        $returned = $task->fresh();
        $this->assertSame($version + 1, $returned->version);
        $this->assertSame('التسويق', $returned->department);
        $this->assertSame('author', $returned->employee_id);
        $this->assertSame('in_progress', $returned->status);
        $data = $returned->data;
        $this->assertSame('new', $data['employeeState']);
        $this->assertSame('returned', $data['followUp']['stage']);
        $this->assertSame($request['note'], $data['followUp']['note']);
        $this->assertSame(0, $data['workTiming']['activeStartedAt']);
        $this->assertSame($task->data['workTiming']['approvedExecutions'], $data['workTiming']['approvedExecutions']);
        $this->assertSame('original', $data['workChat'][0]['id']);
        $this->assertSame($request['note'], $data['workChat'][array_key_last($data['workChat'])]['text']);
        $event = $data['history'][array_key_last($data['history'])];
        $this->assertSame('publish_return', $event['command']);
        $this->assertSame('operator', $event['fromEmployeeId']);
        $this->assertSame('author', $event['toEmployeeId']);
        $this->assertStringContainsString($request['note'], $event['text']);
        $this->signIn('author');
        $this->getJson($url)->assertOk()->assertJsonPath('data.followUpActions', ['reroute'])
            ->assertJsonPath('data.followUpDestinations', ['التصميم']);
    }

    public function test_manager_receives_own_revision_and_explicitly_approves_it_for_publication(): void
    {
        $task = $this->distributedPublishingTask();
        $url = '/api/tasks/'.rawurlencode(self::ID);
        $this->followUp(['employeeId' => 'lead', 'note' => 'تعديل المقاس'])->assertOk();
        $this->signIn('lead');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.id', self::ID)
            ->assertJsonPath('data.0.assigneeId', 'lead')->assertJsonPath('data.0.followUp.stage', 'returned');
        $this->patchJson($url, ['_version' => 4, 'employeeState' => 'working'])->assertOk();
        $this->patchJson($url, ['_version' => 5, 'employeeState' => 'submitted'])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('data.department', 'التسويق')
            ->assertJsonPath('data.employeeState', 'submitted')->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.canApproveForPublishing', true);
        $this->approve(['version' => 6])->assertOk();
        $this->assertSame('النشر', $task->fresh()->department);
        $this->assertNull($task->fresh()->employee_id);
        $this->signIn('publisher');
        $this->patchJson($url, ['_version' => 7, 'assignmentMode' => 'manager_assigned', 'assigneeId' => 'operator'])->assertOk();
        $this->signIn('operator');
        $this->getJson('/api/r34/tasks/'.rawurlencode(self::ID).'/publish-return-options')->assertOk()
            ->assertJsonPath('data.senderId', 'lead');
        $this->followUp(['version' => 8, 'note' => 'تعديل إضافي'])->assertOk();
        $this->assertSame('lead', $task->fresh()->employee_id);
    }

    public function test_return_rechecks_the_current_marketing_manager_even_with_a_different_hr_department(): void
    {
        $task = $this->distributedPublishingTask();
        $setting = Setting::findOrFail('department-managers');
        $original = $setting->value;
        $setting->update(['value' => ['التسويق' => 'designer'] + $original]);
        $url = '/api/r34/tasks/'.rawurlencode(self::ID).'/publish-return-options';
        $ids = $this->getJson($url)->assertOk()->json('data.marketingEmployees.*.id');
        $this->assertContains('designer', $ids);
        $this->assertSame(array_unique($ids), $ids);
        $setting->update(['value' => $original]);
        $this->followUp(['employeeId' => 'designer', 'note' => 'مقاس جديد'])->assertUnprocessable();
        $this->assertSame('operator', $task->fresh()->employee_id);
        $this->assertNotContains('designer', $this->getJson($url)->assertOk()->json('data.marketingEmployees.*.id'));
    }

    public function test_an_alternate_marketing_employee_can_correct_and_resubmit_for_fresh_approval(): void
    {
        $task = $this->distributedPublishingTask();
        $this->followUp(['employeeId' => 'editor', 'note' => 'صحّح النص'])->assertOk();
        $this->assertSame('editor', $task->fresh()->employee_id);
        $this->signIn('editor');
        $this->getJson('/api/r19/notifications')->assertOk()
            ->assertJsonFragment(['title' => 'إرجاع من النشر: Post', 'body' => 'سبب الإرجاع: صحّح النص']);
        $url = '/api/tasks/'.rawurlencode(self::ID);
        $this->getJson($url)->assertOk()->assertJsonPath('data.followUp.stage', 'returned')
            ->assertJsonPath('data.followUpActions', ['reroute'])->assertJsonPath('data.followUpDestinations', ['التصميم']);
        $this->followUp(['command' => 'reroute', 'department' => 'النشر', 'version' => 4])->assertUnprocessable();
        $this->patchJson($url, ['_version' => 4, 'employeeState' => 'working'])->assertOk();
        $this->patchJson($url, ['_version' => 5, 'employeeState' => 'submitted'])->assertOk();
        $this->assertSame('التسويق', $task->fresh()->department);
        $this->approve(['version' => 6])->assertForbidden();
        $this->signIn('lead');
        $this->getJson($url)->assertOk()->assertJsonPath('data.canApproveForPublishing', true);
        $this->approve(['version' => 6])->assertOk()->assertJsonPath('data.id', self::ID);
        $published = $task->fresh();
        $this->assertSame('editor', $published->data['followUp']['senderId']);
        $this->assertSame('النشر', $published->department);
        $this->assertSame('manager', $published->data['assignmentMode']);
        $this->assertNull($published->employee_id);
    }

    public function test_return_options_and_command_require_the_assigned_publisher_a_reason_and_an_available_employee(): void
    {
        $task = $this->distributedPublishingTask();
        $url = '/api/r34/tasks/'.rawurlencode(self::ID).'/publish-return-options';
        foreach (['author', 'editor', 'publisher', 'colleague', 'lead'] as $id) {
            $this->signIn($id);
            $this->assertContains($this->getJson($url)->status(), [403, 404], $id);
            $this->assertContains($this->followUp(['note' => 'تصحيح'])->status(), [403, 404], $id);
        }
        $this->signIn('operator');
        $this->followUp([])->assertUnprocessable();
        $this->followUp(['note' => '  '])->assertUnprocessable();
        $this->followUp(['note' => 'تصحيح', 'spentAmount' => 500])->assertUnprocessable();
        $this->followUp(['note' => 'تصحيح', 'employeeIds' => ['author', 'editor']])->assertUnprocessable();
        $this->followUp(['version' => 2, 'note' => 'تصحيح'])->assertConflict();
        User::findOrFail('u-editor')->update(['active' => false]);
        User::findOrFail('u-lead')->update(['data' => ['moduleOverrides' => ['marketing' => ['status' => false]]]]);
        User::findOrFail('u-author')->update(['data' => ['moduleOverrides' => ['marketing' => ['status' => false]]]]);
        $options = $this->getJson($url)->assertOk()->json('data.marketingEmployees');
        $this->assertNotContains('lead', array_column($options, 'id'));
        $this->assertNotContains('editor', array_column($options, 'id'));
        $this->assertNotContains('author', array_column($options, 'id'));
        $this->followUp(['note' => 'تصحيح'])->assertUnprocessable();
        foreach (['unknown', 'operator', 'designer', 'editor', 'lead'] as $target) {
            $this->assertContains($this->followUp(['employeeId' => $target, 'note' => 'تصحيح'])->status(), [409, 422], $target);
        }
        $this->assertSame(3, $task->fresh()->version);
        $this->assertSame('operator', $task->fresh()->employee_id);
        $this->assertSame($task->data, $task->fresh()->data);
    }

    public function test_a_regular_department_handoff_does_not_grant_publishing_return_without_matching_approval(): void
    {
        $task = $this->task([
            'employeeState' => 'received', 'department' => 'النشر', 'assigneeId' => 'operator', 'assignee' => 'operator',
            'followUp' => ['stage' => 'routed', 'senderId' => 'author', 'senderName' => 'author',
                'senderDepartment' => 'التسويق', 'productionDepartment' => 'النشر'],
        ]);
        $this->signIn('operator');
        $approval = ['type' => 'marketing_publishing_approval', 'fromEmployeeId' => 'author',
            'fromDepartment' => 'التسويق', 'toDepartment' => 'النشر'];
        foreach ([[], [['fromEmployeeId' => 'editor'] + $approval],
            [$approval, ['type' => 'task_follow_up', 'command' => 'reroute']]] as $history) {
            $task->update(['data' => ['history' => $history] + $task->data]);
            $details = $this->getJson('/api/tasks/'.rawurlencode(self::ID))->assertOk();
            $this->assertSame(['request_review'], $details->json('data.followUpActions'));
            $this->getJson('/api/r34/tasks/'.rawurlencode(self::ID).'/publish-return-options')->assertNotFound();
            $this->followUp(['version' => 1, 'note' => 'تصحيح'])->assertForbidden();
            $this->assertSame(1, $task->fresh()->version);
        }
        // Valid approvals already in the Publishing queue predate the explicit route flag.
        $task->update(['data' => ['history' => [$approval, ['text' => 'تم توزيع المهمة']]] + $task->data]);
        $this->getJson('/api/r34/tasks/'.rawurlencode(self::ID).'/publish-return-options')
            ->assertOk()->assertJsonPath('data.senderId', 'author');
        $this->followUp(['version' => 1, 'note' => 'تصحيح'])->assertOk();
        $this->assertSame('author', $task->fresh()->employee_id);
    }

    public function test_approval_preserves_the_actual_submission_and_publishing_can_return_to_the_worker(): void
    {
        $task = $this->task(['employeeState' => 'received']);
        $url = '/api/tasks/'.rawurlencode(self::ID);
        $this->signIn('author');
        $this->patchJson($url, ['_version' => 1, 'employeeState' => 'working'])->assertOk();
        $this->travel(2)->minutes();
        $this->patchJson($url, ['_version' => 2, 'employeeState' => 'submitted'])->assertOk();
        $before = $task->fresh()->data;
        $this->travel(30)->minutes();

        User::findOrFail('u-lead')->update(['data' => ['moduleOverrides' => ['marketing' => ['assign' => false]]]]);
        $this->signIn('lead');
        $this->getJson($url)->assertOk()->assertJsonPath('data.canApproveForPublishing', true);
        $request = ['version' => 3, 'requestId' => (string) Str::uuid()];
        $this->approve($request)->assertOk()->assertJsonPath('data.id', self::ID);
        $this->approve($request)->assertOk();
        $current = $task->fresh();
        $this->assertSame(4, $current->version);
        $this->assertSame('النشر', $current->department);
        $this->assertSame('in_progress', $current->status);
        $this->assertNull($current->employee_id);
        $data = $current->data;
        $this->assertSame('manager', $data['assignmentMode']);
        $this->assertSame('new', $data['employeeState']);
        $this->assertEmpty($data['assignee']);
        $this->assertEmpty($data['assigneeId']);
        $this->assertEmpty($data['socialFlow'] ?? null);
        $this->assertSame('author', $data['followUp']['senderId']);
        $this->assertSame('التسويق', $data['followUp']['senderDepartment']);
        $this->assertSame($before['workChat'], $data['workChat']);
        $this->assertSame($before['workTiming']['totalMs'], $data['workTiming']['totalMs']);
        $this->assertSame($before['workTiming']['sessions'], $data['workTiming']['sessions']);
        $this->assertSame([$before['workTiming']['confirmedExecution']], $data['workTiming']['approvedExecutions']);
        $this->assertCount(count($before['history']) + 1, $data['history']);
        $event = $data['history'][array_key_last($data['history'])];
        $this->assertSame('marketing_publishing_approval', $event['type']);
        $this->assertSame('u-lead', $event['actorId']);
        $this->assertSame('author', $event['fromEmployeeId']);
        $this->assertSame('التسويق', $event['fromDepartment']);
        $this->assertSame('النشر', $event['toDepartment']);

        $this->signIn('author');
        $this->getJson('/api/task-views/completed')->assertOk()->assertJsonPath('data.0.id', self::ID)
            ->assertJsonPath('data.0.reviewStatus', 'approved');
        $this->signIn('publisher');
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonPath('data.items.0.taskEvent', 'distribution')
            ->assertJsonPath('data.items.0.taskId', self::ID)->assertJsonPath('data.items.0.source', 'النشر');
        // The marketing manager has approval but no distribution grant. The original author can still receive a return.
        $this->getJson($url)->assertOk()->assertJsonPath('data.followUpActions', ['return_sender'])
            ->assertJsonMissingPath('data.followUpDestinations');
        User::findOrFail('u-lead')->update(['data' => []]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.followUpActions', ['return_sender', 'reroute'])
            ->assertJsonPath('data.followUpDestinations', ['التسويق']);
        $this->postJson('/api/r34/tasks/'.rawurlencode(self::ID).'/follow-up', [
            'command' => 'return_sender', 'note' => 'عدّل المقاس', 'version' => 4, 'requestId' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('data.stage', 'returned');
        $returned = $task->fresh();
        $this->assertSame('author', $returned->employee_id);
        $this->assertSame('التسويق', $returned->department);
        $this->assertSame('عدّل المقاس', $returned->data['followUp']['note']);
        $this->assertSame($data['workTiming']['approvedExecutions'], $returned->data['workTiming']['approvedExecutions']);
    }

    public function test_root_can_approve_without_becoming_the_sender_even_when_one_manager_runs_both_departments(): void
    {
        Setting::findOrFail('department-managers')->update(['value' => ['التسويق' => 'lead', 'النشر' => 'lead']]);
        $task = $this->task();
        $this->signIn('root');
        $this->getJson('/api/tasks/'.rawurlencode(self::ID))->assertOk()->assertJsonPath('data.canApproveForPublishing', true);
        $this->approve()->assertOk()->assertJsonPath('data.task.department', 'النشر')
            ->assertJsonPath('data.task.followUp.senderId', 'author')
            ->assertJsonPath('data.task.workTiming.approvedExecutions.0.employeeId', 'author');
        $this->assertNull($task->fresh()->employee_id);
        $this->signIn('lead');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
        $this->patchJson('/api/tasks/'.rawurlencode(self::ID), [
            '_version' => 2, 'assignmentMode' => 'manager_self', 'assigneeId' => 'lead',
        ])->assertOk()->assertJsonPath('data.assigneeId', 'lead');
    }

    public function test_approval_checks_the_effective_manager_and_permissions_at_submission(): void
    {
        $task = $this->task();
        $this->signIn('lead');
        $this->getJson('/api/tasks/'.rawurlencode(self::ID))->assertOk()->assertJsonPath('data.canApproveForPublishing', true);
        $this->approve(['version' => 2])->assertConflict();
        User::findOrFail('u-lead')->update(['data' => ['moduleOverrides' => ['marketing' => ['approve' => false]]]]);
        foreach (['author', 'peer', 'publisher', 'lead'] as $id) {
            $this->signIn($id);
            $this->assertNotTrue($this->getJson('/api/tasks/'.rawurlencode(self::ID))->json('data.canApproveForPublishing'));
            $this->assertContains($this->approve()->status(), [403, 404], $id);
        }
        $this->assertSame(1, $task->fresh()->version);
    }

    public function test_an_unavailable_publishing_manager_does_not_consume_the_submission(): void
    {
        $task = $this->task();
        $this->signIn('lead');
        User::findOrFail('u-publisher')->update(['active' => false]);
        $this->approve()->assertConflict();
        $this->assertSame(1, $task->fresh()->version);
        $this->assertSame('submitted', $task->fresh()->data['employeeState']);
    }

    public function test_special_work_and_non_submitted_tasks_cannot_be_sent_by_this_command(): void
    {
        $task = $this->task();
        $this->signIn('root');
        foreach ([['department' => 'التصميم'], ['employeeState' => 'working'], ['employeeState' => 'finished'],
            ['assigneeId' => '', 'assignee' => ''], ['status' => 'completed'], ['status' => 'cancelled'],
            ['status' => 'awaiting_invoice'], ['archivedAt' => '2026-01-01'], ['deletedAt' => '2026-01-01'],
            ['customerPackageId' => 'package'], ['socialMediaTask' => true], ['socialFlow' => ['stage' => 'approval']],
            ['sharedDistributionRoot' => true], ['sharedDistributionChild' => true], ['sharedTeamContainer' => true],
            ['followUp' => ['stage' => 'review']], ['followUp' => ['stage' => 'final']], ['followUp' => ['stage' => 'changes']],
            ['origin' => 'personal-task'], ['parentTaskId' => 'parent'], ['keyAccountFlow' => ['status' => 'pending']],
            ['keyAccountFlow' => ['status' => 'approved']]] as $fields) {
            $data = $fields + $task->data;
            $task->fresh()->update(['data' => $data, 'department' => $data['department'],
                'status' => $data['status'], 'employee_id' => $data['assigneeId'] ?: null]);
            $this->assertSame(409, $this->approve()->status(), json_encode($fields, JSON_UNESCAPED_UNICODE));
        }
        $this->assertSame(1, $task->fresh()->version);
    }
}
