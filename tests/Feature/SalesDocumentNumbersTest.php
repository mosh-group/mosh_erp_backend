<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Quotation, ServiceContract, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\AssignsSalesCustomers;
use Tests\TestCase;

final class SalesDocumentNumbersTest extends TestCase
{
    use AssignsSalesCustomers, RefreshDatabase;

    private const API = '/api/sales/document-number';
    private const CLIENT = ['customer' => 'Client', 'customerId' => 'visible'];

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
        Customer::create(['id' => 'visible', 'data' => ['name' => 'Client']]);
    }

    private function account(string $id, bool $root = false): User
    {
        $department = $root ? 'الإدارة' : 'المبيعات';
        Employee::create(['id' => $id, 'department' => $department,
            'data' => ['name' => $id, 'department' => $department, 'active' => true]]);
        return User::create(['id' => 'account-'.$id, 'username' => $id, 'employee_id' => $id, 'name' => $id,
            'password' => 'Fixture-only12!', 'role_id' => $root ? 'app_programmer' : 'role_employee',
            'is_root' => $root, 'department' => $department, 'active' => true, 'must_change' => false,
            'auth_version' => 1, 'version' => 1, 'data' => []]);
    }

    private function login(User $user): void
    {
        $this->actingAs($user)->withSession(['auth_version' => 1, 'last_activity' => now()->timestamp]);
    }

    private function reserve(string $kind, string $expected): void
    {
        $this->postJson(self::API, compact('kind'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['success' => true, 'data' => ['number' => $expected]]);
    }

    public function test_both_sequences_start_beyond_hidden_legacy_documents_without_disclosing_or_rewriting_them(): void
    {
        $seller = $this->account('sales');
        $this->assignSalesCustomer($seller, 'visible');
        $this->login($seller);
        $private = ['customerId' => 'hidden', 'customer' => 'Other customer'];
        Quotation::create(['id' => 'Q', 'data' => ['number' => 'S00047'] + $private, 'version' => 2]);
        ServiceContract::create(['id' => 'old', 'data' => ['contractNumber' => 'MSC/00072'] + $private]);
        ServiceContract::create(['id' => 'MSC/00080', 'data' => $private]);
        $this->getJson('/api/quotations')->assertOk()->assertJsonCount(0, 'data');
        $revision = DB::table('app_locks')->where('id', 'business')->value('revision');
        $this->reserve('quotation', 'S00048');
        $this->reserve('contract', 'MSC/00081');
        $this->reserve('quotation', 'S00049');
        $this->assertSame($revision, DB::table('app_locks')->where('id', 'business')->value('revision'));
        $this->assertSame(2, Quotation::findOrFail('Q')->version);
        $this->assertSame($private, ServiceContract::findOrFail('MSC/00080')->data);
    }

    public function test_a_reservation_belongs_to_one_actor_and_is_only_consumed_after_commit(): void
    {
        $one = $this->account('first', true);
        $two = $this->account('second', true);
        $this->login($one);
        $this->reserve('quotation', 'S00001');
        $this->reserve('contract', 'MSC/00001');
        $quote = ['id' => 'q1', 'number' => 'S00001'] + self::CLIENT;
        $contract = ['id' => 'MSC/00001', 'contractNumber' => 'MSC/00001', 'contractTitle' => 'Title'] + self::CLIENT;
        $this->postJson('/api/transactions', ['operations' => [
            ['resource' => 'quotations', 'action' => 'create', 'data' => $quote],
            ['resource' => 'quotations', 'action' => 'create', 'data' => ['id' => 'q2'] + $quote],
        ]], ['Idempotency-Key' => 'rollback-held-number'])->assertConflict();
        $this->assertSame(0, Quotation::count());
        $this->login($two);
        $this->reserve('quotation', 'S00002');
        $this->postJson('/api/quotations', $quote)->assertConflict();
        $this->postJson('/api/service-contracts', $contract)->assertConflict();
        $this->postJson('/api/service-contracts', ['contractNumber' => 'Legacy'] + $contract)->assertConflict();
        $this->login($one);
        $this->postJson('/api/quotations', $quote)->assertCreated();
        $this->postJson('/api/service-contracts', $contract)->assertCreated();
        $this->postJson('/api/quotations', ['id' => 'copy'] + $quote)->assertConflict();
        $this->postJson('/api/service-contracts', ['id' => 'other'] + $contract)->assertConflict();
        $this->assertSame(1, DB::table('sequences')->where('id', 'like', 'sales-hold:%')->count());
    }

    public function test_legacy_creates_advance_counters_and_expired_holds_are_pruned_without_recycling(): void
    {
        $root = $this->account('root', true);
        $this->login($root);
        $this->reserve('quotation', 'S00001');
        $this->postJson('/api/quotations', ['id' => 'legacy', 'number' => 'ORDER-1'] + self::CLIENT)->assertCreated();
        $this->postJson('/api/quotations', ['id' => 'without-number'] + self::CLIENT)->assertCreated();
        $this->postJson('/api/quotations', ['id' => 'late', 'number' => 'S99999'] + self::CLIENT)->assertCreated();
        $this->postJson('/api/service-contracts', ['id' => 'MSC/00091', 'contractTitle' => 'Title'] + self::CLIENT)
            ->assertCreated();
        $this->reserve('quotation', 'S100000');
        $this->travel(25)->hours();
        $this->login($root);
        $this->reserve('contract', 'MSC/00092');
        $this->assertSame(1, DB::table('sequences')->where('id', 'like', 'sales-hold:%')->count());
        $this->reserve('quotation', 'S100001');
    }

    public function test_reserving_requires_sales_creation_rights_or_an_eligible_assignment(): void
    {
        $request = ['kind' => 'quotation'];
        $this->postJson(self::API, $request)->assertUnauthorized();
        $seller = $this->account('employee');
        $this->login($seller);
        $this->postJson(self::API, $request)->assertForbidden();
        $this->assignSalesCustomer($seller, 'visible');
        $this->postJson(self::API, ['kind' => 'invoice'])->assertUnprocessable();
        $this->postJson(self::API, $request + ['customerId' => 'hidden'])->assertUnprocessable();
        $this->reserve('quotation', 'S00001');
        foreach (['view', 'create'] as $action) {
            $seller->update(['data' => ['moduleOverrides' => ['sales' => [$action => false]]]]);
            $this->postJson(self::API, $request)->assertForbidden();
        }
        $this->login($this->account('admin', true));
        $this->reserve('quotation', 'S00002');
    }
}
