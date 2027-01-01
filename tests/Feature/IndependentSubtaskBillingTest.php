<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Invoice, Setting, Task, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class IndependentSubtaskBillingTest extends TestCase
{
    use RefreshDatabase;

    private const BILLING = '/api/r34/sales-task-billing';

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
        Customer::create(['id'=>'client','data'=>['name'=>'Client']]);
        Employee::create(['id'=>'billing','department'=>'المحاسبة','data'=>[
            'department'=>'المحاسبة','name'=>'Billing','active'=>true,
        ]]);
        $user = User::create(['id'=>'u-billing','name'=>'Billing','username'=>'accounting','department'=>'المحاسبة',
            'role_id'=>'role_manager','employee_id'=>'billing','password'=>'Fixture-billing-2026!',
            'active'=>true,'must_change'=>false,'auth_version'=>1,'data'=>['moduleOverrides'=>['accounting'=>[
                'view'=>true,'list'=>true,'details'=>true,'create'=>true,'edit'=>true,'approve'=>true,
            ]]]]);
        $this->actingAs($user)->withSession(['auth_version'=>1,'last_activity'=>time()]);
    }

    /** Start at the server's accounting handoff. Keep each signed decision private. */
    private function task(string $id, ?string $parent = null, string $pricing = 'open', array $extra = []): Task
    {
        $signed = in_array($pricing, ['approved','free'], true);
        $data = $extra + ['id'=>$id, 'title'=>'Title '.$id, 'taskNo'=>'TASK/'.$id, 'customer'=>'Client', 'assigneeId'=>'', 'assignee'=>'',
            'customerId'=>'client','pricingStatus'=>$pricing,'department'=>$signed?'المحاسبة':'التصميم',
            'status'=>$signed?'awaiting_invoice':'in_progress','employeeState'=>$signed?'finished':'new'];
        if ($parent !== null) $data['parentTaskId'] = $parent;
        if ($signed) Setting::create(['id'=>'_task_pricing_'.hash('sha256',$id),'value'=>[
            'taskId'=>$id,'final'=>['amount'=>$pricing==='free'?'0.00':'25.50','currency'=>'USD'],
            'approvedBy'=>'executive','approver'=>'CEO',
        ]]);
        return Task::create(['id'=>$id,'parent_id'=>$parent,'customer_id'=>$data['customerId'],
            'status'=>$data['status'],'department'=>$data['department'],'version'=>1,'data'=>$data]);
    }

    private function draft(string $id, ?string $key = null)
    {
        return $this->postJson(self::BILLING.'/'.$id.'/draft', [
            'confirmSale'=>true,'approved'=>true,'reviewKey'=>$key ?? str_repeat('0',64),
        ]);
    }

    public function test_approved_child_alone_is_invoiced_and_archived_while_parent_and_sibling_remain_active(): void
    {
        $root = $this->task('event');
        $this->task('delivery','event','approved');
        $sibling = $this->task('ongoing','event');
        $item = $this->getJson(self::BILLING.'?approved=1')->assertOk()->assertJsonCount(1,'data.items')
            ->assertJsonPath('data.items.0.id','delivery')->assertJsonPath('data.items.0.parentTaskNo','TASK/event')
            ->assertJsonPath('data.items.0.parentTaskTitle','Title event')->json('data.items.0');
        $this->draft('delivery')->assertConflict();
        $this->draft('delivery', $item['reviewKey'])->assertCreated();
        $this->draft('delivery', $item['reviewKey'])->assertOk()->assertJsonPath('data.created', false);
        $invoice = Invoice::sole();
        $finance = $invoice->data['finance21'];
        $this->assertSame('delivery', $finance['pricedTaskId']);
        $this->assertSame(['delivery'], $finance['taskIds']);
        $this->assertSame(2550, $finance['total']);
        $this->assertSame('client', $invoice->customer_id);
        $this->patchJson('/api/invoices/'.$invoice->id, ['_version'=>1,'finance21'=>['taskIds'=>['event']]+$finance])->assertConflict();
        $this->patchJson('/api/invoices/'.$invoice->id, ['_version'=>1,'finance21'=>['status'=>'posted']+$finance])->assertOk();
        $this->patchJson('/api/tasks/delivery', ['_version'=>1,'status'=>'archived_invoiced',
            'finance21InvoiceId'=>'INV:'.$invoice->id])->assertOk();
        $this->assertSame($root->data, $root->fresh()->data);
        $this->assertSame($sibling->data, $sibling->fresh()->data);
    }

    public function test_free_child_can_be_archived_and_neither_it_nor_cancelled_work_blocks_parent(): void
    {
        $this->task('event', null, 'approved');
        $this->task('free','event','free');
        $this->task('cancelled','event','open',['status'=>'cancelled']);
        $this->getJson(self::BILLING.'?approved=1')->assertOk()->assertJsonFragment(['billingState'=>'free']);
        $this->draft('free')->assertConflict();
        $this->patchJson('/api/tasks/free', ['_version'=>1,'status'=>'archived_no_invoice','finance21Reason'=>'Free'])->assertOk();
        $this->assertSame(0, Invoice::count());
        $key = $this->getJson(self::BILLING.'?approved=1')->assertOk()->assertJsonCount(1,'data.items')
            ->assertJsonPath('data.items.0.id','event')->json('data.items.0.reviewKey');
        $this->draft('event',$key)->assertCreated();
        $this->assertSame(['event'], Invoice::sole()->data['finance21']['taskIds']);
    }

    public function test_signed_child_cannot_bypass_ordinary_scope_or_manual_invoice_protection(): void
    {
        Customer::create(['id'=>'other','data'=>['name'=>'Client']]);
        $this->task('root');
        $this->task('valid','root','approved');
        $this->task('step','valid','approved');
        $this->task('wrong-customer','root','approved',['customerId'=>'other']);
        $this->task('shared','root','approved',['sharedDistributionChild'=>true]);
        $this->task('package',null,'open',['customerPackageId'=>'pkg']);
        $this->task('package-child','package','approved');
        $this->task('order',null,'sales_order',['salesOrderId'=>'so']);
        $this->task('order-child','order','approved');
        $this->getJson(self::BILLING.'?approved=1')->assertOk()->assertJsonCount(1,'data.items')
            ->assertJsonPath('data.items.0.id','valid');
        foreach (['step','wrong-customer','shared','package-child','order-child'] as $id) {
            $this->draft($id)->assertConflict();
        }
        $this->postJson('/api/invoices', ['number'=>'manual','customer'=>'Client','finance21'=>[
            'status'=>'draft','currency'=>'USD','date'=>today()->toDateString(),'dueDate'=>today()->toDateString(),
            'lines'=>[['name'=>'Manual','qty'=>1,'price'=>'25.50']], 'taskIds'=>['valid'],
        ]])->assertConflict();
        $this->assertSame(0, Invoice::count());
    }

    public function test_historical_manual_link_with_different_party_blocks_duplicate_without_disclosing_details(): void
    {
        $this->task('event');
        $this->task('delivery','event','approved');
        $old = Invoice::create(['id'=>'manual','data'=>['customer'=>'Other party','number'=>'hidden-reference',
            'finance21'=>['taskIds'=>['delivery'],'status'=>'posted','total'=>2550,'currency'=>'USD']]]);
        $this->getJson(self::BILLING.'?approved=1')->assertOk()->assertJsonPath('data.items.0.billingState','needs_details')
            ->assertJsonPath('data.items.0.invoice',null)->assertDontSee('hidden-reference')->assertDontSee('Other party');
        $this->draft('delivery')->assertConflict();
        $this->assertSame(1, Invoice::count());
        $old->update(['data'=>['finance21'=>['status'=>'cancelled']+$old->data['finance21']]+$old->data]);
        $key = $this->getJson(self::BILLING.'?approved=1')->assertOk()->json('data.items.0.reviewKey');
        $this->draft('delivery',$key)->assertCreated();
    }

    public function test_posting_rechecks_the_parent_after_the_child_draft_was_prepared(): void
    {
        $root = $this->task('event');
        $this->task('delivery','event','approved');
        $key = $this->getJson(self::BILLING.'?approved=1')->assertOk()->json('data.items.0.reviewKey');
        $this->draft('delivery',$key)->assertCreated();
        $invoice = Invoice::sole();
        $root->update(['data'=>['salesOrderId'=>'order']+$root->data]);
        $this->patchJson('/api/invoices/'.$invoice->id, ['_version'=>1,
            'finance21'=>['status'=>'posted']+$invoice->data['finance21']])->assertConflict();
        $this->assertSame('draft',$invoice->fresh()->data['finance21']['status']);
    }
}
