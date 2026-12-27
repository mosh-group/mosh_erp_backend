<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Setting, Task, User};
use App\Support\{AccountAccess, DepartmentManagers, SocialSubtaskFlow, TaskReadQuery};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class SocialMainFlowTest extends TestCase
{
    use RefreshDatabase;

    private const MARKETING = 'التسويق';
    private const PUBLISHING = 'النشر';
    private const ID = '42';
    private const FLOW = '/api/r34/social-subtasks/'.self::ID;
    private const LEGACY = '/api/r34/key-account/tasks';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Customer::create(['id' => 'CLIENT', 'data' => ['name' => 'Client', 'active' => true]]);
        $this->account('SALES', 'المبيعات', true);
        $this->account('MANAGER', 'التسويق', true);
        $this->account('CENTRAL', 'المهمات', true);
        $this->account('DESIGN', 'التصميم', true);
        $this->account('DESIGNER', 'التصميم');
        $this->account('SECOND', 'التصميم');
        $this->account('EDITOR', 'المونتاج');
        foreach (['KEY', 'OTHER', 'FIRAS', 'SHARIF', 'UNLISTED'] as $name) {
            $this->account($name, in_array($name, ['FIRAS', 'SHARIF'], true) ? self::PUBLISHING : self::MARKETING);
        }
        // The marketing manager also runs social media, without changing their employment department.
        Setting::findOrFail('department-managers')->update(['value' => [
            'التصميم' => 'E-DESIGN',
            'المبيعات' => 'E-SALES', self::PUBLISHING => 'E-MANAGER', self::MARKETING => 'E-MANAGER', 'المهمات' => 'E-CENTRAL',
        ]]);
        config([
            'mosh.key_account_task_accounts' => ['U-KEY' => 'E-KEY', 'U-OTHER' => 'E-OTHER'],
            'mosh.personal_publishing_accounts' => ['U-FIRAS' => 'E-FIRAS', 'U-SHARIF' => 'E-SHARIF'],
        ]);
        $this->loginAs('SALES');
    }

    private function account(string $name, string $department, bool $manager = false): void
    {
        Employee::create([
            'id' => 'E-'.$name, 'department' => $department, 'status' => 'active',
            'data' => ['name' => $name, 'department' => $department, 'active' => true, 'employmentStatus' => 'active'],
        ]);
        User::create([
            'id' => 'U-'.$name, 'name' => $name, 'username' => strtolower($name), 'employee_id' => 'E-'.$name,
            'password' => 'Fixture-only-social-123!', 'role_id' => $manager ? 'role_manager' : 'role_employee',
            'department' => $department, 'active' => true, 'must_change' => false, 'auth_version' => 1, 'version' => 1,
            'data' => [
                'taskScope' => $manager ? 'department' : 'mine',
                'globalOverrides' => ['createTasks' => $manager],
                'moduleOverrides' => [User::departmentApp($department) => [
                    'view' => true, 'details' => true, 'list' => $manager, 'status' => true,
                    'create' => $manager, 'edit' => $manager, 'assign' => $manager, 'approve' => $manager,
                ]],
            ],
        ]);
    }

    public function test_flexible_handoff_sales_direct_publishing_from_another_department(): void
    {
        $this->createMain();
        $this->loginAs('MANAGER');
        $this->command('distribute',['employeeIds'=>['E-KEY']])->assertOk();
        $this->loginAs('KEY');
        $send = fn ($dept,$employee='') => $this->postJson('/api/r34/tasks/'.self::ID.'/handoff', [
            'department'=>$dept,'employeeId'=>$employee,'version'=>$this->task()->version,'requestId'=>(string)Str::uuid()]);
        $send('التصميم','E-DESIGNER')->assertOk();
        $this->loginAs('DESIGNER');
        $send(self::PUBLISHING,'E-UNLISTED')->assertUnprocessable();
        $send(self::PUBLISHING,'E-FIRAS')->assertOk();
        $this->assertStage('publishing','E-FIRAS',self::PUBLISHING);
        $this->assertArrayNotHasKey('approvedBy', $this->task()->data['socialFlow']);
        $this->loginAs('FIRAS');
        $this->command('publish', ['spentAmount'=>'0', 'currency'=>'USD'])->assertOk();
        $this->assertStage('published', 'E-KEY');
    }

    public function test_post_publication_regular_social_task_keeps_all_normal_transfer_destinations(): void
    {
        $this->createMain();
        $this->loginAs('MANAGER');
        $this->command('distribute', ['employeeIds'=>['E-KEY']])->assertOk();
        $this->loginAs('KEY');
        $url = '/api/r34/tasks/'.self::ID.'/handoff';
        $send = fn ($department, $employeeId = '') => $this->postJson($url, [
            'department'=>$department, 'employeeId'=>$employeeId, 'version'=>$this->task()->version,
            'requestId'=>(string) Str::uuid(),
        ]);
        $choices = fn () => $this->getJson($url.'-options')->assertOk()->json('data.teams');
        $normal = $choices();
        $send(self::PUBLISHING, 'E-FIRAS')->assertOk();
        $this->loginAs('FIRAS');
        $this->command('publish', ['spentAmount'=>'18', 'currency'=>'USD'])->assertOk();
        $this->loginAs('KEY');
        $this->assertSame($normal, $choices());
        $this->assertArrayHasKey('المونتاج', $normal);
        $send(self::MARKETING)->assertOk();
        $this->assertStage('opinion', 'E-MANAGER');
        $this->loginAs('MANAGER');
        $send(self::MARKETING, 'E-KEY')->assertOk();
        $this->assertStage('published', 'E-KEY');
        $this->loginAs('KEY');
        $send('المونتاج', 'E-EDITOR')->assertOk();
        $this->loginAs('EDITOR');
        $this->getJson('/api/tasks/'.self::ID)->assertOk()->assertJsonMissingPath('data.pendingPublication')
            ->assertJsonMissingPath('data.socialFlow.spentAmount');
        $send(self::MARKETING, 'E-KEY')->assertOk();
        $this->assertStage('published', 'E-KEY');
        $this->loginAs('KEY');
        $send(self::PUBLISHING, 'E-FIRAS')->assertOk();
        $this->loginAs('FIRAS');
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.additionalPublication', true);
        $this->command('publish_return', ['note'=>'تعديل المقاس'])->assertOk();
        $this->loginAs('KEY');
        $this->assertStage('key_account', 'E-KEY');
        $this->command('complete')->assertForbidden();
        $send(self::PUBLISHING, 'E-FIRAS')->assertOk();
        $this->loginAs('FIRAS');
        $this->command('publish', ['spentAmount'=>'0', 'currency'=>'USD'])->assertOk();
        $this->loginAs('KEY');
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.previousPublications.0.spentAmount', '18.00')
            ->assertJsonPath('data.spentAmount', '0.00')->assertJsonMissingPath('data.additionalPublication');
        $this->command('complete')->assertOk();
        $this->assertSame(1, count(array_keys(array_column($this->task()->data['workTiming']['approvedExecutions'], 'employeeId'), 'E-FIRAS', true)));
    }

    public function test_post_publication_shared_marketing_return_waits_until_one_recipient_claims_it(): void
    {
        $this->createMain();
        $this->loginAs('MANAGER');
        $this->command('distribute', ['employeeIds'=>['E-KEY']])->assertOk();
        $send = fn ($department, $employeeId = '') => $this->postJson('/api/r34/tasks/'.self::ID.'/handoff', [
            'department'=>$department, 'employeeId'=>$employeeId, 'version'=>$this->task()->version,
            'requestId'=>(string) Str::uuid(),
        ]);
        $this->loginAs('KEY');
        $send(self::PUBLISHING, 'E-FIRAS')->assertOk();
        $this->loginAs('FIRAS');
        $this->command('publish', ['spentAmount'=>'0', 'currency'=>'USD'])->assertOk();
        $this->loginAs('KEY');
        $send('التصميم','E-DESIGNER')->assertOk();
        $this->loginAs('DESIGNER');
        $send(self::MARKETING)->assertOk();
        $this->loginAs('MANAGER');
        $this->command('distribute', ['employeeIds'=>['E-KEY','E-OTHER']])->assertOk();
        $this->loginAs('OTHER');
        $this->command('complete')->assertForbidden();
        $this->command('claim')->assertOk();
        $this->assertStage('published', 'E-OTHER');
        $this->getJson('/api/tasks/'.self::ID)->assertOk()->assertJsonPath('data.handoffAvailable', true);
        $this->command('complete')->assertOk();
    }

    public function test_flexible_handoff_package_root(): void
    {
        $packageId = $this->postJson('/api/customer-packages', [
            'name'=>'Page','customerId'=>'CLIENT','targets'=>['post'=>1,'reel'=>0,'story'=>0],
            'budget'=>'50.00','currency'=>'AED','requestId'=>(string)Str::uuid(),
        ])->assertCreated()->json('data.id');
        $this->loginAs('MANAGER');
        $this->createMain(['customerPackageId'=>$packageId,'packageItemType'=>'post']);
        $this->command('distribute',['employeeIds'=>['E-KEY']])->assertOk();
        $this->loginAs('KEY');
        $path='/api/r34/tasks/'.self::ID.'/handoff';
        $this->getJson($path.'-options')->assertOk()->assertJsonCount(2,'data.teams.النشر.employees');
        $input=['department'=>self::PUBLISHING,'employeeId'=>'E-FIRAS','version'=>$this->task()->version,'requestId'=>(string)Str::uuid()];
        $this->postJson($path,['version'=>1]+$input)->assertConflict();
        $this->postJson($path,$input)->assertOk();
        $this->assertStage('publishing','E-FIRAS',self::PUBLISHING);
        $this->loginAs('FIRAS');
        $this->command('publish',['spentAmount'=>'80'])->assertOk();
        $this->assertStage('published','E-KEY');
        $this->loginAs('KEY');
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.packageBudget.remainingAmount','-30.00');
        $this->command('complete')->assertOk();
    }

    public function test_predeployment_form_still_delivers_a_social_task_to_marketing_for_distribution(): void
    {
        $this->useFormerDepartment();
        $this->postJson('/api/tasks', [
            'id' => self::ID, 'title' => 'Older form', 'customer' => 'Client', 'customerId' => 'CLIENT',
            'department' => 'السوشال ميديا', 'assignmentMode' => 'manager',
            'assigneeId' => '', 'assignee' => '', 'status' => 'in_progress', 'employeeState' => 'new',
        ])->assertCreated();
        $this->assertStage('distribution', 'E-MANAGER');
        $this->loginAs('MANAGER');
        $this->assertEqualsCanonicalizing(['E-KEY', 'E-OTHER'], $this->getJson(self::FLOW)->assertOk()->json('data.keyAccounts.*.id'));
        $this->command('distribute', ['employeeIds' => ['E-KEY', 'E-OTHER']])->assertOk();
        $this->loginAs('OTHER');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.id', self::ID);
    }

    public static function rosters(): array
    {
        return ['current records' => [false], 'former social department' => [true]];
    }

    private function useFormerDepartment(): void
    {
        $old = 'السوشال ميديا';
        foreach (['KEY', 'OTHER', 'FIRAS', 'SHARIF', 'UNLISTED'] as $name) {
            $person = Employee::findOrFail('E-'.$name);
            $person->update(['department' => $old, 'data' => ['department' => $old] + $person->data]);
            User::whereKey('U-'.$name)->update(['department' => $old]);
        }
        $setting = Setting::findOrFail('department-managers');
        $map = $setting->value;
        $map[$old] = $map[self::PUBLISHING];
        unset($map[self::PUBLISHING]);
        $setting->update(['value' => $map]);
    }

    public function test_former_records_are_projected_for_directories_access_and_task_lists_without_writes(): void
    {
        $this->useFormerDepartment();
        $old = 'السوشال ميديا';
        foreach (['KEY', 'FIRAS'] as $owner) {
            Task::create(['id' => $owner, 'department' => $old, 'employee_id' => 'E-'.$owner, 'status' => 'in_progress',
                'data' => ['id' => $owner, 'department' => $old, 'assigneeId' => 'E-'.$owner, 'status' => 'in_progress',
                    'employeeState' => 'new', 'title' => 'Legacy '.$owner]]);
        }
        $snapshot = static fn () => array_map(static fn ($table) => DB::table($table)->orderBy('id')->get()->toJson(),
            ['employees', 'users', 'tasks', 'settings']);
        $before = $snapshot();
        $manager = User::findOrFail('U-MANAGER');
        $managers = DepartmentManagers::effective();
        $this->assertSame('E-MANAGER', $managers[self::PUBLISHING]);
        $this->assertSame('E-MANAGER', $managers[self::MARKETING]);
        $this->assertArrayNotHasKey($old, $managers);
        $this->assertSame($old, Employee::findOrFail('E-UNLISTED')->department);
        $this->assertEqualsCanonicalizing(['E-KEY', 'E-OTHER'], array_column(SocialSubtaskFlow::marketingDirectory()['marketingEmployees'], 'id'));
        $read = TaskReadQuery::forDatabase();
        foreach (['KEY' => self::MARKETING, 'FIRAS' => self::PUBLISHING] as $name => $dept) {
            $user = User::findOrFail('U-'.$name);
            $this->assertSame($dept, $user->department);
            $this->assertSame($dept, $user->employee->department);
            $this->assertSame($dept, $user->employee->document()['department']);
            $this->assertSame($dept, Task::findOrFail($name)->document()['department']);
            $this->assertSame([$name], $read->visibleTo($manager, ['filter' => ['department' => $dept]])->pluck('id')->all());
            // The employee fixture explicitly denies department listing, but allows its own inbox.
            $this->assertSame([], $read->visibleTo($user)->pluck('id')->all());
            $this->assertSame([$name], array_column($read->mine($user), 'id'));
            $user->data = array_replace_recursive($user->data, ['moduleOverrides' => [User::departmentApp($dept) => ['list' => true]]]);
            $this->assertSame([$name], $read->visibleTo($user)->pluck('id')->all());
            $this->assertContains($user->id, AccountAccess::visibleUsers($user)->pluck('id')->all());
            $this->assertNotContains('U-UNLISTED', AccountAccess::visibleUsers($user)->pluck('id')->all());
        }
        $this->assertNotContains('U-FIRAS', AccountAccess::visibleUsers(User::findOrFail('U-KEY'))->pluck('id')->all());
        $counts = $read->summary($read->visibleTo($manager))['byDepartment'];
        $this->assertSame(1, $counts[self::PUBLISHING]);
        $this->assertSame(1, $counts[self::MARKETING]);
        $this->assertSame($before, $snapshot());
    }

    private function loginAs(string $name): void
    {
        $user = User::findOrFail('U-'.$name);
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'last_activity' => time()]);
    }

    private function task(): Task
    {
        return Task::findOrFail(self::ID);
    }

    private function createMain(array $fields = []): void
    {
        $this->postJson('/api/tasks', $fields + [
            'id' => self::ID, 'title' => 'Post', 'customer' => 'Client', 'customerId' => 'CLIENT',
            'department' => self::MARKETING, 'socialMediaTask' => true, 'assignmentMode' => 'manager', 'assigneeId' => '', 'assignee' => '',
            'status' => 'in_progress', 'employeeState' => 'new',
        ])->assertCreated();
        $this->assertStage('distribution', 'E-MANAGER');
    }

    private function assertStage(string $stage, string $recipient, string $department = self::MARKETING): void
    {
        $task = $this->task();
        $this->assertNull($task->parent_id);
        $this->assertSame($stage, $task->data['socialFlow']['stage'] ?? null);
        $this->assertSame('CLIENT', $task->customer_id);
        $this->assertSame('in_progress', $task->status);
        $this->assertSame($department, $task->department);
        $this->assertSame($recipient, $task->employee_id);
    }

    private function command(string $command, array $params = []): TestResponse
    {
        return $this->postJson(self::FLOW, $params + [
            'command' => $command, 'version' => $this->task()->version, 'requestId' => (string) Str::uuid(),
        ]);
    }

    private function patchTask(array $fields): TestResponse
    {
        return $this->patchJson('/api/tasks/'.self::ID, ['_version' => $this->task()->version] + $fields);
    }

    private function assignDesigner(): void
    {
        $this->loginAs('DESIGN');
        $this->command('assign', ['employeeId' => 'E-DESIGNER'])->assertOk();
        $this->assertStage('production', 'E-DESIGNER', 'التصميم');
        $this->loginAs('DESIGNER');
    }

    private function finishDesign(string $requester): void
    {
        $this->command('send_requester')->assertOk();
        $this->assertDesignDelivered($requester);
    }

    private function assertDesignDelivered(string $requester): void
    {
        $this->assertStage('key_account', 'E-'.$requester);
        $this->assertSame('التصميم', $this->task()->data['socialFlow']['deliveredProduction']['productionDepartment']);
        $this->loginAs($requester);
        $this->assertLegacyPublishingBlocked();
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.actions', ['route', 'review', 'revise']);
    }

    private function assertLegacyPublishingBlocked(): void
    {
        $version = $this->task()->version;
        $response = $this->postJson(self::LEGACY.'/'.self::ID, [
            'command' => 'route', 'destination' => 'publishing', 'version' => $version, 'requestId' => (string) Str::uuid(),
        ]);
        $this->assertContains($response->status(), [403, 404, 409, 422]);
        $this->assertSame($version, $this->task()->version);
    }

    #[DataProvider('rosters')]
    public function test_new_social_staff_share_one_package_reel_with_its_chat_and_file_through_publication(bool $former): void
    {
        if ($former) $this->useFormerDepartment();
        Storage::fake('local');
        $this->account('FOURTH', self::MARKETING);
        $packageId = $this->postJson('/api/customer-packages', [
            'name' => 'December', 'customerId' => 'CLIENT', 'targets' => ['post' => 0, 'reel' => 1, 'story' => 0],
            'budget' => '50.00', 'currency' => 'AED', 'requestId' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $this->loginAs('MANAGER');
        $this->createMain(['customerPackageId' => $packageId, 'packageItemType' => 'reel', 'taskNo' => 'TASK/00042']);
        $team = ['E-KEY', 'E-OTHER', 'E-FOURTH'];
        if (!$former) $team[] = 'E-UNLISTED';
        $this->assertEqualsCanonicalizing($team, $this->getJson(self::FLOW)->assertOk()->json('data.keyAccounts.*.id'));
        $this->account('NEW', self::MARKETING);
        $this->assertEqualsCanonicalizing([...$team, 'E-NEW'],
            $this->getJson(self::FLOW)->assertOk()->json('data.keyAccounts.*.id'));
        $assignment = ['employeeIds' => ['E-KEY', 'E-OTHER', 'E-NEW'],
            'version' => $this->task()->version, 'requestId' => (string) Str::uuid()];
        $this->command('distribute', $assignment)->assertOk();
        $assignedVersion = $this->task()->version;
        $this->command('distribute', $assignment)->assertOk();
        $this->command('distribute', ['requestId' => (string) Str::uuid()] + $assignment)->assertConflict();
        $this->assertSame($assignedVersion, $this->task()->version);
        $this->assertDatabaseCount('tasks', 1);
        $this->loginAs('UNLISTED');
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.canReceiveSocialTasks', !$former);
        $this->getJson(self::FLOW)->assertNotFound();
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonMissing(['taskId' => self::ID]);
        foreach (['KEY', 'OTHER', 'NEW'] as $name) {
            $this->loginAs($name);
            $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', self::ID);
            $this->getJson('/api/r19/notifications')->assertOk()->assertJsonCount(1, 'data.items')
                ->assertJsonFragment(['taskId' => self::ID, 'taskEvent' => 'assignment']);
        }
        $this->loginAs('NEW');
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.canReceiveSocialTasks', true)
            ->assertJsonPath('data.canUseKeyAccountFlow', false);
        $this->getJson(self::LEGACY)->assertForbidden();
        $this->command('claim')->assertOk();
        $this->assertStage('key_account', 'E-NEW');
        $this->loginAs('OTHER');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
        $this->command('claim')->assertNotFound();

        $this->loginAs('NEW');
        $key = $this->post('/api/files', ['file' => UploadedFile::fake()->createWithContent('reel.txt', 'reel'),
            'kind' => 'task-chat'], ['Accept' => 'application/json'])->assertCreated()->json('data.key');
        $this->postJson('/api/r34/chat/send', ['taskId' => self::ID, 'requestId' => (string) Str::uuid(),
            'text' => 'Reel brief', 'files' => [$key]])->assertOk()->assertJsonPath('data.attachments.0.key', $key);
        $original = $this->task()->data;
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->assertStage('production_assignment', 'E-DESIGN', 'التصميم');
        $this->assignDesigner();
        $this->finishDesign('NEW');
        $this->command('review')->assertOk();
        $this->assertStage('approval', 'E-MANAGER');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertForbidden();
        $this->loginAs('MANAGER');
        $this->command('approve', ['employeeId' => 'E-NEW'])->assertUnprocessable();
        $this->command('approve', ['employeeId' => 'E-SHARIF'])->assertOk();
        $this->assertStage('publishing', 'E-SHARIF', self::PUBLISHING);
        $this->loginAs('SHARIF');
        $this->getJson('/api/r34/chat?taskId='.self::ID)->assertOk()
            ->assertJsonPath('data.task.id', self::ID)->assertJsonPath('data.task.attachments.0.key', $key)
            ->assertJsonPath('data.task.workChat.0.text', 'Reel brief');
        $this->getJson('/api/files/'.$key)->assertOk()->assertJsonPath('data.name', 'reel.txt');
        $this->patchTask(['employeeState' => 'received'])->assertOk();
        $this->patchTask(['employeeState' => 'working'])->assertOk();
        $this->travel(3)->seconds();
        $this->patchTask(['employeeState' => 'submitted'])->assertConflict();
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.currency', 'AED')
            ->assertJsonPath('data.actions', ['publish', 'publish_transfer', 'publish_return']);
        $this->command('publish', ['spentAmount' => '12.5'])->assertOk();
        $this->assertStage('published', 'E-NEW');
        $this->loginAs('NEW');
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.spentAmount', '12.50')
            ->assertJsonPath('data.packageBudget.remainingAmount', '37.50')->assertJsonPath('data.actions', ['complete']);
        $this->getJson('/api/r19/notifications')->assertOk()
            ->assertJsonFragment(['title' => 'تم النشر: Post', 'body' => 'مبلغ التمويل: 12.50 AED. أكّد الإنهاء لإغلاق المهمة.']);
        $this->command('complete')->assertOk();
        $this->assertDatabaseCount('tasks', 1);
        $published = $this->task()->data;
        $this->assertSame('completed', $published['status']);
        $this->assertSame('NEW', $published['completedBy']);
        $this->assertSame('finished', $published['employeeState']);
        $this->assertSame($packageId, $published['customerPackageId']);
        $this->assertSame('TASK/00042', $published['taskNo']);
        $this->assertSame('reel', $published['packageItemType']);
        $this->assertSame($original['workChat'], $published['workChat']);
        $this->assertSame($original['attachments'], $published['attachments']);
    }

    #[DataProvider('rosters')]
    public function test_publishers_can_transfer_the_same_approved_task_back_and_forth_before_publication(bool $former): void
    {
        Storage::fake('local');
        if ($former) $this->useFormerDepartment();
        $package = $this->postJson('/api/customer-packages', [
            'name' => 'Publishing transfer', 'customerId' => 'CLIENT', 'targets' => ['post' => 1, 'reel' => 0, 'story' => 0],
            'budget' => '150', 'currency' => 'USD', 'requestId' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $this->loginAs('MANAGER');
        $this->createMain(['customerPackageId' => $package, 'packageItemType' => 'post']);
        $this->command('distribute', ['employeeIds' => ['E-KEY']])->assertOk();
        $this->loginAs('KEY');
        $key = $this->post('/api/files', ['file' => UploadedFile::fake()->createWithContent('approved-post.txt', 'Approved content'),
            'kind' => 'task-chat'], ['Accept' => 'application/json'])->assertCreated()->json('data.key');
        $this->postJson('/api/r34/chat/send', ['taskId' => self::ID, 'requestId' => (string) Str::uuid(),
            'text' => 'Approved post brief', 'files' => [$key]])->assertOk();
        $this->command('review')->assertOk();
        $this->loginAs('MANAGER');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $approved = $this->task()->data;

        foreach ([['FIRAS', 'SHARIF'], ['SHARIF', 'FIRAS']] as [$sender, $receiver]) {
            $this->loginAs($sender);
            $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.publishers.0.id', 'E-'.$receiver)
                ->assertJsonCount(1, 'data.publishers')->assertJsonPath('data.packageBudget.remainingAmount', '150.00');
            $this->patchTask(['employeeState' => 'received'])->assertOk();
            $this->patchTask(['employeeState' => 'working'])->assertOk();
            $this->travel(3)->seconds();
            $input = ['employeeId' => 'E-'.$receiver, 'note' => 'Please publish the approved content',
                'version' => $this->task()->version, 'requestId' => (string) Str::uuid()];
            $this->command('publish_transfer', $input)->assertOk();
            $version = $this->task()->version;
            $this->command('publish_transfer', $input)->assertOk(); // A retry never moves it a second time.
            $this->assertSame($version, $this->task()->version);
            $this->assertStage('publishing', 'E-'.$receiver, self::PUBLISHING);
            $data = $this->task()->data;
            $this->assertSame('new', $data['employeeState']);
            $this->assertSame('E-'.$receiver, $data['socialFlow']['publisherId']);
            foreach (['approvedBy', 'approvedAt', 'keyAccountId', 'keyAccountIds'] as $field) {
                $this->assertSame($approved['socialFlow'][$field], $data['socialFlow'][$field]);
            }
            foreach (['title', 'description', 'customer', 'customerId', 'customerPackageId', 'packageItemType', 'workChat', 'attachments'] as $field) {
                $this->assertSame($approved[$field] ?? null, $data[$field] ?? null, $field);
            }
            $this->assertArrayNotHasKey('publishedAt', $data['socialFlow']);
            $this->assertArrayNotHasKey('spentAmount', $data['socialFlow']);
            $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
            $this->command('publish', ['spentAmount' => '0'])->assertNotFound();
            $this->command('publish_transfer', ['employeeId' => 'E-'.$sender])->assertNotFound();

            $this->loginAs($receiver);
            $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.id', self::ID);
            $this->getJson('/api/r19/notifications')->assertOk()->assertJsonFragment(['taskId' => self::ID, 'taskEvent' => 'assignment']);
            $this->getJson('/api/r34/chat?taskId='.self::ID)->assertOk()
                ->assertJsonPath('data.task.workChat.0.text', 'Approved post brief');
            $this->getJson('/api/files/'.$key)->assertOk()->assertJsonPath('data.name', 'approved-post.txt');
            $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.actions', ['publish', 'publish_transfer', 'publish_return'])
                ->assertJsonPath('data.packageBudget.remainingAmount', '150.00');
            $this->command('publish_transfer', ['employeeId' => 'E-'.$sender, 'version' => $input['version']])->assertConflict();
        }
        $this->command('publish', ['spentAmount' => '12.5'])->assertOk();
        $this->assertStage('published', 'E-KEY');
        $this->loginAs('KEY');
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.publisherName', 'FIRAS')
            ->assertJsonPath('data.spentAmount', '12.50')->assertJsonPath('data.packageBudget.remainingAmount', '137.50');
        $this->command('publish_transfer', ['employeeId' => 'E-SHARIF'])->assertForbidden();
        $this->command('complete')->assertOk();
        $this->assertDatabaseCount('tasks', 1);
        $this->assertSame('completed', $this->task()->data['status']);
    }

    public function test_publication_transfer_rejects_multiple_invalid_self_and_unapproved_recipients_without_changes(): void
    {
        $this->createMain();
        $this->loginAs('MANAGER');
        $this->command('publish_transfer', ['employeeId' => 'E-FIRAS'])->assertForbidden();
        $this->command('distribute', ['employeeIds' => ['E-KEY']])->assertOk();
        $this->loginAs('KEY');
        $this->command('publish_transfer', ['employeeId' => 'E-FIRAS'])->assertForbidden();
        $this->command('review')->assertOk();
        $this->loginAs('MANAGER');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $this->loginAs('SHARIF');
        $this->command('publish_transfer', ['employeeId' => 'E-FIRAS'])->assertNotFound();
        $this->loginAs('FIRAS');
        $before = $this->task()->getRawOriginal();
        foreach ([[], ['employeeId' => ''], ['employeeId' => null], ['employeeId' => 'E-FIRAS'],
            ['employeeId' => 'E-KEY'], ['employeeId' => 'E-DESIGNER'], ['employeeId' => 'missing'],
            ['employeeIds' => ['E-SHARIF']], ['employeeId' => ['E-SHARIF']],
            ['employeeId' => 'E-SHARIF', 'employeeIds' => ['E-SHARIF']],
            ['employeeId' => 'E-SHARIF', 'department' => 'التصميم'],
            ['employeeId' => 'E-SHARIF', 'spentAmount' => '12'],
            ['employeeId' => 'E-SHARIF', 'currency' => 'USD']] as $input) {
            $this->command('publish_transfer', $input)->assertUnprocessable();
            $this->assertSame($before, $this->task()->getRawOriginal());
        }
        foreach (['approvedAt', 'approvedBy'] as $field) {
            $data = $this->task()->data;
            $saved = $data;
            unset($data['socialFlow'][$field]);
            $this->task()->update(['data' => $data]);
            $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.actions', []);
            $this->command('publish_transfer', ['employeeId' => 'E-SHARIF'])->assertForbidden();
            $this->task()->update(['data' => $saved]);
        }
    }

    public static function unavailablePublishers(): array
    {
        return array_map(fn ($value) => [$value], ['disabled', 'password_change', 'archived', 'other_department', 'no_access']);
    }

    #[DataProvider('unavailablePublishers')]
    public function test_publication_transfer_rechecks_the_recipient_after_the_dialog_was_opened(string $reason): void
    {
        $this->createMain();
        $this->loginAs('MANAGER');
        $this->command('distribute', ['employeeIds' => ['E-KEY']])->assertOk();
        $this->loginAs('KEY');
        $this->command('review')->assertOk();
        $this->loginAs('MANAGER');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $this->loginAs('FIRAS');
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.publishers.0.id', 'E-SHARIF');
        $receiver = User::findOrFail('U-SHARIF');
        $employee = $receiver->employee;
        match ($reason) {
            'disabled' => $receiver->update(['active' => false]),
            'password_change' => $receiver->update(['must_change' => true]),
            'archived' => $employee->update(['data' => ['archivedAt' => now()->toIso8601String()] + $employee->data]),
            'other_department' => $employee->update(['department' => 'التصميم', 'data' => ['department' => 'التصميم'] + $employee->data]),
            'no_access' => $receiver->update(['data' => array_replace_recursive($receiver->data, ['moduleOverrides' => ['social' => ['details' => false]]])]),
        };
        $before = $this->task()->getRawOriginal();
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.publishers', []);
        $this->command('publish_transfer', ['employeeId' => 'E-SHARIF'])->assertUnprocessable();
        $this->assertSame($before, $this->task()->getRawOriginal());
    }

    public function test_pre_card_package_spend_imports_to_jod_without_reposting_to_the_client(): void
    {
        $package = $this->postJson('/api/customer-packages', [
            'name' => 'Campaign', 'customerId' => 'CLIENT', 'targets' => ['post' => 0, 'reel' => 1, 'story' => 0],
            'budget' => '150', 'currency' => 'USD', 'requestId' => 'historic-package',
        ])->assertCreated()->json('data.id');
        $this->loginAs('MANAGER');
        $this->createMain(['customerPackageId' => $package, 'packageItemType' => 'reel']);
        $this->command('distribute', ['employeeIds' => ['E-KEY']])->assertOk();
        $this->loginAs('KEY');
        $this->command('review')->assertOk();
        $this->loginAs('MANAGER');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $this->loginAs('FIRAS');
        $this->command('publish', ['spentAmount' => '100'])->assertOk();
        $version = $this->task()->version;
        $cards = '/api/publishing-payment-cards';
        $token = $this->getJson($cards.'/history?currency=JOD&feeBps=520&usdRateMicros=708000')
            ->assertOk()->assertJsonPath('data.count', 1)->assertJsonPath('data.totalCents', 74482)->json('data.token');
        $this->postJson($cards, ['bank' => 'Test Bank', 'last4' => '0123', 'currency' => 'JOD',
            'feeBps' => 520, 'usdRateMicros' => 708000, 'historyToken' => $token, 'requestId' => 'import-card'])
            ->assertCreated()->assertJsonCount(1, 'data.entries')->assertJsonPath('data.balanceCents', null);
        $this->assertSame($version, $this->task()->version);
        $this->loginAs('MANAGER');
        $this->getJson('/api/customer-packages/'.$package)->assertOk()
            ->assertJsonPath('data.spentAmount', '100.00')->assertJsonPath('data.remainingAmount', '50.00');
    }

    public function test_publishing_payment_card_and_customer_budget_commit_together_with_distinct_totals(): void
    {
        $package = $this->postJson('/api/customer-packages', [
            'name' => 'Campaign', 'customerId' => 'CLIENT', 'targets' => ['post' => 0, 'reel' => 1, 'story' => 0],
            'budget' => '150', 'currency' => 'USD', 'requestId' => 'paid-package',
        ])->assertCreated()->json('data.id');
        $this->loginAs('MANAGER');
        $this->createMain(['customerPackageId' => $package, 'packageItemType' => 'reel']);
        $this->command('distribute', ['employeeIds' => ['E-KEY']])->assertOk();
        $this->loginAs('KEY');
        $this->command('review')->assertOk();
        $this->loginAs('MANAGER');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $this->loginAs('FIRAS');
        $cards = '/api/publishing-payment-cards';
        $id = $this->postJson($cards, ['bank' => 'Test Bank', 'last4' => '0123', 'currency' => 'USD',
            'feeBps' => 520, 'openingCents' => 20000, 'requestId' => 'package-card'])->assertCreated()->json('data.id');
        // Currency comes from the customer package. Card fees are not advertising spend.
        $report = ['paymentCardId' => $id, 'paymentFeeBps' => 520, 'spentAmount' => '100',
            'version' => $this->task()->version, 'requestId' => 'publish-package'];
        $this->command('publish', ['spentAmount' => '200'] + $report)->assertConflict();
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.packageBudget.spentAmount', '0.00');
        User::whereKey('U-KEY')->update(['active' => false]);
        $this->command('publish', $report)->assertConflict();
        $this->getJson($cards.'/'.$id)->assertOk()->assertJsonPath('data.balanceCents', 20000)->assertJsonCount(1, 'data.entries');
        User::whereKey('U-KEY')->update(['active' => true]);
        $this->command('publish', $report)->assertOk();
        $this->command('publish', $report)->assertOk();
        $this->getJson($cards.'/'.$id)->assertOk()->assertJsonPath('data.balanceCents', 9480)
            ->assertJsonCount(2, 'data.entries')->assertJsonPath('data.entries.0.feeCents', 520)
            ->assertJsonPath('data.entries.0.amountCents', 10000);
        $this->loginAs('MANAGER');
        $this->getJson('/api/customer-packages/'.$package)->assertOk()
            ->assertJsonPath('data.spentAmount', '100.00')->assertJsonPath('data.remainingAmount', '50.00');
    }

    public function test_package_publishing_spends_only_its_own_reserve_and_card_corrections_leave_the_package_intact(): void
    {
        $package = $this->postJson('/api/customer-packages', [
            'name' => 'Campaign', 'customerId' => 'CLIENT', 'targets' => ['post' => 0, 'reel' => 1, 'story' => 0],
            'budget' => '150', 'currency' => 'USD', 'requestId' => 'reserved-package',
        ])->assertCreated()->json('data.id');
        $this->loginAs('MANAGER');
        $this->createMain(['customerPackageId' => $package, 'packageItemType' => 'reel']);
        $this->command('distribute', ['employeeIds' => ['E-KEY']])->assertOk();
        $this->loginAs('KEY');
        $this->command('review')->assertOk();
        $this->loginAs('MANAGER');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $this->loginAs('FIRAS');
        $cards = '/api/publishing-payment-cards';
        $id = $this->postJson($cards, ['bank' => 'Test Bank', 'last4' => '0123', 'currency' => 'USD',
            'openingCents' => 0, 'requestId' => 'package-card'])->assertCreated()->json('data.id');
        $url = $cards.'/'.$id;
        $this->postJson($url.'/entries', ['kind' => 'deposit', 'version' => 1, 'requestId' => 'client-transfer',
            'customerId' => 'CLIENT', 'amountCents' => 12000, 'allocationCents' => 12000])->assertOk();
        $report = ['paymentCardId' => $id, 'paymentFeeBps' => 520, 'spentAmount' => '100', 'paymentCardVersion' => 2];
        $this->command('publish', $report)->assertConflict();
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.packageBudget.spentAmount', '0.00');
        $this->command('publish', ['paymentConfirmReserved' => true] + $report)->assertOk();
        $version = $this->task()->version;
        $entry = $this->getJson($url)->assertOk()->assertJsonPath('data.balanceCents', 1480)
            ->assertJsonPath('data.reservedCents', 2000)->assertJsonPath('data.availableCents', -520)
            ->assertJsonPath('data.entries.0.customerId', 'CLIENT')->assertJsonPath('data.entries.0.shortfallCents', 520)
            ->assertJsonPath('data.entries.0.allocationDeltaCents', -10000)->json('data.entries.0.id');
        $this->postJson($url.'/corrections', ['action' => 'refund', 'entryId' => $entry, 'version' => 3,
            'requestId' => 'refund-funding', 'reason' => 'رجع المبلغ للبطاقة'])->assertOk()
            ->assertJsonPath('data.balanceCents', 12000)->assertJsonPath('data.reservedCents', 12000);
        $this->assertSame($version, $this->task()->version);
        $this->loginAs('MANAGER');
        $this->getJson('/api/customer-packages/'.$package)->assertOk()
            ->assertJsonPath('data.spentAmount', '100.00')->assertJsonPath('data.remainingAmount', '50.00');
    }

    public function test_publication_and_owner_confirmation_are_distinct_and_debit_the_package_exactly_once(): void
    {
        $package = $this->postJson('/api/customer-packages', [
            'name' => 'December', 'customerId' => 'CLIENT', 'targets' => ['post' => 0, 'reel' => 2, 'story' => 0],
            'budget' => '1000', 'currency' => 'USD', 'requestId' => (string) Str::uuid(),
        ])->assertCreated()->assertJsonPath('data.remainingAmount', '1000.00')->json('data.id');
        $this->loginAs('MANAGER');
        $this->createMain(['customerPackageId' => $package, 'packageItemType' => 'reel']);
        $this->command('distribute', ['employeeIds' => ['E-KEY', 'E-OTHER']])->assertOk();
        $this->loginAs('OTHER');
        $this->command('review')->assertOk();
        $this->loginAs('MANAGER');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $this->loginAs('SHARIF');
        $this->command('publish', ['spentAmount' => '3'])->assertNotFound();
        $this->loginAs('FIRAS');
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.packageBudget.remainingAmount', '1000.00');
        $this->getJson('/api/customer-packages/'.$package)->assertForbidden();
        $this->command('publish')->assertUnprocessable();
        $this->command('publish', ['spentAmount' => '300', 'currency' => 'EUR'])->assertUnprocessable();
        foreach (['-3','2.001','3e5','1,000','1000000000000'] as $invalid) {
            $this->command('publish', ['spentAmount' => $invalid])->assertUnprocessable();
        }
        $input = ['spentAmount' => '300', 'currency' => 'USD', 'version' => $this->task()->version,
            'requestId' => (string) Str::uuid()];
        User::whereKey('U-OTHER')->update(['active' => false]);
        $this->command('publish', $input)->assertConflict(); // Roll back the debit on a failed handoff.
        User::findOrFail('U-OTHER')->update(['active' => true, 'data' => [
            'taskScope' => 'mine', 'globalOverrides' => ['personalTaskCompleted' => true],
            'moduleOverrides' => ['marketing' => ['view' => false, 'details' => false]],
        ]]);
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.packageBudget.spentAmount', '0.00');
        $this->command('publish', $input)->assertOk();
        $this->command('publish', $input)->assertOk();
        $this->assertStage('published', 'E-OTHER');
        $this->command('complete')->assertNotFound();
        $this->loginAs('KEY');
        $this->command('complete')->assertNotFound();
        $this->loginAs('MANAGER');
        $this->command('complete')->assertForbidden();
        $this->patchTask(['status' => 'completed', 'employeeState' => 'finished'])->assertConflict();
        $this->getJson('/api/customer-packages/'.$package)->assertOk()->assertJsonPath('data.counts.reel.done', 0)
            ->assertJsonPath('data.budget', '1000.00')->assertJsonPath('data.spentAmount', '300.00')
            ->assertJsonPath('data.remainingAmount', '700.00');
        $this->loginAs('OTHER');
        $this->getJson('/api/bootstrap?section=marketing&tasks=mine')->assertOk()
            ->assertJsonPath('data.state.salesTasks.0.socialFlow.stage', 'published');
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonFragment(['title' => 'تم النشر: Post']);
        $this->command('complete', ['spentAmount' => '500'])->assertUnprocessable();
        $this->command('complete', ['version' => $input['version']])->assertConflict();
        $this->command('complete')->assertOk();
        $this->assertSame('completed', $this->task()->status);
        $this->getJson('/api/task-views/completed')->assertOk()->assertJsonPath('data.0.id', self::ID);
        $this->getJson('/api/communication/counts')->assertOk()->assertJsonCount(0, 'data.assignedTasks');
        $this->loginAs('MANAGER');
        $this->getJson('/api/customer-packages')->assertOk()->assertJsonPath('data.items.0.remainingAmount', '700.00')
            ->assertJsonPath('data.items.0.counts.reel.done', 1);
        $this->postJson('/api/tasks', [
            'id' => '43', 'title' => 'Second reel', 'customer' => 'Client', 'customerId' => 'CLIENT',
            'customerPackageId' => $package, 'packageItemType' => 'reel', 'department' => self::MARKETING,
            'status' => 'in_progress', 'employeeState' => 'new',
        ])->assertCreated();
        $action = fn (string $command, array $data = []) => $this->postJson('/api/r34/social-subtasks/43', [
            'command' => $command, 'requestId' => (string) Str::uuid(), 'version' => Task::findOrFail('43')->version,
        ] + $data)->assertOk();
        $action('distribute', ['employeeIds' => ['E-KEY']]);
        $this->loginAs('KEY');
        $action('review');
        $this->loginAs('MANAGER');
        $action('approve', ['employeeId' => 'E-SHARIF']);
        $this->loginAs('SHARIF');
        $action('publish', ['spentAmount' => '750.05']);
        $this->loginAs('KEY');
        $this->getJson('/api/r34/social-subtasks/43')->assertOk()->assertJsonPath('data.packageBudget.remainingAmount', '-50.05');
        $action('complete');
        $this->loginAs('SALES');
        $this->getJson('/api/customer-packages/'.$package)->assertOk()
            ->assertJsonPath('data.remainingAmount', '-50.05')->assertJsonPath('data.spentAmount', '1050.05')
            ->assertJsonPath('data.counts.reel.done', 2);
        $this->assertDatabaseCount('tasks', 2);
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_publishing_problem_goes_back_to_requester_without_spend_and_clears_legacy_approval(): void
    {
        $package = $this->postJson('/api/customer-packages', [
            'name' => 'Page', 'customerId' => 'CLIENT', 'targets' => ['post' => 1, 'reel' => 0, 'story' => 0],
            'budget' => '150', 'currency' => 'USD', 'requestId' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $this->loginAs('MANAGER');
        $this->createMain(['customerPackageId' => $package, 'packageItemType' => 'post']);
        // The second recipient actually submitted the work, so they are the default even after a transfer.
        $this->command('distribute', ['employeeIds' => ['E-OTHER', 'E-KEY']])->assertOk();
        $this->loginAs('KEY');
        $this->command('review')->assertOk();
        $this->loginAs('MANAGER');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $this->loginAs('FIRAS');
        $this->command('publish_transfer', ['employeeId' => 'E-SHARIF'])->assertOk();
        $this->loginAs('SHARIF');
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.keyAccountId', 'E-KEY')
            ->assertJsonPath('data.requesterName', 'KEY');
        $this->command('publish_return', ['note' => '  '])->assertUnprocessable();
        $this->command('publish_return', ['note' => 'القياس', 'spentAmount' => '70'])->assertUnprocessable();
        $this->command('publish_return', ['note' => 'القياس غير مناسب'])->assertOk();
        $this->assertStage('key_account', 'E-KEY');
        $this->assertArrayNotHasKey('approvedBy', $this->task()->data['socialFlow']);
        $this->loginAs('KEY');
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.handoffNote', 'القياس غير مناسب');
        $this->getJson('/api/r19/notifications')->assertOk()
            ->assertJsonFragment(['title' => 'إرجاع من النشر: Post', 'body' => 'سبب الإرجاع: القياس غير مناسب']);
        $this->command('complete')->assertForbidden();
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->assignDesigner();
        $this->finishDesign('KEY');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertForbidden();
        $this->command('review')->assertOk();
        $this->loginAs('MANAGER');
        $this->command('approve', ['employeeId' => 'E-SHARIF'])->assertOk();
        $this->loginAs('SHARIF');
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.packageBudget.remainingAmount', '150.00');
        $this->command('publish', ['spentAmount' => '0'])->assertOk();
        $this->assertStage('published', 'E-KEY');
        $this->assertDatabaseCount('tasks', 1);
    }

    #[DataProvider('rosters')]
    public function test_current_publisher_can_choose_a_different_marketing_worker_for_revision(bool $former): void
    {
        if ($former) $this->useFormerDepartment();
        $this->createMain();
        $this->loginAs('MANAGER');
        $this->command('distribute', ['employeeIds' => ['E-KEY']])->assertOk();
        $this->loginAs('KEY');
        $this->command('review')->assertOk();
        $this->loginAs('MANAGER');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $this->loginAs('FIRAS');
        $this->command('publish_transfer', ['employeeId' => 'E-SHARIF'])->assertOk();
        $recipient = $former ? 'OTHER' : 'UNLISTED';
        $return = ['employeeId' => 'E-'.$recipient, 'note' => 'تعديل مقاس الصورة', 'requestId' => (string) Str::uuid(),
            'version' => $this->task()->version];
        $this->command('publish_return', $return)->assertNotFound();
        $this->loginAs('SHARIF');
        $options = $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.requesterName', 'KEY')
            ->assertJsonPath('data.keyAccountId', 'E-KEY')->json('data.marketingEmployees');
        $expected = $former ? ['KEY', 'OTHER', 'MANAGER'] : ['KEY', 'OTHER', 'UNLISTED', 'MANAGER'];
        $this->assertEqualsCanonicalizing(array_map(fn ($name) => ['id' => 'E-'.$name, 'name' => $name], $expected), $options);
        $this->command('publish_return', $return)->assertOk();
        $once = $this->task()->getRawOriginal();
        $this->command('publish_return', $return)->assertOk();
        $this->assertSame($once, $this->task()->getRawOriginal());
        $this->assertStage('key_account', 'E-'.$recipient);
        $flow = $this->task()->data['socialFlow'];
        $this->assertSame('E-'.$recipient, $flow['keyAccountId']);
        $this->assertSame(['E-'.$recipient], $flow['keyAccountIds']);
        $this->assertSame($return['note'], $flow['handoffNote']);
        foreach (['approvedBy', 'approvedAt', 'publisherId', 'publishedAt', 'spentAmount'] as $field) {
            $this->assertArrayNotHasKey($field, $flow);
        }
        $this->loginAs('KEY');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
        $this->loginAs($recipient);
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.id', self::ID);
        $this->getJson('/api/r19/notifications')->assertOk()
            ->assertJsonFragment(['title' => 'إرجاع من النشر: Post', 'body' => 'سبب الإرجاع: '.$return['note']]);
        $this->command('publish', ['spentAmount' => '0'])->assertForbidden();
        $this->command('review')->assertOk();
        $this->loginAs('MANAGER');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $this->loginAs('FIRAS');
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.requesterName', $recipient);
        $this->command('publish_return', ['note' => 'تعديل إضافي'])->assertOk();
        $this->assertStage('key_account', 'E-'.$recipient);
        $this->assertDatabaseCount('tasks', 1);
    }

    public function test_manager_can_personally_revise_a_package_item_and_approve_it_before_publication(): void
    {
        $package = $this->postJson('/api/customer-packages', [
            'name' => 'Page', 'customerId' => 'CLIENT', 'targets' => ['post' => 1, 'reel' => 0, 'story' => 0],
            'budget' => '150', 'currency' => 'USD', 'requestId' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $this->loginAs('MANAGER');
        $this->createMain(['customerPackageId' => $package, 'packageItemType' => 'post']);
        $this->assertNotContains('E-MANAGER', $this->getJson(self::FLOW)->assertOk()->json('data.marketingEmployees.*.id'));
        $this->command('distribute', ['employeeIds' => ['E-KEY']])->assertOk();
        $this->loginAs('KEY');
        $this->command('review')->assertOk();
        $this->loginAs('MANAGER');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $this->loginAs('FIRAS');
        $this->getJson(self::FLOW)->assertOk()->assertJsonFragment(['id' => 'E-MANAGER', 'name' => 'MANAGER']);
        $this->command('publish_return', ['employeeId' => 'E-MANAGER', 'note' => 'عدّل النص'])->assertOk();
        $this->assertStage('key_account', 'E-MANAGER');
        $this->loginAs('MANAGER');
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.canReceiveSocialTasks', true)
            ->assertJsonPath('data.canExecuteMarketingAssignment', true)->assertJsonPath('data.marketingTasksOnly', false);
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.id', self::ID);
        $this->getJson('/api/r19/notifications')->assertOk()
            ->assertJsonFragment(['title' => 'إرجاع من النشر: Post', 'body' => 'سبب الإرجاع: عدّل النص']);
        $this->patchTask(['employeeState' => 'working'])->assertOk();
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.actions', ['route', 'review']);
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertForbidden();
        $this->command('review')->assertOk();
        $this->assertStage('approval', 'E-MANAGER');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $this->loginAs('FIRAS');
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.requesterName', 'MANAGER')
            ->assertJsonPath('data.packageBudget.remainingAmount', '150.00');
        $this->command('publish_return', ['note' => 'تعديل إضافي'])->assertOk();
        $this->assertStage('key_account', 'E-MANAGER');
        $this->loginAs('MANAGER');
        $this->command('review')->assertOk();
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $this->loginAs('FIRAS');
        $this->command('publish', ['spentAmount' => '0'])->assertOk();
        $this->assertStage('published', 'E-MANAGER');
        $this->loginAs('MANAGER');
        $this->command('complete')->assertOk();
        $this->assertSame('completed', $this->task()->data['socialFlow']['stage']);
        $this->assertDatabaseCount('tasks', 1);
    }

    public function test_return_for_revision_rechecks_recipient_and_rejects_unauthorized_targets_without_changes(): void
    {
        $this->createMain();
        $this->loginAs('MANAGER');
        $this->command('distribute', ['employeeIds' => ['E-KEY']])->assertOk();
        $this->loginAs('KEY');
        $this->command('review')->assertOk();
        $this->loginAs('MANAGER');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $this->loginAs('FIRAS');
        $this->getJson(self::FLOW)->assertOk()->assertJsonCount(4, 'data.marketingEmployees')
            ->assertJsonFragment(['id' => 'E-OTHER', 'name' => 'OTHER']);
        User::whereKey('U-OTHER')->update(['active' => false]);
        User::whereKey('U-MANAGER')->update(['active' => false]);
        $before = $this->task()->getRawOriginal();
        foreach (['E-MANAGER', 'E-DESIGNER', 'E-SHARIF', 'E-OTHER', 'missing'] as $id) {
            $this->command('publish_return', ['employeeId' => $id, 'note' => 'تعديل'])->assertUnprocessable();
        }
        foreach ([['note' => '  '], ['note' => "\u{200B}\u{00A0}"], ['spentAmount' => '10'], ['currency' => 'USD'],
            ['employeeIds' => ['E-KEY']], ['department' => self::MARKETING]] as $invalid) {
            $this->command('publish_return', $invalid + ['employeeId' => 'E-UNLISTED', 'note' => 'تعديل'])->assertUnprocessable();
        }
        $this->assertSame($before, $this->task()->getRawOriginal());
        $this->assertEqualsCanonicalizing(['E-KEY', 'E-UNLISTED'],
            $this->getJson(self::FLOW)->assertOk()->json('data.marketingEmployees.*.id'));

        // Losing the original requester must not redirect a return without an explicit choice.
        User::whereKey('U-KEY')->update(['active' => false]);
        $this->command('publish_return', ['note' => 'تعديل'])->assertConflict();
        $this->assertSame($before, $this->task()->getRawOriginal());
        $this->command('publish_return', ['employeeId' => 'E-UNLISTED', 'note' => 'تعديل'])->assertOk();
        $this->assertStage('key_account', 'E-UNLISTED');
    }

    public function test_package_and_subtask_distribution_follow_hr_profiles_even_when_department_indexes_are_stale(): void
    {
        config(['mosh.key_account_task_accounts' => []]);
        $package = $this->postJson('/api/customer-packages', [
            'name' => 'December', 'customerId' => 'CLIENT', 'targets' => ['post' => 0, 'reel' => 1, 'story' => 0],
            'budget' => '10.00', 'currency' => 'AED', 'requestId' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $this->loginAs('MANAGER');
        $this->createMain(['customerPackageId' => $package, 'packageItemType' => 'reel', 'taskNo' => 'TASK/00042']);
        // HR profiles say Marketing. The directory index and login still say the old department.
        Employee::whereIn('id', ['E-KEY','E-OTHER','E-UNLISTED'])->update(['department' => 'السوشال ميديا']);
        User::whereIn('id', ['U-KEY','U-OTHER','U-UNLISTED'])->update(['department' => 'السوشال ميديا']);
        Employee::whereKey('E-DESIGNER')->update(['department' => self::MARKETING]);
        $expected = ['E-KEY', 'E-OTHER', 'E-UNLISTED'];
        foreach ([self::FLOW, '/api/r34/social-subtasks/options'] as $url) {
            $response = $this->getJson($url)->assertOk();
            $this->assertEqualsCanonicalizing($expected, $response->json('data.keyAccounts.*.id'));
            $this->assertSame($response->json('data.keyAccounts'), $response->json('data.marketingEmployees'));
            $response->assertJsonPath('data.marketingAvailability', 'ready');
        }
        $this->command('distribute', ['employeeIds' => ['E-DESIGNER']])->assertUnprocessable();
        $this->command('distribute', ['employeeIds' => ['E-UNLISTED','E-OTHER']])->assertOk();
        $this->loginAs('OTHER');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.id', self::ID);
        $this->command('claim')->assertOk();
        $this->assertStage('key_account', 'E-OTHER');
        $this->getJson(self::FLOW)->assertOk()->assertJsonMissingPath('data.marketingEmployees')
            ->assertJsonMissingPath('data.marketingAvailability');
    }

    #[DataProvider('rosters')]
    public function test_marketing_staff_with_the_former_preset_receive_only_their_assigned_reel(bool $former): void
    {
        if ($former) $this->useFormerDepartment();
        $names = $former ? ['KEY', 'OTHER'] : ['KEY', 'OTHER', 'UNLISTED'];
        // The former "my tasks" preset saved a full matrix, including false for other sections.
        foreach ($names as $name) {
            User::findOrFail('U-'.$name)->update(['data' => [
                'taskScope' => 'mine',
                'moduleOverrides' => [
                    'marketing' => ['view' => false, 'running' => false, 'details' => false, 'list' => false, 'status' => false],
                    'social' => ['view' => true, 'running' => true, 'details' => true, 'status' => true, 'list' => false],
                ],
            ]]);
        }
        $package = $this->postJson('/api/customer-packages', [
            'name' => 'باقة شهر 12', 'customerId' => 'CLIENT', 'targets' => ['post' => 0, 'reel' => 1, 'story' => 0],
            'budget' => '0', 'currency' => 'USD', 'requestId' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $this->loginAs('MANAGER');
        $this->createMain(['customerPackageId' => $package, 'packageItemType' => 'reel', 'title' => 'ريل رقم 1']);
        foreach ([self::FLOW, '/api/r34/social-subtasks/options'] as $path) {
            $options = $this->getJson($path)->assertOk()->assertJsonPath('data.marketingAvailability', 'ready');
            $this->assertEqualsCanonicalizing(array_map(fn ($name) => 'E-'.$name, $names),
                $options->json('data.marketingEmployees.*.id'));
        }
        $this->command('distribute', ['employeeIds' => ['E-KEY', 'E-OTHER']])->assertOk();
        foreach (['KEY', 'OTHER'] as $name) {
            $this->loginAs($name);
            $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.canReceiveSocialTasks', true)
                ->assertJsonPath('data.moduleOverrides.marketing.view', false)
                ->assertJsonPath('data.marketingTasksOnly', false)
                ->assertJsonPath('data.effectivePermissions.modules.marketing.view', true)
                ->assertJsonPath('data.canExecuteMarketingAssignment', true);
            $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.id', self::ID);
            $this->getJson('/api/communication/counts')->assertOk()->assertJsonPath('data.assignedTasks.0.id', self::ID);
            $this->getJson('/api/r19/notifications')->assertOk()->assertJsonFragment(['taskId' => self::ID, 'taskEvent' => 'assignment']);
            $this->getJson('/api/tasks/'.self::ID)->assertOk();
            $this->getJson('/api/customer-packages')->assertForbidden();
            $this->assertSame([], TaskReadQuery::forDatabase()->visibleTo(User::findOrFail('U-'.$name))->pluck('id')->all());
        }
        $this->command('claim')->assertOk();
        $this->loginAs('KEY');
        $this->getJson('/api/tasks/'.self::ID)->assertNotFound();
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/communication/counts')->assertOk()->assertJsonCount(0, 'data.assignedTasks');
        $this->loginAs('OTHER');
        $this->patchTask(['title' => 'لا يحق له التعديل'])->assertForbidden();
        $this->patchTask(['employeeState' => 'working'])->assertOk();
        $this->travel(5)->seconds();
        $this->patchTask(['employeeState' => 'paused'])->assertOk();
        $this->postJson('/api/r34/chat/send', ['taskId' => self::ID, 'text' => 'ملاحظات', 'requestId' => (string) Str::uuid()])->assertOk();
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->getJson('/api/tasks/'.self::ID)->assertNotFound();
        $this->assignDesigner();
        $this->finishDesign('OTHER');
        $this->command('review')->assertOk();
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.actions', ['route']);
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertForbidden();
        $this->loginAs('MANAGER');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $this->loginAs('OTHER');
        $this->getJson('/api/tasks/'.self::ID)->assertNotFound();
    }

    public function test_manager_can_distinguish_empty_department_from_unreachable_accounts_without_receiving_private_data(): void
    {
        $this->createMain();
        $this->loginAs('MANAGER');
        $check = function (string $reason): void {
            $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.marketingAvailability', $reason)
                ->assertJsonPath('data.marketingEmployees', [])->assertJsonPath('data.keyAccounts', [])
                ->assertJsonMissing(['name' => 'UNLISTED']);
        };
        User::whereKey('U-KEY')->update(['active' => false]);
        User::whereKey('U-OTHER')->update(['must_change' => true]);
        config(['mosh.personal_publishing_accounts.U-UNLISTED' => 'E-UNRELATED']);
        $check('publishing_account');
        User::whereKey('U-UNLISTED')->update(['employee_id' => null]);
        $check('account_unavailable');
        User::whereIn('id', ['U-KEY','U-OTHER'])->update(['employee_id' => null]);
        $check('no_linked_account');
        foreach (['KEY','OTHER','UNLISTED'] as $name) {
            $person = Employee::findOrFail('E-'.$name);
            $person->update(['data' => ['active' => false] + $person->data]);
        }
        $check('no_staff');
        $this->account('NEW', self::MARKETING);
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.marketingAvailability', 'ready')
            ->assertJsonPath('data.marketingEmployees', [['id' => 'E-NEW', 'name' => 'NEW']]);
    }

    public function test_social_distribution_rechecks_recipients_before_saving(): void
    {
        $this->account('FOURTH', self::MARKETING);
        $this->createMain();
        $this->loginAs('MANAGER');
        $this->getJson(self::FLOW)->assertOk()->assertJsonCount(4, 'data.keyAccounts');
        // HR moved this employee after the manager opened the form. The login still says Marketing.
        $moved = Employee::findOrFail('E-UNLISTED');
        $moved->update(['department' => 'التصميم', 'data' => ['department' => 'التصميم'] + $moved->data]);
        User::whereKey('U-KEY')->update(['active' => false]);
        User::whereKey('U-OTHER')->update(['must_change' => true]);
        User::whereKey('U-FOURTH')->update(['employee_id' => null]);
        $this->getJson(self::FLOW)->assertOk()->assertJsonCount(0, 'data.keyAccounts');
        $this->account('NEW', self::MARKETING);
        foreach (['KEY', 'OTHER', 'UNLISTED', 'FOURTH', 'MANAGER', 'FIRAS', 'SHARIF', 'DESIGNER'] as $name) {
            $this->command('distribute', ['employeeIds' => ['E-'.$name]])->assertUnprocessable();
        }
        $this->assertStage('distribution', 'E-MANAGER');
        $this->command('distribute', ['employeeIds' => ['E-NEW']])->assertOk();
        $this->assertStage('key_account', 'E-NEW');
    }

    public function test_distribution_uses_current_hr_department_even_if_no_client_approval_accounts_exist(): void
    {
        config(['mosh.key_account_task_accounts' => []]);
        $this->createMain();
        $this->loginAs('MANAGER');
        $moved = Employee::findOrFail('E-DESIGNER');
        $moved->update(['department' => self::MARKETING, 'data' => ['department' => self::MARKETING] + $moved->data]);
        foreach (['KEY' => 'archivedAt', 'OTHER' => 'deletedAt'] as $name => $field) {
            $person = Employee::findOrFail('E-'.$name);
            $person->update(['data' => [$field => now()->toIso8601String()] + $person->data]);
        }
        $this->assertEqualsCanonicalizing(['E-DESIGNER', 'E-UNLISTED'],
            $this->getJson(self::FLOW)->assertOk()->json('data.keyAccounts.*.id'));
        $this->command('distribute', ['employeeIds' => ['E-DESIGNER']])->assertOk();
        $this->loginAs('DESIGNER');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.id', self::ID);
        $this->command('route', ['department' => self::PUBLISHING, 'employeeId' => 'E-FIRAS'])->assertUnprocessable();
        $this->assertStage('key_account', 'E-DESIGNER');
        $this->command('review')->assertOk();
        $this->assertStage('approval', 'E-MANAGER');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertForbidden();
        $this->loginAs('MANAGER');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $this->assertStage('publishing', 'E-FIRAS', self::PUBLISHING);
    }

    #[DataProvider('rosters')]
    public function test_sales_task_goes_to_the_manager_and_only_the_manager_can_approve_a_publisher(bool $former): void
    {
        if ($former) $this->useFormerDepartment();
        $this->createMain();
        $this->loginAs('MANAGER');
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.actions', ['distribute']);
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertForbidden();
        $this->command('distribute', ['employeeIds' => ['E-KEY']])->assertOk();
        $this->assertStage('key_account', 'E-KEY');
        $this->loginAs('KEY');
        $this->assertLegacyPublishingBlocked();
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertForbidden();
        $this->command('review')->assertOk();
        $this->assertStage('approval', 'E-MANAGER');
        $this->loginAs('MANAGER');
        $this->assertEqualsCanonicalizing(['E-FIRAS', 'E-SHARIF'], $this->getJson(self::FLOW)->assertOk()->json('data.publishers.*.id'));
        $this->command('approve', ['employeeId' => 'E-UNLISTED'])->assertUnprocessable();
        User::whereKey('U-SHARIF')->update(['active' => false]);
        $this->command('approve', ['employeeId' => 'E-SHARIF'])->assertUnprocessable();
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $this->assertStage('publishing', 'E-FIRAS', self::PUBLISHING);
        $this->assertSame('U-MANAGER', $this->task()->data['socialFlow']['approvedBy']);
    }

    public function test_client_confirmation_is_available_to_one_owner_who_can_send_to_publishing(): void
    {
        $this->createMain();
        $this->loginAs('MANAGER');
        $this->command('distribute', ['employeeIds' => ['E-KEY', 'E-OTHER']])->assertOk();
        $this->loginAs('KEY');
        $client = fn (string $command) => $this->postJson(self::LEGACY.'/'.self::ID, [
            'command' => $command, 'version' => $this->task()->version, 'requestId' => (string) Str::uuid(),
        ]);
        $publish = fn () => $this->postJson('/api/r34/tasks/'.self::ID.'/handoff', [
            'department' => self::PUBLISHING, 'employeeId' => 'E-SHARIF', 'version' => $this->task()->version,
            'requestId' => (string) Str::uuid(),
        ]);
        $client('send')->assertNotFound();
        $this->command('claim')->assertOk();
        $client('send')->assertOk()->assertJsonPath('data.socialReview', true);
        $this->command('review')->assertForbidden();
        $publish()->assertForbidden();
        $client('approve')->assertOk()->assertJsonPath('data.socialReview', false);
        $this->assertStage('key_account', 'E-KEY');
        $this->assertLegacyPublishingBlocked();
        $publish()->assertOk();
        $this->assertStage('publishing', 'E-SHARIF', self::PUBLISHING);
    }

    public function test_review_requester_can_redirect_pending_work_and_the_manager_needs_a_fresh_review(): void
    {
        $this->createMain();
        $this->loginAs('MANAGER');
        $this->command('distribute', ['employeeIds' => ['E-OTHER', 'E-KEY']])->assertOk();
        $this->loginAs('KEY');
        $this->command('review')->assertOk();
        $this->assertStage('approval', 'E-MANAGER');
        $pendingVersion = $this->task()->version;
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.socialFlow.stage', 'approval');
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.actions', ['route']);
        $this->command('review')->assertForbidden();
        $this->loginAs('OTHER');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::FLOW)->assertNotFound();

        $this->loginAs('KEY');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->assertStage('production_assignment', 'E-DESIGN', 'التصميم');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
        $this->loginAs('MANAGER');
        $approval = ['employeeId' => 'E-FIRAS'];
        $stale = $approval + ['version' => $pendingVersion];
        $this->assertContains($this->command('approve', $stale)->status(), [404, 409]);
        $this->assertStage('production_assignment', 'E-DESIGN', 'التصميم');
        $this->assignDesigner();
        $this->finishDesign('KEY');
        $this->loginAs('MANAGER');
        $this->command('approve', $approval)->assertForbidden();
        $this->assertStage('key_account', 'E-KEY');

        $this->loginAs('KEY');
        $this->command('review')->assertOk();
        $this->loginAs('MANAGER');
        $this->command('approve', $stale)->assertConflict();
        $this->assertStage('approval', 'E-MANAGER');
        $this->command('approve', $approval)->assertOk();
        $this->assertStage('publishing', 'E-FIRAS', self::PUBLISHING);
    }

    public function test_package_worker_can_return_the_same_item_to_the_department_manager_without_publishing_approval(): void
    {
        $packageId = $this->postJson('/api/customer-packages', [
            'name' => 'Manager review plan', 'customerId' => 'CLIENT', 'targets' => ['post' => 1, 'reel' => 0, 'story' => 0],
            'budget' => '50.00', 'currency' => 'AED', 'requestId' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $this->loginAs('MANAGER');
        $this->createMain(['customerPackageId' => $packageId, 'packageItemType' => 'post']);
        $this->command('distribute', ['employeeIds' => ['E-KEY', 'E-OTHER']])->assertOk();
        $this->loginAs('OTHER');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->loginAs('DESIGN');
        $this->command('assign', ['employeeIds' => ['E-DESIGNER']])->assertOk();
        $this->loginAs('DESIGNER');
        $this->command('send_manager')->assertOk();
        $this->assertStage('production_review', 'E-DESIGN', 'التصميم');
        $this->loginAs('DESIGN');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonFragment(['id' => self::ID]);
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonFragment(['taskId' => self::ID, 'taskEvent' => 'assignment']);
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertForbidden();
        $this->command('assign', ['employeeIds' => ['E-SECOND']])->assertOk();
        $this->assertStage('production', 'E-SECOND', 'التصميم');
        $this->loginAs('DESIGNER');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
        $this->loginAs('SECOND');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonFragment(['id' => self::ID]);
        $this->command('send_manager')->assertOk();
        $this->loginAs('DESIGN');
        $this->command('finalize')->assertForbidden();
        $this->finishDesign('OTHER');
        $this->assertSame($packageId, $this->task()->data['customerPackageId']);
        $this->assertSame(1, Task::where('data->customerPackageId', $packageId)->count());
        $this->assertLegacyPublishingBlocked();
        $this->loginAs('OTHER');
        $this->command('review')->assertOk();
        $this->loginAs('MANAGER');
        $this->command('approve', ['employeeId' => 'E-SHARIF'])->assertOk();
        $this->assertStage('publishing', 'E-SHARIF', self::PUBLISHING);
    }

    public function test_rerouting_to_marketing_goes_to_its_manager_before_distribution_or_return(): void
    {
        $this->loginAs('MANAGER');
        $this->createMain();
        $this->command('distribute', ['employeeIds' => ['E-KEY']])->assertOk();
        $this->loginAs('KEY');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->loginAs('DESIGN');
        $this->command('reroute', ['department' => self::MARKETING, 'note' => 'أعيدوا توزيع المهمة'])->assertOk();
        $this->assertStage('distribution', 'E-MANAGER');
        $this->loginAs('MANAGER');
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.actions', ['distribute', 'return_for_info', 'reroute'])
            ->assertJsonPath('data.senderId', 'E-DESIGN')->assertJsonPath('data.senderDepartment', 'التصميم')
            ->assertJsonPath('data.senderName', 'DESIGN')->assertJsonPath('data.keyAccountId', 'E-KEY');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertForbidden();
        $this->command('reroute', ['department' => self::PUBLISHING])->assertUnprocessable();
        $this->command('return_for_info')->assertUnprocessable();
        $this->command('return_for_info', ['note' => 'حدّدوا الملف المطلوب'])->assertOk();
        $this->assertStage('production_assignment', 'E-DESIGN', 'التصميم');
        $this->loginAs('DESIGN');
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.returnedForInfo', true)
            ->assertJsonPath('data.handoffNote', 'حدّدوا الملف المطلوب');
        $this->command('reroute', ['department' => self::MARKETING])->assertOk();
        $this->loginAs('MANAGER');
        $this->command('distribute', ['employeeIds' => ['E-OTHER']])->assertOk();
        $this->assertStage('key_account', 'E-OTHER');
        $this->loginAs('OTHER');
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.actions', ['route', 'review'])
            ->assertJsonMissingPath('data.returnedForInfo');
        $this->command('review')->assertOk();
        $this->assertStage('approval', 'E-MANAGER');
        $this->assertDatabaseCount('tasks', 1);
    }

    public function test_package_item_keeps_one_root_from_department_assignment_through_revisions_approval_and_billing(): void
    {
        $packageId = $this->postJson('/api/customer-packages', [
            'name' => 'Social plan', 'customerId' => 'CLIENT', 'targets' => ['post' => 1, 'reel' => 0, 'story' => 0],
            'budget' => '50.00', 'currency' => 'AED', 'requestId' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $this->loginAs('MANAGER');
        $this->createMain(['customerPackageId' => $packageId, 'packageItemType' => 'post']);
        $this->command('distribute', ['employeeIds' => ['E-KEY', 'E-OTHER']])->assertOk();
        $this->loginAs('OTHER');
        $this->command('route', ['department' => 'التصميم', 'employeeIds' => ['E-DESIGNER', 'E-EDITOR']])->assertUnprocessable();
        $this->assertStage('key_account', 'E-KEY');
        $this->command('route', ['department' => 'التصميم', 'employeeIds' => ['E-DESIGNER', 'E-DESIGNER']])->assertUnprocessable();
        $this->command('route', ['department' => 'التصميم', 'employeeId' => 'E-DESIGNER'])->assertUnprocessable();
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->assertStage('production_assignment', 'E-DESIGN', 'التصميم');
        $this->assignDesigner();
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonFragment(['title' => 'Post']);
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonFragment(['taskId' => self::ID, 'taskEvent' => 'assignment']);
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.actions', ['send_requester', 'send_manager', 'request_info']);
        $this->command('review')->assertForbidden();
        $this->command('return', ['employeeIds' => ['E-KEY', 'E-OTHER']])->assertForbidden();
        $this->command('send_manager')->assertOk();
        $this->assertStage('production_review', 'E-DESIGN', 'التصميم');
        $this->loginAs('DESIGN');
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.actions', ['send_requester', 'revise']);
        $this->command('finalize')->assertForbidden();
        $this->command('revise')->assertUnprocessable();
        $this->command('revise', ['note' => 'Change the layout'])->assertOk();
        $this->assertStage('production', 'E-DESIGNER', 'التصميم');
        $this->assertSame('Change the layout', $this->task()->data['socialFlow']['revisionNote']);
        $this->loginAs('DESIGNER');
        $this->command('send_requester')->assertOk();
        $this->assertStage('key_account', 'E-OTHER');
        $this->loginAs('KEY');
        $this->command('revise', ['note' => 'Unauthorized revision'])->assertNotFound();
        $this->loginAs('OTHER');
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.actions', ['route', 'review', 'revise']);
        $this->command('accept')->assertForbidden();
        $this->command('revise', ['note' => '  '])->assertUnprocessable();
        $this->command('revise', ['note' => 'Use the new logo'])->assertOk();
        $this->assertStage('production', 'E-DESIGNER', 'التصميم');
        $this->assertSame('Use the new logo', $this->task()->data['socialFlow']['revisionNote']);
        $this->loginAs('DESIGNER');
        $this->command('send_requester')->assertOk();
        $this->loginAs('OTHER');
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonFragment(['taskId' => self::ID, 'taskEvent' => 'assignment']);
        $this->assertStage('key_account', 'E-OTHER');
        $this->getJson(self::FLOW)->assertOk()->assertJsonFragment(['packageTask' => true]);
        $this->command('finalize')->assertForbidden();
        $this->command('revise', ['note' => 'Fix the margins'])->assertOk();
        $this->assertStage('production', 'E-DESIGNER', 'التصميم');
        $this->loginAs('DESIGNER');
        $this->finishDesign('OTHER');
        $this->assertSame(['E-OTHER'], $this->task()->data['socialFlow']['keyAccountIds']);
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonFragment(['title' => 'Post']);
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonFragment(['title' => 'تم التسليم للتسويق: Post']);
        $this->loginAs('KEY');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
        $this->loginAs('OTHER');
        $this->command('review')->assertOk();
        $this->loginAs('MANAGER');
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonFragment(['title' => 'مهمة بانتظار اعتماد النشر: Post']);
        $this->command('approve', ['employeeId' => 'E-SHARIF'])->assertOk();
        $this->assertStage('publishing', 'E-SHARIF', self::PUBLISHING);
        $this->assertSame('U-MANAGER', $this->task()->data['socialFlow']['approvedBy']);
        $approvalHistory = $this->task()->data['history'];
        $this->loginAs('SHARIF');
        $this->patchTask(['employeeState' => 'received'])->assertOk();
        $this->patchTask(['employeeState' => 'working'])->assertOk();
        $this->travel(3)->seconds();
        $this->command('publish', ['spentAmount' => '0', 'currency' => 'AED'])->assertOk();
        $this->assertStage('published', 'E-OTHER');
        $this->loginAs('OTHER');
        $this->command('complete')->assertOk();
        $task = $this->task();
        $this->assertSame('المهمات', $task->department);
        $this->assertSame('finished', $task->data['employeeState']);
        $this->assertSame('completed', $task->status);
        $this->assertNull($task->employee_id);
        $this->assertSame($packageId, $task->data['customerPackageId']);
        $this->assertSame('completed', $task->data['socialFlow']['stage']);
        $this->assertSame('0.00', $task->data['socialFlow']['spentAmount']);
        $this->assertSame($approvalHistory, array_slice($task->data['history'], 0, count($approvalHistory)));
        $this->loginAs('CENTRAL');
        $this->patchTask(['status' => 'awaiting_invoice'])->assertOk();
        $this->loginAs('SALES');
        $this->getJson('/api/customer-packages/'.$packageId)->assertOk()->assertJsonCount(1, 'data.tasks')
            ->assertJsonPath('data.counts.post', ['created' => 1, 'done' => 1]);
        $this->assertDatabaseCount('invoices', 0);
    }

    public static function directTaskKinds(): array
    {
        return ['social service' => [false], 'package item' => [true]];
    }

    #[DataProvider('directTaskKinds')]
    public function test_only_last_contributor_can_request_information_and_both_assigned_workers_remain_selectable(bool $package): void
    {
        $fields = [];
        if ($package) {
            $packageId = $this->postJson('/api/customer-packages', [
                'name' => 'Team handoffs', 'customerId' => 'CLIENT', 'targets' => ['post' => 1, 'reel' => 0, 'story' => 0],
                'budget' => '50.00', 'currency' => 'AED', 'requestId' => (string) Str::uuid(),
            ])->assertCreated()->json('data.id');
            $fields = ['customerPackageId' => $packageId, 'packageItemType' => 'post'];
        }
        $this->loginAs('MANAGER');
        $this->createMain($fields);
        $this->command('distribute', ['employeeIds' => ['E-KEY']])->assertOk();
        $this->loginAs('KEY');
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->loginAs('DESIGN');
        $team = ['E-DESIGNER', 'E-SECOND'];
        $this->command('assign', ['employeeIds' => $team])->assertOk();
        $reason = ['note' => 'نحتاج الشعار بدقة أعلى'];
        $this->loginAs('DESIGNER');
        $this->command('request_info', $reason)->assertForbidden();
        $this->assertSame($team, $this->task()->data['socialFlow']['pendingProductionIds']);
        $this->command('deliver')->assertOk();
        $this->loginAs('SECOND');
        $this->command('request_info', $reason)->assertOk();
        $this->assertStage('key_account', 'E-KEY');
        $this->loginAs('KEY');
        $options = $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.actions', ['route']);
        $this->assertEqualsCanonicalizing($team, $options->json('data.transferEmployees.*.id'));
        $this->command('review')->assertForbidden();
        $version = $this->task()->version;
        $client = $this->postJson(self::LEGACY.'/'.self::ID, [
            'command' => 'send', 'version' => $version, 'requestId' => (string) Str::uuid(),
        ]);
        $this->assertContains($client->status(), [403, 404, 409]);
        $this->assertSame($version, $this->task()->version);
        $this->command('route', ['department' => 'التصميم', 'employeeId' => 'E-SECOND'])->assertOk();
        $this->assertStage('production', 'E-SECOND', 'التصميم');
        $this->loginAs('DESIGNER');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
        $this->loginAs('SECOND');
        $this->finishDesign('KEY');
        $this->assertEqualsCanonicalizing($team, $this->getJson(self::FLOW)->assertOk()->json('data.transferEmployees.*.id'));
        $this->command('review')->assertOk();
        $this->loginAs('MANAGER');
        $this->command('approve', ['employeeId' => 'E-FIRAS'])->assertOk();
        $this->assertStage('publishing', 'E-FIRAS', self::PUBLISHING);
        $this->assertSame(1, Task::count());
        if ($package) $this->assertSame($packageId, $this->task()->data['customerPackageId']);
    }

    #[DataProvider('directTaskKinds')]
    public function test_department_manager_assigns_a_team_that_returns_the_same_task_with_chat_and_files(bool $package): void
    {
        Storage::fake('local');
        $fields = [];
        if ($package) {
            $packageId = $this->postJson('/api/customer-packages', [
                'name' => 'Direct production', 'customerId' => 'CLIENT', 'targets' => ['post' => 1, 'reel' => 0, 'story' => 0],
                'budget' => '50.00', 'currency' => 'AED', 'requestId' => (string) Str::uuid(),
            ])->assertCreated()->json('data.id');
            $fields = ['customerPackageId' => $packageId, 'packageItemType' => 'post'];
        }
        $this->loginAs('MANAGER');
        $this->createMain($fields);
        $this->command('distribute', ['employeeIds' => ['E-KEY']])->assertOk();
        $this->loginAs('KEY');
        $key = $this->post('/api/files', ['file' => UploadedFile::fake()->createWithContent('artwork.txt', 'artwork'),
            'kind' => 'task-chat'], ['Accept' => 'application/json'])->assertCreated()->json('data.key');
        $this->postJson('/api/r34/chat/send', ['taskId' => self::ID, 'requestId' => (string) Str::uuid(),
            'text' => 'Approved brief', 'files' => [$key]])->assertOk();
        $original = $this->task()->data;
        $accounts = User::all()->map->getRawOriginal()->all();
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->loginAs('DESIGN');
        $this->command('return_for_info', ['note' => 'يرجى تحديد المقاس'])->assertOk();
        $this->assertStage('key_account', 'E-KEY');
        $this->loginAs('KEY');
        $this->getJson('/api/files/'.$key)->assertOk();
        $corrected = $this->task()->data;
        $this->assertSame($original['attachments'], $corrected['attachments']);
        $this->assertSame($original['workChat'], array_slice($corrected['workChat'], 0, -1));
        $this->assertSame('يرجى تحديد المقاس', $corrected['workChat'][array_key_last($corrected['workChat'])]['text']);
        if ($package) $this->assertSame($packageId, $corrected['customerPackageId']);
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->assertStage('production_assignment', 'E-DESIGN', 'التصميم');
        $this->loginAs('DESIGNER');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
        $this->command('assign', ['employeeIds' => ['E-DESIGNER']])->assertNotFound();
        $this->loginAs('DESIGN');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonFragment(['id' => self::ID]);
        $this->getJson('/api/r19/notifications')->assertOk()->assertJsonFragment(['taskId' => self::ID, 'taskEvent' => 'assignment']);
        $this->command('assign', ['employeeIds' => ['E-DESIGNER', 'E-SECOND']])->assertOk();
        $this->assertStage('production', 'E-DESIGNER', 'التصميم');
        foreach (['DESIGNER', 'SECOND'] as $name) {
            $this->loginAs($name);
            $this->getJson('/api/task-views/mine')->assertOk()->assertJsonFragment(['id' => self::ID]);
            $this->getJson('/api/communication/counts')->assertOk()->assertJsonPath('data.assignedTasks.0.id', self::ID);
            $this->getJson('/api/r19/notifications')->assertOk()->assertJsonFragment(['taskId' => self::ID, 'taskEvent' => 'assignment']);
            $this->getJson('/api/r34/chat?taskId='.self::ID)->assertOk()->assertJsonPath('data.task.attachments.0.key', $key);
            $this->getJson('/api/files/'.$key)->assertOk();
            $this->command('deliver')->assertOk();
        }
        $this->assertDesignDelivered('KEY');
        // The marketing requester can still ask a specific contributor for changes after official delivery.
        $options = $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.productionDepartment', 'التصميم');
        $this->assertEqualsCanonicalizing(['route', 'review', 'revise'], $options->json('data.actions'));
        $this->assertEqualsCanonicalizing(['E-DESIGNER', 'E-SECOND'], $options->json('data.revisionEmployees.*.id'));
        $this->command('revise', ['note' => 'Change the crop', 'employeeIds' => ['E-DESIGNER']])->assertOk();
        $this->assertStage('production', 'E-DESIGNER', 'التصميم');
        $this->loginAs('SECOND');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonCount(0, 'data');
        $this->loginAs('DESIGNER');
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.revisionNote', 'Change the crop');
        $this->getJson('/api/files/'.$key)->assertOk();
        $this->finishDesign('KEY');
        $this->assertSame(1, Task::count());
        $this->assertSame($corrected['workChat'], $this->task()->data['workChat']);
        $this->assertSame($original['attachments'], $this->task()->data['attachments']);
        if ($package) $this->assertSame($packageId, $this->task()->data['customerPackageId']);
        $this->loginAs('KEY');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonFragment(['id' => self::ID]);
        $this->getJson('/api/files/'.$key)->assertOk();
        $this->command('approve', ['employeeId' => 'E-SHARIF'])->assertForbidden();
        $this->command('review')->assertOk();
        $this->assertArrayNotHasKey('deliveredProduction', $this->task()->data['socialFlow']);
        $this->command('revise', ['note' => 'Too late', 'employeeIds' => ['E-DESIGNER']])->assertForbidden();
        $this->loginAs('MANAGER');
        $this->command('approve', ['employeeId' => 'E-SHARIF'])->assertOk();
        $this->assertStage('publishing', 'E-SHARIF', self::PUBLISHING);
        $this->loginAs('SHARIF');
        $this->command('publish_return', ['note' => 'Wrong dimensions'])->assertOk();
        $this->loginAs('KEY');
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.actions', ['route', 'review'])
            ->assertJsonMissingPath('data.deliveredProduction')->assertJsonMissingPath('data.revisionEmployees');
        $this->command('revise', ['note' => 'Stale delivery', 'employeeIds' => ['E-DESIGNER']])->assertForbidden();
        $this->assertSame($accounts, User::all()->map->getRawOriginal()->all());
    }

    private function createLegacy(string $state): void
    {
        Task::create([
            'id' => self::ID, 'department' => self::MARKETING, 'status' => 'in_progress', 'employee_id' => 'E-KEY',
            'customer_id' => 'CLIENT', 'version' => 1, 'data' => [
                'id' => 42, 'taskNo' => 'TASK/00042', 'title' => 'Legacy post', 'socialMediaTask' => true, 'department' => self::MARKETING,
                'customer' => 'Client', 'customerId' => 'CLIENT', 'status' => 'in_progress', 'employeeState' => $state,
                'assigneeId' => 'E-KEY', 'assignee' => 'KEY', 'reviewManager' => $state === 'submitted' ? 'MANAGER' : '',
                'workChat' => [['id' => 'draft', 'text' => 'Original message']],
            ],
        ]);
    }

    public function test_only_the_assigned_key_account_or_manager_can_act_on_an_existing_submission(): void
    {
        config(['mosh.key_account_task_accounts' => []]);
        $this->createLegacy('submitted');
        $this->loginAs('KEY');
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.stage', 'key_account');
        $this->loginAs('OTHER');
        $this->getJson(self::FLOW)->assertNotFound();
        $this->command('route', ['department' => 'التصميم'])->assertNotFound();
        $this->loginAs('MANAGER');
        $actions = $this->getJson(self::FLOW)->assertOk()->json('data.actions');
        $this->assertEqualsCanonicalizing(['approve', 'return'], $actions);
        $this->assertArrayNotHasKey('socialFlow', $this->task()->data);
        $this->command('return', ['employeeIds' => ['E-OTHER', 'E-KEY']])->assertOk();
        $this->assertStage('key_account', 'E-OTHER');
        $this->assertSame('new', $this->task()->data['employeeState']);
        $this->assertEmpty($this->task()->data['reviewManager'] ?? '');
        $this->command('approve', ['employeeId' => 'E-SHARIF'])->assertForbidden();
    }

    public function test_old_unassigned_social_task_uses_the_marketing_roster_before_publishing(): void
    {
        $this->createLegacy('new');
        $row = $this->task();
        $row->update(['employee_id' => null, 'data' => ['assigneeId' => '', 'assignee' => '', 'assignmentMode' => 'manager'] + $row->data]);
        $this->loginAs('MANAGER');
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('data.actions', ['distribute'])
            ->assertJsonFragment(['id' => 'E-UNLISTED']);
        $this->patchTask(['department' => self::PUBLISHING])->assertForbidden();
        $this->patchTask(['department' => 'التصميم', 'assigneeId' => 'E-DESIGNER'])->assertForbidden();
        $this->command('distribute', ['employeeIds' => ['E-UNLISTED']])->assertOk();
        $this->assertStage('key_account', 'E-UNLISTED');
    }

    public static function legacyStates(): array
    {
        return [['submitted'], ['new']];
    }

    #[DataProvider('legacyStates')]
    public function test_existing_assigned_social_post_can_be_transferred_without_recreating_it(string $state): void
    {
        $this->createLegacy($state);
        $this->loginAs('KEY');
        $this->getJson('/api/task-views/mine')->assertOk()->assertJsonPath('data.0.taskNo', 'TASK/00042')
            ->assertJsonPath('data.0.legacySocialStage', 'key_account');
        $this->assertLegacyPublishingBlocked();
        $actions = $this->getJson(self::FLOW)->assertOk()->json('data.actions');
        $this->assertContains('route', $actions);
        $this->assertContains('review', $actions);
        $this->assertArrayNotHasKey('socialFlow', $this->task()->data);
        $this->command('route', ['department' => 'التصميم', 'version' => 2])->assertConflict();
        $this->assertSame($state, $this->task()->data['employeeState']);
        $this->assertArrayNotHasKey('socialFlow', $this->task()->data);
        $this->command('route', ['department' => 'التصميم'])->assertOk();
        $this->assertStage('production_assignment', 'E-DESIGN', 'التصميم');
        $task = $this->task();
        $this->assertSame('new', $task->data['employeeState']);
        $this->assertEmpty($task->data['reviewManager'] ?? '');
        $this->assertSame('Original message', $task->data['workChat'][0]['text']);
        $this->assertSame('TASK/00042', $task->data['taskNo']);
        $this->assertDatabaseCount('tasks', 1);
    }
}
