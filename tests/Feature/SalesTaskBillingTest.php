<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Invoice, Quotation, Task, User};
use App\Support\Audit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AssignsSalesCustomers;
use Tests\TestCase;

final class SalesTaskBillingTest extends TestCase
{
    use AssignsSalesCustomers, RefreshDatabase;

    private const API = '/api/r34/sales-task-billing';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Customer::create(['id' => 'SALE-CUSTOMER', 'version' => 1, 'data' => ['name' => 'Sale customer']]);
    }

    private function signInAsSales(string $id, string $employeeId): User
    {
        Employee::create(['id' => $employeeId, 'department' => 'المبيعات', 'version' => 1,
            'data' => ['name' => $id, 'department' => 'المبيعات', 'active' => true]]);
        $user = User::create(['id' => $id, 'name' => $id, 'username' => strtolower($id),
            'password' => 'Fixture-password-only12!', 'role_id' => 'role_manager', 'employee_id' => $employeeId,
            'department' => 'المبيعات', 'active' => true, 'is_root' => false, 'must_change' => false,
            'auth_version' => 1, 'version' => 1, 'data' => []]);
        $this->assignSalesCustomer($user, 'SALE-CUSTOMER');
        $this->actingAs($user)->withSession(['auth_version' => 1, 'last_activity' => time()]);
        return $user;
    }

    private function task(string $id, array $extras = []): Task
    {
        $data = $extras + ['id' => $id, 'taskNo' => 'TASK/'.$id, 'title' => 'Task '.$id, 'creatorId' => 'DELEGATED-SALES',
            'customer' => 'Sale customer', 'department' => 'المهمات',
            'status' => 'in_progress', 'employeeState' => 'finished', 'followUpFromDepartment' => 'التصميم',
            'taskServices' => [['name' => 'Printing', 'quantity' => 3, 'unitPrice' => '12.25', 'currency' => 'USD']]];
        return Task::create(['id' => $id, 'department' => $data['department'], 'status' => $data['status'],
            'parent_id' => $data['parentTaskId'] ?? null, 'customer_id' => 'SALE-CUSTOMER', 'version' => 1, 'data' => $data]);
    }

    public function test_own_legacy_task_can_create_one_draft_with_no_task_change_or_accounting_grant(): void
    {
        $actor = $this->signInAsSales('DELEGATED-SALES', 'EMP/00496');
        $task = $this->task('OLD-A', ['creatorId' => null]);
        Audit::record($actor, 'sales', 'tasks', $task->id, 'create');
        $this->task('OTHER', ['creatorId' => 'OTHER-SALES', 'createdBy' => $actor->name]);
        $this->task('WORKING', ['employeeState' => 'working', 'department' => 'التصميم']);
        $this->task('MIXED', ['taskServices' => [
            ['name' => 'Printing', 'quantity' => 3, 'unitPrice' => '12.25', 'currency' => 'USD'],
            ['name' => 'Design', 'quantity' => 1, 'unitPrice' => '10.00', 'currency' => 'EUR'],
        ]]);
        $before = $task->document();

        $list = $this->getJson(self::API)->assertOk()->assertJsonCount(2, 'data.items')
            ->assertJsonFragment(['id' => 'OLD-A', 'billingState' => 'ready', 'total' => 36.75])
            ->assertJsonFragment(['id' => 'MIXED', 'billingState' => 'needs_details']);
        $this->postJson(self::API.'/OLD-A/draft', [])->assertUnprocessable();
        $this->postJson(self::API.'/OTHER/draft', ['confirmSale' => true])->assertNotFound();
        $this->postJson(self::API.'/WORKING/draft', ['confirmSale' => true])->assertConflict();
        $this->postJson(self::API.'/MIXED/draft', ['confirmSale' => true])->assertUnprocessable();
        $this->assertFalse($actor->allows('accounting', 'create'));

        $this->postJson(self::API.'/OLD-A/draft', ['confirmSale' => true])->assertConflict();
        $this->postJson(self::API.'/OLD-A/draft', ['confirmSale' => true, 'reviewKey' => str_repeat('0', 64)])->assertConflict();
        $reviewKey = collect($list->json('data.items'))->firstWhere('id', 'OLD-A')['reviewKey'];
        $first = $this->postJson(self::API.'/OLD-A/draft', ['confirmSale' => true, 'reviewKey' => $reviewKey])->assertCreated()
            ->assertJsonPath('data.invoice.status', 'draft')->assertJsonPath('data.created', true);
        $id = $first->json('data.invoice.id');
        $this->postJson(self::API.'/OLD-A/draft', ['confirmSale' => true])->assertOk()
            ->assertJsonPath('data.invoice.id', $id)->assertJsonPath('data.created', false);
        $this->assertSame($before, $task->fresh()->document());
        $this->assertSame(1, Invoice::count());
        $data = Invoice::findOrFail($id)->data;
        $this->assertSame(['OLD-A'], $data['finance21']['taskIds']);
        $this->assertSame(3675, $data['finance21']['total']);

        $actor->update(['data' => ['moduleOverrides' => ['tasks' => ['details' => false]]]]);
        $this->actingAs($actor->fresh())->withSession(['auth_version' => 1, 'last_activity' => time()]);
        $this->getJson(self::API)->assertOk()->assertJsonCount(0, 'data.items');
        $this->postJson(self::API.'/OLD-A/draft', ['confirmSale' => true])->assertForbidden();

        $this->signInAsSales('OUTSIDE-SALES', 'OUTSIDE-SALES-EMP');
        $this->getJson(self::API)->assertForbidden();
        $this->postJson(self::API.'/OLD-A/draft', ['confirmSale' => true])->assertForbidden();
    }

    public function test_shared_work_waits_for_all_approvals_and_linked_order_uses_saved_price_once(): void
    {
        $this->signInAsSales('DELEGATED-SALES', 'EMP/00496');
        Quotation::create(['id' => 'SALE-ORDER', 'customer_id' => 'SALE-CUSTOMER', 'status' => 'order', 'version' => 1,
            'data' => ['number' => 'SO-45', 'customer' => 'Sale customer', 'status' => 'order', 'currency' => 'USD',
                'lines' => [['type' => 'product', 'product' => 'Approved design', 'qty' => 2, 'price' => '20.00',
                    'discount' => 10, 'tax' => 5]]]]);
        $this->task('SHARED', ['sharedDistributionRoot' => true, 'employeeState' => 'new', 'salesOrderId' => 'SALE-ORDER']);
        $this->task('UNIT', ['parentTaskId' => 'SHARED', 'sharedTeamContainer' => true, 'status' => 'shared_container']);
        $this->task('MEMBER-1', ['parentTaskId' => 'UNIT', 'status' => 'completed']);
        $member = $this->task('MEMBER-2', ['parentTaskId' => 'UNIT', 'status' => 'in_progress', 'employeeState' => 'submitted']);
        $this->getJson(self::API)->assertOk()->assertJsonCount(0, 'data.items');
        $this->postJson(self::API.'/SHARED/draft', ['confirmSale' => true])->assertConflict();

        $member->update(['status' => 'completed', 'data' => array_replace($member->data, ['status' => 'completed', 'employeeState' => 'finished'])]);
        $list = $this->getJson(self::API)->assertOk()->assertJsonPath('data.items.0.id', 'SHARED')
            ->assertJsonPath('data.items.0.sourceNo', 'SO-45')->assertJsonPath('data.items.0.total', 37.8);
        $quote = Quotation::findOrFail('SALE-ORDER');
        $updated = $quote->data;
        $updated['lines'][0]['price'] = '40.00';
        $quote->update(['data' => $updated]);
        $this->postJson(self::API.'/SHARED/draft',
            ['confirmSale' => true, 'reviewKey' => $list->json('data.items.0.reviewKey')])->assertConflict();
        $quote->update(['data' => array_replace($updated, ['lines' => $this->approvedLines()])]);
        $response = $this->postJson(self::API.'/SHARED/draft',
            ['confirmSale' => true, 'reviewKey' => $list->json('data.items.0.reviewKey')])->assertCreated();
        $id = $response->json('data.invoice.id');
        $this->task('FOLLOW-UP', ['salesOrderId' => 'SALE-ORDER']);
        $this->postJson(self::API.'/FOLLOW-UP/draft', ['confirmSale' => true])->assertOk()
            ->assertJsonPath('data.invoice.id', $id)->assertJsonPath('data.created', false);
        $this->assertSame(1, Invoice::count());
        $data = Invoice::findOrFail($id)->data;
        $this->assertSame('SO-45', $data['source']);
        $this->assertSame(['SHARED'], $data['finance21']['taskIds']);
        $this->assertSame('SALE-ORDER', $data['finance21']['sourceId']);
        $this->assertSame(3780, $data['finance21']['total']);
    }

    private function approvedLines(): array
    {
        return [['type' => 'product', 'product' => 'Approved design', 'qty' => 2, 'price' => '20.00',
            'discount' => 10, 'tax' => 5]];
    }

    public function test_task_and_order_cannot_share_a_name_with_different_customer_records(): void
    {
        $seller = $this->signInAsSales('DELEGATED-SALES', 'EMP/00496');
        Customer::create(['id' => 'A-OTHER-CUSTOMER', 'version' => 1, 'data' => ['name' => 'Sale customer']]);
        $this->assignSalesCustomer($seller, 'A-OTHER-CUSTOMER');
        Quotation::create(['id' => 'OTHER-CUSTOMER-ORDER', 'customer_id' => 'A-OTHER-CUSTOMER',
            'status' => 'order', 'version' => 1, 'data' => ['number' => 'SO-46', 'customer' => 'Sale customer',
                'status' => 'order', 'currency' => 'USD', 'lines' => $this->approvedLines()]]);
        $this->task('MISMATCH', ['salesOrderId' => 'OTHER-CUSTOMER-ORDER']);
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.items.0.billingState', 'needs_details');
        $this->postJson(self::API.'/MISMATCH/draft', ['confirmSale' => true])->assertUnprocessable();

        $same = $this->task('SAME');
        $list = $this->getJson(self::API)->assertOk();
        $key = collect($list->json('data.items'))->firstWhere('id', 'SAME')['reviewKey'];
        $response = $this->postJson(self::API.'/SAME/draft', ['confirmSale' => true, 'reviewKey' => $key])->assertCreated();
        $invoice = Invoice::findOrFail($response->json('data.invoice.id'));
        $this->assertSame($same->customer_id, $invoice->customer_id);
        $root = User::create(['id' => 'ACCOUNTING-ADMIN', 'name' => 'Accounting admin', 'username' => 'accountingadmin',
            'password' => 'Fixture-password-only12!', 'role_id' => 'app_programmer',
            'department' => 'المحاسبة', 'active' => true, 'is_root' => true, 'must_change' => false,
            'auth_version' => 1, 'version' => 1, 'data' => []]);
        $this->actingAs($root)->withSession(['auth_version' => $root->auth_version, 'last_activity' => time()]);
        $finance = $invoice->data['finance21'];
        unset($finance['partyId']);
        $this->patchJson('/api/invoices/'.rawurlencode($invoice->id),
            ['_version' => $invoice->version, 'finance21' => $finance])->assertOk();
        $this->assertSame($same->customer_id, $invoice->fresh()->customer_id);
        $this->assertSame($same->customer_id, $invoice->fresh()->data['finance21']['partyId']);
    }
}
