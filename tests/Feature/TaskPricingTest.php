<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Invoice, Setting, Task, User};
use App\Services\R34\Hierarchy;
use App\Support\TaskPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class TaskPricingTest extends TestCase
{
    use RefreshDatabase;

    private const ID = 'TASK/PRICE-1';
    private const BILLING = '/api/r34/sales-task-billing';
    private const QUEUE = '/api/r34/task-pricing';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Customer::create(['id' => 'client', 'data' => ['name' => 'Client']]);
        foreach (['ceo'=>'الإدارة','other'=>'الإدارة','sales'=>'المبيعات','billing'=>'المحاسبة',
            'artist'=>'التصميم','lead'=>'التصميم','root'=>'الإدارة'] as $id => $department) {
            Employee::create(['id'=>$id, 'department'=>$department, 'version'=>1,
                'data'=>compact('department')+['name'=>$id,'active'=>true]]);
            $module = User::departmentApp($department);
            User::create(['id'=>'u-'.$id,'name'=>$id,'username'=>'test_'.$id,'department'=>$department,
                'role_id'=>$id === 'root' ? 'app_programmer' : 'role_manager','employee_id'=>$id,
                'password'=>'Fixture-Price-2026!', 'active'=>true,'must_change'=>false,'is_root'=>$id==='root',
                'version'=>1,'auth_version'=>1,'data'=>['moduleOverrides'=>[$module=>[
                    'view'=>true,'list'=>true,'details'=>true,'create'=>true,'edit'=>true,'approve'=>true,'status'=>true,
                ]]]]);
        }
        Setting::updateOrCreate(['id'=>Hierarchy::KEY], ['value'=>['executiveId'=>'ceo','enabled'=>true], 'version'=>1]);
        Setting::updateOrCreate(['id'=>'department-managers'], ['value'=>['التصميم'=>'lead'], 'version'=>1]);
    }

    private function asUser(string $id): static
    {
        return $this->actingAs(User::findOrFail('u-'.$id))->withSession(['auth_version'=>1,'last_activity'=>time()]);
    }

    private function createTask(?string $price): void
    {
        $data = ['id'=>self::ID,'title'=>'Brochure','customer'=>'Client','customerId'=>'client',
            'department'=>'التصميم','status'=>'in_progress','employeeState'=>'new','assigneeId'=>'artist'];
        if ($price !== null) $data['pricing'] = ['amount'=>$price,'currency'=>'USD'];
        $this->asUser('root')->postJson('/api/tasks', $data)->assertCreated()->assertJsonMissingPath('data.pricing')
            ->assertJsonPath('data.pricingStatus','open');
    }

    private function patchTask(array $patch): TestResponse
    {
        return $this->patchJson('/api/tasks/'.rawurlencode(self::ID), $patch+['_version'=>Task::findOrFail(self::ID)->version]);
    }

    private function finish(?string $price): void
    {
        $this->createTask($price);
        $this->asUser('artist')->patchTask(['employeeState'=>'working'])->assertOk();
        $this->patchTask(['employeeState'=>'submitted'])->assertOk();
        $this->asUser('lead')->patchTask(['employeeState'=>'finished', 'department'=>'المحاسبة',
            'status'=>'awaiting_invoice','closedFromDepartment'=>'التصميم'])->assertOk()
            ->assertJsonPath('data.pricingStatus','pending');
        $this->assertSame('pending', Task::findOrFail(self::ID)->data['pricingStatus']);
        $this->assertSame('المهمات', Task::findOrFail(self::ID)->department);
    }

    private function decide(array $input): TestResponse
    {
        return $this->postJson('/api/r34/tasks/'.rawurlencode(self::ID).'/approve-pricing', $input+[
            'requestId'=>(string) Str::uuid(),'version'=>Task::findOrFail(self::ID)->version, 'currency'=>'USD',
        ]);
    }

    private function draft(array $input): TestResponse
    {
        return $this->postJson(self::BILLING.'/'.rawurlencode(self::ID).'/draft',
            ['confirmSale'=>true,'approved'=>true]+$input);
    }

    public function test_executive_sees_actual_cost_even_if_someone_else_approved_and_must_review_late_purchases(): void
    {
        $this->finish('90.00');
        $empty = $this->asUser('ceo')->getJson(self::QUEUE)->assertOk()
            ->assertJsonMissingPath('data.items.0.purchaseCosts')->json('data.items.0.purchaseRevision');
        $purchase = (string) Str::ulid();
        Setting::create(['id'=>'_ops_request:'.$purchase, 'value'=>[
            'id'=>$purchase, 'taskId'=>self::ID, 'ownerId'=>'buyer', 'orderNo'=>'PR-01',
            'type'=>'purchase', 'status'=>'done', 'financeStatus'=>'purchased',
        ]]);
        Setting::create(['id'=>'_ops_finance:'.$purchase,'value'=>[
            'id'=>$purchase, 'officerId'=>'buyer', 'approvedById'=>'u-other', 'status'=>'purchased',
            'currency'=>'SYP','chosen'=>1,'quotes'=>[['amount'=>'99'],['supplier'=>'private-supplier','amount'=>'300000']],
        ]]);
        $this->decide(['amount'=>'90','purchaseRevision'=>$empty])->assertConflict();
        $this->decide(['amount'=>'90'])->assertConflict();
        $this->asUser('other')->getJson(self::QUEUE)->assertForbidden();
        $new = $this->asUser('ceo')->getJson(self::QUEUE)->assertOk()
            ->assertDontSee('private-supplier')->assertJsonMissingPath('data.items.0.quotes')
            ->assertJsonPath('data.items.0.purchaseCosts.references.0','PR-01')
            ->assertJsonPath('data.items.0.purchaseCosts.totals.0.amount','300000.00')
            ->assertJsonPath('data.items.0.purchaseCosts.totals.0.currency','SYP')
            ->json('data.items.0.purchaseRevision');
        $this->assertNotSame($empty, $new);
        $this->decide(['amount'=>'90','purchaseRevision'=>$new])->assertOk();
        $this->assertStringNotContainsString('300000',json_encode(Task::findOrFail(self::ID)->data));
    }

    public function test_new_unpriced_work_cannot_be_added_to_a_manual_invoice_or_marked_approved_in_a_patch(): void
    {
        $this->createTask(null);
        $this->patchTask(['pricingStatus'=>'approved','description'=>'Updated'])->assertOk()
            ->assertJsonPath('data.pricingStatus','open');
        $this->postJson('/api/tasks', ['id'=>'leaf','title'=>'Design','parentTaskId'=>self::ID,'department'=>'التصميم',
            'customer'=>'Client','customerId'=>'client','status'=>'in_progress','employeeState'=>'new'])->assertCreated();
        foreach ([self::ID, 'leaf'] as $reference) {
            $this->postJson('/api/invoices', ['customer'=>'Client','number'=>'INV-TEST','finance21'=>[
                'status'=>'draft','currency'=>'USD','date'=>today()->toDateString(),'dueDate'=>today()->toDateString(),
                'lines'=>[['name'=>'Brochure','qty'=>1,'price'=>'123.00']], 'taskIds'=>[$reference],
            ]])->assertConflict()->assertJsonPath('message','أنشئ فاتورة المهمة من قائمة التسعير المعتمد.');
        }
        $this->assertSame(0,Invoice::count());
    }

    public function test_only_the_primary_admin_gets_the_additional_department_and_pricing_authority(): void
    {
        $root = User::findOrFail('u-root');
        $this->assertFalse($root->primaryAdmin());
        $this->assertFalse(TaskPricing::canApprove($root));
        $root->update(['username' => 'mosh_admin']);
        $this->asUser('root');
        $this->assertTrue($root->primaryAdmin());
        foreach ($root->effectivePermissions()['effectivePermissions']['modules'] as $module => $rights) {
            $this->assertTrue($rights['edit'], $module);
            $this->assertTrue($rights['delete'], $module);
        }
        $profile = $this->getJson('/api/auth/me')->assertOk()->json('data');
        foreach (['canApproveTaskPricing', 'canCorrectTaskCustomer', 'canCorrectAttendance', 'canManageHandbook',
            'manageLeavePolicy', 'manageExternalContacts', 'canAccessPublishingCalendar', 'canAccessCompanyFollowup',
            'canManageCustomerPrivacy', 'canManagePublishingCards'] as $key) {
            $this->assertTrue($profile[$key], $key);
        }
        $this->finish('100');
        $this->asUser('root')->getJson(self::QUEUE)->assertOk()->assertJsonPath('data.items.0.amount', '100.00');
        $this->decide(['amount' => '110', 'reason' => 'تغيير السعر قبل الفوترة'])->assertOk();
        $decision = TaskPricing::decision(self::ID);
        $this->assertSame($root->id, $decision['approvedBy']);
        $this->patchTask(['title' => 'العنوان الصحيح', 'description' => 'تصحيح الوصف'])->assertOk()
            ->assertJsonPath('data.title', 'العنوان الصحيح')->assertJsonPath('data.pricingStatus', 'approved');
        $this->assertSame($decision, TaskPricing::decision(self::ID));
        $this->patchTask(['customer' => 'other'])->assertForbidden()
            ->assertJsonPath('message', 'استخدم تغيير العميل من قسم المهمات لتصحيح الارتباط.');
        $root->update(['username' => 'other-root']);
        $this->asUser('root')->patchTask(['title' => 'غير مخوّل'])->assertConflict();
        foreach (['active' => false, 'must_change' => true, 'is_root' => false, 'role_id' => 'role_admin'] as $key => $value) {
            $actor = clone $root;
            $actor->username = 'mosh_admin';
            $actor->$key = $value;
            $this->assertFalse($actor->primaryAdmin());
        }
    }

    public function test_estimate_is_private_and_only_the_current_executive_or_primary_admin_can_release_a_final_price(): void
    {
        $this->finish('100');
        $this->assertArrayNotHasKey('pricing', Task::findOrFail(self::ID)->data);
        foreach (['artist','sales','other','billing','root'] as $user) {
            $this->asUser($user)->getJson(self::QUEUE)->assertForbidden();
            $this->decide(['amount'=>'150','reason'=>'changed'])->assertForbidden();
        }
        $this->asUser('root')->patchTask(['status'=>'awaiting_invoice','department'=>'المحاسبة'])->assertConflict();
        $this->postJson('/api/tasks', ['id'=>'extra','title'=>'Late work','parentTaskId'=>self::ID,
            'department'=>'التصميم','customer'=>'Client','status'=>'in_progress','employeeState'=>'new'])->assertConflict();
        $this->patchTask(['pricing'=>['amount'=>'1','currency'=>'USD']])->assertForbidden();
        $this->asUser('billing')->getJson(self::BILLING.'?approved=1')->assertOk()->assertJsonCount(0,'data.items');
        $this->asUser('ceo')->getJson(self::QUEUE)->assertOk()->assertJsonPath('data.items.0.amount','100.00');
        $this->decide(['amount'=>'150'])->assertUnprocessable();
        $this->decide(['amount'=>'150','version'=>1,'reason'=>'changed'])->assertConflict();
        $input = ['amount'=>'150','reason'=>'extra work','version'=>Task::findOrFail(self::ID)->version,'requestId'=>(string) Str::uuid()];
        $this->decide($input)->assertOk()->assertJsonPath('data.pricingStatus','approved');
        $this->decide($input)->assertOk();
        $this->decide(['amount'=>'180','reason'=>'later change'])->assertConflict();
        $this->getJson(self::QUEUE)->assertJsonCount(0,'data.items');
        $this->assertSame('المحاسبة', Task::findOrFail(self::ID)->department);
        $this->asUser('sales')->getJson(self::BILLING.'?approved=1')->assertForbidden();
        $item = $this->asUser('billing')->getJson(self::BILLING.'?approved=1')->assertOk()
            ->assertJsonPath('data.items.0.pricing.initial.amount','100.00')
            ->assertJsonPath('data.items.0.pricing.final.amount','150.00')
            ->assertJsonPath('data.items.0.pricing.approvedBy','u-ceo')
            ->assertJsonPath('data.items.0.pricing.reason','extra work')->json('data.items.0');
        $this->assertEquals(150, $item['total']);
        $this->draft([])->assertConflict();
        $this->draft(['reviewKey'=>$item['reviewKey']])->assertCreated();
        $this->draft(['reviewKey'=>$item['reviewKey']])->assertOk()->assertJsonPath('data.created',false);
        $invoice = Invoice::sole();
        $this->assertEquals(150, $invoice->data['total']);
        $invoiceUrl = '/api/invoices/'.$invoice->id;
        $f = $invoice->data['finance21'];
        $f['lines'][0]['price'] = '2.00';
        $this->patchJson($invoiceUrl, ['_version'=>1,'finance21'=>$f])->assertConflict();
        $f = $invoice->data['finance21'];
        $f['status'] = 'posted';
        $this->patchJson($invoiceUrl, ['_version'=>1,'finance21'=>$f])->assertOk();
        $this->assertSame(['INV:'.$invoice->id],array_values(TaskPricing::postedInvoices([self::ID])));
        $this->getJson('/api/tasks/'.rawurlencode(self::ID))->assertOk()->assertJsonPath('data.approvedInvoiceId','INV:'.$invoice->id);
        $this->patchTask(['status'=>'archived_invoiced', 'finance21InvoiceId'=>'INV:'.$invoice->id])->assertOk();
    }

    public function test_protected_draft_survives_a_customer_rename_and_cannot_be_duplicated_by_changing_its_label(): void
    {
        $this->finish(null);
        $this->asUser('ceo')->decide(['amount'=>'75'])->assertOk();
        $this->asUser('root')->patchTask(['finance21ExternalInvoice'=>'other'])->assertConflict();
        $review = $this->getJson(self::BILLING.'?approved=1')->assertOk()->json('data.items.0.reviewKey');
        $this->draft(['reviewKey'=>$review])->assertCreated();
        $invoice = Invoice::sole();
        $this->patchJson('/api/customers/client', ['_version'=>Customer::findOrFail('client')->version,
            'name'=>'Updated Client'])->assertOk();
        $invoice->refresh();
        $this->assertSame('Updated Client',$invoice->data['finance21']['party']);
        $invoice->update(['data'=>array_replace($invoice->data,['status'=>'ملغاة'])]);
        $this->draft(['reviewKey'=>$review])->assertOk()->assertJsonPath('data.created',false);
        $this->assertSame(1,Invoice::count());
        $f = $invoice->data['finance21'];
        $f['status'] = 'posted';
        $this->patchJson('/api/invoices/'.$invoice->id, ['_version'=>$invoice->version,'finance21'=>$f])->assertOk();
        $invoice->refresh();
        $f['pricedTaskId'] = '392';
        $invoice->update(['data'=>array_replace($invoice->data,['finance21'=>$f])]);
        $this->assertSame('INV:'.$invoice->id,TaskPricing::postedInvoices([392])[392]);
    }

    public function test_unrelated_legacy_invoice_is_flagged_for_review_instead_of_marking_the_approved_price_paid(): void
    {
        $this->finish(null);
        $this->asUser('ceo')->decide(['amount'=>'75'])->assertOk();
        Invoice::create(['id'=>'old','customer_id'=>'client','data'=>['customer'=>'Client',
            'finance21'=>['taskIds'=>[self::ID],'status'=>'posted']]]);
        $this->asUser('billing')->getJson(self::BILLING.'?approved=1')->assertOk()
            ->assertJsonPath('data.items.0.billingState','needs_details');
        $this->draft([])->assertConflict();
        $this->assertSame(1,Invoice::count());
    }

    public function test_free_without_estimate_reaches_accounting_but_never_creates_an_invoice(): void
    {
        $this->finish(null);
        $this->asUser('ceo')->getJson(self::QUEUE)->assertJsonPath('data.items.0.amount',null);
        $this->decide(['amount'=>'0'])->assertUnprocessable();
        $this->decide(['amount'=>'0','reason'=>'Client courtesy'])->assertOk()->assertJsonPath('data.pricingStatus','free');
        $this->asUser('billing')->getJson(self::BILLING.'?approved=1')->assertOk()->assertJsonPath('data.items.0.billingState','free');
        $this->draft([])->assertConflict();
        $this->patchTask(['status'=>'archived_no_invoice','finance21Reason'=>'Free'])->assertOk();
        $this->assertSame(0,Invoice::count());
    }

    public function test_same_price_or_first_price_and_executive_change(): void
    {
        $this->finish('100.00');
        $this->asUser('ceo');
        Setting::findOrFail(Hierarchy::KEY)->update(['value'=>['executiveId'=>'other']]);
        $this->decide(['amount'=>'100'])->assertForbidden();
        $this->asUser('other')->decide(['amount'=>'100'])->assertOk();
        $this->assertSame('100.00',TaskPricing::decision(self::ID)['final']['amount']);
    }

    public function test_first_price_requires_a_valid_currency_and_decimal_amount(): void
    {
        $this->finish(null);
        $this->asUser('ceo');
        foreach (['-1','13.211','1e3',true] as $amount) $this->decide(compact('amount'))->assertUnprocessable();
        $this->decide(['amount'=>'20','currency'=>'XYZ'])->assertUnprocessable();
        $this->decide(['amount'=>'٢٠٫٢٥'])->assertOk();
        $this->assertSame('20.25',TaskPricing::decision(self::ID)['final']['amount']);
    }
}
