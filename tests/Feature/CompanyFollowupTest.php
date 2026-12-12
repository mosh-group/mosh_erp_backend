<?php

namespace Tests\Feature;

use App\Models\{Employee, Setting, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CompanyFollowupTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/company-followup';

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

    private function account(string $label, bool $root = false): User
    {
        $employee = Employee::create([
            'id' => 'E-'.$label,
            'status' => 'active',
            'department' => 'الإدارة',
            'data' => ['name' => $label, 'department' => 'الإدارة', 'employmentStatus' => 'active', 'active' => true],
        ]);
        return User::create([
            'id' => 'U-'.$label,
            'name' => $label,
            'username' => strtolower($label),
            'password' => 'Test-company-followup-123!',
            'role_id' => $root ? 'app_programmer' : 'role_employee',
            'employee_id' => $employee->id,
            'department' => $employee->department,
            'active' => true,
            'is_root' => $root,
            'must_change' => false,
            'auth_version' => 1,
            'version' => 1,
            'data' => [],
        ]);
    }

    private function signInAs(User $user): void
    {
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'last_activity' => time()]);
    }

    public function test_periods_start_empty_and_are_isolated_by_the_verified_account(): void
    {
        $anas = $this->account('ANAS');
        $firas = $this->account('FIRAS');
        $root = $this->account('ROOT', true);
        config([
            'mosh.company_followup_accounts' => [$anas->id => $anas->employee_id, $root->id => $root->employee_id],
            'mosh.publishing_calendar_accounts' => [$firas->id => $firas->employee_id],
        ]);

        $month = self::API.'/2026/11';
        $this->signInAs($anas);
        $settingsBefore = Setting::count();
        $this->getJson($month)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.version', 0)->assertJsonPath('data.rows', []);
        $this->getJson(self::API.'/periods')->assertOk()->assertJsonPath('data.items', []);
        $this->assertSame($settingsBefore, Setting::count());
        $company = ['version' => 0, 'requestId' => 'anas-company', 'rows' => [['Private prospect', null, '٠٩١١٠٠٠٠٠٠']]];
        $this->putJson($month, $company)->assertOk()->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.rows.0', ['Private prospect', '', '٠٩١١٠٠٠٠٠٠']);
        $this->putJson(self::API.'/2026/0', ['version' => 0, 'requestId' => 'anas-annual', 'rows' => [['Internal task']]])
            ->assertOk()->assertJsonPath('data.month', 0);
        $this->getJson(self::API.'/periods')->assertOk()->assertJsonPath('data.items', [
            ['year' => 2026, 'month' => 11, 'version' => 1],
            ['year' => 2026, 'month' => 0, 'version' => 1],
        ]);
        $this->assertStringNotContainsString('Private prospect', (string) DB::table('audit_events')
            ->where('resource', 'company-followup')->where('action', 'save-period')->value('after_data'));

        $this->signInAs($firas);
        $this->getJson($month)->assertForbidden();
        $this->getJson(self::API.'/periods')->assertForbidden();
        $this->putJson($month, $company)->assertForbidden();
        $this->deleteJson($month, ['version' => 1, 'requestId' => 'firas-denied'])->assertForbidden();

        $this->signInAs($root);
        $this->getJson($month)->assertOk()->assertJsonPath('data.rows', []);
        $this->getJson(self::API.'/periods')->assertOk()->assertJsonPath('data.items', []);
        config(['mosh.company_followup_accounts' => [$root->id => $anas->employee_id]]);
        $this->getJson($month)->assertForbidden();
    }

    public function test_write_conflicts_delete_and_recreate_are_versioned_and_retry_safe(): void
    {
        $anas = $this->account('ANAS');
        config(['mosh.company_followup_accounts' => [$anas->id => $anas->employee_id]]);
        $this->signInAs($anas);
        $month = self::API.'/2027/1';

        $first = ['version' => 0, 'requestId' => 'first-save', 'rows' => [['First']]];
        $this->putJson($month, $first)->assertOk()->assertJsonPath('data.version', 1);
        $this->putJson($month, $first)->assertOk()->assertJsonPath('data.version', 1);
        $this->putJson($month, [...$first, 'requestId' => 'stale-save'])->assertConflict();

        $deletion = ['version' => 1, 'requestId' => 'delete-table'];
        $this->deleteJson($month, [...$deletion, 'version' => 2])->assertConflict();
        $this->deleteJson($month, $deletion)->assertOk()->assertJsonPath('data.deleted', true)
            ->assertJsonPath('data.version', 2)->assertJsonPath('data.rows', []);
        $this->deleteJson($month, $deletion)->assertOk()->assertJsonPath('data.version', 2);
        $this->getJson(self::API.'/periods')->assertOk()->assertJsonPath('data.items', []);
        $this->getJson($month)->assertOk()->assertJsonPath('data.deleted', true);

        $this->putJson($month, [...$first, 'version' => 2, 'requestId' => 'new-table', 'rows' => []])
            ->assertOk()->assertJsonPath('data.version', 3)->assertJsonMissingPath('data.deleted');
        $this->deleteJson($month, $deletion)->assertOk()->assertJsonPath('data.version', 3)->assertJsonMissingPath('data.deleted');
    }

    public function test_import_sized_rows_are_accepted_and_invalid_row_shapes_are_rejected(): void
    {
        $anas = $this->account('ANAS');
        config(['mosh.company_followup_accounts' => [$anas->id => $anas->employee_id]]);
        $this->signInAs($anas);
        $month = self::API.'/2027/2';

        $this->putJson($month, ['version' => 0, 'requestId' => 'too-many-columns', 'rows' => [array_fill(0, 19, 'x')]])
            ->assertUnprocessable();
        $this->putJson($month, ['version' => 0, 'requestId' => 'invalid-cell', 'rows' => [[false]]])
            ->assertUnprocessable();
        $this->getJson(self::API.'/2026/13')->assertUnprocessable();
        $this->putJson($month, ['version' => 0, 'requestId' => 'large-import', 'rows' => array_fill(0, 4034, ['Imported', '123'])])
            ->assertOk()->assertJsonCount(4034, 'data.rows');
    }
}
