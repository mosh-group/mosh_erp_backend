<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Invoice, Setting, Task, User};
use App\Support\SalesCustomerAssignments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class SalesOrderWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const ORDER = 'QUOTE/fixture';
    private const WORK = '/api/sales/order-work?id=QUOTE%2Ffixture';
    private const OUTLOOK = '/api/sales/outlook';
    private const BILL = '/api/sales/order-invoice-draft';
    private const CHOICE = '/api/sales/order-work';
    private const LINK = '/api/sales/order-link';
    private const CANDIDATES = self::LINK.'?id=QUOTE%2Ffixture';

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
        foreach (['rep1' => 'المبيعات', 'rep2' => 'المبيعات', 'manager' => 'المبيعات',
            'lead' => 'التصميم', 'artist' => 'التصميم', 'billing' => 'المحاسبة'] as $id => $department) {
            Employee::create(['id' => $id, 'department' => $department,
                'data' => ['name' => $id, 'department' => $department, 'active' => true]]);
            User::create(['id' => 'account-'.$id, 'name' => $id, 'username' => $id, 'employee_id' => $id,
                'department' => $department, 'password' => 'Fixture-only12!',
                'role_id' => in_array($id, ['rep1', 'rep2', 'artist'], true) ? 'role_employee' : 'role_manager',
                'auth_version' => 1, 'active' => true, 'must_change' => false, 'data' => []]);
        }
        Setting::findOrFail('department-managers')->update(['value' => ['المبيعات' => 'manager', 'التصميم' => 'lead']]);
        Customer::create(['id' => 'C1', 'data' => ['name' => 'Client', 'active' => true]]);
        SalesCustomerAssignments::save(User::findOrFail('account-manager'), [
            'customerId' => 'C1', 'employeeIds' => ['rep1', 'rep2'], 'version' => 0,
        ]);
    }

    private function login(string $id): static
    {
        return $this->actingAs(User::findOrFail('account-'.$id))->withSession(['auth_version' => 1, 'last_activity' => time()]);
    }

    private function approve(): void
    {
        $this->login('rep1')->postJson('/api/quotations', [
            'id' => self::ORDER, 'number' => 'S00001', 'customerId' => 'C1', 'customer' => 'Client',
            'title' => 'Sales offer', 'status' => 'draft', 'quoteBuilder' => ['currency' => 'USD'],
            'discountMode' => 'total', 'discountTotal' => 20, 'lines' => [
                ['type' => 'product', 'product' => 'Photography', 'qty' => 2, 'price' => 60, 'tax' => 10],
                ['type' => 'product', 'product' => 'Design', 'qty' => 1, 'price' => 80, 'tax' => 0],
            ],
        ])->assertCreated();
        $this->postJson('/api/sales/quotation-review', ['id' => self::ORDER, 'action' => 'submit', 'version' => 1])->assertOk();
        $this->login('manager')->postJson('/api/sales/quotation-review', [
            'id' => self::ORDER, 'action' => 'approve', 'version' => 2,
        ])->assertOk()->assertJsonPath('data.quotation.salesReview.state', 'approved');
    }

    private function confirm(): void
    {
        $this->login('rep2')->patchJson('/api/quotations/QUOTE%2Ffixture', ['_version' => 3, 'status' => 'order'])
            ->assertOk()->assertJsonPath('data.status', 'order');
    }

    private function createWork(string $id, array $extras = []): TestResponse
    {
        return $this->postJson('/api/tasks', $extras + [
            'id' => $id, 'title' => 'Work '.$id, 'department' => 'التصميم', 'assignmentMode' => 'direct',
            'assigneeId' => 'artist', 'employeeState' => 'new', 'status' => 'in_progress',
            'salesOrderId' => self::ORDER, 'salesOrderNo' => 'S00001', 'origin' => 'أمر مبيعات',
            'customerId' => 'C1', 'customer' => 'Client', 'notes' => 'Private production notes',
        ]);
    }

    private function finishWork(string $id, bool $child = false, int $version = 1): void
    {
        $path = '/api/tasks/'.rawurlencode($id);
        $this->login('artist')->patchJson($path, ['_version' => $version, 'employeeState' => 'working'])->assertOk();
        $this->patchJson($path, ['_version' => $version+1, 'employeeState' => 'submitted'])->assertOk();
        $this->login('lead')->patchJson($path, ['_version' => $version+2, 'employeeState' => 'finished'] + ($child
            ? ['status' => 'completed']
            : ['department' => 'المحاسبة', 'status' => 'awaiting_invoice', 'closedFromDepartment' => 'التصميم']))->assertOk();
    }

    private function outlook(string $stage, int $done, int $count): array
    {
        $response = $this->login('billing')->getJson(self::OUTLOOK)->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.kind', 'order')->assertJsonPath('data.items.0.id', self::ORDER)
            ->assertJsonPath('data.items.0.stage', $stage)->assertJsonPath('data.items.0.currency', 'USD')
            ->assertJsonPath('data.items.0.total', '190.80')->assertJsonPath('data.items.0.completed', $done)
            ->assertJsonPath('data.items.0.count', $count)->assertDontSee('Private production notes');
        if ($stage === 'ready') $this->assertNotEmpty($response->json('data.items.0.reviewKey'));
        else $response->assertJsonMissingPath('data.items.0.reviewKey');
        return $response->json('data.items.0');
    }

    private function standalone(string $id, array $details = []): void
    {
        $this->createWork($id, $details + ['salesOrderId'=>null, 'salesOrderNo'=>'', 'origin'=>'مهمة مباشرة'])->assertCreated();
    }

    private function linkRequest(string $id): array
    {
        $items = $this->getJson(self::CANDIDATES)->assertOk()->assertDontSee('Private production notes')
            ->assertDontSee('190.80')->json('data.items');
        $task = collect($items)->firstWhere('id', $id);
        $this->assertNotNull($task);
        return ['id'=>self::ORDER, 'taskId'=>$id, 'reviewKey'=>$task['reviewKey']];
    }

    public function test_completed_task_joins_order_without_duplication_or_a_separate_executive_price(): void
    {
        $this->login('rep1')->standalone('previous');
        $this->finishWork('previous');
        $row = Task::findOrFail('previous');
        $this->assertSame('pending', $row->data['pricingStatus']);
        $this->approve();
        $this->login('rep1')->getJson(self::CANDIDATES)->assertConflict();
        $this->confirm();
        $this->login('rep1')->getJson(self::CANDIDATES)->assertOk()->assertJsonPath('data.items.0.done', true);
        $input = $this->linkRequest('previous');
        $this->postJson(self::LINK, $input)->assertOk()->assertJsonPath('data.stage','ready')->assertJsonPath('data.completed',1);
        $after = $row->fresh();
        $this->assertSame('sales_order',$after->data['pricingStatus']);
        $this->assertSame(self::ORDER, $after->quotation_id);
        $this->assertSame('S00001', $after->data['salesOrderNo']);
        $this->assertSame($row->data['history'], array_slice($after->data['history'],0,-1));
        $this->assertSame($row->version + 1, $after->version);
        $this->assertDatabaseHas('audit_events',['action'=>'link-sales-order','record_id'=>'previous','actor_id'=>'account-rep1']);
        $this->postJson(self::LINK, $input)->assertConflict();
        $this->assertDatabaseCount('tasks',1);
        $ready = $this->outlook('ready',1,1);
        $draft = ['id'=>self::ORDER,'reviewKey'=>$ready['reviewKey']];
        $key = $this->postJson(self::BILL,$draft)->assertCreated()->json('data.invoice.id');
        $this->postJson(self::BILL,$draft)->assertOk()->assertJsonPath('data.invoice.id',$key);
        $this->assertSame(['previous'],Invoice::findOrFail($key)->data['finance21']['taskIds']);
        $this->assertDatabaseCount('invoices',1);
        $this->login('rep1')->getJson(self::WORK)->assertOk()->assertJsonPath('data.canLink',false);
        $this->getJson(self::CANDIDATES)->assertConflict();
    }

    public function test_already_priced_task_keeps_audit_but_leaves_the_standalone_billing_queue_after_linking(): void
    {
        $this->login('rep1')->standalone('priced');
        $this->finishWork('priced');
        User::create(['id'=>'account-admin','name'=>'Admin','username'=>'mosh_admin','is_root'=>true,'role_id'=>'app_programmer',
            'auth_version'=>1,'active'=>true,'must_change'=>false,'data'=>[],'password'=>'Fixture-only12!']);
        $this->login('admin')->postJson('/api/r34/tasks/priced/approve-pricing',[
            'requestId'=>'approve-order-task', 'version'=>4, 'amount'=>'47.50', 'currency'=>'USD',
        ])->assertOk();
        $decision = \App\Support\TaskPricing::decision('priced');
        $billing = '/api/r34/sales-task-billing';
        $key = $this->login('billing')->getJson($billing.'?approved=1')->assertOk()
            ->assertJsonPath('data.items.0.pricing.final.amount','47.50')->json('data.items.0.reviewKey');
        $this->approve();
        $this->confirm();
        $input = $this->login('rep1')->linkRequest('priced');
        $this->postJson(self::LINK,$input)->assertOk()->assertJsonPath('data.stage','ready')->assertDontSee('47.50');
        $this->assertSame($decision,\App\Support\TaskPricing::decision('priced'));
        $this->login('billing')->getJson($billing.'?approved=1')->assertOk()->assertJsonCount(0,'data.items');
        $this->postJson($billing.'/priced/draft',['approved'=>true,'confirmSale'=>true,'reviewKey'=>$key])->assertNotFound();
        $ready = $this->outlook('ready',1,1);
        $this->postJson(self::BILL,['id'=>self::ORDER,'reviewKey'=>$ready['reviewKey']])->assertCreated();
        $this->assertSame(19080,Invoice::sole()->data['finance21']['total']);
    }

    public function test_link_keeps_assignment_and_work_and_only_invoices_once_all_descendants_are_done(): void
    {
        $this->login('rep1')->standalone('ongoing');
        $this->login('lead')->standalone('sub',['parentTaskId'=>'ongoing']);
        $this->standalone('second',['parentTaskId'=>'ongoing']);
        $this->approve();
        $this->confirm();
        $this->login('rep1')->getJson(self::CANDIDATES)->assertOk()->assertJsonCount(1,'data.items')
            ->assertJsonPath('data.items.0.children',2);
        $stale = $this->linkRequest('ongoing');
        $row = Task::findOrFail('sub');
        $row->update(['version'=>2,'data'=>['workChat'=>[['text'=>'Private message']],'attachments'=>[['name'=>'media.mp4']]]+$row->data]);
        $this->postJson(self::LINK,$stale)->assertConflict();
        $this->assertNull(Task::findOrFail('ongoing')->quotation_id);
        $request = $this->linkRequest('ongoing');
        $this->postJson(self::LINK,$request)->assertOk()->assertJsonPath('data.stage','in_progress')->assertJsonPath('data.count',1);
        $this->assertSame('artist',Task::findOrFail('ongoing')->employee_id);
        $this->assertSame(self::ORDER,$row->fresh()->quotation_id);
        foreach (['workChat','attachments','employeeState','assigneeId','department','status','createdBy','origin'] as $field) {
            $this->assertSame($row->data[$field],$row->fresh()->data[$field]);
        }
        $this->outlook('in_progress',0,1);
        $this->login('rep1')->getJson(self::CANDIDATES)->assertOk()->assertJsonCount(0,'data.items');
        $this->finishWork('sub',true,3);
        $this->outlook('in_progress',0,1);
        // The established department workflow finishes the parent when its final child is delivered.
        $this->finishWork('second',true,2);
        $this->assertSame('finished', Task::findOrFail('ongoing')->data['employeeState']);
        $this->outlook('ready',1,1);
        $this->assertSame('sales_order',Task::findOrFail('ongoing')->data['pricingStatus']);
    }

    public function test_link_cannot_sweep_an_independently_priced_child_into_an_order(): void
    {
        $this->login('rep1')->standalone('project');
        $this->login('lead')->standalone('delivery',['parentTaskId'=>'project']);
        $this->finishWork('delivery',true);
        $this->approve();
        $this->confirm();
        $input = $this->login('rep1')->linkRequest('project');
        User::create(['id'=>'account-admin','name'=>'Admin','username'=>'mosh_admin','is_root'=>true,'role_id'=>'app_programmer',
            'auth_version'=>1,'active'=>true,'must_change'=>false,'data'=>[],'password'=>'Fixture-only12!']);
        $this->login('admin')->postJson('/api/r34/tasks/delivery/approve-pricing',[
            'requestId'=>'approve-order-child', 'version'=>4, 'amount'=>'47.50', 'currency'=>'USD',
        ])->assertOk();
        $this->login('rep1')->getJson(self::CANDIDATES)->assertOk()->assertJsonCount(0,'data.items');
        $this->postJson(self::LINK,$input)->assertConflict();
        $this->assertNull(Task::findOrFail('project')->quotation_id);
        $this->assertSame('approved', Task::findOrFail('delivery')->data['pricingStatus']);
    }

    public function test_link_is_rechecked_after_reassignment_or_without_tasks_choice(): void
    {
        $this->login('rep1')->standalone('own');
        $this->approve();
        $this->confirm();
        $input = $this->login('rep1')->linkRequest('own');
        $this->login('artist')->getJson(self::CANDIDATES)->assertForbidden();
        $this->postJson(self::LINK,$input)->assertForbidden();
        $this->login('rep2')->postJson(self::CHOICE,['id'=>self::ORDER,'version'=>0,'withoutTasks'=>true])->assertOk();
        $this->login('rep1')->postJson(self::LINK,$input)->assertConflict();
        $this->postJson(self::CHOICE,['id'=>self::ORDER,'version'=>1,'withoutTasks'=>false])->assertOk();
        $this->postJson(self::LINK,$input)->assertConflict();
        $input = $this->linkRequest('own');
        SalesCustomerAssignments::save(User::findOrFail('account-manager'), [
            'customerId'=>'C1', 'employeeIds'=>['rep2'], 'version'=>1,
        ]);
        $this->login('rep1')->getJson(self::CANDIDATES)->assertForbidden();
        $this->postJson(self::LINK,$input)->assertForbidden();
        $this->assertNull(Task::findOrFail('own')->quotation_id);
    }

    public function test_link_excludes_other_customers_packages_other_orders_and_existing_invoices(): void
    {
        $this->login('rep1')->standalone('permitted');
        $this->login('rep1')->standalone('drafted');
        $this->login('lead')->standalone('branch',['parentTaskId'=>'drafted']);
        $this->approve();
        $this->confirm();
        $request = $this->login('rep1')->linkRequest('drafted');
        $base = Task::findOrFail('permitted');
        Customer::create(['id'=>'C2','data'=>['name'=>'Client','active'=>true]]);
        foreach (['other'=>['customerId'=>'C2'],'package'=>['customerPackageId'=>'x'],'order'=>['salesOrderId'=>'y'],
            'external'=>['finance21ExternalInvoice'=>'A1'],'paid'=>['status'=>'invoiced'],'cancel'=>['status'=>'cancelled'],
            'private'=>['origin'=>'personal-task'],'gone'=>['deletedAt'=>'old'],'archive'=>['status'=>'archived_invoiced'],
            'signed'=>['pricingStatus'=>'approved']] as $id=>$extra) {
            Task::create(['id'=>$id,'customer_id'=>$extra['customerId'] ?? 'C1','status'=>$extra['status'] ?? 'in_progress',
                'data'=>['id'=>$id]+$extra+$base->data]);
        }
        Invoice::create(['id'=>'draft','data'=>['finance21'=>['status'=>'draft','taskIds'=>['branch']]]]);
        Invoice::create(['id'=>'posted','data'=>['finance21'=>['status'=>'posted','pricedTaskId'=>'signed']]]);
        $this->getJson(self::CANDIDATES)->assertOk()->assertJsonCount(1,'data.items')->assertJsonPath('data.items.0.id','permitted');
        $this->postJson(self::LINK,$request)->assertConflict();
        foreach (['other','package','order','external','paid','branch','signed'] as $id) {
            $this->postJson(self::LINK,['taskId'=>$id]+$request)->assertConflict();
        }
        $this->assertNull(Task::findOrFail('drafted')->quotation_id);
    }

    public function test_without_tasks_is_an_explicit_reversible_choice_and_never_implicit(): void
    {
        $this->approve();
        $choice = ['id'=>self::ORDER, 'version'=>0, 'withoutTasks'=>true];
        $this->login('rep1')->postJson(self::CHOICE, $choice)->assertConflict();
        $this->confirm();
        $this->outlook('waiting', 0, 0);
        $this->postJson(self::BILL, ['id'=>self::ORDER, 'reviewKey'=>'old'])->assertConflict();
        $this->login('artist')->postJson(self::CHOICE, $choice)->assertForbidden();
        $this->login('rep1')->postJson(self::CHOICE, $choice)->assertOk()
            ->assertJsonPath('data.stage', 'ready')->assertJsonPath('data.canCreate', false)
            ->assertJsonPath('data.canMarkNoWork', true)->assertJsonPath('data.version', 1);
        $this->createWork('stale')->assertConflict();
        $this->postJson(self::CHOICE, $choice)->assertConflict();
        $ready = $this->outlook('ready', 0, 0);
        $this->assertTrue($ready['withoutTasks']);
        $this->login('rep2')->postJson(self::CHOICE, ['id'=>self::ORDER,'version'=>1,'withoutTasks'=>false])
            ->assertOk()->assertJsonPath('data.canCreate', true)->assertJsonPath('data.stage','waiting');
        $this->createWork('added')->assertCreated();
        $this->postJson(self::CHOICE, ['version'=>2]+$choice)->assertConflict();
        $this->login('billing')->postJson(self::BILL, ['id'=>self::ORDER,'reviewKey'=>$ready['reviewKey']])->assertConflict();
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_sales_order_invoice_is_locked_until_cancelled_and_only_posting_counts_as_invoiced(): void
    {
        $this->approve();
        $this->confirm();
        $this->postJson(self::CHOICE, ['id'=>self::ORDER,'version'=>0,'withoutTasks'=>true])->assertOk();
        $item = $this->outlook('ready', 0, 0);
        $this->postJson('/api/invoices', ['id'=>'EARLY','source'=>'S00001','customer'=>'Client','number'=>'MANUAL'])
            ->assertConflict();
        $request = ['id'=>self::ORDER, 'reviewKey'=>$item['reviewKey']];
        $id = $this->postJson(self::BILL, $request)->assertCreated()->json('data.invoice.id');
        $invoice = Invoice::findOrFail($id);
        $this->assertSame(self::ORDER, $invoice->quotation_id);
        $f = $invoice->data['finance21'];
        $this->assertSame([], $f['taskIds']);
        $this->assertSame('C1', $invoice->customer_id);
        $this->outlook('draft', 0, 0);
        $path = '/api/invoices/'.$id;
        $altered = $f;
        $altered['lines'][0]['price'] = 1;
        $this->patchJson($path, ['_version'=>1, 'finance21'=>$altered])->assertConflict();
        $this->patchJson($path, ['_version'=>1, 'finance21'=>['taskIds'=>['any']]+$f])->assertConflict();
        $this->login('rep1')->postJson(self::CHOICE, ['id'=>self::ORDER,'version'=>1,'withoutTasks'=>false])->assertConflict();
        $this->getJson(self::WORK)->assertOk()->assertJsonPath('data.canMarkNoWork', false)
            ->assertJsonPath('data.stage','draft')->assertJsonMissingPath('data.invoice');
        $this->login('billing')->patchJson($path, ['_version'=>1, 'finance21'=>['status'=>'cancelled','cancelReason'=>'Correction']+$f])->assertOk();
        $item = $this->outlook('ready', 0, 0);
        $this->postJson(self::BILL, $request)->assertConflict();
        $new = $this->postJson(self::BILL, ['id'=>self::ORDER, 'reviewKey'=>$item['reviewKey']])->assertCreated()->json('data.invoice.id');
        $this->assertNotSame($id, $new);
        $f = Invoice::findOrFail($new)->data['finance21'];
        $this->patchJson('/api/invoices/'.$new, ['_version'=>1, 'finance21'=>['status'=>'posted']+$f])->assertOk();
        $this->outlook('invoiced', 0, 0);
        $this->postJson(self::BILL, $request)->assertOk()->assertJsonPath('data.created',false);
        $this->assertDatabaseCount('invoices',2);
        $this->assertDatabaseCount('tasks',0);
    }

    public function test_only_customer_confirmation_releases_work_and_forecast_for_the_right_accounts(): void
    {
        $this->approve();
        $this->login('billing')->getJson(self::OUTLOOK)->assertOk()->assertJsonCount(0, 'data.items');
        $this->login('rep1')->getJson(self::WORK)->assertConflict();
        $this->createWork('early')->assertUnprocessable();
        $this->confirm();
        $this->getJson(self::WORK)->assertOk()->assertJsonPath('data.stage', 'waiting')
            ->assertJsonPath('data.canCreate', true)->assertJsonPath('data.tasks', []);
        $this->outlook('waiting', 0, 0);
        foreach (['rep1', 'manager', 'artist'] as $id) {
            $this->login($id)->getJson(self::OUTLOOK)->assertForbidden();
            $this->postJson(self::BILL, ['id' => self::ORDER, 'reviewKey' => str_repeat('a', 64)])->assertForbidden();
        }
        SalesCustomerAssignments::save(User::findOrFail('account-manager'), [
            'customerId' => 'C1', 'employeeIds' => ['rep2'], 'version' => 1,
        ]);
        $this->login('rep1')->getJson(self::WORK)->assertForbidden();
        $this->createWork('revoked')->assertForbidden();
        $this->login('rep2')->createWork('allowed')->assertCreated();
        $this->assertDatabaseCount('tasks', 1);
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_two_reps_can_split_work_and_only_accounting_can_draft_one_invoice_for_all_completed_work(): void
    {
        $this->approve();
        $this->confirm();
        $this->login('rep1')->createWork('photo')->assertCreated();
        $this->login('rep2')->createWork('design')->assertCreated();
        $this->login('lead')->createWork('child', ['parentTaskId' => 'design', 'salesOrderId' => null])->assertCreated();
        foreach (['photo', 'design', 'child'] as $id) {
            $row = Task::findOrFail($id);
            $this->assertSame(self::ORDER, $row->quotation_id);
            $this->assertSame('C1', $row->customer_id);
            if ($id !== 'child') $this->assertSame('sales_order', $row->data['pricingStatus']);
        }
        $this->login('artist')->getJson('/api/tasks/photo')->assertOk()->assertJsonMissingPath('data.pricing')
            ->assertJsonMissingPath('data.lines')->assertDontSee('190.80');
        $this->finishWork('photo');
        $this->outlook('in_progress', 1, 2);
        $this->login('rep2')->getJson(self::WORK)->assertOk()->assertJsonPath('data.completed', 1)
            ->assertJsonPath('data.count', 2)->assertJsonPath('data.canCreate', true)
            ->assertJsonFragment(['id' => 'photo', 'title' => 'Work photo'])->assertDontSee('Private production notes');
        $this->finishWork('child', true);
        $this->login('rep1')->getJson(self::WORK)->assertOk()->assertJsonPath('data.completed', 2);
        $initial = $this->outlook('ready', 2, 2);
        // A reopened child must block a finished parent even on historical imported records.
        $original = Task::findOrFail('child');
        Task::whereKey('child')->update(['status' => 'in_progress', 'data->status' => 'in_progress', 'data->employeeState' => 'new']);
        $this->outlook('in_progress', 1, 2);
        $this->postJson(self::BILL, ['id' => self::ORDER, 'reviewKey' => $initial['reviewKey']])->assertConflict();
        $original->fresh()->update(['status' => $original->status, 'data' => $original->data]);
        $this->login('rep1')->createWork('extra')->assertCreated();
        $this->finishWork('extra');
        $current = $this->outlook('ready', 3, 3);
        $this->assertNotSame($initial['reviewKey'], $current['reviewKey']);
        $this->postJson(self::BILL, ['id' => self::ORDER, 'reviewKey' => $initial['reviewKey']])->assertConflict();
        $this->assertDatabaseCount('invoices', 0);
        $payload = ['id' => self::ORDER, 'reviewKey' => $current['reviewKey']];
        $invoiceId = $this->postJson(self::BILL, $payload)->assertCreated()->assertJsonPath('data.created', true)
            ->assertJsonPath('data.invoice.status', 'draft')->json('data.invoice.id');
        $this->postJson(self::BILL, $payload)->assertOk()->assertJsonPath('data.created', false)
            ->assertJsonPath('data.invoice.id', $invoiceId);
        $this->assertDatabaseCount('invoices', 1);
        $invoice = Invoice::findOrFail($invoiceId);
        $this->assertSame('C1', $invoice->customer_id);
        $this->assertSame(self::ORDER, $invoice->data['finance21']['sourceId']);
        $this->assertSame(19080, $invoice->data['finance21']['total']);
        $this->assertCount(2, $invoice->data['finance21']['lines']);
        $this->assertEqualsCanonicalizing(['photo', 'design', 'extra'], $invoice->data['finance21']['taskIds']);
        $this->outlook('draft', 3, 3);
        $this->login('rep1')->getJson(self::WORK)->assertOk()->assertJsonPath('data.canCreate', false);
        $this->createWork('late')->assertConflict();
    }

    public function test_work_cannot_switch_agreements_or_receive_a_second_price_and_standalone_work_remains_available(): void
    {
        $this->approve();
        $this->confirm();
        $this->login('manager')->createWork('double-price', ['pricing' => ['currency' => 'USD', 'amount' => '100']])
            ->assertUnprocessable();
        $this->login('rep1')->createWork('wrong-customer', ['customerId' => 'C2'])->assertUnprocessable();
        $this->createWork('ordered')->assertCreated();
        $this->login('lead')->createWork('different-order', ['parentTaskId' => 'ordered', 'salesOrderId' => 'another'])
            ->assertUnprocessable();
        $this->patchJson('/api/tasks/ordered', ['_version' => 1, 'salesOrderId' => null])->assertConflict();
        $this->assertSame(self::ORDER, Task::findOrFail('ordered')->quotation_id);
        $this->login('rep1')->createWork('standalone', ['salesOrderId' => null, 'salesOrderNo' => '', 'origin' => 'مهمة مباشرة'])
            ->assertCreated();
        $this->assertSame('open', Task::findOrFail('standalone')->data['pricingStatus']);
        $this->getJson(self::WORK)->assertOk()->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.tasks.0.id', 'ordered')->assertDontSee('standalone');
        $this->assertDatabaseCount('tasks', 2);
    }

    public function test_same_customer_has_separate_agreements_without_adding_task_rows_or_posting_sales(): void
    {
        $this->approve();
        $this->confirm();
        $this->createWork('photo')->assertCreated();
        $this->createWork('design')->assertCreated();
        $package = $this->login('manager')->postJson('/api/customer-packages', [
            'requestId' => 'independent-package', 'name' => 'Social media', 'customerId' => 'C1',
            'budget' => '1000', 'currency' => 'EUR', 'serviceFee' => '500', 'adFee' => '1300',
            'targets' => ['post' => 6, 'reel' => 0, 'story' => 0],
        ])->assertCreated()->json('data.id');
        $items = $this->login('billing')->getJson(self::OUTLOOK)->assertOk()->assertJsonCount(2, 'data.items')
            ->assertDontSee('Private production notes')->assertDontSee('adMargin')->json('data.items');
        $rows = array_column($items, null, 'kind');
        $this->assertSame(self::ORDER, $rows['order']['id']);
        $this->assertSame(2, $rows['order']['count']);
        $this->assertSame('190.80', $rows['order']['total']);
        $this->assertSame('USD', $rows['order']['currency']);
        $this->assertSame($package, $rows['package']['id']);
        $this->assertSame(6, $rows['package']['count']);
        $this->assertSame('1800.00', $rows['package']['total']);
        $this->assertSame('EUR', $rows['package']['currency']);
        $this->assertDatabaseCount('invoices', 0);
    }
}
