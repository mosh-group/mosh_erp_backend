<?php

namespace Tests\Feature;

use App\Models\{AuditEvent, Customer, Employee, Quotation, Setting, User};
use App\Support\{Money, QuotationAmounts, SalesCustomerAssignments};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class SalesQuotationReviewTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/sales/quotation-review';
    private const QUOTES = '/api/quotations';
    private const ID = 'QUOTE/fixture';
    private const PATH = self::QUOTES.'/QUOTE%2Ffixture';
    private const ITEM = ['type' => 'product', 'product' => 'Custom service',
        'price' => 100, 'qty' => 2, 'discount' => 0, 'tax' => 0];
    private const DRAFT = [
        'id' => self::ID, 'number' => 'S00001', 'customerId' => 'C1', 'customer' => 'Client',
        'title' => 'Offer', 'status' => 'draft', 'quoteBuilder' => ['currency' => 'USD'],
        'lines' => [self::ITEM],
    ];

    private User $manager;
    private User $first;
    private User $second;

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
        $this->manager = $this->account('manager', 'role_manager');
        Setting::findOrFail('department-managers')->update(['value' => ['المبيعات' => 'manager']]);
        $this->first = $this->account('rep1');
        $this->second = $this->account('rep2');
        Customer::create(['id' => 'C1', 'data' => ['name' => 'Client'], 'version' => 1]);
        SalesCustomerAssignments::save($this->manager, [
            'customerId' => 'C1', 'employeeIds' => ['rep1', 'rep2'], 'version' => 0,
        ]);
        $this->login($this->first);
    }

    private function account(string $id, string $role = 'role_employee'): User
    {
        Employee::create(['id' => $id, 'department' => 'المبيعات',
            'data' => ['name' => $id, 'department' => 'المبيعات', 'active' => true]]);
        return User::create(['id' => 'account-'.$id, 'username' => $id, 'employee_id' => $id,
            'name' => $id, 'password' => 'Fixture-only12!', 'role_id' => $role,
            'department' => 'المبيعات', 'active' => true, 'must_change' => false,
            'auth_version' => 1, 'version' => 1, 'data' => []]);
    }

    private function login(User $user): void
    {
        $this->actingAs($user)->withSession(['auth_version' => 1, 'last_activity' => now()->timestamp]);
    }

    private function draft(array $overrides = []): void
    {
        $this->postJson(self::QUOTES, $overrides + self::DRAFT)->assertCreated()
            ->assertJsonPath('data._version', 1)->assertJsonPath('data.status', 'draft');
    }

    private function review(string $action, int $version, ?string $note = null): TestResponse
    {
        $data = ['id' => self::ID, 'version' => $version, 'action' => $action];
        if ($note !== null) $data['note'] = $note;
        return $this->postJson(self::API, $data);
    }

    private function reviewNotices(): array
    {
        return collect($this->getJson('/api/r19/notifications')->assertOk()->json('data.items'))
            ->where('type', 'sales-quotation-review')->values()->all();
    }

    public function test_review_notifications_follow_the_current_action_with_independent_read_receipts(): void
    {
        $this->freezeTime();
        $this->draft();
        $this->review('submit', 1, 'Private note')->assertOk();
        $this->assertSame([], $this->reviewNotices());
        $this->login($this->manager);
        $notices = $this->reviewNotices();
        $this->assertCount(1, $notices);
        $notice = $notices[0];
        $this->assertSame(self::ID, $notice['sourceId']);
        $this->assertSame(['state' => 'pending', 'number' => 'S00001'], $notice['details']);
        $this->assertStringContainsString('S00001', $notice['title']);
        foreach (['Client', 'Private note', 'Offer', 'Custom service', 'price'] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, json_encode($notice));
        }
        $this->postJson('/api/r19/notifications/'.$notice['id'].'/acknowledge', ['requestId' => 'review-read-01'])->assertOk();
        $this->patchJson(self::PATH, ['_version' => 2, 'lines' => [['price' => 125] + self::ITEM]])->assertOk();
        $this->assertNotEmpty($this->reviewNotices()[0]['readAt']);
        $this->review('return', 3, 'Private reason')->assertOk();
        $this->assertSame([], $this->reviewNotices());
        $this->login($this->second);
        $this->assertSame([], $this->reviewNotices());
        $this->login($this->first);
        $returned = $this->reviewNotices();
        $this->assertSame('returned', $returned[0]['details']['state']);
        $this->assertStringNotContainsString('Private reason', json_encode($returned));
        $this->review('submit', 4)->assertOk();
        $this->assertSame([], $this->reviewNotices());
        $this->login($this->manager);
        $new = $this->reviewNotices();
        $this->assertCount(1, $new);
        $this->assertNotSame($notice['id'], $new[0]['id']);
        $this->assertEmpty($new[0]['readAt'] ?? null);
        $this->review('approve', 5)->assertOk();
        $this->assertSame([], $this->reviewNotices());
        $this->login($this->second);
        $this->assertSame([], $this->reviewNotices());
        $this->login($this->first);
        $this->assertSame('approved', $this->reviewNotices()[0]['details']['state']);
        $this->patchJson(self::PATH, ['_version' => 6, 'status' => 'order'])->assertOk();
        $this->assertSame([], $this->reviewNotices());
    }

    public function test_review_notifications_recheck_manager_and_customer_assignment_even_on_receipts(): void
    {
        $this->draft();
        $this->review('submit', 1)->assertOk();
        $this->login($this->manager);
        $pending = $this->reviewNotices()[0];
        Setting::findOrFail('department-managers')->update(['value' => ['المبيعات' => 'rep2']]);
        $this->postJson('/api/r19/notifications/'.$pending['id'].'/acknowledge', ['requestId' => 'review-stale-01'])
            ->assertNotFound();
        $this->assertSame([], $this->reviewNotices());
        Setting::findOrFail('department-managers')->update(['value' => ['المبيعات' => 'manager']]);
        $this->review('approve', 2)->assertOk();
        $this->login($this->first);
        $decision = $this->reviewNotices()[0];
        $receipt = '/api/r19/notifications/'.$decision['id'].'/acknowledge';
        $this->postJson($receipt, ['requestId' => 'review-read-02'])->assertOk();
        SalesCustomerAssignments::save($this->manager, [
            'customerId' => 'C1', 'employeeIds' => ['rep2'], 'version' => 1,
        ]);
        $this->postJson($receipt, ['requestId' => 'review-read-02'])->assertNotFound();
        $this->postJson($receipt, ['requestId' => 'review-stale-02'])->assertNotFound();
        $this->assertSame([], $this->reviewNotices());
    }

    public function test_manager_reviews_the_latest_price_and_both_assigned_reps_can_use_the_approved_offer(): void
    {
        $this->draft();
        $this->review('submit', 1)->assertOk()
            ->assertJsonPath('data.quotation.salesReview.state', 'pending')
            ->assertJsonPath('data.quotation._version', 2);
        $this->login($this->second);
        $this->patchJson(self::PATH, ['_version' => 2, 'title' => 'Another shift'])->assertForbidden();
        $this->review('authorize-output', 2)->assertForbidden();
        $this->login($this->manager);
        $this->patchJson(self::PATH, ['_version' => 2, 'lines' => [['price' => 125] + self::ITEM]])
            ->assertOk()->assertJsonPath('data.salesReview.state', 'pending');
        $this->review('approve', 2)->assertConflict();
        $this->review('approve', 3)->assertOk()
            ->assertJsonPath('data.quotation._version', 4)
            ->assertJsonPath('data.quotation.status', 'draft')
            ->assertJsonPath('data.quotation.lines.0.price', 125)
            ->assertJsonPath('data.quotation.salesReview.state', 'approved')
            ->assertJsonPath('data.quotation.salesReview.byId', $this->manager->id)
            ->assertJsonStructure(['data' => ['quotation' => ['salesReview' => ['by', 'at']]]]);
        $this->review('approve', 3)->assertConflict();
        foreach ([$this->first, $this->second] as $actor) {
            $this->login($actor);
            $this->review('authorize-output', 3)->assertConflict();
            $this->review('authorize-output', 4)->assertOk();
        }
        $this->patchJson(self::PATH, ['_version' => 4, 'status' => 'order'])->assertOk()
            ->assertJsonPath('data.status', 'order')->assertJsonPath('data.salesReview.state', 'approved');
        $this->assertSame(1, AuditEvent::where(['record_id' => self::ID, 'actor_id' => $this->manager->id,
            'action' => 'approve'])->count());
    }

    public function test_return_requires_a_reason_and_allows_another_shift_to_revise_and_resubmit(): void
    {
        $this->draft();
        $this->review('submit', 1)->assertOk();
        $this->login($this->manager);
        $this->review('return', 2, '   ')->assertUnprocessable();
        $this->review('return', 2, 'Check quantity')->assertOk()
            ->assertJsonPath('data.quotation.salesReview.state', 'returned')
            ->assertJsonPath('data.quotation.salesReview.note', 'Check quantity');
        $this->login($this->second);
        $this->review('authorize-output', 3)->assertForbidden();
        $this->patchJson(self::PATH, ['_version' => 3, 'lines' => [['qty' => 4] + self::ITEM]])->assertOk();
        $this->review('submit', 4)->assertOk();
        $this->login($this->manager);
        $this->review('return', 5, 'Check date')->assertOk();
        $this->login($this->first);
        $this->review('submit', 6)->assertOk();
        $this->login($this->manager);
        $this->review('approve', 7)->assertOk()->assertJsonPath('data.quotation.lines.0.qty', 4);
        $events = AuditEvent::where('record_id', self::ID);
        $this->assertSame(3, (clone $events)->where('action', 'submit')->count());
        $this->assertSame(2, (clone $events)->where('action', 'return')->count());
    }

    public function test_generic_updates_transactions_and_email_cannot_skip_a_manager_decision(): void
    {
        Mail::spy();
        $this->postJson(self::QUOTES, ['status' => 'order'] + self::DRAFT)->assertForbidden();
        $this->draft();
        $this->review('authorize-output', 1)->assertForbidden();
        $this->patchJson(self::PATH, ['_version' => 1, 'status' => 'order'])->assertForbidden();
        $this->postJson('/api/transactions', ['operations' => [
            ['action' => 'update', 'resource' => 'quotations', 'id' => self::ID, 'version' => 1,
                'data' => ['title' => 'Should roll back']],
            ['action' => 'update', 'resource' => 'quotations', 'id' => self::ID, 'version' => 2,
                'data' => ['salesReview' => ['state' => 'approved', 'byId' => $this->manager->id]]],
        ]], ['Idempotency-Key' => 'quote-forged-review'])->assertForbidden();
        $this->login($this->manager);
        $this->postJson(self::PATH.'/email', ['_version' => 1, 'to' => 'client@example.com',
            'subject' => 'Draft', 'body' => 'Not approved'], ['Idempotency-Key' => 'quote-draft-email'])
            ->assertForbidden();
        Mail::shouldNotHaveReceived('raw');
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('data.title', 'Offer')
            ->assertJsonPath('data._version', 1);
    }

    public function test_only_primary_sales_manager_can_approve_even_with_generic_approval_grants(): void
    {
        $this->draft();
        $this->review('submit', 1)->assertOk();
        $this->second->update(['data' => ['moduleOverrides' => ['sales' => ['approve' => true]]]]);
        foreach ([$this->first, $this->second->fresh(), $this->account('admin', 'role_admin')] as $user) {
            $this->login($user);
            $this->review('approve', 2)->assertForbidden();
            $this->review('return', 2, 'Not your decision')->assertForbidden();
        }
        $this->login($this->manager);
        $this->review('approve', 2)->assertOk();
    }

    public function test_revocation_blocks_a_still_open_quote_and_keeps_the_other_rep_authorized(): void
    {
        $this->draft();
        $this->review('submit', 1)->assertOk();
        $this->login($this->manager);
        $this->review('approve', 2)->assertOk();
        $this->login($this->first);
        $this->review('authorize-output', 3)->assertOk();
        SalesCustomerAssignments::save($this->manager, [
            'customerId' => 'C1', 'employeeIds' => ['rep2'], 'version' => 1,
        ]);
        $this->review('authorize-output', 3)->assertForbidden();
        $this->patchJson(self::PATH, ['_version' => 3, 'status' => 'order'])->assertForbidden();
        $this->login($this->second);
        $this->review('authorize-output', 3)->assertOk();
    }

    public function test_a_disabled_manager_does_not_leave_reps_with_an_unreviewable_pending_offer(): void
    {
        $this->draft();
        $this->manager->update(['active' => false]);
        $this->review('submit', 1)->assertUnprocessable();
        $this->assertSame(1, Quotation::findOrFail(self::ID)->version);
        $this->manager->update(['active' => true]);
        $this->review('submit', 1)->assertOk();
    }

    public function test_explicit_print_denial_still_applies_to_an_approved_offer(): void
    {
        $this->draft();
        $this->review('submit', 1)->assertOk();
        $this->login($this->manager);
        $this->review('approve', 2)->assertOk();
        $this->first->update(['data' => ['moduleOverrides' => ['sales' => ['print' => false]]]]);
        $this->login($this->first->fresh());
        $this->getJson(self::PATH)->assertOk();
        $this->review('authorize-output', 3)->assertForbidden();
        $this->login($this->second);
        $this->review('authorize-output', 3)->assertOk();
    }

    public function test_manager_can_approve_directly_but_repricing_or_copying_cannot_carry_approval(): void
    {
        $this->login($this->manager);
        $this->draft();
        $review = $this->review('approve', 1)->assertOk()->json('data.quotation.salesReview');
        $this->login($this->first);
        $this->postJson(self::QUOTES, ['id' => 'copy', 'number' => 'S00002', 'salesReview' => $review] + self::DRAFT)
            ->assertForbidden();
        $this->patchJson(self::PATH, ['_version' => 2, 'status' => 'order',
            'lines' => [['price' => 20] + self::ITEM]])->assertForbidden();
        $this->patchJson(self::PATH, ['_version' => 2, 'lines' => [['price' => 20] + self::ITEM]])
            ->assertOk()->assertJsonPath('data.salesReview.state', 'draft');
        $this->review('authorize-output', 3)->assertForbidden();
        $this->review('submit', 3)->assertOk();
    }

    public function test_only_preexisting_sales_orders_retain_legacy_output_rights(): void
    {
        Quotation::create(['id' => self::ID, 'customer_id' => 'C1', 'version' => 5,
            'data' => ['status' => 'order'] + self::DRAFT]);
        $this->review('authorize-output', 5)->assertOk();
        $this->assertSame(5, Quotation::findOrFail(self::ID)->version);
    }

    public function test_a_commercial_reference_is_text_even_when_it_looks_like_a_number(): void
    {
        $this->login($this->manager);
        $this->draft(['customerReference' => '001']);
        $this->review('approve', 1)->assertOk();
        $this->login($this->first);
        $this->patchJson(self::PATH, ['_version' => 2, 'customerReference' => '1'])
            ->assertOk()->assertJsonPath('data.salesReview.state', 'draft');
        $this->review('authorize-output', 3)->assertForbidden();
    }

    public function test_discounts_are_fixed_amounts_on_the_line_or_total_with_server_derived_rates(): void
    {
        $this->draft(['discountMode' => 'line', 'lines' => [
            ['discountAmount' => 25, 'discount' => 99] + self::ITEM, self::ITEM,
        ]]);
        $quote = Quotation::findOrFail(self::ID)->data;
        $this->assertEquals(12.5, $quote['lines'][0]['discount']);
        $this->assertEquals(0, $quote['lines'][1]['discount']);
        $this->patchJson(self::PATH, ['_version' => 1, 'discountMode' => 'total', 'discountTotal' => 40,
            'lines' => [self::ITEM, self::ITEM]])->assertOk();
        $quote = Quotation::findOrFail(self::ID)->data;
        $this->assertEquals(10, $quote['lines'][0]['discount']);
        $this->assertEquals(10, $quote['lines'][1]['discount']);
        $this->review('submit', 2)->assertOk();
    }

    public function test_fully_discounted_offer_cannot_be_approved_until_the_total_can_be_invoiced(): void
    {
        $this->draft(['discountMode' => 'total', 'discountTotal' => 200]);
        $this->review('submit', 1)->assertUnprocessable();
        $this->login($this->manager);
        $this->review('approve', 1)->assertUnprocessable();
        $this->patchJson(self::PATH, ['_version' => 1, 'discountTotal' => 199.99])->assertOk();
        $this->review('approve', 2)->assertOk();
    }

    public function test_invalid_discounts_and_missing_service_rows_cannot_enter_review(): void
    {
        foreach ([-1, 201] as $amount) {
            $this->postJson(self::QUOTES, ['discountMode' => 'line',
                'lines' => [['discountAmount' => $amount] + self::ITEM]] + self::DRAFT)->assertUnprocessable();
            $this->postJson(self::QUOTES, ['discountMode' => 'total', 'discountTotal' => $amount] + self::DRAFT)
                ->assertUnprocessable();
        }
        $this->postJson(self::QUOTES, ['discountMode' => 'total', 'discountTotal' => 10,
            'lines' => [['discountAmount' => 5] + self::ITEM]] + self::DRAFT)->assertUnprocessable();
        $this->draft(['lines' => [['type' => 'note', 'description' => 'No service']]]);
        $this->review('submit', 1)->assertUnprocessable();
        $this->assertSame(1, Quotation::findOrFail(self::ID)->version);
    }

    public function test_draft_may_omit_currency_but_submit_and_direct_approval_require_it(): void
    {
        $this->draft(['quoteBuilder' => ['currency' => '']]);
        $this->review('submit', 1)->assertUnprocessable();
        $this->login($this->manager);
        $this->review('approve', 1)->assertUnprocessable();
        $this->assertSame(1, Quotation::findOrFail(self::ID)->version);
    }

    public function test_invoice_preserves_the_last_cent_of_a_fixed_discount_and_taxes_only_the_net_amount(): void
    {
        $quote = ['discountMode' => 'total', 'discountTotal' => 0.01,
            'lines' => [
                ['price' => 100000, 'qty' => 1, 'tax' => 10] + self::ITEM,
                ['type' => 'note', 'description' => 'Not a billable service'],
                ['price' => 100000, 'qty' => 1, 'tax' => 10] + self::ITEM,
            ]] + self::DRAFT;
        $totals = Money::totals(QuotationAmounts::invoiceLines($quote, 'USD'), 'USD');
        $this->assertCount(2, $totals['lines']);
        $this->assertSame(19999999, $totals['net']);
        $this->assertSame(22000000 - 1, $totals['total']);

        $quote['discountTotal'] = 2500;
        $totals = Money::totals(QuotationAmounts::invoiceLines($quote, 'USD'), 'USD');
        $this->assertSame(19750000, $totals['net']);
        $this->assertSame(1975000, $totals['tax']);
    }
}
