<?php

namespace Tests\Feature;

use App\Models\{Employee, Setting, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class AccountAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function createAccount(
        string $id,
        string $department,
        string $role = 'role_employee',
        array $attributes = [],
    ): User {
        $employee = Employee::create([
            'id' => 'EMP-'.$id,
            'department' => $department,
            'version' => 1,
            'data' => ['name' => $id, 'department' => $department, 'active' => true],
        ]);

        return User::create(array_replace([
            'id' => 'USR-'.$id,
            'name' => $id,
            'username' => strtolower($id),
            'password' => 'Fixture-original-password12',
            'role_id' => $role,
            'employee_id' => $employee->id,
            'department' => $department,
            'active' => true,
            'must_change' => false,
            'is_root' => false,
            'auth_version' => 1,
            'version' => 1,
            'data' => [],
        ], $attributes));
    }

    private function signInAs(User $actor): void
    {
        $this->actingAs($actor->fresh())->withSession([
            'auth_version' => $actor->auth_version,
            'last_activity' => time(),
        ]);
    }

    public function test_general_task_defaults_follow_department_and_current_marketing_manager_not_old_checkboxes(): void
    {
        $lead = $this->createAccount('LEAD', 'التصميم', 'role_manager');
        $replacement = $this->createAccount('NEW-LEAD', 'التسويق');
        $assignments = Setting::findOrFail('department-managers');
        $assignments->update(['value' => ['التسويق' => $lead->employee_id]]);
        foreach ([
            [$this->createAccount('ROOT', 'IT', 'app_programmer', ['is_root' => true]), true],
            [$this->createAccount('ADMIN', 'IT', 'role_admin'), true],
            [$this->createAccount('SALES', 'المبيعات'), true],
            [$this->createAccount('OFFICE', 'الإدارة'), true],
            [$this->createAccount('DESIGN', 'التصميم', 'role_manager'), false],
            [$this->createAccount('MARKETING', 'التسويق', 'role_manager'), false],
            [$lead, true], [$replacement, false],
        ] as [$account, $expected]) {
            $account->update(['data' => ['globalOverrides' => ['createTasks' => !$expected]]]);
            $this->signInAs($account);
            $this->getJson('/api/auth/me')->assertOk()
                ->assertJsonPath('data.generalTaskDefault', $expected)
                ->assertJsonPath('data.canCreateGeneralTask', $expected)
                ->assertJsonPath('data.effectivePermissions.globals.createTasks', $expected);
        }
        $assignments->update(['value' => ['التسويق' => $replacement->employee_id]]);
        $this->assertFalse($lead->fresh()->canCreateGeneralTask());
        $this->assertTrue($replacement->fresh()->canCreateGeneralTask());
    }

    public function test_general_task_override_is_individual_and_retains_other_creation_permissions(): void
    {
        $root = $this->createAccount('ROOT', 'الإدارة', 'app_programmer', ['is_root' => true]);
        $designer = $this->createAccount('DESIGN', 'التصميم', 'role_employee', [
            'data' => ['globalOverrides' => ['createTasks' => false]],
        ]);
        $sales = $this->createAccount('SALES', 'المبيعات', 'role_employee', [
            'data' => ['globalOverrides' => ['createTasks' => true]],
        ]);
        $this->signInAs($root);
        foreach ([[$designer, true], [$sales, false]] as [$account, $grant]) {
            $path = '/api/users/'.$account->id.'/permissions';
            $this->putJson($path, ['_version' => 1, 'moduleOverrides' => [],
                'globalOverrides' => ['createTasks' => !$grant, 'createGeneralTasks' => $grant],
            ])->assertOk()->assertJsonPath('data.canCreateGeneralTask', $grant)
                ->assertJsonPath('data.generalTaskDefault', !$grant)
                ->assertJsonPath('data.customerPackagePermissions.create', !$grant);
            $this->putJson($path, ['_version' => 2, 'moduleOverrides' => [],
                'globalOverrides' => ['createTasks' => !$grant, 'personalTaskCreate' => true],
            ])->assertOk()->assertJsonPath('data.canCreateGeneralTask', $grant)
                ->assertJsonPath('data.globalOverrides.createTasks', !$grant);
            $this->putJson($path, ['_version' => 3, 'moduleOverrides' => [],
                'globalOverrides' => ['createTasks' => !$grant, 'createGeneralTasks' => null, 'personalTaskCreate' => true],
            ])->assertOk()->assertJsonPath('data.canCreateGeneralTask', !$grant)
                ->assertJsonMissingPath('data.globalOverrides.createGeneralTasks')
                ->assertJsonPath('data.personalTaskCreate', false);
            $this->putJson($path, ['_version' => 4, 'moduleOverrides' => [], 'globalOverrides' => []])
                ->assertOk()->assertJsonPath('data.globalOverrides', []);
        }
    }

    public function test_relinking_an_account_returns_the_new_employee_department_default_immediately(): void
    {
        $root = $this->createAccount('ROOT', 'الإدارة', 'app_programmer', ['is_root' => true]);
        $account = $this->createAccount('STAFF', 'التصميم');
        $this->assertFalse($account->canCreateGeneralTask());
        Employee::create(['id' => 'SALES', 'department' => 'المبيعات',
            'data' => ['name' => 'SALES', 'department' => 'المبيعات', 'active' => true]]);
        $this->signInAs($root);
        $this->patchJson('/api/users/'.$account->id, ['_version' => 1, 'employeeId' => 'SALES'])->assertOk()
            ->assertJsonPath('data.generalTaskDefault', true)->assertJsonPath('data.canCreateGeneralTask', true);
    }

    public function test_publisher_permissions_preserve_completed_tasks_and_calendar_but_disable_personal_creation(): void
    {
        $firas = $this->createAccount('FIRAS', 'النشر');
        $sharif = $this->createAccount('SHARIF', 'النشر');
        $other = $this->createAccount('SOCIAL', 'النشر');
        $root = $this->createAccount('ROOT', 'الإدارة', 'app_programmer', ['is_root' => true]);
        config([
            'mosh.publishing_calendar_accounts' => [$firas->id => $firas->employee_id],
            'mosh.personal_publishing_accounts' => [$firas->id => $firas->employee_id, $sharif->id => $sharif->employee_id],
        ]);

        foreach ([$firas, $sharif, $other] as $account) {
            $this->signInAs($account);
            $publisher = $account->id !== $other->id;
            $this->getJson('/api/auth/me')->assertOk()
                ->assertJsonPath('data.canAccessPublishingCalendar', $account->id === $firas->id)
                ->assertJsonPath('data.personalTaskCreate', false)
                ->assertJsonPath('data.personalTaskCompleted', $publisher)
                ->assertJsonPath('data.canPublishPersonalTask', false)
                ->assertJsonPath('data.effectivePermissions.globals.personalTaskCreate', false)
                ->assertJsonPath('data.effectivePermissions.globals.personalTaskCompleted', $publisher);
        }

        $this->signInAs($root);
        foreach ([[$firas, false, true], [$other, true, false]] as [$account, $create, $completed]) {
            $this->putJson('/api/users/'.$account->id.'/permissions', [
                '_version' => $account->version,
                'globalOverrides' => ['personalTaskCreate' => $create, 'personalTaskCompleted' => $completed],
                'moduleOverrides' => [],
            ])->assertOk()->assertJsonPath('data.personalTaskCreate', false)
                ->assertJsonMissingPath('data.globalOverrides.personalTaskCreate')
                ->assertJsonPath('data.personalTaskCompleted', $completed);
        }

        $this->signInAs($other);
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.personalTaskCreate', false)
            ->assertJsonPath('data.personalTaskCompleted', false)->assertJsonPath('data.canPublishPersonalTask', false);
    }

    public function test_account_manager_only_lists_accounts_in_own_department_including_bootstrap(): void
    {
        $manager = $this->createAccount('SCOPED', 'التصميم', 'role_manager', [
            'data' => ['globalOverrides' => ['manageUsers' => true]],
        ]);
        $local = $this->createAccount('LOCAL', 'التصميم');
        $outside = $this->createAccount('OUTSIDE', 'المبيعات', attributes: [
            'department' => 'التصميم', // The linked employee moved to Sales.
        ]);
        $newLocal = $this->createAccount('NEW_LOCAL', 'التصميم', attributes: [
            'department' => 'المبيعات',
        ]);
        $root = $this->createAccount('PRIMARY', 'التصميم', 'app_programmer', ['is_root' => true]);

        $this->signInAs($manager);
        $expected = [$local->id, $newLocal->id, $manager->id];
        $listed = $this->getJson('/api/users')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing($expected, array_column($listed, 'id'));
        $initial = $this->getJson('/api/bootstrap?section=dashboard&tasks=omit')->assertOk()->json('data.users');
        $this->assertEqualsCanonicalizing($expected, array_column($initial, 'id'));
        $this->getJson('/api/users/'.$local->id)->assertOk();
        $this->getJson('/api/users/'.$outside->id)->assertNotFound();
        $this->getJson('/api/users/'.$root->id)->assertNotFound();
    }

    public function test_scoped_manager_can_manage_an_eligible_local_account_without_changing_other_accounts(): void
    {
        $manager = $this->createAccount('SCOPED', 'التصميم', 'role_manager', [
            'data' => ['globalOverrides' => ['manageUsers' => true, 'managePermissions' => true]],
        ]);
        $local = $this->createAccount('LOCAL', 'التصميم');
        $outside = $this->createAccount('OUTSIDE', 'المبيعات');
        $senior = $this->createAccount('SENIOR', 'التصميم', 'role_admin', ['active' => false]);

        $this->signInAs($manager);
        $changePassword = [
            '_version' => 1,
            'password' => 'Fixture-replacement-password12',
            'password_confirmation' => 'Fixture-replacement-password12',
        ];
        $changePermissions = ['_version' => 1, 'globalOverrides' => [], 'moduleOverrides' => []];
        foreach ([$outside, $senior] as $unmanaged) {
            $before = $unmanaged->fresh()->getAttributes();
            $path = '/api/users/'.$unmanaged->id;
            $this->patchJson($path, ['_version' => 1, 'name' => 'Changed'])->assertForbidden();
            $this->postJson($path.'/password', $changePassword)->assertForbidden();
            $this->putJson($path.'/permissions', $changePermissions)->assertForbidden();
            $this->deleteJson($path, ['_version' => 1])->assertForbidden();
            $this->assertSame($before, $unmanaged->fresh()->getAttributes());
        }

        $path = '/api/users/'.$local->id;
        $this->putJson($path.'/permissions', ['_version' => 1, 'moduleOverrides' => [],
            'globalOverrides' => ['createGeneralTasks' => true],
        ])->assertForbidden();
        $this->patchJson($path, ['_version' => 1, 'name' => 'Updated'])->assertOk()->assertJsonPath('data._version', 2);
        $this->postJson($path.'/password', array_replace($changePassword, ['_version' => 2]))
            ->assertOk()->assertJsonPath('data.mustChange', true);
        $this->assertTrue(Hash::check($changePassword['password'], $local->fresh()->password));
        $this->assertSame(2, $local->fresh()->auth_version);
    }

    public function test_hr_directory_lists_company_accounts_without_widening_edit_access(): void
    {
        $hr = $this->createAccount('HR_DIRECTORY', 'الموارد البشرية', 'role_manager', [
            'data' => ['globalOverrides' => ['manageUsers' => true]],
        ]);
        config([
            'hr_leave.manager_user_id' => $hr->id,
            'hr_leave.manager_employee_id' => $hr->employee_id,
        ]);
        $otherHr = $this->createAccount('OTHER_HR', 'الموارد البشرية', 'role_manager', [
            'data' => ['globalOverrides' => ['manageUsers' => true]],
        ]);
        $local = $this->createAccount('HR_LOCAL', 'الموارد البشرية');
        $outside = $this->createAccount('DIRECTORY_SALES', 'المبيعات', attributes: [
            'active' => false,
            'data' => ['globalOverrides' => ['viewArchive' => true], 'moduleOverrides' => ['sales' => ['view' => true]]],
        ]);
        $root = $this->createAccount('DIRECTORY_PRIMARY', 'الإدارة', 'app_programmer', ['is_root' => true]);

        $this->signInAs($hr);
        $first = $this->getJson('/api/users?perPage=3')->assertOk()->assertJsonPath('meta.lastPage', 2);
        $second = $this->getJson('/api/users?perPage=3&page=2')->assertOk();
        $listed = array_column([...$first->json('data'), ...$second->json('data')], null, 'id');
        $this->assertEqualsCanonicalizing([$hr->id, $otherHr->id, $local->id, $outside->id, $root->id], array_keys($listed));
        $this->assertSame([
            'edit' => true, 'permissions' => false, 'toggle' => true, 'delete' => true,
        ], $listed[$local->id]['accountActions']);
        foreach ([$outside, $root] as $account) {
            $row = $listed[$account->id];
            $this->assertFalse($row['accountActions']['edit']);
            $this->assertFalse($row['accountActions']['permissions']);
            $this->assertFalse($row['accountActions']['toggle']);
            $this->assertFalse($row['accountActions']['delete']);
            foreach (['password', '_version', 'globalOverrides', 'moduleOverrides'] as $private) {
                $this->assertArrayNotHasKey($private, $row);
            }
            $this->getJson('/api/users/'.$account->id)->assertNotFound();
            $this->patchJson('/api/users/'.$account->id, ['_version' => 1, 'name' => 'Changed'])->assertForbidden();
        }
        $this->assertFalse($listed[$outside->id]['active']);
        $this->assertTrue($listed[$root->id]['isRoot']);
        $bootstrap = $this->getJson('/api/bootstrap?section=dashboard&tasks=omit')->assertOk()
            ->assertJsonPath('data.user.canViewCompanyAccountDirectory', true)->json('data.users');
        $departmentIds = [$hr->id, $otherHr->id, $local->id];
        $this->assertEqualsCanonicalizing($departmentIds, array_column($bootstrap, 'id'));

        $this->signInAs($otherHr);
        $scoped = $this->getJson('/api/users')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing($departmentIds, array_column($scoped, 'id'));
        $this->getJson('/api/bootstrap?section=dashboard&tasks=omit')->assertOk()
            ->assertJsonPath('data.user.canViewCompanyAccountDirectory', false);
    }

    public function test_company_wide_account_manager_keeps_cross_department_access_and_root_stays_protected(): void
    {
        $admin = $this->createAccount('COMPANY', 'الإدارة', 'role_admin');
        $sales = $this->createAccount('SALES', 'المبيعات');
        $root = $this->createAccount('PRIMARY', 'الإدارة', 'app_programmer', ['is_root' => true]);

        $this->signInAs($admin);
        $this->getJson('/api/users/'.$sales->id)->assertOk();
        $this->patchJson('/api/users/'.$sales->id, ['_version' => 1, 'name' => 'Updated'])->assertOk();
        $this->patchJson('/api/users/'.$root->id, ['_version' => 1, 'name' => 'Changed'])->assertForbidden();
        $this->deleteJson('/api/users/'.$root->id, ['_version' => 1])->assertForbidden();
    }
    public function test_hr_can_create_an_employee_account_in_another_department_with_existing_management_permission(): void
    {
        $hr = $this->createAccount('HR_CREATOR', 'الموارد البشرية', 'role_manager', [
            'data' => ['globalOverrides' => ['manageUsers' => true]],
        ]);
        $manager = $this->createAccount('DESIGN_CREATOR', 'التصميم', 'role_manager', [
            'data' => ['globalOverrides' => ['manageUsers' => true]],
        ]);
        $employee = Employee::create([
            'id' => 'EMP-NEW-SOCIAL', 'department' => 'النشر', 'version' => 1,
            'data' => ['name' => 'New Social Employee', 'department' => 'النشر', 'active' => true],
        ]);
        $body = [
            'username' => 'qa_new_social', 'name' => 'New Social Employee',
            'employeeId' => $employee->id, 'department' => 'التصميم',
            'roleId' => 'role_employee', 'active' => true, 'password' => 'Fixture-temporary-password12',
        ];

        $this->signInAs($manager);
        $this->postJson('/api/users', $body)->assertForbidden();
        $this->signInAs($hr);
        $this->postJson('/api/users', array_replace($body, ['roleId'=>'role_manager']))->assertForbidden();
        $this->postJson('/api/users', array_replace($body, ['taskScope'=>'department']))->assertForbidden();
        $created = $this->postJson('/api/users', $body)->assertCreated()
            ->assertJsonPath('data.department', 'النشر')
            ->assertJsonPath('data.employeeId', $employee->id)
            ->json('data.id');
        $this->patchJson('/api/users/'.$created, ['_version'=>1, 'name'=>'Changed'])->assertForbidden();
    }

    public function test_create_account_picker_reports_account_presence_within_the_creators_scope(): void
    {
        $hr = $this->createAccount('HR_PICKER', 'الموارد البشرية', 'role_manager', [
            'data' => ['globalOverrides' => ['manageUsers' => true]],
        ]);
        $design = $this->createAccount('DESIGN_PICKER', 'التصميم', 'role_manager', [
            'data' => ['globalOverrides' => ['manageUsers' => true]],
        ]);
        $frozen = $this->createAccount('FROZEN_PICKER', 'النشر', attributes: ['active'=>false]);
        $ordinary = $this->createAccount('EMPLOYEE_PICKER', 'النشر');
        foreach (['FREE_PICKER'=>null,'ARCHIVED_PICKER'=>'2026-11-29'] as $id=>$archive) {
            Employee::create([
                'id' => $id, 'department' => 'النشر', 'version' => 1,
                'data' => ['name' => $id, 'department' => 'النشر', 'archivedAt' => $archive],
            ]);
        }

        $path = '/api/users/employee-account-status';
        $this->signInAs($ordinary);
        $this->getJson($path)->assertForbidden();

        $this->signInAs($design);
        $local = $this->getJson($path)->assertOk()->json('data');
        $this->assertSame([$design->employee_id], array_column($local, 'id'));
        $this->assertTrue($local[0]['hasAccount']);

        $this->signInAs($hr);
        $company = array_column($this->getJson($path)->assertOk()->json('data'), null, 'id');
        $this->assertSame([
            'id'=>$frozen->employee_id, 'name'=>'FROZEN_PICKER', 'department'=>'النشر', 'hasAccount'=>true,
        ], $company[$frozen->employee_id]);
        $this->assertFalse($company['FREE_PICKER']['hasAccount']);
        $this->assertArrayNotHasKey('ARCHIVED_PICKER', $company);
    }

}

