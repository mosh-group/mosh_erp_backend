<?php

namespace Tests\Feature;

use App\Models\{AuditEvent, Employee, Setting, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class HandbookTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/handbook';
    private const KEY = '_mosh_private_handbook';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        config(['mosh.handbook_editor_accounts' => ['guide-hr' => 'hr-person', 'guide-manager' => 'manager-person']]);
    }

    private function login(string $role = 'role_manager', string $department = 'الموارد البشرية', array $overrides = [],
        ?string $account = null, ?string $employee = null): User
    {
        if ($employee !== null) {
            Employee::create(['id' => $employee, 'department' => $department, 'version' => 1,
                'data' => ['name' => 'Handbook test', 'department' => $department, 'active' => true]]);
        }
        $actor = User::create([
            'id' => $account ?? (string) Str::ulid(), 'employee_id' => $employee,
            'username' => (string) Str::ulid(), 'name' => 'Handbook test',
            'role_id' => $role, 'department' => $department, 'is_root' => $role === 'app_programmer',
            'auth_version' => 1, 'active' => true, 'must_change' => false, 'password' => 'Fixture-password-123!',
            'data' => ['moduleOverrides' => $overrides],
        ]);
        $this->actingAs($actor)->withSession(['auth_version' => 1, 'last_activity' => time()]);

        return $actor;
    }

    private function loginEditor(): User
    {
        return $this->login('role_manager', 'الموارد البشرية', ['instructions' => ['view' => false, 'edit' => false]],
            'guide-hr', 'hr-person');
    }

    private function revision(int $version = 0): array
    {
        return [
            'requestId' => (string) Str::ulid(), 'version' => $version,
            'handbook' => [
                'topics' => [[
                    'id' => 'hours', 'code' => 'HR-01', 'title' => 'الدوام',
                    'blocks' => [['title' => 'الدوام الصباحي', 'body' => "SamplePolicyText\nالسطر الثاني"]],
                ]],
                'notes' => [['title' => 'المصدر', 'body' => 'دليل موش', 'topicId' => 'hours']],
            ],
        ];
    }

    public function test_default_guide_is_read_without_writes_and_survives_an_hr_save(): void
    {
        $this->loginEditor();
        $this->getJson('/api/bootstrap?section=hr')->assertOk()->assertJsonPath('data.user.canManageHandbook', true);
        $guide = $this->getJson(self::API)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.canManage', true)->assertJsonPath('data.version', 0)
            ->assertJsonCount(15, 'data.handbook.topics')->assertJsonCount(6, 'data.handbook.notes')
            ->json('data.handbook');
        $this->assertSame(60, array_sum(array_map('count', array_column($guide['topics'], 'blocks'))));
        $this->assertNull(Setting::find(self::KEY));
        $this->putJson(self::API, ['handbook' => $guide] + $this->revision())->assertOk()
            ->assertJsonPath('data.version', 1)->assertJsonPath('data.handbook', $guide);
        $this->login('role_employee', 'المبيعات');
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.canManage', false)
            ->assertJsonPath('data.handbook', $guide);
    }

    public function test_every_active_account_can_read_but_roles_and_overrides_cannot_grant_editing(): void
    {
        $this->getJson(self::API)->assertUnauthorized();
        $this->putJson(self::API, $this->revision())->assertUnauthorized();
        foreach ([
            ['role_employee', 'المبيعات', ['instructions' => ['view' => false]]],
            ['role_admin', 'الإدارة'],
            ['app_programmer', 'الإدارة', [], 'another-root', 'other-person'],
            ['role_manager', 'الموارد البشرية', ['hr' => ['view' => true, 'edit' => true],
                'instructions' => ['edit' => true, 'create' => true, 'delete' => true]], 'other-hr', 'second-hr-person'],
            ['role_manager', 'المبيعات', ['hr' => ['view' => true, 'edit' => true]]],
            ['role_manager', 'الموارد البشرية', ['hr' => ['edit' => false]]],
            ['role_manager', 'الموارد البشرية', ['hr' => ['view' => false]]],
        ] as $account) {
            $actor = $this->login(...$account);
            $this->assertTrue($actor->allows('instructions', 'view'));
            foreach (['edit', 'create', 'delete'] as $action) $this->assertFalse($actor->allows('instructions', $action));
            $this->assertFalse($actor->document()['canManageHandbook']);
            $this->getJson(self::API)->assertOk()->assertJsonPath('data.canManage', false);
            $this->putJson(self::API, $this->revision() + ['canManage' => true])->assertForbidden();
        }
        $this->assertNull(Setting::find(self::KEY));

        $manager = $this->login('role_admin', 'الإدارة', ['hr' => ['view' => false, 'edit' => false]],
            'guide-manager', 'manager-person');
        $this->assertTrue($manager->document()['canManageHandbook']);
        $this->assertTrue($manager->allows('instructions', 'edit'));
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.canManage', true);
        $this->putJson(self::API, $this->revision())->assertOk()->assertJsonPath('data.canManage', true);
        $this->getJson('/api/settings/'.self::KEY)->assertNotFound();
        $this->getJson('/api/bootstrap')->assertOk()->assertDontSee('SamplePolicyText');
        $this->assertSame(['version' => 1], AuditEvent::where('resource', 'handbook')->sole()->after_data);
        $this->assertStringNotContainsString('SamplePolicyText', DB::table('transactions')->sole()->changes);
    }

    public function test_an_editor_account_requires_its_own_active_employee(): void
    {
        $actor = $this->login('app_programmer', 'الإدارة', [], 'guide-manager', 'replacement');
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.canManage', false);
        $this->putJson(self::API, $this->revision())->assertForbidden();
        $actor = $this->loginEditor();
        $actor->employee->update(['data' => ['active' => false]]);
        $this->putJson(self::API, $this->revision())->assertForbidden();
        $this->assertNull(Setting::find(self::KEY));
        $actor->active = false;
        $this->assertFalse($actor->allows('instructions', 'view'));
    }

    public function test_stale_writes_conflict_and_retries_cannot_overwrite_a_newer_or_empty_guide(): void
    {
        $this->loginEditor();
        $create = $this->revision();
        $this->putJson(self::API, $create)->assertOk()->assertJsonPath('data.version', 1);
        $this->putJson(self::API, $create)->assertOk()->assertJsonPath('data.version', 1);
        $this->putJson(self::API, ['version' => 1] + $create)->assertConflict();
        $this->putJson(self::API, $this->revision())->assertConflict();
        $empty = ['topics' => [], 'notes' => []];
        $this->putJson(self::API, ['handbook' => $empty] + $this->revision(1))->assertOk()->assertJsonPath('data.version', 2);
        $this->putJson(self::API, $this->revision(1))->assertConflict();
        $this->putJson(self::API, $create)->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.handbook', $empty);
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.handbook', $empty);
        $this->assertSame(2, AuditEvent::where('resource', 'handbook')->count());
    }

    public function test_authority_is_rechecked_after_acquiring_the_write_lock(): void
    {
        $actor = $this->loginEditor();
        $this->assertTrue($actor->document()['canManageHandbook']);
        User::whereKey($actor->id)->update(['employee_id' => null]);
        $this->putJson(self::API, $this->revision())->assertForbidden();
        $this->assertNull(Setting::find(self::KEY));
    }

    public function test_invalid_topics_blocks_and_references_never_replace_the_guide(): void
    {
        $valid = $this->revision();
        $topic = $valid['handbook']['topics'][0];
        $this->loginEditor();
        foreach ([
            ['version', null], ['version', -1], ['requestId', 'short'],
            ['handbook.topics', null], ['handbook.notes', 'bad'], ['handbook.notes.0.topicId', 'missing'],
            ['handbook.topics.0.id', 'search'], ['handbook.topics.0.id', 'bad id'],
            ['handbook.topics.0.title', '  '], ['handbook.topics.0.summary', []],
            ['handbook.topics.0.blocks', []], ['handbook.topics.0.blocks.0.title', ''],
            ['handbook.topics.0.blocks.0.body', str_repeat('x', 20001)],
            ['handbook.topics.0.blocks.0.html', '<b>unexpected</b>'],
            ['handbook.topics.1', ['code' => [], 'id' => 'hours2'] + $topic],
            ['handbook.topics.1', ['code' => 'HR-02'] + $topic],
            ['handbook.topics.1', ['code' => 'hr-01', 'id' => 'hours2'] + $topic],
        ] as [$path, $value]) {
            $invalid = $valid;
            data_set($invalid, $path, $value);
            $this->putJson(self::API, $invalid)->assertUnprocessable();
        }
        $this->assertNull(Setting::find(self::KEY));
    }
}
