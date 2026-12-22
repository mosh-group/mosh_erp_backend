<?php

namespace Tests\Feature;

use App\Models\{Employee, Role, Setting, Task, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class TaskReadQueryTest extends TestCase
{
    use RefreshDatabase;

    private function account(string $id, string $scope, array $data = []): User
    {
        $root = $scope === 'root';
        $roleId = $root ? 'app_programmer' : 'role-'.$id;
        Role::firstOrCreate(['id' => $roleId], [
            'name' => $roleId,
            'data' => [
                'taskScope' => $scope,
                'scope' => 'custom',
                'modules' => ['marketing' => ['list' => true, 'details' => true]],
            ],
        ]);
        Employee::create([
            'id' => 'E-'.$id, 'status' => 'active', 'department' => 'التسويق',
            'data' => ['name' => $id, 'department' => 'التسويق', 'employmentStatus' => 'active'],
        ]);

        return User::create([
            'id' => $id, 'name' => $id, 'username' => $id, 'password' => 'Synthetic-password123!',
            'role_id' => $roleId, 'employee_id' => 'E-'.$id, 'department' => 'التسويق',
            'active' => true, 'is_root' => $root, 'must_change' => false, 'data' => $data,
        ]);
    }

    private function authenticate(User $user): void
    {
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'last_activity' => time()]);
    }

    private function task(string $id, array $data = [], array $columns = []): void
    {
        $document = $data + [
            'title' => $id, 'department' => 'التسويق', 'status' => 'in_progress',
            'createdAt' => '2026-10-01T10:00:00Z',
        ];
        Task::create($columns + [
            'id' => $id, 'department' => $document['department'], 'status' => $document['status'],
            'data' => $document, 'created_at' => '2026-10-01 10:00:00',
        ]);
    }

    public function test_platform_programs_persist_counts_and_preserve_task_visibility(): void
    {
        $this->seed();
        $url = '/api/platform/programs';
        $root = $this->account('platform-owner', 'root');
        $member = $this->account('platform-member', 'mine', ['moduleOverrides' => ['platform' => [
            'view' => true, 'dashboard' => true, 'create' => false, 'edit' => true,
        ]]]);
        $outside = $this->account('platform-outsider', 'mine');
        $this->task('PLATFORM/001', ['title' => 'مرحلة التصوير', 'taskNo' => 'TASK/00392', 'department' => 'MOSH MEDIA',
            'assigneeId' => $member->employee_id, 'assignee' => 'موظف المنصة', 'notes' => 'internal-storyboard']);
        $this->task('PLATFORM/002', ['title' => 'مراجعة حلقات', 'department' => 'MOSH MEDIA']);
        $this->task('PLATFORM/DELETED', ['department' => 'MOSH MEDIA', 'deletedAt' => '2026-10-02']);
        $this->task('M/0001', ['title' => 'مهمة التسويق']);

        $this->getJson($url)->assertUnauthorized();
        $this->authenticate($outside->fresh());
        $this->getJson($url)->assertForbidden();
        $this->getJson($url.'/task-options')->assertForbidden();
        $this->postJson($url, [])->assertForbidden();

        $this->authenticate($root->fresh());
        $this->getJson($url)->assertOk()->assertJsonPath('data.canCreate', true)->assertJsonCount(0, 'data.programs');
        $this->getJson($url.'/task-options?q='.urlencode('التصوير'))->assertOk()
            ->assertJsonPath('data.tasks.0.id', 'PLATFORM/001')->assertJsonCount(1, 'data.tasks');
        $this->getJson($url.'/task-options?q=internal-storyboard')->assertOk()->assertJsonCount(0, 'data.tasks');
        $this->getJson($url.'/task-options?q=00392')->assertOk()->assertJsonCount(1, 'data.tasks')
            ->assertJsonPath('data.tasks.0.taskNo', 'TASK/00392');

        $payload = ['name' => 'برنامج المنصة', 'participantCount' => 12, 'completedEpisodeCount' => 4,
            'taskIds' => ['PLATFORM/001', 'PLATFORM/002'], 'requestId' => 'platform-test-create-0001'];
        $this->postJson($url, array_replace($payload, ['taskIds' => ['M/0001']]))->assertUnprocessable();
        $this->postJson($url, array_replace($payload, ['taskIds' => ['PLATFORM/DELETED']]))->assertUnprocessable();
        $this->postJson($url, array_replace($payload, ['participantCount' => -1]))->assertUnprocessable();

        $created = $this->postJson($url, $payload)->assertCreated()->assertJsonPath('data.participantCount', 12)
            ->assertJsonPath('data.completedEpisodeCount', 4)->assertJsonPath('data.taskCount', 2)
            ->assertJsonPath('data.tasks.0', ['id' => 'PLATFORM/001', 'taskNo' => 'TASK/00392', 'title' => 'مرحلة التصوير',
                'status' => 'in_progress', 'assignee' => 'موظف المنصة'])
            ->assertJsonPath('data._version', 1);
        $id = $created->json('data.id');
        $this->assertStringContainsString('no-store', $created->headers->get('Cache-Control'));
        $this->postJson($url, $payload)->assertCreated()->assertJsonPath('data.id', $id);
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data.programs')->assertJsonPath('data.programs.0.id', $id);

        $this->authenticate($member->fresh());
        $this->getJson($url)->assertOk()->assertJsonPath('data.programs.0.taskCount', 1)
            ->assertJsonPath('data.canCreate', false)->assertJsonPath('data.canEdit', true)
            ->assertJsonMissing(['id' => 'PLATFORM/002']);
        $this->getJson($url.'/task-options')->assertOk()->assertJsonCount(1, 'data.tasks')
            ->assertJsonPath('data.tasks.0.id', 'PLATFORM/001');
        $this->postJson($url, $payload)->assertForbidden();

        $edit = array_replace($payload, ['participantCount' => 13, 'taskIds' => ['PLATFORM/001'],
            '_version' => 1, 'requestId' => 'platform-test-edit-0001']);
        $this->putJson($url.'/'.$id, array_replace($edit, ['taskIds' => ['PLATFORM/002']]))->assertUnprocessable();
        $this->putJson($url.'/'.$id, $edit)->assertOk()->assertJsonPath('data._version', 2)
            ->assertJsonPath('data.participantCount', 13)->assertJsonPath('data.taskCount', 1);
        $this->putJson($url.'/'.$id, array_replace($edit, ['requestId' => 'platform-test-edit-stale']))->assertConflict();

        $this->authenticate($root->fresh());
        $this->getJson($url)->assertOk()->assertJsonPath('data.programs.0.participantCount', 13)
            ->assertJsonPath('data.programs.0.taskCount', 2);
        $moved = Task::findOrFail('PLATFORM/002');
        $moved->update(['department' => 'التسويق', 'data' => array_replace($moved->data, ['department' => 'التسويق'])]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.programs.0.tasks.1.id', 'PLATFORM/002');
        $this->getJson($url.'/task-options')->assertOk()->assertJsonCount(1, 'data.tasks');

        $this->deleteJson($url.'/'.$id)->assertMethodNotAllowed();
        $this->getJson('/api/settings/_mosh_platform_program_'.$id)->assertNotFound();
    }


    public function test_main_task_list_pages_at_sql_and_preserves_sort_urgency_and_arabic_search(): void
    {
        $this->seed();
        $this->authenticate($this->account('read-root', 'root'));
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.canOpenTasksSection', true);
        $this->task('normal', ['title' => 'تصميم ألف']);
        $this->task('urgent', ['title' => 'تصميم ياء', 'priority' => 'urgent']);
        $this->task('normal-legacy', ['title' => 'تصميم باء', 'isUrgent' => false, 'urgent' => true]);
        $this->task('child', ['title' => 'تصميم فرعي', 'parentTaskId' => 'normal']);
        $this->task('archive', ['title' => 'تصميم مؤرشف', 'status' => 'archived_no_invoice']);
        $this->task('deleted', ['title' => 'تصميم محذوف', 'deletedAt' => '2026-10-02']);

        DB::enableQueryLog();
        $response = $this->getJson('/api/tasks?view=main&perPage=1&sort=title&filter[status]=in_progress&q='.urlencode('تصميم'))
            ->assertOk()->assertJsonPath('data.0.id', 'urgent')->assertJsonPath('meta.total', 3)->assertJsonPath('meta.lastPage', 3);
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();
        $response->assertJsonCount(1, 'data');
        $this->assertMatchesRegularExpression('/from ["\x60]tasks["\x60].*limit 1/s', $sql);
    }

    public function test_an_all_tasks_scope_does_not_make_an_account_the_primary_admin(): void
    {
        $this->seed();
        $user = $this->account('other-admin', 'all', [
            'canOpenTasksSection' => true, 'canTrackCompanyTasks' => true,
            'globalOverrides' => ['viewAllTasks' => true],
            'moduleOverrides' => ['tasks' => ['view' => true, 'list' => true]],
        ]);
        $user->update(['role_id' => 'role_admin']);
        $this->authenticate($user->fresh());
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.canOpenTasksSection', false)
            ->assertJsonPath('data.canTrackCompanyTasks', false);
        $this->getJson('/api/tasks?view=main')->assertForbidden();
        $this->getJson('/api/task-views/company')->assertForbidden();
    }

    public function test_customer_options_and_paging_respect_each_task_lists_permissions(): void
    {
        $this->seed();
        $manager = $this->account('client-filter', 'department', [
            'globalOverrides' => ['viewAllTasks' => true],
            'moduleOverrides' => ['tasks' => ['view' => true, 'list' => true], 'design' => ['view' => false]],
        ]);
        Setting::findOrFail('department-managers')->update(['value' => ['التسويق' => $manager->employee_id]]);
        $this->authenticate($manager);
        $this->task('one', ['customer' => 'موش', 'title' => 'تصميم']);
        $this->task('two', ['customer' => 'موش', 'title' => 'تصوير']);
        $this->task('other', ['customer' => 'موش ميديا', 'title' => 'تصوير']);
        $this->task('private', ['department' => 'التصميم', 'customer' => 'خاص']);
        $this->task('deleted', ['customer' => 'محذوف', 'deletedAt' => '2026-10-03']);
        $this->task('legacy', ['customer' => '']);
        $this->getJson('/api/task-views/summary?customer='.urlencode('موش'))->assertOk()->assertJsonPath('data.total', 2);
        $this->getJson('/api/tasks?view=main&includeCustomers=1')->assertForbidden();
        $this->getJson('/api/task-views/company?includeCustomers=1')->assertForbidden();

        config(['mosh.general_task_accounts' => [$manager->id => $manager->employee_id]]);
        foreach (['/api/tasks?view=main&perPage=1', '/api/task-views/company?perPage=1'] as $path) {
            $query = $path.'&customer='.urlencode('موش');
            $response = $this->getJson($query.'&includeCustomers=1&page=2')
                ->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('meta.lastPage', 2)
                ->assertJsonPath('data.0.customer', 'موش');
            $this->assertEqualsCanonicalizing(['موش', 'موش ميديا'], $response->json('meta.customers'));
            $this->getJson($query.'&q='.urlencode('تصوير'))->assertOk()
                ->assertJsonMissingPath('meta.customers')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', 'two');
            $this->getJson($path.'&customer='.urlencode('خاص'))->assertOk()->assertJsonPath('meta.total', 0);
            $this->getJson($path.'&customer[]=bad')->assertUnprocessable();
        }
    }

    public function test_sql_scopes_and_summary_match_detail_permission_with_legacy_rows(): void
    {
        $this->seed();
        $manager = $this->account('scope-manager', 'department', ['moduleOverrides' => ['design' => ['view' => false]]]);
        Setting::findOrFail('department-managers')->update(['value' => ['التسويق' => $manager->employee_id]]);
        $this->authenticate($manager);
        $this->task('marketing');
        $this->task('owned-legacy', ['department' => 'قسم مخصص', 'employeeId' => $manager->employee_id]);
        $this->task('denied-owned', ['department' => 'التصميم', 'assigneeId' => $manager->employee_id]);
        $this->task('explicit-empty', ['department' => 'قسم مخصص', 'assigneeId' => null, 'employeeId' => $manager->employee_id]);
        $this->task('outside', ['department' => 'قسم مخصص']);

        $list = $this->getJson('/api/tasks')->assertOk()->assertJsonPath('meta.total', 2)->json('data');
        $this->assertSame(['marketing', 'owned-legacy'], array_column($list, 'id'));
        $this->getJson('/api/tasks/owned-legacy')->assertOk();
        $this->getJson('/api/tasks/denied-owned')->assertNotFound();
        $this->getJson('/api/tasks/explicit-empty')->assertNotFound();
        $this->getJson('/api/task-views/summary')->assertOk()->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.byStatus.in_progress', 2);
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.id', 'owned-legacy')->assertJsonCount(1, 'data');
    }

    public static function broadEmployeeGrants(): array
    {
        return [
            'employee department' => ['department', false],
            'employee all' => ['all', false],
            'custom limited role' => ['all', true],
        ];
    }

    #[DataProvider('broadEmployeeGrants')]
    public function test_employee_grants_do_not_expose_other_assignees_or_unassigned_work(string $scope, bool $custom): void
    {
        $this->seed();
        $employee = $this->account('employee', $scope, [
            'taskScope' => $scope, 'globalOverrides' => ['viewAllTasks' => true],
            'moduleOverrides' => ['marketing' => ['view' => true, 'list' => true, 'details' => true, 'assign' => true]],
        ]);
        if ($custom) {
            $employee->role->update(['data' => ['scope' => 'department_limited', 'taskScope' => $scope]]);
        } else {
            $employee->update(['role_id' => 'role_employee']);
        }
        $this->authenticate($employee->fresh());
        $this->task('queue', ['customer' => 'Queue']);
        $this->task('own', ['customer' => 'Mine', 'assigneeId' => $employee->employee_id, 'parentTaskId' => 'queue']);
        $this->task('other', ['customer' => 'Hidden', 'assigneeId' => 'OTHER', 'employeeId' => $employee->employee_id,
            'parentTaskId' => 'queue']);
        $this->task('other-department', ['department' => 'التصميم', 'assigneeId' => 'OTHER']);

        $this->getJson('/api/tasks?includeCustomers=1')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.customers', ['Mine'])->assertJsonPath('data.0.id', 'own');
        $this->getJson('/api/tasks?scope=department')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/task-views/summary')->assertOk()->assertJsonPath('data.total', 1);
        foreach (['', '&tasks=mine'] as $filter) {
            $this->getJson('/api/bootstrap?section=marketing'.$filter)->assertOk()
                ->assertJsonCount(1, 'data.state.salesTasks')->assertJsonPath('data.state.salesTasks.0.id', 'own');
        }
        $this->getJson('/api/tasks/own')->assertOk();
        $this->getJson('/api/task-views/family/own')->assertOk()->assertJsonCount(1, 'data');
        foreach (['other', 'queue', 'other-department'] as $hidden) {
            $this->getJson('/api/tasks/'.$hidden)->assertNotFound();
        }
    }

    public function test_employee_managing_another_department_only_gets_team_access_there_while_effective(): void
    {
        $this->seed();
        $grants = ['view' => true, 'list' => true, 'details' => true];
        $employee = $this->account('lead', 'all', [
            'taskScope' => 'all', 'moduleOverrides' => [
                'marketing' => $grants, 'design' => $grants, 'tasks' => $grants + ['edit' => true, 'assign' => true],
            ],
        ]);
        $employee->update(['role_id' => 'role_employee']);
        $this->authenticate($employee->fresh());
        $this->task('own', ['assigneeId' => $employee->employee_id]);
        $this->task('home-coworker', ['assigneeId' => 'OTHER']);
        $this->task('team', ['department' => 'التصميم', 'assigneeId' => 'OTHER']);
        $this->task('queue', ['department' => 'التصميم']);
        $followUp = ['department' => 'المهمات', 'employeeState' => 'finished', 'assigneeId' => ''];
        $this->task('team-followup', $followUp + ['followUpFromDepartment' => 'التصميم']);
        $this->task('unrelated-followup', $followUp + ['followUpFromDepartment' => 'التسويق']);
        $map = Setting::findOrFail('department-managers');
        $map->update(['value' => ['التصميم' => $employee->employee_id]]);
        $visible = $this->getJson('/api/bootstrap?section=design')->assertOk()->json('data.state.salesTasks');
        $this->assertEqualsCanonicalizing(['own', 'team', 'queue'], array_column($visible, 'id'));
        $this->getJson('/api/tasks/home-coworker')->assertNotFound();
        $this->getJson('/api/tasks/team')->assertOk();
        $this->getJson('/api/tasks/team-followup')->assertOk();
        $this->getJson('/api/tasks/unrelated-followup')->assertNotFound();
        $map->update(['value' => []]);
        $this->getJson('/api/tasks/team')->assertNotFound();
        $this->getJson('/api/tasks/team-followup')->assertNotFound();
        $this->getJson('/api/tasks')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', 'own');
    }

    public function test_account_can_track_only_completed_package_services_without_opening_other_departments(): void
    {
        $this->seed();
        $manager = $this->account('package-manager', 'department', [
            'globalOverrides' => ['completedPackageTasksOnly' => true, 'viewArchive' => false],
            'moduleOverrides' => ['design' => ['view' => false, 'list' => false, 'details' => false]],
        ]);
        $otherManager = $this->account('regular-manager', 'department');
        Setting::findOrFail('department-managers')->update([
            'value' => ['التسويق' => $manager->employee_id, 'المبيعات' => $otherManager->employee_id],
        ]);

        $this->task('package');
        $service = [
            'parentTaskId' => 'package', 'parentTaskNo' => 'P-42', 'parentTaskTitle' => 'باقة الحملة',
            'department' => 'التصميم', 'description' => 'private project notes',
        ];
        $this->task('approved-service', ['status' => 'completed'] + $service, ['parent_id' => 'package']);
        $this->task('legacy-service', ['status' => 'invoiced'] + $service);
        $this->task('pending-service', ['employeeState' => 'submitted'] + $service, ['parent_id' => 'package']);
        $this->task('cancelled-service', ['status' => 'cancelled'] + $service);
        $this->task('archived-service', ['status' => 'archived_invoiced'] + $service);
        $this->task('deleted-service', ['status' => 'completed', 'deletedAt' => '2026-10-02'] + $service);
        $this->task('normal-task', ['status' => 'completed']);
        $this->task('single-parent');
        $this->task('single-child', ['parentTaskId' => 'single-parent', 'status' => 'completed']);
        $this->task('nested-service', ['parentTaskId' => 'approved-service', 'status' => 'completed']);
        $this->task('nested-sibling', ['parentTaskId' => 'approved-service']);

        $this->authenticate($manager);
        $this->getJson('/api/task-views/company')->assertForbidden();
        config(['mosh.general_task_accounts' => [$manager->id => $manager->employee_id]]);
        $list = $this->getJson('/api/task-views/company')->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonMissingPath('data.0.description')->assertJsonMissingPath('data.1.description');
        $this->assertEqualsCanonicalizing(['approved-service', 'legacy-service'], array_column($list->json('data'), 'id'));
        $this->getJson('/api/task-views/company?perPage=1&q=P-42')->assertOk()
            ->assertJsonPath('data.0.parentTaskTitle', 'باقة الحملة')
            ->assertJsonPath('meta.total', 2)->assertJsonPath('meta.lastPage', 2);
        $this->getJson('/api/tasks/approved-service')->assertNotFound();
        $this->getJson('/api/task-views/family/approved-service')->assertNotFound();
        $this->getJson('/api/tasks/normal-task')->assertOk();

        $this->authenticate($otherManager);
        $this->getJson('/api/task-views/company?q=normal-task')->assertForbidden();
        config(['mosh.general_task_accounts' => [$otherManager->id => $otherManager->employee_id]]);
        $this->getJson('/api/task-views/company?q=normal-task')->assertOk()
            ->assertJsonPath('data.0.id', 'normal-task');
    }

    public function test_family_links_column_only_children_from_either_direction_without_persisting_the_link(): void
    {
        $this->seed();
        $this->authenticate($this->account('family-owner', 'root'));
        $this->task('main');
        $this->task('child', ['department' => 'التصميم'], ['parent_id' => 'main']);
        $this->task('member', ['parentTaskId' => ''], ['parent_id' => 'child']);
        $this->task('json-only', ['parentTaskId' => 'main']);
        $this->task('removed', ['deletedAt' => '2026-10-02'], ['parent_id' => 'main']);

        foreach (['main', 'child', 'member'] as $id) {
            $family = $this->getJson('/api/task-views/family/'.$id)->assertOk()->assertJsonCount(4, 'data');
            $rows = array_column($family->json('data'), null, 'id');
            $this->assertArrayNotHasKey('parentTaskId', $rows['main']);
            $this->assertSame('main', $rows['child']['parentTaskId'] ?? null);
            $this->assertSame('child', $rows['member']['parentTaskId'] ?? null);
            $this->assertSame('main', $rows['json-only']['parentTaskId']);
        }

        $this->assertArrayNotHasKey('parentTaskId', Task::findOrFail('child')->data);
        $this->assertSame('', Task::findOrFail('member')->data['parentTaskId']);
        $this->getJson('/api/tasks/child')->assertOk()->assertJsonMissingPath('data.parentTaskId');
    }

    public function test_family_does_not_expose_a_private_parent_through_a_column_only_link(): void
    {
        $this->seed();
        $employee = $this->account('family-reader', 'mine');
        $this->authenticate($employee);
        $this->task('private-parent');
        $this->task('mine', ['assigneeId' => $employee->employee_id], ['parent_id' => 'private-parent']);
        $this->task('also-mine', ['assigneeId' => $employee->employee_id], ['parent_id' => 'private-parent']);

        $this->getJson('/api/task-views/family/mine')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', 'mine')->assertJsonMissingPath('data.0.parentTaskId');
        $this->getJson('/api/task-views/family/private-parent')->assertNotFound();
    }

    public function test_bootstrap_omits_task_queries_and_task_family_keeps_permission_boundaries(): void
    {
        $this->seed();
        $employee = $this->account('family-employee', 'mine');
        $this->authenticate($employee);
        $this->task('root');
        $this->task('mine', ['parentTaskId' => 'root', 'assigneeId' => $employee->employee_id], [
            'parent_id' => 'root', 'employee_id' => $employee->employee_id,
        ]);
        $this->task('private-sibling', ['parentTaskId' => 'root'], ['parent_id' => 'root']);

        DB::enableQueryLog();
        $omitted = $this->getJson('/api/bootstrap?section=tasks&tasks=omit')->assertOk()
            ->assertJsonCount(0, 'data.state.salesTasks')->json('data.loadedResources');
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();
        $this->assertNotContains('tasks', $omitted);
        $this->assertDoesNotMatchRegularExpression('/from ["\x60]tasks["\x60]/i', $sql);
        $this->getJson('/api/bootstrap?section=dashboard&tasks=mine')->assertOk()
            ->assertJsonCount(1, 'data.state.salesTasks')->assertJsonPath('data.state.salesTasks.0.id', 'mine');
        $this->getJson('/api/tasks/mine')->assertOk()->assertJsonPath('data.id', 'mine');
        $this->getJson('/api/task-views/family/mine')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', 'mine');
        $this->getJson('/api/task-views/family/private-sibling')->assertNotFound();
    }
}

