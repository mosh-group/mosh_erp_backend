<?php

namespace Tests\Feature;

use App\Models\{AuditEvent, Customer, Invoice, JournalEntry, Payment, Setting, Task, User};
use App\Support\{FinanceRules, JournalRules, TaskPricing, TaskQueueTransfer};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class InvoiceCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private const BILLING = '/api/r34/sales-task-billing';
    private const REASON = 'تصحيح بيانات الفاتورة';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Customer::create(['id' => 'client', 'version' => 1, 'data' => ['name' => 'عميل']]);
        $admin = User::create(['id' => 'u-admin', 'name' => 'الإدارة', 'username' => 'mosh_admin',
            'password' => 'Test-only-password-123!', 'role_id' => 'app_programmer', 'department' => 'الإدارة',
            'is_root' => true, 'active' => true, 'must_change' => false, 'auth_version' => 1, 'data' => []]);
        $this->assertTrue(TaskQueueTransfer::canManageStore($admin));
        $this->actingAs($admin)->withSession(['auth_version' => 1, 'last_activity' => time()]);
    }

    private function invoice(string $status = 'posted'): Invoice
    {
        $date = today()->toDateString();
        $this->postJson('/api/invoices', ['id' => 'first', 'number' => 'INV-1', 'customer' => 'عميل',
            'finance21' => ['status' => 'draft', 'currency' => 'USD', 'date' => $date, 'dueDate' => $date,
                'partyId' => 'client', 'notes' => 'الأصل', 'lines' => [['name' => 'خدمة', 'qty' => 1, 'price' => '25.00']]]])
            ->assertCreated();
        $invoice = Invoice::sole();
        $this->change($invoice, ['status' => $status])->assertOk();
        return $invoice->fresh();
    }

    private function change(Invoice $invoice, array $changes): TestResponse
    {
        return $this->patchJson('/api/invoices/'.$invoice->id, ['_version' => $invoice->version,
            'finance21' => $changes + $invoice->data['finance21']]);
    }

    /** The accounting screen saves both the Arabic status label and the complete document in one batch. */
    private function cancelFromAccounting(Invoice $invoice): TestResponse
    {
        $finance = ['status' => 'cancelled', 'cancelledAt' => now()->toISOString(), 'cancelledBy' => 'واجهة المستخدم',
            'cancelReason' => self::REASON] + $invoice->data['finance21'];
        return $this->postJson('/api/transactions', ['operations' => [['resource' => 'invoices', 'action' => 'update',
            'id' => $invoice->id, 'version' => $invoice->version, 'data' => ['status' => 'ملغاة', 'finance21' => $finance]]]],
            ['Idempotency-Key' => 'cancel-invoice-'.$invoice->id]);
    }

    public function test_posted_invoice_can_only_be_cancelled_with_a_reason_and_an_immutable_reversal(): void
    {
        $invoice = $this->invoice();
        $original = JournalEntry::sole();
        $cancel = ['status' => 'cancelled', 'cancelReason' => self::REASON];
        $this->change($invoice, ['notes' => 'تعديل مباشر'])->assertUnprocessable();
        $this->change($invoice, ['status' => 'cancelled', 'cancelReason' => '   '])->assertUnprocessable();
        $this->change($invoice, $cancel + ['notes' => 'تعديل أثناء الإلغاء'])->assertUnprocessable();
        $this->patchJson('/api/invoices/first', ['_version' => $invoice->version, 'number' => 'INV-X',
            'finance21' => $cancel + $invoice->data['finance21']])->assertUnprocessable();
        $this->assertSame($invoice->document(), $invoice->fresh()->document());
        $this->cancelFromAccounting($invoice)->assertOk();
        $cancelled = $invoice->fresh();
        $document = $cancelled->data['finance21'];
        $this->assertSame('الإدارة', $document['cancelledBy']);
        $this->assertNotEmpty($document['cancelledAt']);
        unset($document['cancelledBy'], $document['cancelledAt']);
        $this->assertEquals($cancel + $invoice->data['finance21'], $document);
        $this->assertSame($original->document(), $original->fresh()->document());
        $reversal = JournalEntry::where('data->key', 'CANCEL:INV:first')->sole()->data;
        $this->assertSame('DOC:INV:first', $reversal['source']['reversalOf']);
        $this->assertSame(self::REASON, $reversal['memo']);
        $this->assertSame(array_column($original->data['lines'], 'debit'), array_column($reversal['lines'], 'credit'));
        $audit = AuditEvent::where('resource', 'invoices')->where('after_data->finance21->status', 'cancelled')->sole();
        $this->assertSame($invoice->data['finance21'], $audit->before_data['finance21']);
        $this->change($cancelled, ['cancelReason' => 'تعديل السبب'])->assertUnprocessable();
        $this->patchJson('/api/customers/client', ['_version' => 1, 'name' => 'اسم جديد'])->assertOk();
        $this->assertSame($cancelled->document(), $cancelled->fresh()->document());
    }

    public function test_cancellation_of_an_invoice_in_review_uses_the_note_without_posting(): void
    {
        $invoice = $this->invoice('review');
        $this->cancelFromAccounting($invoice)->assertOk();
        $this->assertSame(self::REASON, $invoice->fresh()->data['finance21']['decisionReason']);
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_returning_a_reviewed_invoice_to_draft_before_cancellation_does_not_post_it(): void
    {
        $invoice = $this->invoice('review');
        $this->change($invoice, ['status' => 'draft', 'decisionReason' => 'بيانات ناقصة',
            'approvedAt' => now()->toISOString(), 'approvedBy' => 'واجهة المستخدم'])->assertOk();
        $this->cancelFromAccounting($invoice->fresh())->assertOk();
        $this->assertSame('بيانات ناقصة', $invoice->fresh()->data['finance21']['decisionReason']);
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_accounting_locks_and_active_receipts_still_block_the_primary_admin(): void
    {
        $invoice = $this->invoice();
        $cancel = ['status' => 'cancelled', 'cancelReason' => self::REASON];
        $date = today()->toDateString();
        $lock = Setting::updateOrCreate(['id' => 'finance'], ['value' => ['lockedThrough' => $date]]);
        $this->change($invoice, $cancel)->assertUnprocessable()->assertJsonPath('message', 'الفترة المالية مقفلة.');
        $lock->update(['value' => ['lockedThrough' => '']]);
        $this->postJson('/api/cash-accounts', ['id' => 'cash', 'name' => 'صندوق', 'currency' => 'USD',
            'type' => 'cash', 'openingDate' => $date, 'opening' => 0])->assertCreated();
        $this->postJson('/api/payments', ['kind' => 'receipt', 'currency' => 'USD', 'date' => $date,
            'amount' => 100, 'reference' => 'R1', 'docId' => 'INV:first', 'accountId' => 'cash'])->assertCreated();
        $this->change($invoice, $cancel)->assertUnprocessable()->assertJsonPath('message', 'اعكس التسديد قبل الإلغاء.');
        $this->assertSame($invoice->document(), $invoice->fresh()->document());
    }

    private function pricedDraft(): Invoice
    {
        $review = $this->getJson(self::BILLING.'?approved=1')->assertOk()->json('data.items.0.reviewKey');
        $response = $this->postJson(self::BILLING.'/priced/draft',
            ['confirmSale' => true, 'approved' => true, 'reviewKey' => $review])->assertCreated();
        return Invoice::findOrFail($response->json('data.invoice.id'));
    }

    private function pricedTask(): Task
    {
        $task = Task::create(['id' => 'priced', 'customer_id' => 'client', 'department' => 'المحاسبة',
            'status' => 'awaiting_invoice', 'version' => 1, 'data' => ['id' => 'priced', 'department' => 'المحاسبة',
                'title' => 'تصميم', 'customer' => 'عميل', 'customerId' => 'client', 'status' => 'awaiting_invoice',
                'employeeState' => 'finished', 'pricingStatus' => 'approved']]);
        Setting::create(['id' => '_task_pricing_'.hash('sha256', 'priced'), 'version' => 1,
            'value' => ['taskId' => 'priced', 'final' => ['amount' => '125.00', 'currency' => 'USD']]]);
        return $task;
    }

    public function test_a_priced_task_can_be_billed_again_after_cancellation_until_archived(): void
    {
        $task = $this->pricedTask();
        $first = $this->pricedDraft();
        $this->change($first, ['status' => 'posted'])->assertOk();
        $cancel = ['status' => 'cancelled', 'cancelReason' => self::REASON];
        $task->update(['data' => ['finance21InvoiceId' => 'INV:'.$first->id] + $task->data]);
        $this->change($first->refresh(), $cancel)->assertOk();
        $second = $this->pricedDraft();
        $this->assertNotSame($first->id, $second->id);
        $this->change($second, ['status' => 'posted'])->assertOk();
        $this->assertSame(['priced' => 'INV:'.$second->id], TaskPricing::postedInvoices(['priced']));
        $this->assertSame(self::REASON, $first->fresh()->data['finance21']['cancelReason']);
        $task->update(['status' => 'archived_invoiced', 'data' => ['status' => 'archived_invoiced',
            'finance21InvoiceId' => 'INV:'.$second->id] + $task->data]);
        $this->change($second->refresh(), $cancel)->assertUnprocessable()->assertJsonPath('message', 'الفاتورة مرتبطة بمهمة مؤرشفة.');
    }

    public function test_reassigning_paid_work_reissues_only_live_receipts_and_keeps_the_bank_and_journals_balanced(): void
    {
        $this->freezeTime();
        $task = $this->pricedTask();
        $draft = $this->pricedDraft();
        $this->change($draft, ['status' => 'posted'])->assertOk();
        $invoice = $draft->fresh();
        $oldDoc = 'INV:'.$invoice->id;
        $date = today()->toDateString();
        $after = ['customerId' => 'second', 'customer' => 'العميل الصحيح'];
        Customer::create(['id' => 'second', 'version' => 1, 'data' => ['name' => $after['customer']]]);
        foreach (['bank', 'other'] as $id) {
            $this->postJson('/api/cash-accounts', ['id' => $id, 'name' => $id, 'currency' => 'USD',
                'type' => 'bank', 'openingDate' => $date, 'opening' => 0])->assertCreated();
        }
        $api = '/api/task-customer-correction';
        $stale = $this->getJson($api.'?taskId=priced')->assertOk()->assertJsonPath('data.paymentCount', 0)
            ->json('data.previewKey');
        foreach (['p1' => 3500, 'p2' => 9000] as $key => $amount) {
            $this->postJson('/api/payments', ['id' => $key, 'kind' => 'receipt', 'currency' => 'USD', 'date' => $date,
                'amount' => $amount, 'reference' => $key, 'docId' => $oldDoc, 'accountId' => 'bank'])->assertCreated();
        }
        $this->postJson('/api/payments', ['kind' => 'transfer', 'currency' => 'USD', 'date' => $date, 'amount' => 12500,
            'reference' => 'spent', 'accountId' => 'bank', 'toAccountId' => 'other'])->assertCreated();
        $this->travel(1)->day();
        $this->withSession(['last_activity' => now()->getTimestamp()]);
        $preview = $this->getJson($api.'?taskId=priced')->assertOk()->assertJsonPath('data.paymentCount', 2)
            ->assertJsonPath('data.financialAmounts.posted.USD', '125.00')
            ->assertJsonPath('data.financialAmounts.paid.USD', '125.00')
            ->assertJsonPath('data.financialAmounts.remaining.USD', '0.00')
            ->assertJsonPath('data.invoiceCount', 1)->json('data.previewKey');
        $this->assertNotSame($stale, $preview);
        $originals = JournalEntry::all();
        $command = ['requestId' => 'customer-invoice-1', 'taskId' => 'priced', 'customerId' => $after['customerId'],
            'customerName' => $after['customer'], 'confirmFinancial' => true, 'reason' => self::REASON, 'previewKey' => $preview];
        $this->postJson($api, ['previewKey' => $stale] + $command)->assertConflict();
        $this->assertSame($invoice->document(), $invoice->fresh()->document());
        $this->postJson($api, $command)->assertOk()->assertJsonPath('data.paymentCount', 2);
        $this->postJson($api, $command)->assertOk();
        $this->assertSame('second', $task->fresh()->customer_id);
        $new = Invoice::where('data->finance21->status', 'posted')->sole();
        $newDoc = 'INV:'.$new->id;
        $this->assertSame([$newDoc], array_values(TaskPricing::postedInvoices(['priced'])));
        $this->assertSame('cancelled', $invoice->fresh()->data['finance21']['status']);
        $this->assertSame('client', $invoice->fresh()->customer_id);
        $this->assertSame('second', $new->customer_id);
        $this->assertSame($invoice->id, $new->data['finance21']['correction']['invoiceId']);
        $this->assertSame(0, FinanceRules::remaining(FinanceRules::document($newDoc)));
        $this->assertSame(2, Payment::where('data->kind', 'reversal')->count());
        $live = collect(FinanceRules::activePayments())->where('kind', 'receipt');
        $this->assertSame(12500, $live->sum('amount'));
        $this->assertTrue($live->every(fn ($p) => $p['accountId'] === 'bank' && $p['partyId'] === 'second'
            && $p['docId'] === $newDoc && $p['date'] === today()->toDateString()));
        foreach ($originals as $entry) $this->assertSame($entry->document(), $entry->fresh()->document());
        $entries = JournalRules::expected();
        $this->assertCount(count($entries), JournalEntry::all());
        foreach (['CASH:bank', 'customer:client', 'customer:second'] as $account) {
            $lines = collect($entries)->pluck('lines')->flatten(1)
                ->filter(fn ($line) => in_array($account, [$line['account'], $line['party']], true));
            $this->assertGreaterThan(0, $lines->sum('debit'));
            $this->assertSame($lines->sum('debit'), $lines->sum('credit'));
        }
    }
}
