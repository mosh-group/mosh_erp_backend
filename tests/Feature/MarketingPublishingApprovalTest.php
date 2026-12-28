<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Setting, Task, User};
use App\Services\R34\Hierarchy;
use App\Support\TaskExecutionClock;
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

    public function test_opinion_and_publisher_reassignment_preserve_approval_and_marketing_recipient(): void
    {
        $task = $this->distributedPublishingTask();
        $url = '/api/r34/tasks/'.rawurlencode(self::ID).'/handoff';
        $send = fn ($id = '') => $this->postJson($url, ['department'=>'النشر', 'employeeId'=>$id,
            'version'=>$task->fresh()->version, 'requestId'=>(string) Str::uuid()]);
        $this->getJson($url.'-options')->assertOk()->assertJsonPath('data.teams.النشر.opinion', true);
        $send('colleague')->assertOk();
        $this->signIn('colleague');
        $send()->assertOk();
        $this->signIn('publisher');
        $this->assertSame('opinion', $task->fresh()->data['followUp']['stage']);
        $send('colleague')->assertOk();
        $this->signIn('colleague');
        $this->assertTrue($task->fresh()->data['followUp']['publishingApproved']);
        $this->followUp(['command'=>'publish', 'spentAmount'=>'10.00', 'currency'=>'USD',
            'version'=>$task->fresh()->version])->assertOk();
        $this->assertSame('author', $task->fresh()->employee_id);
    }

    public function test_author_can_publish_after_feedback_even_when_the_manager_is_no_longer_available(): void
    {
        $task = $this->task(['employeeState'=>'received']);
        $url = '/api/r34/tasks/'.rawurlencode(self::ID).'/handoff';
        $send = fn ($department, $employeeId = '', $note = '') => $this->postJson($url, [
            'department'=>$department, 'employeeId'=>$employeeId, 'note'=>$note,
            'version'=>$task->fresh()->version, 'requestId'=>(string) Str::uuid(),
        ]);
        $this->signIn('author');
        $send('التسويق', '', 'هل النص مناسب؟')->assertOk();
        $this->assertSame('opinion', $task->fresh()->data['followUp']['stage']);
        $this->signIn('lead');
        $send('التسويق', 'author', 'اختصر العنوان')->assertOk();
        $this->assertTrue($task->fresh()->data['returnedForRevision']);
        Setting::findOrFail('department-managers')->update(['value'=>['النشر'=>'publisher']]);
        User::findOrFail('u-lead')->update(['active'=>false]);
        $this->signIn('author');
        $this->patchJson('/api/tasks/'.rawurlencode(self::ID), [
            '_version'=>$task->fresh()->version, 'employeeState'=>'received',
        ])->assertOk();
        $send('النشر', 'operator')->assertOk();
        $saved = $task->fresh();
        $this->assertSame('operator', $saved->employee_id);
        $this->assertSame('author', $saved->data['followUp']['senderId']);
        $this->assertTrue($saved->data['followUp']['publishingDirect']);
        $this->assertContains('اختصر العنوان', array_column($saved->data['workChat'], 'text'));
        $this->assertArrayNotHasKey('publishingApproved', $saved->data['followUp']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_direct_publication_without_marketing_approval_preserves_confirmation_and_pricing(bool $queue): void
    {
        Setting::updateOrCreate(['id'=>Hierarchy::KEY], ['value'=>['executiveId'=>'peer', 'enabled'=>true], 'version'=>1]);
        $task = $this->task(['employeeState'=>'received', 'reviewManager'=>'']);
        $url = '/api/r34/tasks/'.rawurlencode(self::ID).'/handoff';
        $this->signIn('author');
        if (!$queue) {
            $this->patchJson('/api/tasks/'.rawurlencode(self::ID), [
                '_version'=>1, 'employeeState'=>'working',
            ])->assertOk();
            $this->travel(2)->minutes();
        }
        $options = $this->getJson($url.'-options')->assertOk()
            ->assertJsonPath('data.teams.التسويق.opinion',true)
            ->assertJsonPath('data.teams.النشر.managerId','publisher')
            ->assertJsonMissingPath('data.teams.النشر.approval');
        $this->assertContains('operator', $options->json('data.teams.النشر.employees.*.id'));
        $send = fn ($id) => ['department'=>'النشر', 'employeeId'=>$id,
            'version'=>$task->fresh()->version, 'requestId'=>(string) Str::uuid()];
        $this->postJson($url, $send('editor'))->assertUnprocessable();
        $request = $send($queue ? '' : 'operator');
        $this->postJson($url, $request)->assertOk();
        $this->postJson($url, $request)->assertOk();
        $this->assertSame($request['version'] + 1, $task->fresh()->version);
        if (!$queue) $this->assertSame(0, $task->fresh()->data['workTiming']['activeStartedAt']);
        $this->assertSame('النشر', $task->fresh()->department);
        if ($queue) {
            $this->assertNull($task->fresh()->employee_id);
            $this->signIn('publisher');
            $this->patchJson('/api/tasks/'.rawurlencode(self::ID), [
                '_version'=>2, 'assignmentMode'=>'manager_assigned', 'assigneeId'=>'operator',
            ])->assertOk();
        }
        $row = $task->fresh();
        $this->assertSame('operator', $row->employee_id);
        $this->assertSame('author', $row->data['followUp']['senderId']);
        $this->assertTrue($row->data['followUp']['publishingDirect']);
        $this->assertArrayNotHasKey('publishingApproved', $row->data['followUp']);
        $this->assertArrayNotHasKey('marketingApprovalIntent', $row->data);
        $this->assertNotContains('marketing_publishing_approval', array_column($row->data['history'], 'type'));
        $this->signIn('operator');
        $this->getJson('/api/tasks/'.rawurlencode(self::ID))->assertOk()
            ->assertJsonPath('data.followUpActions', ['publish', 'publish_return']);
        $this->followUp(['version'=>$row->version, 'note'=>'قياس غير صحيح'])->assertOk();
        $this->assertSame('author', $task->fresh()->employee_id);
        $this->assertArrayNotHasKey('publishingDirect', $task->fresh()->data['followUp']);
        $this->signIn('author');
        $this->postJson($url, $send('colleague'))->assertOk();
        $this->signIn('colleague');
        $this->followUp(['command'=>'publish', 'version'=>$task->fresh()->version, 'spentAmount'=>'25.50',
            'currency'=>'USD'])->assertOk()->assertJsonPath('data.stage','published');
        $this->assertSame('author', $task->fresh()->employee_id);
        $this->signIn('author');
        $this->followUp(['command'=>'confirm_published', 'version'=>$task->fresh()->version])->assertOk();
        $saved = $task->fresh()->data;
        $this->assertSame('pending', $saved['pricingStatus']);
        $this->assertSame('25.50', $saved['followUp']['spentAmount']);
        $this->assertEqualsCanonicalizing(['author','colleague'], array_column($saved['workTiming']['approvedExecutions'], 'employeeId'));
    }

    public function test_workdesk_recommendation_is_visible_in_the_queue_and_only_lasts_one_review_cycle(): void
    {
        $task = $this->task(['employeeState' => 'received']);
        $url = '/api/tasks/'.rawurlencode(self::ID);
        $this->signIn('author');
        $this->patchJson($url, ['_version' => 1, 'employeeState' => 'working'])->assertOk();
        $this->travel(2)->minutes();
        $this->postJson('/api/transactions', ['operations' => [[
            'resource' => 'tasks', 'id' => self::ID, 'action' => 'update', 'version' => 2,
            'data' => ['employeeState' => 'submitted', 'returnedForRevision' => false, 'marketingApprovalIntent' => 'publish'],
        ]]], ['Idempotency-Key' => (string) Str::uuid()])->assertOk()
            ->assertJsonPath('data.changes.0.data.marketingApprovalIntent', 'publish')
            ->assertJsonPath('data.changes.0.data.workTiming.activeStartedAt', 0);
        $this->approve(['version' => 3])->assertForbidden();
        $this->signIn('lead');
        $this->getJson('/api/tasks?scope=department')->assertOk()
            ->assertJsonPath('data.0.canApproveForPublishing', true)->assertJsonPath('data.0.marketingApprovalIntent', 'publish');
        $this->getJson($url)->assertOk()->assertJsonPath('data.marketingApprovalIntent', 'publish');
        $this->patchJson($url, ['_version' => 3, 'marketingApprovalIntent' => 'finish'])->assertForbidden();
        $this->patchJson($url, ['_version' => 3, 'employeeState' => 'paused', 'returnedForRevision' => true])
            ->assertOk()->assertJsonMissingPath('data.marketingApprovalIntent');

        $this->signIn('author');
        $this->patchJson($url, ['_version' => 4, 'employeeState' => 'submitted', 'returnedForRevision' => false,
            'marketingApprovalIntent' => 'finish'])->assertOk()->assertJsonPath('data.marketingApprovalIntent', 'finish');
        $this->signIn('lead');
        $this->approve(['version' => 3])->assertConflict();
        // The manager can still publish after the employee requested completion.
        $this->approve(['version' => 5])->assertOk();
        $this->assertSame('النشر', $task->fresh()->department);
        $this->assertArrayNotHasKey('marketingApprovalIntent', $task->fresh()->data);
    }

    public function test_publication_request_can_be_finished_without_publishing_by_the_manager(): void
    {
        $task = $this->task(['employeeState' => 'paused']);
        $url = '/api/tasks/'.rawurlencode(self::ID);
        $this->signIn('author');
        $this->patchJson($url, ['_version' => 1, 'employeeState' => 'submitted', 'marketingApprovalIntent' => 'publish'])
            ->assertOk()->assertJsonPath('data.employeeState', 'submitted');
        $this->signIn('lead');
        $this->patchJson($url, ['_version' => 2, 'employeeState' => 'finished', 'status' => 'awaiting_invoice',
            'closedFromDepartment' => 'التسويق', 'department' => 'المحاسبة', 'returnedForRevision' => false])->assertOk();
        $this->assertSame('pending', $task->fresh()->data['pricingStatus']);
        $this->assertArrayNotHasKey('marketingApprovalIntent', $task->fresh()->data);
    }

    public function test_only_the_assigned_marketer_can_recommend_a_route_during_submission(): void
    {
        $task = $this->task(['employeeState' => 'paused']);
        $url = '/api/tasks/'.rawurlencode(self::ID);
        $this->signIn('author');
        $this->patchJson($url, ['_version' => 1, 'marketingApprovalIntent' => 'publish'])->assertForbidden();
        $this->patchJson($url, ['_version' => 1, 'employeeState' => 'submitted', 'marketingApprovalIntent' => 'bad'])
            ->assertUnprocessable();
        $this->signIn('lead');
        $this->patchJson($url, ['_version' => 1, 'employeeState' => 'submitted', 'marketingApprovalIntent' => 'finish'])
            ->assertForbidden();
        $this->signIn('author');
        $this->patchJson($url, ['_version' => 1, 'employeeState' => 'submitted'])->assertOk()
            ->assertJsonMissingPath('data.marketingApprovalIntent');
        $this->patchJson($url, ['_version' => 2, 'marketingApprovalIntent' => 'publish'])->assertForbidden();
        $this->assertSame(2, $task->fresh()->version);
    }

    public function test_manager_explicitly_requesting_publication_of_own_work_must_decide_before_routing(): void
    {
        $task = $this->task(['assigneeId' => 'lead', 'assignee' => 'lead',
            'assignmentMode' => 'manager_self', 'employeeState' => 'paused']);
        $this->signIn('lead');
        $this->patchJson('/api/tasks/'.rawurlencode(self::ID), ['_version' => 1, 'employeeState' => 'submitted',
            'marketingApprovalIntent' => 'publish'])->assertOk()
            ->assertJsonPath('data.canApproveForPublishing', true)->assertJsonPath('data.employeeState', 'submitted');
        $this->approve(['version' => 2])->assertOk();
        $this->assertSame('lead', $task->fresh()->data['followUp']['senderId']);
    }

    public function test_approval_intent_does_not_apply_to_a_different_department_or_a_shared_role(): void
    {
        $task = $this->task(['employeeState' => 'paused', 'assigneeId' => 'operator', 'assignee' => 'operator',
            'department' => 'النشر']);
        $url = '/api/tasks/'.rawurlencode(self::ID);
        $this->signIn('operator');
        $submit = ['_version' => 1, 'employeeState' => 'submitted', 'marketingApprovalIntent' => 'finish'];
        $this->patchJson($url, $submit)->assertForbidden();
        $task->update(['department' => 'التسويق', 'employee_id' => 'author', 'data' => [
            'department' => 'التسويق', 'assigneeId' => 'author', 'assignee' => 'author', 'sharedDistributionChild' => true,
        ] + $task->data]);
        $this->signIn('author');
        $this->patchJson($url, $submit)->assertForbidden();
        $this->assertSame(1, $task->fresh()->version);
    }

    public function test_a_publication_correction_can_go_to_design_for_missing_information_then_back_for_fresh_approval(): void
    {
        $task = $this->distributedPublishingTask();
        $action = fn ($command, $fields = []) => $this->followUp([
            'command' => $command, 'version' => $task->fresh()->version,
        ] + $fields);
        $patch = fn ($data) => $this->patchJson('/api/tasks/'.rawurlencode(self::ID), [
            '_version' => $task->fresh()->version,
        ] + $data);
        $action('publish_return', ['note' => 'نسبة الصورة خاطئة'])->assertOk();
        $this->signIn('author');
        $action('reroute', ['department' => 'التصميم'])->assertOk();
        $this->signIn('designer');
        $patch(['assignmentMode' => 'manager_self', 'assigneeId' => 'designer'])->assertOk();
        $action('request_info', ['note' => 'ما هو القياس المطلوب؟'])->assertOk();
        $this->signIn('author');
        $this->assertSame('author', $task->fresh()->employee_id);
        $action('reroute', ['department' => 'النشر'])->assertUnprocessable();
        $action('reroute', ['department' => 'التصميم', 'employeeId' => 'designer', 'note' => '1080 × 1350'])->assertOk();
        $this->signIn('designer');
        $patch(['employeeState' => 'working'])->assertOk();
        $action('request_review')->assertOk();
        $this->signIn('author');
        $action('approve_review')->assertForbidden();
        $action('reroute', ['department' => 'النشر'])->assertUnprocessable();
        $patch(['employeeState' => 'working'])->assertOk();
        $patch(['employeeState' => 'submitted'])->assertOk();
        $this->signIn('lead');
        $this->approve(['version' => $task->fresh()->version])->assertOk();
        $this->signIn('publisher');
        $patch(['assignmentMode' => 'manager_assigned', 'assigneeId' => 'operator'])->assertOk();
        $this->signIn('operator');
        $action('publish', ['spentAmount' => '0', 'currency' => 'USD'])->assertOk();
        $this->assertSame('author', $task->fresh()->employee_id);
        $this->signIn('author');
        $action('confirm_published')->assertOk();
        $final = $task->fresh()->data;
        $this->assertSame('pending', $final['pricingStatus']);
        $this->assertSame('0.00', $final['followUp']['spentAmount']);
        $this->assertContains('1080 × 1350', array_column($final['workChat'], 'text'));
        $this->assertEqualsCanonicalizing(['designer', 'author', 'operator'], array_column($final['workTiming']['approvedExecutions'], 'employeeId'));
    }

    public function test_post_publication_design_delivery_restores_the_receipt_and_preserves_execution_credits(): void
    {
        $task = $this->distributedPublishingTask();
        $url = '/api/r34/tasks/'.rawurlencode(self::ID).'/handoff';
        $action = fn ($command, $fields = []) => $this->followUp([
            'command' => $command, 'version' => $task->fresh()->version,
        ] + $fields);
        $action('publish', ['spentAmount' => '12.50', 'currency' => 'USD'])->assertOk();
        $receipt = $task->fresh()->data['followUp'];

        $this->signIn('author');
        $this->getJson('/api/tasks/'.rawurlencode(self::ID))->assertOk()
            ->assertJsonPath('data.handoffAvailable', true)
            ->assertJsonPath('data.followUpActions', ['confirm_published']);
        $this->getJson($url.'-options')->assertOk()->assertJsonPath('data.teams.التصميم.managerId', 'designer');
        $this->postJson($url, [
            'department' => 'التصميم', 'note' => 'تصميم غلاف للبارزة',
            'version' => $task->fresh()->version, 'requestId' => (string) Str::uuid(),
        ])->assertOk();
        $this->assertSame('التصميم', $task->fresh()->department);
        $this->assertSame('in_progress', $task->fresh()->status);
        $this->signIn('designer');
        $patch = fn ($data) => $this->patchJson('/api/tasks/'.rawurlencode(self::ID), [
            '_version' => $task->fresh()->version,
        ] + $data);
        $patch(['assignmentMode' => 'manager_self', 'assigneeId' => 'designer'])->assertOk();
        $patch(['employeeState' => 'working', 'pendingPublication'=>['spentAmount'=>'900.00']])->assertOk();
        $this->travel(2)->minutes();
        $action('confirm_published')->assertForbidden();
        $action('request_review')->assertOk()->assertJsonPath('data.stage', 'published');

        $returned = $task->fresh();
        $this->assertSame('author', $returned->employee_id);
        $this->assertSame('التسويق', $returned->department);
        $this->assertSame('new', $returned->data['employeeState']);
        $this->assertSame('in_progress', $returned->status);
        $this->assertSame('published', $returned->data['followUp']['stage']);
        foreach (['senderId', 'publisherId', 'publisherName', 'publishedAt', 'publishedBy', 'spentAmount', 'currency'] as $key) {
            $this->assertSame($receipt[$key], $returned->data['followUp'][$key]);
        }
        $this->assertCount(1, array_keys(array_column($returned->data['history'], 'command'), 'publish', true));
        $this->signIn('author');
        $action('confirm_published')->assertOk();
        $saved = $task->fresh()->data;
        $this->assertSame('completed', $saved['status']);
        $this->assertSame('pending', $saved['pricingStatus']);
        $credits = $saved['workTiming']['approvedExecutions'];
        $this->assertEqualsCanonicalizing(['author', 'designer', 'operator'], array_column($credits, 'employeeId'));
        $this->assertSame(TaskExecutionClock::epoch($receipt['publishedAt']), array_column($credits, 'completedAt', 'employeeId')['operator']);
    }

    public function test_post_publication_handoff_back_to_publishing_requires_a_fresh_report(): void
    {
        $task = $this->task(['employeeState' => 'received']);
        $url = '/api/r34/tasks/'.rawurlencode(self::ID).'/handoff';
        $send = fn ($id) => $this->postJson($url, [
            'department' => 'النشر', 'employeeId' => $id,
            'version' => $task->fresh()->version, 'requestId' => (string) Str::uuid(),
        ]);
        $this->signIn('author');
        $send('operator')->assertOk();
        $this->signIn('operator');
        $this->followUp(['command' => 'publish', 'version' => $task->fresh()->version,
            'spentAmount' => '10', 'currency' => 'USD'])->assertOk();
        $this->signIn('author');
        $send('colleague')->assertOk();
        $this->signIn('colleague');
        $this->getJson('/api/tasks/'.rawurlencode(self::ID))->assertOk()
            ->assertJsonPath('data.followUpActions', ['publish', 'publish_return'])
            ->assertJsonPath('data.followUp.additionalPublication', true)
            ->assertJsonMissingPath('data.pendingPublication')
            ->assertJsonMissingPath('data.followUp.spentAmount');
        $this->followUp(['command' => 'publish', 'version' => $task->fresh()->version,
            'currency' => 'USD'])->assertUnprocessable();
        $this->followUp(['command' => 'publish', 'version' => $task->fresh()->version,
            'spentAmount' => '4.25', 'currency' => 'USD'])->assertOk();
        $returned = $task->fresh();
        $this->assertSame('author', $returned->employee_id);
        $this->assertSame('published', $returned->data['followUp']['stage']);
        $this->assertSame('colleague', $returned->data['followUp']['publisherId']);
        $this->assertSame('4.25', $returned->data['followUp']['spentAmount']);
        $this->assertCount(2, array_keys(array_column($returned->data['history'], 'command'), 'publish', true));
        $this->assertSame('10.00', $returned->data['followUp']['previousPublications'][0]['spentAmount']);
        $this->signIn('author');
        $this->followUp(['command'=>'confirm_published','version'=>$returned->version])->assertOk();
        $this->assertEqualsCanonicalizing(['author','operator','colleague'],
            array_column($task->fresh()->data['workTiming']['approvedExecutions'], 'employeeId'));
    }

    public function test_post_publication_handoff_back_through_the_marketing_queue_waits_for_assignment(): void
    {
        $task = $this->distributedPublishingTask();
        $this->followUp(['command'=>'publish','version'=>$task->version,'spentAmount'=>'3','currency'=>'USD'])->assertOk();
        $path = '/api/tasks/'.rawurlencode(self::ID);
        $send = fn ($department) => $this->postJson('/api/r34/tasks/'.rawurlencode(self::ID).'/handoff', [
            'department'=>$department, 'version'=>$task->fresh()->version, 'requestId'=>(string) Str::uuid(),
        ]);
        $this->signIn('author');
        $send('التصميم')->assertOk();
        $this->signIn('designer');
        $send('التسويق')->assertOk();
        $this->signIn('lead');
        $this->assertNull($task->fresh()->employee_id);
        $this->followUp(['command'=>'confirm_published', 'version'=>$task->fresh()->version])->assertForbidden();
        $this->patchJson($path, ['_version'=>$task->fresh()->version, 'assignmentMode'=>'manager_assigned',
            'assigneeId'=>'author'])->assertOk();
        $this->signIn('author');
        $this->getJson($path)->assertOk()->assertJsonPath('data.followUp.stage', 'published')
            ->assertJsonPath('data.followUp.spentAmount', '3.00')->assertJsonPath('data.handoffAvailable', true)
            ->assertJsonPath('data.followUpActions', ['confirm_published']);
    }

    public function test_publishing_payment_card_charges_only_the_selected_card_once_with_its_current_fee(): void
    {
        $original = $this->distributedPublishingTask();
        $api = '/api/publishing-payment-cards';
        $card = ['bank' => 'Test Bank', 'last4' => '3012', 'currency' => 'USD',
            'openingCents' => 10000, 'feeBps' => 520, 'requestId' => 'open-usd-card'];
        $usd = $this->postJson($api, $card)->assertCreated()->json('data.id');
        $eur = $this->postJson($api, ['last4' => '2002', 'currency' => 'EUR', 'requestId' => 'open-eur-card'] + $card)
            ->assertCreated()->json('data.id');
        $base = ['command' => 'publish', 'spentAmount' => '25.00', 'currency' => 'USD'];
        $this->followUp($base)->assertUnprocessable();
        $this->followUp(['paymentCardId' => $eur, 'paymentFeeBps' => 520] + $base)->assertUnprocessable();
        $this->followUp(['paymentCardId' => $usd, 'paymentFeeBps' => 0] + $base)->assertConflict();
        $report = ['paymentCardId' => $usd, 'paymentFeeBps' => 520, 'requestId' => 'publish-usd-once'] + $base;
        $this->followUp(['spentAmount' => '100.00'] + $report)->assertConflict();
        $this->assertSame($original->version, $original->fresh()->version);
        $this->getJson($api.'/'.$usd)->assertOk()->assertJsonPath('data.balanceCents', 10000);
        $this->followUp($report)->assertOk()->assertJsonPath('data.stage', 'published');
        $this->followUp($report)->assertOk();
        $this->getJson($api.'/'.$usd)->assertOk()->assertJsonPath('data.balanceCents', 7370)
            ->assertJsonCount(2, 'data.entries')->assertJsonPath('data.entries.0.kind', 'funding')
            ->assertJsonPath('data.entries.0.amountCents', 2500)->assertJsonPath('data.entries.0.feeCents', 130);
        $this->getJson($api.'/'.$eur)->assertOk()->assertJsonPath('data.balanceCents', 10000);
        $receipt = $original->fresh()->data['followUp'];
        $this->assertSame('25.00', $receipt['spentAmount']);
        $this->assertArrayNotHasKey('paymentCardId', $receipt);
        $this->assertArrayNotHasKey('paymentFeeBps', $receipt);
    }

    public function test_usd_publishing_with_a_dinar_card_checks_the_rate_and_keeps_the_original_currency(): void
    {
        $original = $this->distributedPublishingTask();
        $api = '/api/publishing-payment-cards';
        $card = ['bank' => 'Test Bank', 'last4' => '3012', 'currency' => 'JOD', 'usdRateMicros' => 708000,
            'openingCents' => 100000, 'feeBps' => 520, 'requestId' => 'open-jod-card'];
        $id = $this->postJson($api, $card)->assertCreated()->json('data.id');
        $base = ['command' => 'publish', 'spentAmount' => '100.00', 'currency' => 'USD',
            'paymentCardId' => $id, 'paymentFeeBps' => 520];
        $this->followUp($base)->assertConflict();
        $this->followUp(['paymentUsdRateMicros' => 710000] + $base)->assertConflict();
        $this->followUp(['paymentUsdRateMicros' => 708000] + $base)->assertOk();
        $this->getJson($api.'/'.$id)->assertOk()->assertJsonPath('data.balanceCents', 25518)
            ->assertJsonPath('data.entries.0.sourceCurrency', 'USD')->assertJsonPath('data.entries.0.sourceCents', 10000)
            ->assertJsonPath('data.entries.0.amountCents', 70800)->assertJsonPath('data.entries.0.feeCents', 3682);
        $this->assertSame('USD', $original->fresh()->data['followUp']['currency']);
        $this->getJson($api.'/history?currency=JOD&feeBps=520&usdRateMicros=708000')->assertOk()->assertJsonPath('data.count', 0);
    }

    public function test_follow_up_publish_requires_current_reserve_warning_even_for_fee_only_shortfall(): void
    {
        $task = $this->distributedPublishingTask();
        Customer::create(['id' => 'same-name', 'data' => ['name' => 'Client']]);
        $api = '/api/publishing-payment-cards';
        $id = $this->postJson($api, ['bank' => 'Test Bank', 'last4' => '3012', 'currency' => 'JOD',
            'usdRateMicros' => 708000, 'openingCents' => 0, 'requestId' => 'open-reserved'])->assertCreated()->json('data.id');
        $url = $api.'/'.$id;
        foreach (['client', 'same-name'] as $i => $customer) {
            $this->postJson($url.'/entries', ['kind' => 'deposit', 'amountCents' => 20000, 'allocationCents' => 20000,
                'customerId' => $customer, 'requestId' => 'reserve-'.$customer, 'version' => $i + 1])->assertOk();
        }
        $publish = ['command' => 'publish', 'spentAmount' => '25.00', 'currency' => 'USD',
            'paymentCardId' => $id, 'paymentUsdRateMicros' => 708000, 'paymentFeeBps' => 520];
        $this->followUp($publish)->assertConflict();
        $confirmed = ['paymentConfirmReserved' => true, 'requestId' => 'publish-reserved'] + $publish;
        $this->followUp($confirmed)->assertConflict();
        $this->followUp(['paymentCardVersion' => 2] + $confirmed)->assertConflict();
        $this->assertSame($task->version, $task->fresh()->version);
        $this->getJson($url)->assertOk()->assertJsonPath('data.balanceCents', 40000)->assertJsonCount(3, 'data.entries');
        $this->followUp(['paymentCardVersion' => 3] + $confirmed)->assertOk();
        $this->followUp(['paymentCardVersion' => 3] + $confirmed)->assertOk();
        $entry = $this->getJson($url)->assertOk()->assertJsonCount(4, 'data.entries')->assertJsonPath('data.balanceCents', 21380)
            ->assertJsonPath('data.reservedCents', 22300)->assertJsonPath('data.availableCents', -920)
            ->assertJsonPath('data.entries.0.customerId', 'client')->assertJsonPath('data.entries.0.allocationDeltaCents', -17700)
            ->assertJsonPath('data.entries.0.shortfallCents', 920)
            ->assertJsonPath('data.entries.0.affectedCustomers.0.customerId', 'same-name')->json('data.entries.0.id');
        $this->postJson($url.'/corrections', ['action' => 'edit', 'entryId' => $entry, 'version' => 4,
            'requestId' => 'reassign-task', 'amountCents' => 2500, 'customerId' => 'same-name',
            'reason' => 'تغيير عميل المهمة'])->assertUnprocessable();
        $receipt = $task->fresh()->data['followUp'];
        $this->assertArrayNotHasKey('paymentConfirmReserved', $receipt);
        $this->assertArrayNotHasKey('paymentCardVersion', $receipt);
    }

    public function test_publishing_payment_card_is_not_required_for_zero_spend(): void
    {
        $this->distributedPublishingTask();
        $api = '/api/publishing-payment-cards';
        $this->postJson($api, ['bank' => 'Test Bank', 'last4' => '3012', 'currency' => 'USD',
            'openingCents' => 10000, 'feeBps' => 520, 'requestId' => 'open-usd-card'])->assertCreated();
        $this->followUp(['command' => 'publish', 'spentAmount' => '0.00', 'currency' => 'USD'])->assertOk();
        $this->getJson($api)->assertOk()->assertJsonPath('data.cards.0.balanceCents', 10000)
            ->assertJsonPath('data.cards.0.version', 1);
    }

    public function test_only_original_marketing_submitter_confirms_publication_before_executive_pricing(): void
    {
        Setting::updateOrCreate(['id' => Hierarchy::KEY], [
            'value' => ['executiveId' => 'peer', 'enabled' => true], 'version' => 1,
        ]);
        $task = $this->distributedPublishingTask();
        $url = '/api/tasks/'.rawurlencode(self::ID);
        $this->getJson($url)->assertOk()->assertJsonPath('data.followUpActions', ['publish', 'publish_return']);
        $this->patchJson($url, ['_version' => 3, 'employeeState' => 'working'])->assertOk();
        $this->travel(3)->minutes();
        $report = ['command' => 'publish', 'spentAmount' => '0125.5', 'currency' => 'USD',
            'requestId' => (string) Str::uuid(), 'version' => 4];
        $this->followUp($report)->assertOk()->assertJsonPath('data.stage', 'published');
        $this->followUp($report)->assertOk();
        $published = $task->fresh();
        $this->assertSame(5, $published->version);
        $this->assertSame('author', $published->employee_id);
        $this->assertSame('التسويق', $published->department);
        $this->assertSame('in_progress', $published->status);
        $this->assertSame('new', $published->data['employeeState']);
        $receipt = $published->data['followUp'];
        $this->assertSame('operator', $receipt['publisherId']);
        $this->assertSame('u-operator', $receipt['publishedBy']);
        $this->assertSame('125.50', $receipt['spentAmount']);
        $this->assertSame('USD', $receipt['currency']);
        $this->assertEqualsWithDelta(180000, $published->data['workTiming']['totalMs'], 3000);
        $this->assertSame(0, $published->data['workTiming']['activeStartedAt']);
        $this->assertSame($task->data['workTiming']['approvedExecutions'], $published->data['workTiming']['approvedExecutions']);
        $this->assertSame($task->data['workChat'], $published->data['workChat']);
        $this->signIn('peer');
        $this->getJson('/api/r34/task-pricing')->assertOk()->assertJsonCount(0, 'data.items');
        $this->signIn('author');
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonFragment([
            'title' => 'تم النشر: Post', 'body' => 'مبلغ التمويل: 125.50 USD. أكّد الإنهاء لإغلاق المهمة.',
        ]);
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.id', self::ID)
            ->assertJsonPath('data.0.followUpActions', ['confirm_published']);
        $this->travel(30)->minutes();
        $confirm = ['command' => 'confirm_published', 'version' => 5, 'requestId' => (string) Str::uuid()];
        $this->followUp($confirm)->assertOk()->assertJsonPath('data.stage', 'completed');
        $this->followUp($confirm)->assertOk();
        $finished = $task->fresh();
        $this->assertSame(6, $finished->version);
        $this->assertSame('completed', $finished->status);
        $this->assertSame('المهمات', $finished->department);
        $this->assertNull($finished->employee_id);
        $this->assertSame('u-author', $finished->data['followUp']['completedBy']);
        $this->assertSame('pending', $finished->data['pricingStatus']);
        $this->assertSame('التسويق', $finished->data['followUpFromDepartment']);
        $this->assertSame($published->data['workTiming']['sessions'], $finished->data['workTiming']['sessions']);
        $credits = $finished->data['workTiming']['approvedExecutions'];
        $this->assertSame(['author', 'operator'], array_column($credits, 'employeeId'));
        $this->assertSame($published->data['workTiming']['approvedExecutions'][0], $credits[0]);
        $this->assertSame(TaskExecutionClock::epoch($receipt['publishedAt']), $credits[1]['completedAt']);
        $this->signIn('peer');
        $this->getJson('/api/r34/task-pricing')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', self::ID)->assertJsonPath('data.items.0.amount', null);
        $this->postJson('/api/r34/tasks/'.rawurlencode(self::ID).'/approve-pricing', [
            'version' => 6, 'requestId' => (string) Str::uuid(), 'amount' => '150.00', 'currency' => 'USD',
        ])->assertOk()->assertJsonPath('data.pricingStatus', 'approved');
        $invoicing = $task->fresh();
        $this->assertSame('المحاسبة', $invoicing->department);
        $this->assertSame('awaiting_invoice', $invoicing->status);
        $this->assertSame($finished->data['followUp'], $invoicing->data['followUp']);
    }

    public function test_reporting_publication_requires_approval_current_publisher_actual_amount_and_original_sender(): void
    {
        $task = $this->distributedPublishingTask();
        $report = ['command' => 'publish', 'spentAmount' => '0', 'currency' => 'SYP'];
        $this->followUp(['command' => 'publish'])->assertUnprocessable();
        foreach ([['spentAmount' => '-1'], ['spentAmount' => '10.123'], ['spentAmount' => '1234567890123'],
            ['spentAmount' => 15], ['spentAmount' => '1e3'], ['currency' => 'ZZZ'], ['currency' => null],
            ['employeeId' => 'editor'], ['department' => 'التصميم']] as $invalid) {
            $this->followUp($invalid + $report)->assertUnprocessable();
        }
        $this->followUp(['version' => 2] + $report)->assertConflict();
        $this->followUp(['command' => 'request_review'])->assertForbidden();
        $this->followUp(['command' => 'confirm_published'])->assertForbidden();
        foreach (['publisher', 'colleague', 'author', 'lead', 'root'] as $id) {
            $this->signIn($id);
            $this->assertContains($this->followUp($report)->status(), [403, 404], $id);
        }
        $this->signIn('operator');
        User::whereKey('u-author')->update(['active' => false]);
        $this->followUp($report)->assertConflict();
        $this->assertSame($task->getRawOriginal(), $task->fresh()->getRawOriginal());
        User::whereKey('u-author')->update(['active' => true]);
        $this->followUp($report)->assertOk();
        $this->assertSame('0.00', $task->fresh()->data['followUp']['spentAmount']);
        foreach (['publisher', 'operator', 'editor', 'lead', 'root'] as $id) {
            $this->signIn($id);
            $this->assertContains($this->followUp(['command' => 'confirm_published', 'version' => 4])->status(), [403, 404], $id);
        }
        $this->signIn('author');
        $this->followUp(['version' => 4] + $report)->assertForbidden();
        $this->followUp(['command' => 'confirm_published', 'version' => 3])->assertConflict();
        $this->followUp(['command' => 'confirm_published', 'version' => 4, 'spentAmount' => '9'])->assertUnprocessable();
        $this->assertSame(4, $task->fresh()->version);
    }

    public function test_only_the_primary_admin_can_correct_text_without_changing_the_publication(): void
    {
        $row = $this->distributedPublishingTask();
        $url = '/api/tasks/'.rawurlencode(self::ID);
        $flow = $row->data['followUp'];
        $root = User::findOrFail('u-root');
        $root->update(['username' => 'secondary_root']);
        $this->signIn('root');
        $this->patchJson($url, ['_version' => 3, 'description' => 'Not approved'])->assertConflict();
        $root->update(['username' => 'mosh_admin']);
        $this->signIn('root');
        $this->patchJson($url, ['_version' => 3, 'description' => 'وصف منقّح'])->assertOk();
        $this->assertSame($flow, $row->fresh()->data['followUp']);
        $this->signIn('operator');
        $this->followUp(['version' => 4, 'command' => 'publish', 'spentAmount' => '7', 'currency' => 'EUR'])->assertOk();
        $receipt = $row->fresh()->data['followUp'];
        $this->signIn('root');
        $this->patchJson($url, ['_version' => 5, 'title' => 'تصحيح العنوان'])->assertOk()
            ->assertJsonPath('data.title', 'تصحيح العنوان');
        $this->assertSame($receipt, $row->fresh()->data['followUp']);
        $this->assertSame('author', $row->fresh()->employee_id);
        $this->signIn('author');
        $this->followUp(['version' => 6, 'command' => 'confirm_published'])->assertOk();
    }

    public function test_generic_updates_cannot_bypass_either_publication_step(): void
    {
        $task = $this->distributedPublishingTask();
        $url = '/api/tasks/'.rawurlencode(self::ID);
        $this->patchJson($url, ['_version' => 3, 'employeeState' => 'working'])->assertOk();
        $this->patchJson($url, ['_version' => 4, 'employeeState' => 'submitted'])->assertConflict();
        $this->patchJson($url, ['_version' => 4, 'employeeState' => 'paused'])->assertOk();
        $this->signIn('root');
        foreach ([['status' => 'completed'], ['parentTaskId' => 'another'], ['employeeState' => 'finished'],
            ['department' => 'التصميم', 'assigneeId' => '', 'assignee' => '', 'employeeState' => 'new'],
            ['taskNo' => 'TASK/OTHER']] as $patch) {
            $this->patchJson($url, ['_version' => 5] + $patch)->assertConflict();
        }
        $this->signIn('operator');
        $this->followUp(['version' => 5, 'command' => 'publish', 'spentAmount' => '7', 'currency' => 'EUR'])->assertOk();
        $this->signIn('author');
        $this->patchJson($url, ['_version' => 6, 'employeeState' => 'working'])->assertConflict();
        $this->followUp(['version' => 6, 'command' => 'reroute', 'department' => 'التصميم'])->assertForbidden();
        $this->signIn('root');
        foreach ([['assigneeId' => 'editor'], ['employeeState' => 'submitted'], ['employeeState' => 'finished'],
            ['status' => 'completed'], ['status' => 'awaiting_invoice', 'department' => 'المحاسبة']] as $patch) {
            $this->patchJson($url, ['_version' => 6] + $patch)->assertConflict();
        }
        $this->assertSame(6, $task->fresh()->version);
        $this->assertSame('author', $task->fresh()->employee_id);
    }

    public function test_older_approval_survives_reassignment_and_a_former_preset_submitter_can_confirm(): void
    {
        $task = $this->distributedPublishingTask();
        $legacy = $task->data;
        unset($legacy['followUp']['publishingApproved']);
        $task->update(['data' => $legacy]);
        $url = '/api/tasks/'.rawurlencode(self::ID);
        $this->signIn('publisher');
        $this->getJson($url)->assertOk()->assertJsonPath('data.followUp.publishingApproved', true)
            ->assertJsonPath('data.followUpActions', []);
        $this->patchJson($url, ['_version' => 3, 'assigneeId' => 'colleague', 'assignmentMode' => 'manager_assigned'])
            ->assertOk()->assertJsonPath('data.followUp.publishingApproved', true);
        $this->assertTrue($task->fresh()->data['followUp']['publishingApproved']);
        $report = ['command' => 'publish', 'version' => 4, 'spentAmount' => '20', 'currency' => 'SAR'];
        $this->signIn('operator');
        $this->assertContains($this->followUp($report)->status(), [403, 404]);
        $this->signIn('colleague');
        User::findOrFail('u-author')->update(['data' => ['taskScope' => 'mine', 'globalOverrides' => [
            'personalTaskCompleted' => true,
        ], 'moduleOverrides' => [
            'marketing' => ['view' => false, 'running' => false, 'list' => false, 'details' => false, 'status' => false],
            'social' => ['view' => true, 'running' => true, 'list' => false, 'details' => true, 'status' => true],
        ]]]);
        $this->followUp($report)->assertOk();
        $this->assertSame('colleague', $task->fresh()->data['followUp']['publisherId']);
        $this->signIn('author');
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.marketingTasksOnly', false)
            ->assertJsonPath('data.marketingEmployeePermissions.view', true);
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.followUpActions', ['confirm_published']);
        $this->getJson('/api/task-views/completed')->assertOk()->assertJsonCount(0, 'data');
        $this->followUp(['command' => 'confirm_published', 'version' => 5])->assertOk();
        $this->assertSame('pending', $task->fresh()->data['pricingStatus']);
        $this->getJson('/api/task-views/completed')->assertOk()->assertJsonPath('data.0.id', self::ID)
            ->assertJsonPath('data.0.department', 'التسويق');
    }

    public function test_one_manager_executing_both_roles_must_still_confirm_and_keeps_both_credits(): void
    {
        Setting::findOrFail('department-managers')->update(['value' => ['التسويق' => 'lead', 'النشر' => 'lead']]);
        $task = $this->task(['assigneeId' => 'lead', 'assignee' => 'lead']);
        $this->signIn('root');
        $this->approve()->assertOk();
        $this->signIn('lead');
        $this->patchJson('/api/tasks/'.rawurlencode(self::ID), [
            '_version' => 2, 'assignmentMode' => 'manager_self', 'assigneeId' => 'lead',
        ])->assertOk()->assertJsonPath('data.followUpActions', ['publish', 'publish_return']);
        $this->followUp(['command' => 'publish', 'spentAmount' => '10', 'currency' => 'USD'])
            ->assertOk()->assertJsonPath('data.task.followUpActions', ['confirm_published']);
        $this->assertSame('التسويق', $task->fresh()->department);
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonFragment(['title' => 'تم النشر: Post']);
        $this->followUp(['command' => 'confirm_published', 'version' => 4])->assertOk();
        $records = $task->fresh()->data['workTiming']['approvedExecutions'];
        $this->assertSame(['lead', 'lead'], array_column($records, 'employeeId'));
        $this->assertSame(['التسويق', 'النشر'], array_column($records, 'department'));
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
            $this->followUp(['command' => 'publish', 'version' => 1, 'spentAmount' => '0', 'currency' => 'USD'])->assertForbidden();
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
