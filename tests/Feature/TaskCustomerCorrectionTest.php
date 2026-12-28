<?php

namespace Tests\Feature;

use App\Models\{AuditEvent, Customer, Invoice, Setting, Task, User};
use App\Support\{Audit, FinanceRules, PublishingFundingHistory, PublishingPaymentCards};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class TaskCustomerCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/task-customer-correction';
    private const PKG = '_mosh_private_customer_package_';
    private const ROOT = 'TASK/00031';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        foreach (['old' => 'العميل الأول', 'new' => 'العميل الصحيح', 'inactive' => 'مؤرشف'] as $id => $name) {
            Customer::create(['id' => $id, 'data' => ['name' => $name, 'active' => $id !== 'inactive']]);
        }
        $this->login('mosh_admin');
    }

    private function login(string $name, string $role = 'app_programmer'): void
    {
        $user = User::create(['id' => 'u-'.$name, 'name' => $name, 'username' => $name, 'role_id' => $role,
            'is_root' => $role === 'app_programmer', 'department' => 'الإدارة', 'active' => true, 'must_change' => false,
            'auth_version' => 1, 'password' => 'Test-only-password-123!', 'data' => []]);
        $this->actingAs($user)->withSession(['auth_version' => 1, 'last_activity' => time()]);
    }

    private function task(string $id, array $changes = []): Task
    {
        $data = $changes + ['id' => $id, 'title' => 'تصميم '.$id, 'department' => 'التصميم',
            'status' => 'in_progress', 'employeeState' => 'new', 'assignmentMode' => 'manager',
            'customerId' => 'old', 'customer' => 'العميل الأول', 'history' => [['text' => 'الإنشاء']],
            'workChat' => [['id' => 'm1', 'text' => 'النص الأصلي']], 'workTiming' => ['totalMs' => 25000]];
        return Task::create(['id' => $id, 'data' => $data, 'status' => $data['status'], 'version' => 1,
            'department' => $data['department'], 'customer_id' => 'old', 'parent_id' => $data['parentTaskId'] ?? null]);
    }

    private function package(): string
    {
        $id = $this->postJson('/api/customer-packages', ['name' => 'حملة تجريبية', 'customerId' => 'old',
            'targets' => ['reel' => 2, 'post' => 0, 'story' => 0], 'currency' => 'USD', 'budget' => '250.00',
            'requestId' => (string) Str::uuid()])->assertCreated()->json('data.id');
        foreach ([self::ROOT, 'sibling'] as $root) {
            $this->task($root, ['customerPackageId' => $id, 'packageItemType' => 'reel']);
        }
        return $id;
    }

    private function preview(string $taskId = self::ROOT): array
    {
        return $this->getJson(self::API.'?taskId='.rawurlencode($taskId))->assertOk()
            ->assertJsonPath('data.taskId', $taskId)->assertJsonPath('data.customerId', 'old')
            ->assertJsonPath('data.customer', 'العميل الأول')->json('data');
    }

    private function command(array $preview): array
    {
        return ['taskId' => $preview['taskId'], 'customerId' => 'new', 'customerName' => 'العميل الصحيح',
            'previewKey' => $preview['previewKey'],
            'requestId' => (string) Str::uuid()];
    }

    public function test_package_and_all_live_branches_move_once_with_no_loss_of_work(): void
    {
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.canCorrectTaskCustomer', true);
        $id = $this->package();
        $this->task('child', ['parentTaskId' => 'sibling', 'employeeState' => 'working']);
        $this->task('leaf', ['parentTaskId' => 'child']);
        $untouched = [$this->task('other'), $this->task('cancelled', ['parentTaskId' => 'child', 'status' => 'cancelled']),
            $this->task('deleted', ['parentTaskId' => 'sibling', 'deletedAt' => now()->toIso8601String()])];
        $preview = $this->preview();
        $this->assertSame([$id, 'حملة تجريبية', 2, 2, 1], [$preview['packageId'], $preview['packageName'],
            $preview['roots'], $preview['branches'], $preview['version']]);
        $command = $this->command($preview);
        $this->postJson(self::API, $command)->assertOk()->assertJsonPath('data.customerId', 'new')
            ->assertJsonPath('data.packageId', $id)->assertJsonPath('data.customer', 'العميل الصحيح');
        $audit = AuditEvent::where('action', 'correct-customer')->where('actor_id', 'u-mosh_admin');
        $count = $audit->count();
        $this->assertGreaterThan(0, $count);
        $this->assertCount(1, $audit->pluck('transaction_id')->filter()->unique());
        $this->postJson(self::API, $command)->assertOk();
        $this->assertSame($count, $audit->count());
        $package = Setting::findOrFail(self::PKG.$id);
        $this->assertSame('new', $package->value['customerId']);
        $this->assertSame('250.00', $package->value['budget']);
        $this->assertSame(2, $package->version);
        $this->getJson('/api/customer-packages/'.$id)->assertOk()->assertJsonPath('data.customer', 'العميل الصحيح')
            ->assertJsonPath('data.counts.reel.created', 2);
        foreach ([self::ROOT, 'sibling', 'child', 'leaf'] as $key) {
            $row = Task::findOrFail($key);
            $this->assertSame([2, 'new', 'new', 'العميل الصحيح'],
                [$row->version, $row->customer_id, $row->data['customerId'], $row->data['customer']]);
            $this->assertSame('الإنشاء', $row->data['history'][0]['text']);
            $this->assertSame('النص الأصلي', $row->data['workChat'][0]['text']);
            $this->assertSame(25000, $row->data['workTiming']['totalMs']);
        }
        $this->assertSame('working', Task::findOrFail('child')->data['employeeState']);
        foreach ($untouched as $row) $this->assertSame($row->document(), $row->fresh()->document());
        $this->assertSame('العميل الأول', Customer::findOrFail('old')->data['name']);
    }

    public function test_standalone_moves_only_its_family_and_refuses_bad_targets_or_direct_child_entry(): void
    {
        $this->task(self::ROOT, ['pricingStatus' => 'open']);
        $this->task('child', ['parentTaskId' => self::ROOT]);
        $other = $this->task('unrelated');
        $this->getJson(self::API.'?taskId=child')->assertConflict();
        $preview = $this->preview();
        $this->assertSame([null, 1, 1], [$preview['packageId'], $preview['roots'], $preview['branches']]);
        foreach (['old', 'inactive', 'missing'] as $target) {
            $this->postJson(self::API, ['customerId' => $target] + $this->command($preview))->assertUnprocessable();
        }
        $this->postJson(self::API, $this->command($preview))->assertOk();
        $this->assertSame(2, Task::where('customer_id', 'new')->count());
        $this->assertSame($other->document(), $other->fresh()->document());
    }

    public function test_other_accounts_cannot_preview_or_apply_and_generic_task_writes_cannot_bypass_permission(): void
    {
        $this->task('ordinary', ['pricingStatus' => 'open']);
        $command = $this->command($this->preview('ordinary'));
        $change = ['customerId' => 'new', 'customer' => 'العميل الصحيح'];
        $this->patchJson('/api/tasks/ordinary', ['_version' => 1] + $change)->assertForbidden();
        $this->postJson('/api/transactions', ['operations' => [['resource' => 'tasks', 'id' => 'ordinary',
            'action' => 'update', 'version' => 1, 'data' => $change]]], ['Idempotency-Key' => 'bulk-correction'])->assertForbidden();
        foreach (['other-root' => 'app_programmer', 'admin' => 'role_admin', 'manager' => 'role_manager'] as $user => $role) {
            $this->login($user, $role);
            $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.canCorrectTaskCustomer', false);
            $this->getJson(self::API.'?taskId=ordinary')->assertForbidden();
            $this->postJson(self::API, $command)->assertForbidden();
        }
        $this->assertSame('old', Task::findOrFail('ordinary')->customer_id);
    }

    public function test_stale_approval_or_new_invoice_on_sibling_branch_rejects_entire_move(): void
    {
        $id = $this->package();
        $before = $this->command($this->preview());
        $this->task('child', ['parentTaskId' => 'sibling']);
        $this->postJson(self::API, $before)->assertConflict();
        $latest = $this->command($this->preview());
        Invoice::create(['id' => 'draft', 'data' => ['finance21' => ['status' => 'draft', 'taskIds' => ['child']]]]);
        $this->postJson(self::API, $latest)->assertConflict();
        $this->assertSame('old', Setting::findOrFail(self::PKG.$id)->value['customerId']);
        $this->assertSame(3, Task::where('customer_id', 'old')->where('version', 1)->count());
        $this->assertFalse(AuditEvent::where('action', 'correct-customer')->exists());
    }

    public function test_inconsistent_or_external_references_and_sales_orders_prevent_customer_changes(): void
    {
        foreach ([
            'invoiced' => ['status' => 'invoiced', 'finance21InvoiceId' => 'INV:1'],
            'internal' => ['status' => 'awaiting_invoice', 'finance21InvoiceId' => 'INV:2'],
            'external' => ['pricingStatus' => 'approved', 'finance21ExternalInvoice' => 'EXT-001'],
            'legacy' => ['status' => 'archived_invoiced'],
            'order' => ['salesOrderId' => 'order-1', 'salesOrderNo' => 'S00001'],
        ] as $id => $data) {
            $this->task($id, $data);
            $this->getJson(self::API.'?taskId='.$id)->assertConflict();
        }
    }

    public function test_pre_card_spend_moves_with_explicit_consent_and_does_not_create_a_new_debit(): void
    {
        $task = $this->task('funded', ['followUp' => ['stage' => 'published', 'spentAmount' => '15.00', 'currency' => 'USD',
            'publishedBy' => 'u-mosh_admin', 'publishedAt' => now()->subMinute()->toIso8601String()]]);
        Audit::record(User::findOrFail('u-mosh_admin'), 'tasks', 'tasks', 'funded', 'update',
            ['department' => 'النشر', 'followUp' => ['stage' => 'routed']], $task->document(), 'historical-publish');
        $preview = $this->preview('funded');
        $this->assertSame(1, $preview['fundingCount']);
        $this->assertSame(['USD' => '15.00'], $preview['financialAmounts']['funding']);
        $this->postJson(self::API, $this->command($preview))->assertConflict();
        $this->postJson(self::API, ['confirmFinancial' => true, 'reason' => 'تصحيح العميل'] + $this->command($preview))->assertOk();
        $this->assertSame('new', Task::findOrFail('funded')->customer_id);
        $this->assertSame('15.00', Task::findOrFail('funded')->data['followUp']['spentAmount']);
        $entry = collect(PublishingFundingHistory::unlinked('USD'))->sole();
        $this->assertSame(['new', 'العميل الصحيح', 1500], [$entry['customerId'], $entry['customer'], $entry['amountCents']]);
        $package = $this->package();
        $row = Setting::findOrFail(self::PKG.$package);
        $row->update(['value' => ['spentAmount' => '18.00'] + $row->value]);
        $this->getJson(self::API.'?taskId=sibling')->assertOk()->assertJsonPath('data.fundingCount', 1)
            ->assertJsonPath('data.financialAmounts.funding.USD', '18.00');
        $this->postJson(self::API, $this->command($this->preview('sibling')))->assertConflict();
        $this->assertSame('old', $row->fresh()->value['customerId']);
    }

    public function test_existing_customer_and_funding_are_rechecked_before_confirmation(): void
    {
        $id = $this->package();
        $command = $this->command($this->preview());
        $this->postJson(self::API, ['customerName' => 'اسم سابق'] + $command)->assertConflict();
        Setting::create(['id' => '_mosh_private_publishing_payment_entry_fixture',
            'value' => ['taskId' => 'sibling', 'kind' => 'funding', 'imported' => true], 'version' => 1]);
        $this->postJson(self::API, $command)->assertConflict();
        $this->assertSame('old', Setting::findOrFail(self::PKG.$id)->value['customerId']);
        $this->assertSame(2, Task::where('customer_id', 'old')->where('version', 1)->count());
    }

    public function test_package_draft_or_changed_terms_invalidates_the_preview_even_without_task_edits(): void
    {
        $id = $this->package();
        $command = $this->command($this->preview());
        Setting::whereKey(self::PKG.$id)->increment('version');
        $this->postJson(self::API, $command)->assertConflict();
        $next = $this->command($this->preview());
        Invoice::create(['id' => 'inv', 'data' => ['finance21' => ['status' => 'draft', 'customerPackageId' => $id]]]);
        $this->postJson(self::API, $next)->assertConflict();
        $this->assertSame('old', Setting::findOrFail(self::PKG.$id)->value['customerId']);
        $this->assertFalse(AuditEvent::where('action', 'correct-customer')->exists());
    }

    public function test_admin_preview_separates_proposals_from_approved_prices_and_never_exposes_private_terms(): void
    {
        $this->task('quote', ['pricingStatus' => 'pending']);
        $price = Setting::create(['id' => '_task_pricing_'.hash('sha256', 'quote'), 'version' => 1,
            'value' => ['taskId' => 'quote', 'initial' => ['amount' => '12.345', 'currency' => 'JOD'], 'reason' => 'private']]);
        $first = $this->preview('quote');
        $this->assertSame(['proposed' => ['JOD' => '12.345']], $first['financialAmounts']);
        $this->assertStringNotContainsString('private', json_encode($first));
        $price->update(['version' => 2, 'value' => ['final' => ['amount' => '11.001', 'currency' => 'JOD']] + $price->value]);
        $this->postJson(self::API, $this->command($first))->assertConflict();
        $this->assertSame(['price' => ['JOD' => '11.001']], $this->preview('quote')['financialAmounts']);
        $this->task('legacy', ['taskServices' => [
            ['name' => 'إعلان', 'unitPrice' => '15.25', 'quantity' => 3, 'currency' => 'USD'],
            ['name' => 'تصميم', 'unitPrice' => '2.110', 'quantity' => 2, 'currency' => 'JOD'],
        ]]);
        $this->assertSame(['services' => ['JOD' => '4.220', 'USD' => '45.75']], $this->preview('legacy')['financialAmounts']);
        $this->task('plain');
        $this->assertArrayNotHasKey('financialAmounts', $this->preview('plain'));
    }

    public function test_unbilled_pricing_and_awaiting_invoice_do_not_block_a_correction(): void
    {
        foreach (['pending' => 'completed', 'approved' => 'awaiting_invoice', 'free' => 'awaiting_invoice'] as $price => $status) {
            $row = $this->task($price, ['pricingStatus' => $price, 'status' => $status]);
            $preview = $this->preview($price);
            $this->assertNotEmpty($preview['pricingWarning']);
            $this->assertSame(0, $preview['draftCount']);
            $this->postJson(self::API, $this->command($preview))->assertOk();
            $this->assertSame(array_replace($row->data, ['customerId' => 'new', 'customer' => 'العميل الصحيح']), $row->fresh()->data);
        }
        $this->assertSame(0, Invoice::count());
    }

    public function test_priced_package_including_unbilled_branches_keeps_its_prices_and_workflow(): void
    {
        $id = $this->package();
        $this->postJson('/api/customer-packages/'.$id.'/pricing', ['version' => 1, 'requestId' => (string) Str::uuid(),
            'serviceFee' => '500', 'adFee' => '300'])->assertOk();
        $branch = $this->task('branch', ['parentTaskId' => 'sibling', 'pricingStatus' => 'free', 'status' => 'awaiting_invoice']);
        $package = Setting::findOrFail(self::PKG.$id);
        $this->assertSame(['price' => ['USD' => '800.00']], $this->preview('sibling')['financialAmounts']);
        $this->postJson(self::API, $this->command($this->preview()))->assertOk()->assertJsonPath('data.draftCount', 0);
        $this->assertSame(array_replace($package->value, ['customerId' => 'new']), $package->fresh()->value);
        $this->assertSame(3, Task::where('customer_id', 'new')->count());
        $this->assertSame('awaiting_invoice', $branch->fresh()->status);
        $this->assertSame(0, Invoice::count());
    }

    public function test_finished_unbilled_package_stays_finished_and_bills_the_correct_customer(): void
    {
        $id = $this->package();
        $url = '/api/customer-packages/'.$id;
        $this->postJson($url.'/pricing', ['version' => 1, 'requestId' => (string) Str::uuid(),
            'serviceFee' => '500', 'adFee' => '300'])->assertOk();
        foreach ([self::ROOT, 'sibling'] as $key) {
            $this->patchJson('/api/tasks/'.rawurlencode($key), ['_version' => 1, 'status' => 'completed'])->assertOk();
        }
        $this->postJson($url.'/finish', ['version' => 2, 'requestId' => (string) Str::uuid()])->assertOk();
        $package = Setting::findOrFail(self::PKG.$id);
        $this->postJson(self::API, $this->command($this->preview()))->assertOk();
        $this->assertSame($package->value['finishedAt'], $package->fresh()->value['finishedAt']);
        $this->postJson($url.'/invoice-draft', ['version' => $package->fresh()->version, 'requestId' => (string) Str::uuid()])->assertOk();
        $this->assertSame('new', Invoice::sole()->customer_id);
    }

    private function packageDraft(): Invoice
    {
        $id = $this->package();
        $url = '/api/customer-packages/'.$id;
        $this->postJson($url.'/pricing', ['version' => 1, 'requestId' => (string) Str::uuid(),
            'serviceFee' => '500', 'adFee' => '300'])->assertOk();
        foreach ([self::ROOT, 'sibling'] as $key) {
            $this->patchJson('/api/tasks/'.rawurlencode($key), ['_version' => 1, 'status' => 'completed'])->assertOk();
        }
        $this->postJson($url.'/invoice-draft', ['version' => 2, 'requestId' => (string) Str::uuid()])->assertOk();
        return Invoice::sole();
    }

    private function assertCorrectedAndPost(Invoice $original): void
    {
        $invoice = $original->fresh();
        $this->assertSame('new', $invoice->customer_id);
        $this->assertSame($original->version + 1, $invoice->version);
        $expected = $original->data;
        $expected['customer'] = $expected['finance21']['party'] = 'العميل الصحيح';
        $expected['finance21']['partyId'] = 'new';
        $this->assertSame($expected, $invoice->data);
        $this->patchJson('/api/invoices/'.$invoice->id, ['_version' => $invoice->version,
            'finance21' => ['status' => 'posted'] + $expected['finance21']])->assertOk();
        $this->assertSame('posted', $invoice->fresh()->data['finance21']['status']);
        $preview = $this->getJson(self::API.'?taskId='.rawurlencode(self::ROOT))->assertOk()
            ->assertJsonPath('data.invoiceCount', 1)->json('data');
        $this->postJson(self::API, ['customerId' => 'old', 'customerName' => 'العميل الأول'] + $this->command($preview))->assertConflict();
    }

    public function test_package_draft_requires_confirmation_moves_once_and_remains_postable(): void
    {
        $invoice = $this->packageDraft();
        $preview = $this->preview();
        $this->assertSame(1, $preview['draftCount']);
        $this->assertSame(['draft' => ['USD' => '800.00']], $preview['financialAmounts']);
        $this->postJson(self::API, $this->command($preview))->assertConflict();
        $this->assertSame($invoice->document(), $invoice->fresh()->document());
        $this->assertSame(2, Task::where('customer_id', 'old')->count());
        $package = Setting::findOrFail(self::PKG.$preview['packageId']);
        $this->assertSame('old', $package->value['customerId']);
        $command = ['confirmDrafts' => true] + $this->command($preview);
        $this->postJson(self::API, $command)->assertOk();
        $this->postJson(self::API, $command)->assertOk();
        $this->assertSame(2, Task::where('customer_id', 'new')->count());
        $expected = $package->value;
        $expected['customerId'] = 'new';
        $this->assertSame($expected, $package->fresh()->value);
        $this->assertCorrectedAndPost($invoice);
        $this->getJson('/api/customer-packages/'.$preview['packageId'])->assertOk()->assertJsonPath('data.billingStatus', 'invoiced');
    }

    public function test_paid_package_and_card_funding_are_transferred_as_a_single_operation(): void
    {
        $invoice = $this->packageDraft();
        $this->patchJson('/api/invoices/'.$invoice->id, ['_version' => $invoice->version,
            'finance21' => ['status' => 'posted'] + $invoice->data['finance21']])->assertOk();
        $date = now()->toDateString();
        $this->postJson('/api/cash-accounts', ['id' => 'cash', 'name' => 'صندوق', 'currency' => 'USD',
            'type' => 'cash', 'openingDate' => $date, 'opening' => 0])->assertCreated();
        $this->postJson('/api/payments', ['kind' => 'receipt', 'currency' => 'USD', 'date' => $date,
            'amount' => 1200, 'reference' => 'R1', 'docId' => 'INV:'.$invoice->id, 'accountId' => 'cash'])->assertCreated();
        $cards = '/api/publishing-payment-cards';
        $card = $this->postJson($cards, ['requestId' => 'new-card-123', 'currency' => 'USD', 'openingCents' => 10000,
            'bank' => 'مصرف تجريبي', 'last4' => '4511', 'feeBps' => 520])->assertCreated()->json('data.id');
        PublishingPaymentCards::recordFunding(User::findOrFail('u-mosh_admin'), Task::findOrFail('sibling')->document(),
            ['paymentCardId' => $card, 'paymentFeeBps' => 520, 'currency' => 'USD', 'spentAmount' => '10.00'], 'fund-123');
        $preview = $this->preview();
        $this->assertSame([1, 1, 1], [$preview['invoiceCount'], $preview['paymentCount'], $preview['fundingCount']]);
        $this->assertSame(['posted' => ['USD' => '800.00'], 'paid' => ['USD' => '12.00'],
            'remaining' => ['USD' => '788.00'], 'funding' => ['USD' => '10.00']], $preview['financialAmounts']);
        $this->postJson(self::API, ['confirmFinancial' => true] + $this->command($preview))->assertUnprocessable();
        $this->assertSame('posted', $invoice->fresh()->data['finance21']['status']);
        $command = ['confirmFinancial' => true, 'reason' => 'تصحيح العميل للباقة'] + $this->command($preview);
        // Fail at the very end of the transaction, after the card and task changes.
        $fail = true;
        Invoice::creating(function () use (&$fail) {
            abort_if($fail, 409, 'خطأ تجريبي عند إصدار البديل');
        });
        $this->postJson(self::API, $command)->assertConflict()->assertJsonPath('message', 'خطأ تجريبي عند إصدار البديل');
        $this->assertSame('posted', $invoice->fresh()->data['finance21']['status']);
        $this->assertSame(2, Task::where('customer_id', 'old')->count());
        $this->getJson($cards.'/'.$card)->assertOk()->assertJsonPath('data.balanceCents', 8948)
            ->assertJsonPath('data.entries.0.customerId', 'old')->assertJsonCount(2, 'data.entries');
        $fail = false;
        $this->postJson(self::API, $command)->assertOk();
        $this->postJson(self::API, $command)->assertOk();
        $this->assertSame(2, Invoice::count());
        $this->assertSame('cancelled', $invoice->fresh()->data['finance21']['status']);
        $this->assertSame('old', $invoice->fresh()->customer_id);
        $this->assertSame($command['reason'], $invoice->fresh()->data['finance21']['cancelReason']);
        $issued = Invoice::where('customer_id', 'new')->sole();
        $this->assertSame('posted', $issued->data['finance21']['status']);
        $this->assertSame($invoice->data['finance21']['total'], $issued->data['finance21']['total']);
        $this->assertSame($invoice->id, $issued->data['finance21']['correction']['invoiceId']);
        $this->assertSame(2, Task::where('customer_id', 'new')->count());
        $this->assertSame('new', Setting::findOrFail(self::PKG.$preview['packageId'])->value['customerId']);
        $active = collect(FinanceRules::activePayments())->sole();
        $this->assertSame(['INV:'.$issued->id, 'new', 1200], [$active['docId'], $active['partyId'], $active['amount']]);
        $this->getJson($cards.'/'.$card)->assertOk()->assertJsonPath('data.balanceCents', 8948)
            ->assertJsonPath('data.entries.0.customerId', 'new')->assertJsonCount(4, 'data.entries');
        $this->getJson('/api/customer-packages/'.$preview['packageId'])->assertOk()->assertJsonPath('data.billingStatus', 'invoiced');
    }

    public function test_standalone_approved_draft_keeps_the_signed_price_and_can_be_posted(): void
    {
        $this->task(self::ROOT, ['customerPackageId' => '', 'pricingStatus' => 'approved', 'status' => 'awaiting_invoice',
            'department' => 'المحاسبة', 'employeeState' => 'finished']);
        $price = Setting::create(['id' => '_task_pricing_'.hash('sha256', self::ROOT), 'version' => 1,
            'value' => ['taskId' => self::ROOT, 'final' => ['amount' => '125.00', 'currency' => 'USD']]]);
        $url = '/api/r34/sales-task-billing';
        $review = $this->getJson($url.'?approved=1')->assertOk()->json('data.items.0.reviewKey');
        $this->postJson($url.'/'.rawurlencode(self::ROOT).'/draft',
            ['confirmSale' => true, 'approved' => true, 'reviewKey' => $review])->assertCreated();
        $invoice = Invoice::sole();
        $this->assertSame(self::ROOT, $invoice->data['finance21']['pricedTaskId']);
        $preview = $this->preview();
        $this->assertSame(1, $preview['draftCount']);
        $this->postJson(self::API, ['confirmDrafts' => true] + $this->command($preview))->assertOk();
        $this->assertSame($price->value, $price->fresh()->value);
        $this->assertCorrectedAndPost($invoice);
    }

    public function test_stale_mixed_or_mismatched_draft_and_documents_in_review_block_the_whole_move(): void
    {
        $invoice = $this->packageDraft();
        $preview = $this->preview();
        $command = ['confirmDrafts' => true] + $this->command($preview);
        $invoice->increment('version');
        $this->postJson(self::API, $command)->assertConflict();
        $this->task('outside');
        $data = $invoice->data;
        foreach ([['taskIds' => [self::ROOT, 'sibling', 'outside']], ['taskIds' => [self::ROOT]], ['taskIds' => [self::ROOT, self::ROOT]],
            ['partyId' => 'new'], ['status' => 'review']] as $change) {
            $invoice->update(['data' => ['finance21' => $change + $data['finance21']] + $data]);
            $this->getJson(self::API.'?taskId=sibling')->assertConflict();
        }
        $invoice->update(['data' => $data]);
        $other = Task::findOrFail('outside');
        $other->update(['data' => ['finance21InvoiceId' => 'INV:'.$invoice->id] + $other->data]);
        $this->getJson(self::API.'?taskId=sibling')->assertConflict();
        $other->update(['data' => array_diff_key($other->data, ['finance21InvoiceId' => true])]);
        $this->preview('sibling');
        Invoice::create(['id' => 'duplicate', 'data' => $data, 'customer_id' => 'old', 'version' => 1]);
        $this->getJson(self::API.'?taskId=sibling')->assertConflict();
        $this->assertSame('old', Setting::findOrFail(self::PKG.$preview['packageId'])->value['customerId']);
        $this->assertSame(3, Task::where('customer_id', 'old')->count());
        $this->assertFalse(AuditEvent::where('action', 'correct-customer')->exists());
    }

    public function test_closing_the_period_after_preview_prevents_draft_and_package_changes(): void
    {
        $invoice = $this->packageDraft();
        $preview = $this->preview();
        Setting::updateOrCreate(['id' => 'finance'], ['value' => ['lockedThrough' => $invoice->data['finance21']['date']]]);
        $this->postJson(self::API, ['confirmDrafts' => true] + $this->command($preview))->assertUnprocessable();
        $this->assertSame($invoice->document(), $invoice->fresh()->document());
        $this->assertSame('old', Setting::findOrFail(self::PKG.$preview['packageId'])->value['customerId']);
        $this->assertSame(2, Task::where('customer_id', 'old')->count());
    }

    public function test_cancelled_invoice_is_left_with_original_customer_without_confirmation(): void
    {
        $invoice = $this->packageDraft();
        $this->patchJson('/api/invoices/'.$invoice->id, ['_version' => $invoice->version,
            'finance21' => ['status' => 'cancelled', 'cancelReason' => 'أُلغيت المسودة'] + $invoice->data['finance21']])->assertOk();
        $invoice->refresh();
        $preview = $this->preview();
        $this->assertSame(0, $preview['draftCount']);
        $this->postJson(self::API, $this->command($preview))->assertOk();
        $this->assertSame($invoice->document(), $invoice->fresh()->document());
        $this->assertSame('old', $invoice->fresh()->customer_id);
        $this->assertSame(2, Task::where('customer_id', 'new')->count());
    }
}
