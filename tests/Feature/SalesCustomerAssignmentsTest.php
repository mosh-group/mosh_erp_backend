<?php

namespace Tests\Feature;

use App\Models\{AuditEvent, CashAccount, Customer, Employee, Invoice, Payment, Setting, User};
use App\Support\{DepartmentManagers, SalesCustomerAssignments};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SalesCustomerAssignmentsTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/sales/customer-assignments';
    private User $manager;
    private User $first;
    private User $second;
    private Customer $customer;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertEmpty(config('database.connections.sqlite.url'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->manager = $this->account('manager', 'المبيعات', 'role_manager');
        Setting::findOrFail('department-managers')->update(['value' => ['المبيعات' => 'manager']]);
        $this->first = $this->account('EMP/01');
        $this->second = $this->account('EMP/02');
        $this->customer = Customer::create(['id' => 'C/1', 'data' => [
            'name' => 'Customer', 'salesperson' => 'Same name', 'phone' => 'private-phone',
        ], 'version' => 1]);
        $this->login($this->manager);
    }

    private function account(string $id, string $department = 'المبيعات', string $role = 'role_employee'): User
    {
        Employee::create(['id' => $id, 'department' => $department, 'data' => [
            'name' => 'Same name', 'department' => $department, 'active' => true,
        ]]);
        return User::create(['id' => 'account-'.$id, 'username' => $id, 'employee_id' => $id,
            'name' => $id, 'password' => 'Fixture-only12!', 'role_id' => $role, 'is_root' => $role === 'app_programmer',
            'department' => $department, 'active' => true, 'must_change' => false,
            'auth_version' => 1, 'version' => 1, 'data' => []]);
    }

    private function login(User $user): void
    {
        $this->actingAs($user)->withSession(['auth_version' => 1, 'last_activity' => now()->timestamp]);
    }

    private function save(array $employeeIds, int $version = 0, string $customerId = 'C/1')
    {
        return $this->postJson(self::API, compact('customerId', 'employeeIds', 'version'));
    }

    public function test_management_uses_actual_department_or_primary_appointment_and_never_coverage_or_grants(): void
    {
        $this->manager->employee->update(['data' => ['department' => 'المبيعات', 'leaveRecords' => [[
            'status' => 'approved', 'startDate' => '2000-01-01', 'endDate' => '2099-12-31',
        ]]]]);
        Setting::create(['id' => '_hr_department_manager_backups', 'value' => ['المبيعات' => 'EMP/01']]);
        $this->first->update(['department' => 'الإدارة', 'data' => [
            'moduleOverrides' => ['sales' => ['view' => true, 'create' => true, 'approve' => true]],
            'globalOverrides' => ['createCustomers' => true, 'editCustomers' => true],
        ]]);
        $this->assertSame('EMP/01', DepartmentManagers::coverage()['acting']['المبيعات']);
        $this->assertTrue(SalesCustomerAssignments::restricted($this->first));
        $this->assertNotSame('', SalesCustomerAssignments::revision($this->first->fresh()));
        foreach ([$this->first, $this->second, $this->account('other', 'التسويق', 'role_manager')] as $user) {
            $this->login($user);
            $this->getJson(self::API)->assertForbidden();
            $this->save(['EMP/02'])->assertForbidden();
        }
        $admin = $this->account('office', 'الإدارة');
        $admin->update(['department' => 'المبيعات']);
        foreach ([$this->manager, $admin, $this->account('admin', 'التسويق', 'role_admin'),
            $this->account('root', 'المحاسبة', 'app_programmer')] as $user) {
            $this->login($user);
            $this->getJson(self::API)->assertOk();
            $this->save([])->assertOk();
            $user->must_change = true;
            $this->assertFalse(SalesCustomerAssignments::canManage($user));
        }
    }

    public function test_multiple_assignments_are_versioned_private_and_revoked_per_employee(): void
    {
        $count = Setting::count();
        $revision = DB::table('app_locks')->where('id', 'business')->value('revision');
        $this->getJson(self::API)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['success' => true, 'data' => ['employees' => [
                ['id' => 'EMP/01', 'name' => 'Same name'], ['id' => 'EMP/02', 'name' => 'Same name'],
            ], 'assignments' => []]]);
        $this->assertSame([], SalesCustomerAssignments::ids($this->first));
        $empty = SalesCustomerAssignments::revision($this->first);
        $this->save([])->assertOk()->assertJsonPath('data.version', 0);
        $this->assertSame($count, Setting::count());
        $this->assertSame($revision, DB::table('app_locks')->where('id', 'business')->value('revision'));
        $this->save(['EMP/02', 'EMP/01'])->assertOk()->assertExactJson(['success' => true, 'data' => [
            'customerId' => 'C/1', 'employeeIds' => ['EMP/01', 'EMP/02'], 'version' => 1,
        ]]);
        $first = SalesCustomerAssignments::revision($this->first);
        $second = SalesCustomerAssignments::revision($this->second);
        $this->assertNotSame($empty, $first);
        $this->assertSame(['C/1'], SalesCustomerAssignments::ids($this->first));
        $this->save(['EMP/02', 'EMP/01'], 1)->assertOk()->assertJsonPath('data.version', 1);
        $this->save([], 0)->assertConflict();
        $this->save(['EMP/02'], 1)->assertOk()->assertJsonPath('data.version', 2);
        $this->assertNotSame($first, SalesCustomerAssignments::revision($this->first));
        $this->assertSame($second, SalesCustomerAssignments::revision($this->second));
        $this->assertSame([], SalesCustomerAssignments::ids($this->first));
        $this->assertSame(['C/1'], SalesCustomerAssignments::ids($this->second));
        $this->save([], 2)->assertOk()->assertJsonPath('data.version', 3);
        $this->getJson(self::API)->assertJsonPath('data.assignments.0.employeeIds', [])
            ->assertJsonPath('data.assignments.0.version', 3);
        $this->save(['EMP/02'], 0)->assertConflict();
        $this->assertSame([], SalesCustomerAssignments::ids($this->second));
        $this->assertNotSame($second, SalesCustomerAssignments::revision($this->second));
        $this->assertSame(1, $this->customer->fresh()->version);
        $events = AuditEvent::where('resource', 'customer-assignments')->orderBy('id')->get();
        $this->assertCount(3, $events);
        $this->assertSame($this->manager->id, $events[1]->actor_id);
        $this->assertNotNull($events[1]->created_at);
        $this->assertSame(['EMP/01', 'EMP/02'], $events[1]->before_data['employeeIds']);
        $this->assertSame(['EMP/02'], $events[1]->after_data['employeeIds']);
        $this->assertStringNotContainsString('private-phone', $events->toJson());
    }

    public function test_only_current_sales_employees_are_accepted_and_no_generic_setting_is_exposed(): void
    {
        $this->account('inactive')->update(['active' => false]);
        $this->account('pending')->update(['must_change' => true]);
        $this->account('other', 'التسويق')->update(['department' => 'المبيعات']);
        $this->account('admin', 'المبيعات', 'role_admin');
        $this->account('archived')->employee->update(['data' => ['department' => 'المبيعات', 'archivedAt' => '2025-01-01']]);
        Employee::create(['id' => 'unlinked', 'department' => 'المبيعات', 'data' => ['name' => 'No account']]);
        $this->getJson(self::API)->assertJsonCount(2, 'data.employees');
        foreach (['inactive', 'pending', 'other', 'admin', 'archived', 'unlinked', 'manager', 'EMP/01',
            'account-EMP/02', 'Same name', 'unknown', 123, null] as $id) {
            $this->save(['EMP/01', $id])->assertUnprocessable();
        }
        $this->save([], 0, 'missing')->assertNotFound();
        $valid = ['customerId' => 'C/1', 'employeeIds' => ['EMP/01'], 'version' => 0];
        foreach ([['employeeIds' => (object) []], ['employeeIds' => null], ['version' => '0'], ['unexpected' => 'x']] as $invalid) {
            $this->postJson(self::API, $invalid + $valid)->assertUnprocessable();
        }
        $this->postJson(self::API, $valid)->assertOk();
        foreach (['sales-assignment:'.hash('sha256', 'C/1'), 'sales-portfolio:'.hash('sha256', 'EMP/01')] as $key) {
            $this->getJson('/api/settings/'.$key)->assertNotFound();
            $this->postJson('/api/transactions', ['operations' => [[
                'resource' => 'settings/'.$key, 'action' => 'update', 'version' => 1, 'data' => [],
            ]]], ['Idempotency-Key' => 'overwrite-'.$key])->assertNotFound();
        }
        $this->assertSame(['C/1'], SalesCustomerAssignments::ids($this->first));
        $this->first->update(['active' => false]);
        $this->assertSame([], SalesCustomerAssignments::ids($this->first));
        $this->getJson(self::API)->assertJsonCount(1, 'data.employees')
            ->assertJsonPath('data.assignments.0.employeeIds', ['EMP/01']);
        $this->save(['EMP/01'], 1)->assertUnprocessable();
        $this->save([], 1)->assertOk()->assertJsonPath('data.version', 2);
        $this->first->update(['active' => true]);
        $this->assertSame([], SalesCustomerAssignments::ids($this->first));
    }

    public function test_archived_customers_only_allow_removals_and_hard_deletion_clears_the_index(): void
    {
        $this->save(['EMP/01', 'EMP/02'])->assertOk();
        $this->customer->update(['data' => ['name' => 'Customer', 'active' => false]]);
        $this->save(['EMP/01'], 1)->assertOk();
        $this->save(['EMP/02'], 2)->assertUnprocessable();
        $old = SalesCustomerAssignments::revision($this->first);
        $this->customer->delete();
        Customer::create(['id' => 'C/1', 'data' => ['name' => 'Reused id']]);
        $this->assertNotSame($old, SalesCustomerAssignments::revision($this->first));
        $this->assertSame([], SalesCustomerAssignments::ids($this->first));
        $this->getJson(self::API)->assertJsonPath('data.assignments', []);
    }

    public function test_customer_receipts_and_their_reversals_follow_assignments_even_with_accounting_access(): void
    {
        $this->save(['EMP/01'])->assertOk();
        Customer::create(['id'=>'C2','data'=>['name'=>'Other customer']]);
        $access = ['moduleOverrides'=>['accounting'=>['view'=>true,'list'=>true,'details'=>true,'create'=>true,'edit'=>true]]];
        $this->first->update(['data'=>$access]);
        $accountant = $this->account('accountant', 'المحاسبة');
        $accountant->update(['data'=>$access]);
        CashAccount::create(['id'=>'cash','data'=>['name'=>'Cash','type'=>'cash','currency'=>'USD','openingDate'=>'2026-01-01','opening'=>0]]);
        $receipt = ['kind'=>'receipt','accountId'=>'cash','amount'=>100,'currency'=>'USD','date'=>'2026-01-02'];
        foreach (['A'=>'C/1','B'=>'C2'] as $id=>$customer) {
            Invoice::create(['id'=>$id,'customer_id'=>$customer,'data'=>[
                'customer'=>$id==='A'?'Customer':'Other customer','number'=>'INV-'.$id,
                'finance21'=>['status'=>'posted','date'=>'2026-01-01','partyId'=>$customer,'total'=>1000,'currency'=>'USD'],
            ]]);
            Payment::create(['id'=>'receipt-'.$id,'data'=>$receipt+['reference'=>$id,'docId'=>'INV:'.$id,
                'partyId'=>$customer,'reversedAt'=>'2026-01-03']]);
            Payment::create(['id'=>'return-'.$id,'data'=>['kind'=>'reversal','reverses'=>'receipt-'.$id,
                'amount'=>100,'currency'=>'USD','date'=>'2026-01-03']]);
        }
        $this->login($this->first);
        $this->getJson('/api/payments/receipt-A')->assertOk();
        $this->getJson('/api/payments/receipt-B')->assertNotFound();
        $this->getJson('/api/payments/return-A')->assertOk();
        $this->getJson('/api/payments/return-B')->assertNotFound();
        $this->getJson('/api/payments')->assertOk()->assertJsonCount(2,'data');
        $other = $receipt+['reference'=>'other','docId'=>'INV:B'];
        $this->postJson('/api/payments', $other)->assertForbidden();
        $this->postJson('/api/payments', $other+['partyId'=>'C/1'])->assertForbidden();
        $this->postJson('/api/payments', ['kind'=>'reversal','reverses'=>'receipt-B','reference'=>'again']+$receipt)
            ->assertForbidden();
        $this->postJson('/api/payments', $receipt+['reference'=>'mine','docId'=>'INV:A'])->assertCreated();
        $this->login($accountant);
        $this->getJson('/api/payments/receipt-B')->assertOk();
        $this->getJson('/api/payments/return-B')->assertOk();
        $this->postJson('/api/payments', $other)->assertCreated();
    }

    public function test_two_ordinary_sales_staff_share_one_file_until_revoked_even_in_open_sessions(): void
    {
        Customer::create(['id' => 'C2', 'version' => 1,
            'data' => ['name' => 'Other customer', 'salesperson' => 'Same name']]);
        $this->postJson('/api/quotations', ['id' => 'HIDDEN', 'customer' => 'Other customer',
            'title' => 'Hidden offer'])->assertCreated();
        $this->save(['EMP/01', 'EMP/02'])->assertOk();
        $this->login($this->first);
        $initial = $this->getJson('/api/bootstrap?section=sales')->assertOk()
            ->assertJsonPath('data.user.canManageCustomerAssignments', false)
            ->assertJsonPath('data.user.canManageCustomerRecords', false)
            ->assertJsonCount(1, 'data.state.customers')->assertJsonCount(0, 'data.state.quotations')
            ->json('data.user.salesCustomerRevision');
        $this->assertNotEmpty($initial);
        $this->getJson('/api/auth/session?idle=1')->assertOk()->assertJsonPath('data.salesCustomerRevision', $initial);
        $headers = ['Idempotency-Key' => 'shared-offer-receipt'];
        $offer = ['id' => 'Q1', 'customer' => 'Customer', 'title' => 'Shared price'];
        $this->postJson('/api/quotations', $offer, $headers)->assertCreated()->assertJsonPath('data.id', 'Q1');
        $this->postJson('/api/service-contracts', ['id' => 'SC1', 'customer' => 'Customer',
            'customerId' => 'C/1', 'contractTitle' => 'Shared terms'])->assertCreated();
        $this->getJson('/api/quotations/HIDDEN')->assertNotFound();
        $this->patchJson('/api/quotations/HIDDEN', ['_version' => 1, 'customer' => 'Customer',
            'customerId' => 'C/1'])->assertForbidden();
        $this->postJson('/api/quotations', ['customerId' => 'C2', 'customer' => 'Other customer'])->assertForbidden();
        $this->postJson('/api/quotations', ['customerId' => 'C/1', 'customer' => 'Other customer'])->assertUnprocessable();
        $this->login($this->second);
        $this->getJson('/api/quotations/Q1')->assertOk()->assertJsonPath('data.title', 'Shared price');
        $this->patchJson('/api/quotations/Q1', ['_version' => 1, 'title' => 'Second shift'])->assertOk();
        $this->getJson('/api/service-contracts/SC1')->assertOk()->assertJsonPath('data.contractTitle', 'Shared terms');
        $this->getJson('/api/customer-contacts')->assertOk()->assertJsonCount(1, 'data.customers');
        $this->login($this->manager);
        $this->save(['EMP/02'], 1)->assertOk();
        $this->login($this->first);
        $revoked = $this->getJson('/api/auth/session?idle=1')->assertOk()->json('data.salesCustomerRevision');
        $this->assertNotEmpty($revoked);
        $this->assertNotSame($initial, $revoked);
        $this->getJson('/api/bootstrap?section=sales')->assertOk()->assertJsonCount(0, 'data.state.customers')
            ->assertJsonCount(0, 'data.state.quotations')->assertJsonCount(0, 'data.state.serviceContracts');
        $this->getJson('/api/customer-contacts?customerId=C%2F1')->assertNotFound();
        $this->postJson('/api/customer-contacts', ['customerId' => 'C/1', '_version' => 1,
            'salesOpinion' => 'stale'])->assertForbidden();
        $this->getJson('/api/quotations/Q1')->assertNotFound();
        $this->getJson('/api/service-contracts/SC1')->assertNotFound();
        $this->patchJson('/api/quotations/Q1', ['_version' => 2, 'title' => 'Stale'])->assertForbidden();
        $this->assertStringNotContainsString('Shared price',
            $this->postJson('/api/quotations', $offer, $headers)->getContent());
        $this->login($this->second);
        $this->getJson('/api/quotations/Q1')->assertOk()->assertJsonPath('data.title', 'Second shift');
        $this->assertSame(2, AuditEvent::where('resource', 'quotations')->where('record_id', 'Q1')->count());
    }

    public function test_renaming_a_customer_and_reusing_the_name_does_not_move_old_documents(): void
    {
        $this->postJson('/api/quotations', ['id' => 'OLD', 'customer' => 'Customer',
            'title' => 'Legacy offer'])->assertCreated();
        $this->postJson('/api/service-contracts', ['id' => 'LEGACY', 'customer' => 'Customer',
            'contractTitle' => 'Legacy terms'])->assertCreated();
        $this->customer->update(['data' => ['name' => 'New name']]);
        Customer::create(['id' => 'C2', 'version' => 1, 'data' => ['name' => 'Customer']]);
        $this->save(['EMP/01'])->assertOk();
        $this->save(['EMP/02'], 0, 'C2')->assertOk();
        $this->login($this->second);
        $this->getJson('/api/quotations/OLD')->assertNotFound();
        $this->getJson('/api/service-contracts/LEGACY')->assertNotFound();
        $this->login($this->first);
        $this->getJson('/api/quotations/OLD')->assertOk()->assertJsonPath('data.customerId', 'C/1');
        $this->getJson('/api/service-contracts/LEGACY')->assertOk()->assertJsonPath('data.customerId', 'C/1');
    }

    public function test_old_customer_grants_cannot_create_edit_or_delete_and_explicit_document_denials_hold(): void
    {
        $this->save(['EMP/01'])->assertOk();
        $this->first->update(['data' => ['globalOverrides' => ['createCustomers' => true, 'editCustomers' => true],
            'moduleOverrides' => ['sales' => ['create' => false, 'list' => true, 'edit' => true, 'delete' => true]]]]);
        $this->login($this->first->fresh());
        $this->postJson('/api/quotations', ['customer' => 'Customer'])->assertForbidden();
        $this->postJson('/api/customers', ['name' => 'Forbidden'])->assertForbidden();
        $this->patchJson('/api/customers/C%2F1', ['phone' => 'forbidden', '_version' => 1])->assertForbidden();
        $this->deleteJson('/api/customers/C%2F1', ['_version' => 1])->assertForbidden();
        $this->assertSame('private-phone', $this->customer->fresh()->data['phone']);
        $this->login($this->account('office-2', 'الإدارة'));
        $this->postJson('/api/customers', ['name' => 'Allowed'])->assertCreated();
        $this->patchJson('/api/customers/C%2F1', ['phone' => 'allowed', '_version' => 1])->assertOk();
    }

    public function test_audit_failure_rolls_back_customer_and_both_employee_scopes(): void
    {
        $this->save(['EMP/01'])->assertOk();
        $before = SalesCustomerAssignments::revision($this->first);
        AuditEvent::creating(function (AuditEvent $event) {
            if ($event->resource === 'customer-assignments') throw new \RuntimeException('Simulated audit failure');
        });
        $this->expectExceptionMessage('Simulated audit failure');
        try {
            SalesCustomerAssignments::save($this->manager, ['customerId' => 'C/1', 'employeeIds' => ['EMP/02'], 'version' => 1]);
        } finally {
            $this->assertSame($before, SalesCustomerAssignments::revision($this->first));
            $this->assertSame(['C/1'], SalesCustomerAssignments::ids($this->first));
            $this->assertSame([], SalesCustomerAssignments::ids($this->second));
            $this->getJson(self::API)->assertJsonPath('data.assignments.0.version', 1)
                ->assertJsonPath('data.assignments.0.employeeIds', ['EMP/01']);
        }
    }
}
