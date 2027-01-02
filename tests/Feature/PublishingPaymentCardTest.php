<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Setting, Task, User};
use App\Support\{Audit, PublishingPaymentCards};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PublishingPaymentCardTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/publishing-payment-cards';
    private const CARD = ['bank' => 'بنك الاختبار', 'last4' => '0017', 'currency' => 'USD',
        'openingCents' => 10000, 'requestId' => 'card-test-opening'];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        foreach (['admin' => 'الإدارة', 'manager' => 'النشر', 'publisher' => 'النشر',
            'accounts' => 'المحاسبة', 'other' => 'التسويق'] as $id => $department) {
            Employee::create(['id' => $id, 'status' => 'active', 'department' => $department,
                'data' => ['name' => $id, 'department' => $department, 'employmentStatus' => 'active', 'active' => true]]);
            User::create(['id' => 'U-'.$id, 'name' => $id, 'username' => 'test_'.$id, 'password' => 'Card-fixture-pass-123!',
                'role_id' => match ($id) {'admin' => 'role_admin', 'manager' => 'role_manager', default => 'role_employee'},
                'employee_id' => $id, 'department' => $department, 'active' => true, 'is_root' => false,
                'must_change' => false, 'auth_version' => 1, 'version' => 1,
                'data' => ['moduleOverrides' => [User::departmentApp($department) => [
                    'view' => true, 'details' => true, 'list' => $id !== 'publisher',
                ]]]]);
        }
        Setting::findOrFail('department-managers')->update(['value' => ['النشر' => 'manager']]);
    }

    private function signIn(string $id): void
    {
        $this->actingAs(User::findOrFail('U-'.$id))->withSession(['auth_version' => 1, 'last_activity' => time()]);
    }

    private function publication(string $tx, string $id, string $at, string $amount, string $currency = 'USD',
        string $flow = 'followUp'): array
    {
        $publisher = User::findOrFail('U-publisher');
        $before = ['id' => $id, 'department' => 'النشر', $flow => [
            'stage' => $flow === 'followUp' ? 'routed' : 'publishing', 'publisherId' => 'publisher',
        ]];
        $after = ['id' => $id, 'taskNo' => 'TASK/'.$id, 'title' => 'إعلان', 'department' => 'التسويق',
            $flow => ['stage' => 'published', 'spentAmount' => $amount, 'currency' => $currency,
                'publishedAt' => $at, 'publishedBy' => $publisher->id, 'publisherId' => 'publisher',
                'publisherName' => $publisher->name]];
        Audit::record($publisher, 'tasks', 'tasks', $id, 'update', $before, $after, $tx);
        return $after;
    }

    private function historicalCard(string $token): array
    {
        return ['feeBps' => 520, 'historyToken' => $token, 'requestId' => 'import-history']
            + array_diff_key(self::CARD, ['openingCents' => true]);
    }

    private function cardForPublisher(int $opening = 0): string
    {
        foreach (['A' => 'العميل الأول', 'B' => 'العميل الثاني'] as $id => $name) {
            Customer::create(['id' => $id, 'data' => ['name' => $name, 'phone' => 'private']]);
        }
        $this->signIn('publisher');
        $id = $this->postJson(self::API, ['openingCents' => $opening] + self::CARD)->assertCreated()
            ->assertJsonPath('data.availableCents', $opening)->assertJsonPath('data.reservedCents', 0)
            ->assertJsonPath('data.allocations', [])->json('data.id');
        return self::API.'/'.$id;
    }

    private function transfer(string $customer, int $amount, int $allocation, int $version = 1): array
    {
        return ['kind' => 'deposit', 'amountCents' => $amount, 'allocationCents' => $allocation,
            'customerId' => $customer, 'version' => $version, 'requestId' => 'transfer-'.$version];
    }

    public function test_publishing_employee_can_allocate_only_part_of_a_deposit_and_charge_fees_to_company(): void
    {
        $card = $this->cardForPublisher();
        Customer::create(['id' => 'inactive', 'data' => ['name' => 'Inactive', 'active' => false]]);
        Customer::create(['id' => 'deleted', 'data' => ['name' => 'Deleted', 'deletedAt' => now()->toIso8601String()]]);
        $customers = $this->getJson(self::API.'/customers')->assertOk()->json('data.customers');
        $this->assertEqualsCanonicalizing([['id' => 'A', 'name' => 'العميل الأول'],
            ['id' => 'B', 'name' => 'العميل الثاني']], $customers);
        $transfer = $this->transfer('A', 300000, 235000);
        foreach ([['customerId' => 'inactive'], ['customerId' => 'deleted'], ['customerId' => 'missing'],
            ['customerId' => ''], ['allocationCents' => 300001], ['allocationCents' => -1], ['allocationCents' => 2.5]] as $patch) {
            $this->postJson($card.'/entries', $patch + $transfer)->assertUnprocessable();
        }
        $this->postJson($card.'/entries', $transfer)->assertOk()->assertJsonPath('data.balanceCents', 300000)
            ->assertJsonPath('data.availableCents', 65000)->assertJsonPath('data.reservedCents', 235000)
            ->assertJsonPath('data.entries.0.allocationDeltaCents', 235000);
        $this->postJson($card.'/entries', $transfer)->assertOk()->assertJsonCount(2, 'data.entries');
        foreach ([self::API, self::API.'/options'] as $list) {
            $this->getJson($list)->assertOk()->assertJsonPath('data.cards.0.allocations.0.customerId', 'A')
                ->assertJsonPath('data.cards.0.allocations.0.amountCents', 235000)
                ->assertJsonPath('data.cards.0.availableCents', 65000);
        }
        $funding = ['kind' => 'funding', 'amountCents' => 235000, 'customerId' => 'A', 'note' => 'تمويل',
            'requestId' => 'manual-funding', 'version' => 2];
        $this->postJson($card.'/entries', $funding)->assertOk()->assertJsonPath('data.balanceCents', 52780)
            ->assertJsonPath('data.availableCents', 52780)->assertJsonPath('data.reservedCents', 0)
            ->assertJsonPath('data.entries.0.customerId', 'A')->assertJsonPath('data.entries.0.feeCents', 12220)
            ->assertJsonPath('data.entries.0.allocationDeltaCents', -235000);
        $this->signIn('accounts');
        $this->getJson($card)->assertOk()->assertJsonPath('data.entries.1.customer', 'العميل الأول')
            ->assertJsonPath('data.entries.1.availableCents', 65000)->assertJsonPath('data.entries.1.reservedCents', 235000);
    }

    public function test_reserved_cash_needs_explicit_confirmation_for_each_new_shortfall_and_rights_survive(): void
    {
        $card = $this->cardForPublisher(10000);
        $this->postJson($card.'/entries', $this->transfer('A', 7000, 7000))->assertOk();
        $this->postJson($card.'/entries', $this->transfer('B', 3000, 3000, 2))->assertOk()
            ->assertJsonPath('data.balanceCents', 20000)->assertJsonPath('data.availableCents', 10000);
        $expense = ['kind' => 'expense', 'amountCents' => 15000, 'note' => 'اشتراك',
            'version' => 3, 'requestId' => 'expense-one'];
        $this->postJson($card.'/entries', $expense)->assertConflict();
        $this->postJson($card.'/entries', ['confirmReserved' => 'true'] + $expense)->assertUnprocessable();
        $this->postJson($card.'/entries', ['confirmReserved' => true, 'version' => 2] + $expense)->assertConflict();
        $this->postJson($card.'/entries', ['confirmReserved' => true, 'amountCents' => 20000] + $expense)->assertConflict();
        $this->getJson($card)->assertOk()->assertJsonCount(3, 'data.entries')->assertJsonPath('data.balanceCents', 20000);
        $posted = $this->postJson($card.'/entries', ['confirmReserved' => true] + $expense)->assertOk()
            ->assertJsonPath('data.balanceCents', 4220)->assertJsonPath('data.availableCents', -5780)
            ->assertJsonPath('data.reservedCents', 10000)->assertJsonPath('data.entries.0.shortfallCents', 5780)
            ->json('data');
        $this->assertEqualsCanonicalizing([['customerId' => 'B', 'customer' => 'العميل الثاني', 'amountCents' => 3000],
            ['customerId' => 'A', 'customer' => 'العميل الأول', 'amountCents' => 2780]], $posted['entries'][0]['affectedCustomers']);
        $next = ['requestId' => 'expense-two', 'version' => 4, 'amountCents' => 1000] + $expense;
        $this->postJson($card.'/entries', $next)->assertConflict();
        $this->postJson($card.'/entries', ['confirmReserved' => true] + $next)->assertOk()
            ->assertJsonPath('data.availableCents', -6832)->assertJsonPath('data.entries.0.shortfallCents', 1052)
            ->assertJsonCount(1, 'data.entries.0.affectedCustomers')
            ->assertJsonPath('data.entries.0.affectedCustomers.0.customerId', 'A');
        $this->postJson($card.'/entries', ['kind' => 'deposit', 'amountCents' => 7000,
            'requestId' => 'replenish', 'version' => 5])->assertOk()
            ->assertJsonPath('data.availableCents', 168)->assertJsonPath('data.reservedCents', 10000)
            ->assertJsonPath('data.allocations.0.amountCents', 7000)->assertJsonPath('data.allocations.1.amountCents', 3000);
    }

    public function test_edit_and_refund_restore_the_right_customer_without_reversing_the_same_charge_twice(): void
    {
        $card = $this->cardForPublisher(10000);
        $this->postJson($card.'/entries', $this->transfer('A', 5000, 5000))->assertOk();
        $this->postJson($card.'/entries', $this->transfer('B', 6000, 6000, 2))->assertOk();
        $original = $this->postJson($card.'/entries', [
            'kind' => 'funding', 'amountCents' => 4500, 'customerId' => 'A', 'note' => 'إعلان',
            'version' => 3, 'requestId' => 'original-funding',
        ])->assertOk()->assertJsonPath('data.balanceCents', 16266)->json('data.entries.0');
        $change = ['action' => 'edit', 'entryId' => $original['id'], 'version' => 4, 'requestId' => 'edit-funding',
            'amountCents' => 2500, 'note' => 'تمويل مصحح', 'customerId' => 'B', 'reason' => 'خطأ باسم العميل والمبلغ'];
        $path = $card.'/corrections';
        foreach (['accounts', 'other'] as $actor) {
            $this->signIn($actor);
            $this->getJson(self::API.'/customers')->assertForbidden();
            $this->postJson($path, $change)->assertForbidden();
        }
        $this->signIn('publisher');
        $this->postJson($path, ['reason' => ' '] + $change)->assertUnprocessable();
        $this->postJson($path, ['version' => 3] + $change)->assertConflict();
        $this->postJson($path, ['customerId' => 'missing'] + $change)->assertUnprocessable();
        $this->postJson($path, ['amountCents' => 21000, 'confirmReserved' => true] + $change)->assertConflict();
        $this->getJson($card)->assertOk()->assertJsonCount(4, 'data.entries')->assertJsonPath('data.balanceCents', 16266)
            ->assertJsonPath('data.reservedCents', 6500);
        $saved = $this->postJson($path, $change)->assertOk()->assertJsonCount(6, 'data.entries')
            ->assertJsonPath('data.balanceCents', 18370)->assertJsonPath('data.reservedCents', 8500)
            ->assertJsonPath('data.availableCents', 9870)->assertJsonPath('data.entries.0.customerId', 'B')
            ->assertJsonPath('data.entries.0.replacesId', $original['id'])->assertJsonPath('data.entries.0.feeCents', 130)
            ->assertJsonPath('data.entries.1.reversesId', $original['id'])->assertJsonPath('data.entries.1.kind', 'reversal')
            ->assertJsonPath('data.entries.1.reason', $change['reason'])->assertJsonPath('data.entries.1.allocationDeltaCents', 4500)
            ->assertJsonPath('data.entries.2.id', $original['id'])->assertJsonPath('data.entries.2.balanceCents', 16266)
            ->json('data');
        $this->assertEquals(['A' => 5000, 'B' => 3500], array_column($saved['allocations'], 'amountCents', 'customerId'));
        $this->postJson($path, $change)->assertOk()->assertJsonCount(6, 'data.entries');
        $this->postJson($path, ['amountCents' => 2200] + $change)->assertConflict();
        $refund = ['version' => $saved['version'], 'requestId' => 'refund-corrected', 'action' => 'refund',
            'entryId' => $saved['entries'][0]['id'], 'keepFee' => true, 'reason' => 'أعاد البنك المبلغ دون العمولة'];
        $this->postJson($path, ['entryId' => $original['id']] + $refund)->assertConflict();
        $returned = $this->postJson($path, $refund)->assertOk()->assertJsonCount(7, 'data.entries')
            ->assertJsonPath('data.balanceCents', 20870)->assertJsonPath('data.reservedCents', 11000)
            ->assertJsonPath('data.availableCents', 9870)->assertJsonPath('data.entries.0.feeCents', 0)
            ->assertJsonPath('data.entries.0.allocationDeltaCents', 2500)->json('data');
        $this->postJson($path, ['requestId' => 'duplicate-refund', 'version' => $returned['version']] + $refund)->assertConflict();
    }

    public function test_editing_an_expense_checks_only_the_new_deficit_and_void_reverses_the_fee_too(): void
    {
        $card = $this->cardForPublisher(10000);
        $this->postJson($card.'/entries', $this->transfer('A', 10000, 10000))->assertOk();
        $id = $this->postJson($card.'/entries', ['requestId' => 'service-fee', 'version' => 2, 'kind' => 'expense',
            'amountCents' => 5000, 'note' => 'اشتراك'])->assertOk()->json('data.entries.0.id');
        $edit = ['action' => 'edit', 'entryId' => $id, 'version' => 3, 'requestId' => 'edit-service-fee',
            'amountCents' => 15000, 'note' => 'اشتراك سنوي', 'reason' => 'خطأ بالمبلغ'];
        $this->postJson($card.'/corrections', $edit)->assertConflict();
        $this->getJson($card)->assertOk()->assertJsonCount(3, 'data.entries')->assertJsonPath('data.balanceCents', 14740);
        $changed = $this->postJson($card.'/corrections', ['confirmReserved' => true] + $edit)->assertOk()
            ->assertJsonPath('data.availableCents', -5780)->assertJsonPath('data.entries.0.shortfallCents', 5780)
            ->assertJsonPath('data.entries.0.note', $edit['note'])->json('data');
        $void = ['action' => 'void', 'entryId' => $changed['entries'][0]['id'], 'version' => $changed['version'],
            'requestId' => 'void-service-fee', 'reason' => 'لم تكتمل العملية'];
        $this->postJson($card.'/corrections', $void)->assertOk()->assertJsonPath('data.balanceCents', 20000)
            ->assertJsonPath('data.availableCents', 10000)->assertJsonPath('data.entries.0.feeCents', 780)
            ->assertJsonPath('data.entries.0.originalKind', 'expense');
    }

    public function test_deposit_edit_respects_spent_funds_card_ownership_and_final_coverage(): void
    {
        $card = $this->cardForPublisher();
        $deposited = $this->postJson($card.'/entries', $this->transfer('A', 10000, 9000))->assertOk()->json('data');
        $other = self::API.'/'.$this->postJson(self::API, ['requestId' => 'other-card', 'last4' => '9370'] + self::CARD)
            ->assertCreated()->json('data.id');
        $void = ['action' => 'void', 'entryId' => $deposited['entries'][0]['id'], 'reason' => 'خطأ بالإيداع',
            'requestId' => 'invalid-void', 'version' => 1];
        $this->postJson($other.'/corrections', $void)->assertNotFound();
        $this->postJson($card.'/corrections', ['entryId' => $deposited['entries'][1]['id'], 'version' => 2] + $void)
            ->assertUnprocessable();
        $this->postJson($card.'/entries', ['requestId' => 'spend-some', 'version' => 2, 'kind' => 'funding',
            'customerId' => 'A', 'amountCents' => 2000, 'note' => 'تمويل'])->assertOk()
            ->assertJsonPath('data.balanceCents', 7896)->assertJsonPath('data.reservedCents', 7000);
        $change = ['action' => 'edit', 'version' => 3, 'requestId' => 'correct-deposit', 'amountCents' => 10000,
            'allocationCents' => 10000, 'customerId' => 'A'] + $void;
        $this->postJson($card.'/corrections', ['allocationCents' => 1999] + $change)->assertConflict();
        $this->postJson($card.'/corrections', $change)->assertConflict();
        $this->getJson($card)->assertOk()->assertJsonCount(3, 'data.entries')->assertJsonPath('data.balanceCents', 7896)
            ->assertJsonPath('data.reservedCents', 7000);
        $this->postJson($card.'/corrections', ['confirmReserved' => true] + $change)->assertOk()
            ->assertJsonCount(5, 'data.entries')->assertJsonPath('data.balanceCents', 7896)
            ->assertJsonPath('data.reservedCents', 8000)->assertJsonPath('data.availableCents', -104)
            ->assertJsonPath('data.entries.0.shortfallCents', 104);
        $this->getJson($other)->assertOk()->assertJsonCount(1, 'data.entries')->assertJsonPath('data.reservedCents', 0);
    }

    public function test_editing_funding_only_applies_the_increase_to_later_customer_deposits(): void
    {
        $card = $this->cardForPublisher(10000);
        $entry = $this->postJson($card.'/entries', ['requestId' => 'first-campaign', 'version' => 1, 'kind' => 'funding',
            'customerId' => 'A', 'amountCents' => 1000, 'note' => 'تمويل'])->assertOk()->json('data.entries.0.id');
        $deposit = $this->postJson($card.'/entries', $this->transfer('A', 1000, 1000, 2))->assertOk()->json('data.entries.0.id');
        $version = $this->postJson($card.'/corrections', [
            'action' => 'edit', 'entryId' => $entry, 'version' => 3, 'requestId' => 'increase-campaign',
            'customerId' => 'A', 'amountCents' => 1100, 'note' => 'تمويل', 'reason' => 'تصحيح المبلغ',
        ])->assertOk()->assertJsonPath('data.reservedCents', 900)->assertJsonPath('data.entries.0.allocationDeltaCents', -100)
            ->json('data.version');
        $this->postJson($card.'/corrections', ['action' => 'void', 'entryId' => $deposit, 'version' => $version,
            'requestId' => 'void-used-reserve', 'reason' => 'خطأ بالإيداع'])->assertConflict();
    }

    public function test_old_funding_is_imported_once_and_balances_wait_for_a_single_opening(): void
    {
        $publisher = User::findOrFail('U-publisher');
        $first = '2025-01-01T10:00:00+03:00';
        $last = '2025-01-03T12:00:00+03:00';
        // Deliberately out of chronological order. A second publication of one task is a real debit.
        $this->publication('tx-repeat', 'A', $last, '1.10');
        $this->publication('tx-first', 'A', $first, '100.00');
        $package = $this->publication('tx-package', 'B', '2025-01-02T11:00:00+03:00', '1.10', 'USD', 'socialFlow');
        Audit::record($publisher, 'marketing', 'customer-packages', 'package', 'publish', null,
            ['publicationAmount' => '1.10', 'currency' => 'USD', 'taskId' => 'B'], 'tx-package');
        $linked = $this->publication('tx-linked', 'C', $first, '25.00');
        Audit::record($publisher, 'social', 'publishing-payment-card', 'card', 'funding', null,
            ['entryId' => 'linked'], 'tx-linked');
        foreach ([$package, $linked] as $data) {
            Task::create(['id' => $data['id'], 'department' => $data['department'], 'status' => 'in_progress',
                'version' => 2, 'data' => $data]);
        }
        $this->publication('tx-free', 'D', $first, '0.00');
        $this->publication('tx-euro', 'E', $first, '37.00', 'EUR');
        $this->signIn('manager');
        // Each 1.10 payment rounds to 0.06. A fee on the total would be a cent short.
        $token = $this->getJson(self::API.'/history?currency=USD&feeBps=520')->assertOk()
            ->assertJsonPath('data.count', 3)->assertJsonPath('data.amountCents', 10220)
            ->assertJsonPath('data.feeCents', 532)->assertJsonPath('data.totalCents', 10752)->json('data.token');
        $input = $this->historicalCard($token);
        $card = $this->postJson(self::API, $input)->assertCreated()->assertJsonCount(3, 'data.entries')
            ->assertJsonPath('data.openingPending', true)->assertJsonPath('data.balanceCents', null)
            ->assertJsonPath('data.entries.0.balanceCents', null)->assertJsonPath('data.entries.0.kind', 'funding')
            ->assertJsonPath('data.entries.0.feeCents', 6)->assertJsonPath('data.entries.1.taskId', 'B')
            ->assertJsonPath('data.entries.2.by', 'publisher')->json('data');
        $this->assertSame(strtotime($last), strtotime($card['entries'][0]['at']));
        $this->assertSame(strtotime($first), strtotime($card['entries'][2]['at']));
        $this->postJson(self::API, $input)->assertCreated()->assertJsonPath('data.id', $card['id']);
        $this->postJson(self::API, ['requestId' => 'another-card', 'last4' => '9999'] + $input)->assertConflict();
        $this->getJson(self::API.'/options')->assertOk()->assertJsonCount(1, 'data.cards')
            ->assertJsonPath('data.cards.0.openingPending', true)->assertJsonPath('data.cards.0.balanceCents', null);
        $url = self::API.'/'.$card['id'];
        $opening = ['version' => $card['version'], 'requestId' => 'set-opening', 'openingCents' => 20000];
        $this->postJson($url.'/entries', ['version' => $card['version'], 'kind' => 'deposit',
            'amountCents' => 10000, 'requestId' => 'early-deposit'])->assertConflict();
        $this->postJson($url.'/opening', ['openingCents' => 10751] + $opening)->assertConflict();
        $this->getJson($url)->assertOk()->assertJsonCount(3, 'data.entries')->assertJsonPath('data.balanceCents', null);
        $opened = $this->postJson($url.'/opening', $opening)->assertOk()->assertJsonCount(4, 'data.entries')
            ->assertJsonPath('data.balanceCents', 9248)->assertJsonPath('data.entries.3.kind', 'opening')
            ->assertJsonPath('data.entries.3.balanceCents', 20000)->assertJsonPath('data.entries.2.balanceCents', 9480)
            ->assertJsonPath('data.entries.1.balanceCents', 9364)->assertJsonPath('data.entries.0.balanceCents', 9248)
            ->json('data');
        $this->assertLessThanOrEqual(strtotime($first), strtotime($opened['entries'][3]['at']));
        $this->postJson($url.'/opening', $opening)->assertOk()->assertJsonCount(4, 'data.entries');
        $this->postJson($url.'/opening', ['requestId' => 'replace-opening', 'version' => $opened['version']] + $opening)
            ->assertConflict();
        $this->postJson($url.'/entries', ['version' => $opened['version'], 'kind' => 'deposit',
            'amountCents' => 752, 'requestId' => 'late-deposit'])->assertOk()
            ->assertJsonCount(5, 'data.entries')->assertJsonPath('data.balanceCents', 10000);
    }

    public function test_statement_resolves_task_customers_without_rewriting_funding_or_disclosing_task_data(): void
    {
        $this->signIn('publisher');
        Customer::create(['id' => 'A', 'data' => ['name' => 'العميل الأول', 'phone' => 'private-phone']]);
        Customer::create(['id' => 'B', 'data' => ['name' => 'العميل الثاني']]);
        $legacy = $this->publication('tx-history', 'legacy', '2025-01-01T10:00:00+03:00', '10.00');
        Task::create(['id' => 'legacy', 'department' => 'التسويق', 'status' => 'completed', 'version' => 2,
            'customer_id' => 'A', 'data' => $legacy + ['notes' => 'private-notes']]);
        $token = $this->getJson(self::API.'/history?currency=USD&feeBps=520')->assertOk()->json('data.token');
        $card = $this->postJson(self::API, $this->historicalCard($token))->assertCreated()
            ->assertJsonPath('data.entries.0.imported', true)->assertJsonPath('data.entries.0.customerId', '')
            ->assertJsonPath('data.entries.0.reportCustomerId', 'A')
            ->assertJsonPath('data.entries.0.reportCustomer', 'العميل الأول')->json('data');
        $path = self::API.'/'.$card['id'];
        $version = $this->postJson($path.'/opening', ['openingCents' => 10000, 'version' => $card['version'],
            'requestId' => 'report-opening'])->assertOk()->json('data.version');
        $this->postJson($path.'/corrections', ['action' => 'edit', 'entryId' => $card['entries'][0]['id'],
            'requestId' => 'report-correction', 'version' => $version, 'amountCents' => 500,
            'reason' => 'تصحيح قيمة التمويل'])->assertOk();

        Task::create(['id' => 'ordinary', 'department' => 'النشر', 'status' => 'in_progress', 'version' => 1,
            'data' => ['customerId' => 'B', 'customer' => 'العميل الثاني', 'workChat' => ['private-chat']]]);
        foreach ([[], ['customer' => 'عميل سابق'], ['customerId' => 'A']] as $i => $snapshot) {
            PublishingPaymentCards::recordFunding(User::findOrFail('U-publisher'), ['id' => 'ordinary'] + $snapshot,
                ['paymentCardId' => $card['id'], 'paymentFeeBps' => 520, 'currency' => 'USD', 'spentAmount' => '1.00'],
                'tx-report-'.$i);
        }
        $stored = fn () => Setting::where('id', 'like', '_mosh_private_publishing_payment_%')
            ->orderBy('id')->get(['id', 'value', 'version'])->toArray();
        $before = $stored();
        $this->signIn('accounts');
        $data = $this->getJson($path)->assertOk()->assertJsonPath('data.balanceCents', 9159)
            ->assertJsonPath('data.reservedCents', 0)->assertJsonPath('data.allocations', [])
            ->assertDontSee('private-phone')->assertDontSee('private-notes')->assertDontSee('private-chat')->json('data.entries');
        $this->assertSame(['A', '', '', '', '', '', ''], array_column($data, 'customerId'));
        $this->assertSame(['', 'عميل سابق', '', '', '', '', ''], array_column($data, 'customer'));
        $this->assertSame([2 => 'B', 3 => 'A', 4 => 'A', 5 => 'A'], array_filter(
            array_map(fn ($entry) => $entry['reportCustomerId'] ?? null, $data)));
        $this->assertSame([0 => 'العميل الأول', 2 => 'العميل الثاني', 3 => 'العميل الأول', 4 => 'العميل الأول', 5 => 'العميل الأول'],
            array_filter(array_map(fn ($entry) => $entry['reportCustomer'] ?? null, $data)));
        $this->assertSame($before, $stored());
        $this->signIn('other');
        $this->getJson($path)->assertForbidden();
    }

    public function test_history_preview_must_still_match_and_accounting_can_only_read_the_report(): void
    {
        $this->publication('tx-old', 'A', '2025-01-01T10:00:00+03:00', '1.00');
        $this->signIn('publisher');
        $preview = self::API.'/history?currency=USD&feeBps=520';
        $token = $this->getJson($preview)->assertOk()->json('data.token');
        $this->publication('tx-new', 'B', '2025-01-02T10:00:00+03:00', '2.00');
        $this->postJson(self::API, $this->historicalCard($token))->assertConflict();
        $this->getJson(self::API)->assertOk()->assertJsonCount(0, 'data.cards');
        $newToken = $this->getJson($preview)->assertOk()->assertJsonPath('data.count', 2)->json('data.token');
        $input = $this->historicalCard($newToken);
        $this->postJson(self::API, ['openingCents' => 0] + $input)->assertUnprocessable();
        $card = $this->postJson(self::API, $input)->assertCreated()->json('data');
        $url = self::API.'/'.$card['id'];
        $this->signIn('accounts');
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data.entries')->assertJsonPath('data.balanceCents', null);
        $this->getJson($preview)->assertForbidden();
        $this->postJson(self::API, $input)->assertForbidden();
        $this->postJson($url.'/opening', ['version' => $card['version'], 'requestId' => 'accounts-opening',
            'openingCents' => 1000])->assertForbidden();
    }

    public function test_history_keeps_structured_receipts_after_reopening_without_counting_copies(): void
    {
        $original = ['publishedAt' => '2025-02-01T08:00:00+03:00', 'publishedBy' => 'U-publisher',
            'publisherId' => 'publisher', 'publisherName' => 'publisher', 'spentAmount' => '10.00', 'currency' => 'USD'];
        $second = ['publishedAt' => '2025-02-02T09:00:00+03:00', 'spentAmount' => '20.00',
            'previousPublications' => [$original]] + $original;
        $latest = ['publishedAt' => '2025-02-03T10:00:00+03:00', 'spentAmount' => '30.00'] + $original;
        Task::create(['id' => 'archive', 'department' => 'التصميم', 'status' => 'in_progress', 'version' => 7,
            'data' => ['id' => 'archive', 'title' => 'ريل', 'customerPackageId' => 'pkg',
                'socialFlow' => ['stage' => 'production'], 'pendingPublication' => $latest,
                'history' => [
                    ['type' => 'package_task_reopened', 'previousPublication' => $second],
                    ['type' => 'package_task_reopened', 'previousPublication' => $original],
                    ['text' => 'تم النشر بتمويل 500.00 USD'],
                ]]]);
        $this->signIn('admin');
        $this->getJson(self::API.'/history?currency=USD&feeBps=0')->assertOk()
            ->assertJsonPath('data.count', 3)->assertJsonPath('data.amountCents', 6000)
            ->assertJsonPath('data.feeCents', 0)->assertJsonPath('data.totalCents', 6000);
    }

    public function test_deposits_and_independent_expenses_use_the_rate_at_payment_and_never_repeat(): void
    {
        $this->signIn('admin');
        $id = $this->postJson(self::API, self::CARD)->assertCreated()->assertJsonPath('data.balanceCents', 10000)
            ->assertJsonPath('data.last4', '0017')->assertJsonPath('data.feeBps', 520)
            ->assertJsonPath('data.entries.0.kind', 'opening')->assertJsonPath('data.entries.0.feeCents', 0)->json('data.id');
        $this->postJson(self::API, self::CARD)->assertCreated()->assertJsonPath('data.id', $id);
        $url = self::API.'/'.$id;
        $this->signIn('manager');
        $this->getJson(self::API)->assertOk()->assertJsonCount(1, 'data.cards')->assertJsonPath('data.cards.0.id', $id);
        $deposit = ['kind' => 'deposit', 'version' => 1, 'requestId' => 'test-deposit', 'amountCents' => 5000];
        $this->postJson($url.'/entries', $deposit)->assertOk()->assertJsonPath('data.balanceCents', 15000)
            ->assertJsonPath('data.entries.0.feeCents', 0);
        $this->postJson($url.'/entries', $deposit)->assertOk()->assertJsonCount(2, 'data.entries');
        $this->postJson($url.'/entries', ['requestId' => 'stale-deposit'] + $deposit)->assertConflict();
        $expense = ['kind' => 'expense', 'version' => 2, 'requestId' => 'test-expense',
            'amountCents' => 2000, 'note' => 'اشتراك ChatGPT'];
        $this->postJson($url.'/entries', $expense)->assertOk()->assertJsonPath('data.balanceCents', 12896)
            ->assertJsonPath('data.entries.0.feeCents', 104)->assertJsonPath('data.entries.0.note', $expense['note']);
        $this->postJson($url.'/entries', $expense)->assertOk()->assertJsonCount(3, 'data.entries');
        $rate = ['version' => 3, 'requestId' => 'test-fee-change', 'feeBps' => 250];
        $this->postJson($url.'/fee', $rate)->assertOk()->assertJsonPath('data.feeBps', 250)
            ->assertJsonPath('data.balanceCents', 12896);
        $this->postJson($url.'/fee', ['requestId' => 'stale-fee'] + $rate)->assertConflict();
        // Half a cent on USD 1.00 rounds up to 3 cents, without changing the first expense.
        $this->postJson($url.'/entries', ['version' => 4, 'amountCents' => 100, 'requestId' => 'second-expense'] + $expense)
            ->assertOk()->assertJsonPath('data.balanceCents', 12793);
        $this->getJson($url)->assertOk()->assertJsonCount(4, 'data.entries')
            ->assertJsonPath('data.entries.0.feeBps', 250)->assertJsonPath('data.entries.0.feeCents', 3)
            ->assertJsonPath('data.entries.1.feeBps', 520)->assertJsonPath('data.entries.1.feeCents', 104)
            ->assertJsonPath('data.entries.1.balanceCents', 12896);
    }

    public function test_dinar_opening_applies_the_historical_usd_rate_and_fee_only_once(): void
    {
        $this->signIn('admin');
        $this->publication('fx-a', 'D1', '2025-01-01T10:00:00+03:00', '100.00');
        $this->publication('fx-b', 'D2', '2025-01-02T10:00:00+03:00', '1.00', 'JOD');
        $url = self::API.'/history?currency=JOD&feeBps=520&usdRateMicros=708000';
        $token = $this->getJson($url)->assertOk()->assertJsonPath('data.count', 2)
            ->assertJsonPath('data.sources.USD', 10000)->assertJsonPath('data.sources.JOD', 100)
            ->assertJsonPath('data.totalCents', 75534)->json('data.token');
        $input = ['currency' => 'JOD', 'usdRateMicros' => 708000] + $this->historicalCard($token);
        $this->postJson(self::API, ['usdRateMicros' => 0] + $input)->assertUnprocessable();
        $this->postJson(self::API, ['usdRateMicros' => 715000] + $input)->assertConflict();
        $card = $this->postJson(self::API, $input)->assertCreated()->assertJsonPath('data.balanceCents', null)
            ->assertJsonPath('data.entries.1.amountCents', 70800)->assertJsonPath('data.entries.1.feeCents', 3682)
            ->assertJsonPath('data.entries.1.sourceCents', 10000)->assertJsonPath('data.entries.1.sourceCurrency', 'USD')
            ->json('data');
        $this->getJson(self::API.'/history?currency=USD&feeBps=520')->assertOk()->assertJsonPath('data.count', 0);
        $path = self::API.'/'.$card['id'];
        $edit = ['action' => 'edit', 'entryId' => $card['entries'][1]['id'], 'amountCents' => 5000,
            'requestId' => 'correct-imported', 'reason' => 'تصحيح تمويل قديم', 'note' => 'قيمة التمويل الفعلية'];
        $this->assertNull($card['availableCents']);
        $this->postJson($path.'/corrections', ['version' => $card['version']] + $edit)->assertConflict();
        $opened = $this->postJson($path.'/opening', ['openingCents' => 100000, 'version' => $card['version'],
            'requestId' => 'open-dinar'])->assertOk()->assertJsonPath('data.balanceCents', 24466)
            ->assertJsonPath('data.entries.1.balanceCents', 25518)->json('data');
        $rateVersion = $this->postJson($path.'/exchange', ['version' => $opened['version'], 'usdRateMicros' => 710000,
            'requestId' => 'update-rate'])->assertOk()->assertJsonPath('data.balanceCents', 24466)
            ->assertJsonPath('data.usdRateMicros', 710000)->assertJsonPath('data.entries.1.usdRateMicros', 708000)
            ->assertJsonPath('data.entries.1.balanceCents', 25518)->json('data.version');
        $version = $this->postJson($path.'/fee', ['version' => $rateVersion, 'feeBps' => 0,
            'requestId' => 'update-fee'])->assertOk()->json('data.version');
        $this->postJson($path.'/corrections', ['version' => $version] + $edit)->assertOk()
            ->assertJsonCount(5, 'data.entries')->assertJsonPath('data.balanceCents', 61707)
            ->assertJsonPath('data.entries.0.sourceCents', 5000)->assertJsonPath('data.entries.0.taskId', 'D1')
            ->assertJsonPath('data.entries.0.amountCents', 35400)->assertJsonPath('data.entries.0.feeCents', 1841)
            ->assertJsonPath('data.entries.0.usdRateMicros', 708000)->assertJsonPath('data.entries.0.feeBps', 520)
            ->assertJsonPath('data.entries.2.balanceCents', 24466)->assertJsonPath('data.entries.3.balanceCents', 25518);
    }

    public function test_dinar_card_accepts_usd_and_fils_expenses_but_only_native_deposits(): void
    {
        $this->signIn('publisher');
        $id = $this->postJson(self::API, ['currency' => 'JOD', 'usdRateMicros' => 708000] + self::CARD)
            ->assertCreated()->json('data.id');
        $url = self::API.'/'.$id;
        $usd = ['sourceCurrency' => 'USD', 'usdRateMicros' => 708000];
        $deposit = ['kind' => 'deposit', 'amountCents' => 490000, 'version' => 1, 'requestId' => 'deposit-jod'];
        $this->postJson($url.'/entries', $usd + $deposit)->assertUnprocessable();
        $depositId = $this->postJson($url.'/entries', $deposit)->assertOk()
            ->assertJsonPath('data.balanceCents', 500000)->json('data.entries.0.id');
        $this->postJson($url.'/corrections', $usd + ['action' => 'edit', 'entryId' => $depositId,
            'amountCents' => 49000, 'reason' => 'تعديل الإيداع', 'version' => 2, 'requestId' => 'edit-deposit'])->assertUnprocessable();

        $expense = ['kind' => 'expense', 'amountCents' => 30000, 'version' => 2, 'note' => 'اشتراك', 'requestId' => 'buy-usd-1'];
        $this->postJson($url.'/entries', ['sourceCurrency' => 'USD'] + $expense)->assertUnprocessable();
        $this->postJson($url.'/entries', ['usdRateMicros' => 709000] + $usd + $expense)->assertConflict();
        $entry = $this->postJson($url.'/entries', $usd + $expense)->assertOk()
            ->assertJsonPath('data.entries.0.sourceCurrency', 'USD')->assertJsonPath('data.entries.0.sourceCents', 30000)
            ->assertJsonPath('data.entries.0.amountCents', 212400)->assertJsonPath('data.entries.0.feeCents', 11045)
            ->assertJsonPath('data.balanceCents', 276555)->json('data.entries.0.id');
        $refund = ['action' => 'refund', 'entryId' => $entry, 'keepFee' => true, 'version' => 3,
            'reason' => 'استرداد دون عمولة', 'requestId' => 'refund-usd'];
        $this->postJson($url.'/corrections', $usd + $refund)->assertUnprocessable();
        $this->postJson($url.'/corrections', $refund)->assertOk()->assertJsonPath('data.balanceCents', 488955)
            ->assertJsonPath('data.entries.0.sourceCents', 30000)->assertJsonPath('data.entries.0.feeCents', 0);
        $native = ['amountCents' => 1001, 'sourceCurrency' => 'JOD', 'version' => 4, 'requestId' => 'buy-jod-1'] + $expense;
        $this->postJson($url.'/entries', $native + $usd)->assertUnprocessable();
        $this->postJson($url.'/entries', $native)->assertOk()->assertJsonPath('data.entries.0.amountCents', 1001)
            ->assertJsonMissingPath('data.entries.0.sourceCurrency')->assertJsonPath('data.balanceCents', 487902);
    }

    public function test_expense_corrections_switch_currency_using_the_original_exchange_rate_and_fee(): void
    {
        $this->signIn('manager');
        $id = $this->postJson(self::API, ['currency' => 'JOD', 'usdRateMicros' => 708000, 'openingCents' => 500000] + self::CARD)
            ->assertCreated()->json('data.id');
        $url = self::API.'/'.$id;
        $legacy = $this->postJson($url.'/entries', ['kind' => 'expense', 'version' => 1, 'requestId' => 'legacy-jod',
            'amountCents' => 300000, 'note' => 'اشتراك'])->assertOk()->assertJsonPath('data.balanceCents', 184400)
            ->json('data.entries.0.id');
        $this->postJson($url.'/exchange', ['version' => 2, 'usdRateMicros' => 710000, 'requestId' => 'change-rate'])->assertOk();
        $this->postJson($url.'/fee', ['version' => 3, 'feeBps' => 0, 'requestId' => 'change-fee'])->assertOk();
        $path = $url.'/corrections';
        $edit = ['action' => 'edit', 'reason' => 'تصحيح العملة', 'note' => 'اشتراك'];
        $usd = ['version' => 4, 'entryId' => $legacy, 'requestId' => 'expense-to-usd',
            'sourceCurrency' => 'USD', 'amountCents' => 30000] + $edit;
        $this->postJson($path, ['usdRateMicros' => 710000] + $usd)->assertConflict();
        $entry = $this->postJson($path, ['usdRateMicros' => 708000] + $usd)->assertOk()
            ->assertJsonPath('data.entries.1.reversesId', $legacy)->assertJsonPath('data.entries.1.balanceCents', 500000)
            ->assertJsonPath('data.entries.0.usdRateMicros', 708000)->assertJsonPath('data.entries.0.feeBps', 520)
            ->assertJsonPath('data.entries.0.sourceCents', 30000)->assertJsonPath('data.balanceCents', 276555)
            ->json('data.entries.0.id');
        $same = $this->postJson($path, ['version' => 6, 'entryId' => $entry, 'requestId' => 'edit-usd',
            'amountCents' => 10000] + $edit)->assertOk()->assertJsonPath('data.entries.0.sourceCurrency', 'USD')
            ->assertJsonPath('data.entries.0.amountCents', 70800)->assertJsonPath('data.balanceCents', 425518)
            ->json('data.entries.0.id');
        $this->postJson($path, ['version' => 8, 'entryId' => $same, 'requestId' => 'expense-to-jod',
            'sourceCurrency' => 'JOD', 'amountCents' => 10001] + $edit)->assertOk()
            ->assertJsonPath('data.entries.1.sourceCents', 10000)->assertJsonPath('data.entries.0.amountCents', 10001)
            ->assertJsonMissingPath('data.entries.0.sourceCents')->assertJsonMissingPath('data.entries.0.sourceCurrency')
            ->assertJsonPath('data.entries.0.feeCents', 520)->assertJsonPath('data.balanceCents', 489479);
    }

    public function test_manual_usd_funding_charges_only_converted_principal_against_a_dinar_allocation(): void
    {
        $this->signIn('publisher');
        Customer::create(['id' => 'A', 'data' => ['name' => 'العميل الأول']]);
        $id = $this->postJson(self::API, ['currency' => 'JOD', 'usdRateMicros' => 708000] + self::CARD)
            ->assertCreated()->json('data.id');
        $url = self::API.'/'.$id;
        $this->postJson($url.'/entries', $this->transfer('A', 100000, 100000))->assertOk();
        $pay = ['kind' => 'funding', 'amountCents' => 10000, 'customerId' => 'A', 'sourceCurrency' => 'USD',
            'note' => 'تمويل بالدولار', 'version' => 2, 'requestId' => 'dinar-funding'];
        $this->postJson($url.'/entries', ['usdRateMicros' => 709000] + $pay)->assertConflict();
        $entry = $this->postJson($url.'/entries', ['usdRateMicros' => 708000] + $pay)->assertOk()
            ->assertJsonPath('data.balanceCents', 35518)->assertJsonPath('data.reservedCents', 29200)
            ->assertJsonPath('data.availableCents', 6318)->assertJsonPath('data.entries.0.sourceCents', 10000)
            ->assertJsonPath('data.entries.0.allocationDeltaCents', -70800)->json('data.entries.0.id');
        $this->postJson($url.'/corrections', [
            'action' => 'edit', 'entryId' => $entry, 'version' => 3, 'requestId' => 'dinar-correction',
            'customerId' => 'A', 'amountCents' => 5000, 'note' => 'تمويل', 'reason' => 'تصحيح المبلغ',
        ])->assertOk()->assertJsonPath('data.reservedCents', 64600)->assertJsonPath('data.balanceCents', 72759)
            ->assertJsonPath('data.entries.0.sourceCents', 5000)->assertJsonPath('data.entries.0.amountCents', 35400);
    }

    public function test_card_controls_and_history_are_private(): void
    {
        $this->getJson(self::API)->assertUnauthorized();
        $this->signIn('manager');
        $id = $this->postJson(self::API, self::CARD)->assertCreated()->json('data.id');
        $this->signIn('publisher');
        $this->getJson(self::API.'/options')->assertOk()->assertJsonPath('data.cards.0.id', $id)
            ->assertJsonPath('data.cards.0.last4', '0017')->assertJsonPath('data.cards.0.balanceCents', 10000)
            ->assertJsonMissingPath('data.cards.0.entries');
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.canManage', true);
        $deposit = ['requestId' => 'test-deposit', 'kind' => 'deposit', 'version' => 1, 'amountCents' => 100];
        $this->postJson(self::API.'/'.$id.'/entries', $deposit)->assertOk();
        $this->getJson(self::API.'/'.$id)->assertOk()->assertJsonPath('data.balanceCents', 10100);
        foreach (['other', 'accounts'] as $person) {
            $this->signIn($person);
            if ($person === 'accounts') {
                $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.canViewPublishingCards', true)
                    ->assertJsonPath('data.canManagePublishingCards', false)->assertJsonPath('data.canUsePublishingCards', false);
                $this->getJson(self::API)->assertOk()->assertJsonPath('data.canManage', false)
                    ->assertJsonPath('data.cards.0.balanceCents', 10100);
                $this->getJson(self::API.'/'.$id)->assertOk()->assertJsonPath('data.entries.0.kind', 'deposit')
                    ->assertJsonCount(2, 'data.entries');
            } else {
                $this->getJson(self::API)->assertForbidden();
                $this->getJson(self::API.'/'.$id)->assertForbidden();
            }
            $this->postJson(self::API, self::CARD)->assertForbidden();
            $this->postJson(self::API.'/'.$id.'/entries', ['version' => 2] + $deposit)->assertForbidden();
            $this->postJson(self::API.'/'.$id.'/fee', ['requestId' => 'test-fee', 'feeBps' => 0, 'version' => 2])->assertForbidden();
            $this->getJson(self::API.'/options')->assertForbidden();
        }
    }

    public function test_invalid_and_overdrawn_entries_cannot_change_the_balance(): void
    {
        $this->signIn('manager');
        foreach ([['last4' => '1234567890123456'], ['feeBps' => -1], ['feeBps' => 10001],
            ['openingCents' => -1], ['currency' => 'ZZZ']] as $patch) {
            $this->postJson(self::API, $patch + self::CARD)->assertUnprocessable();
        }
        $id = $this->postJson(self::API, self::CARD)->assertCreated()->json('data.id');
        $expense = ['requestId' => 'manual-payment', 'kind' => 'expense', 'version' => 1,
            'amountCents' => 10000, 'note' => 'اشتراك'];
        $url = self::API.'/'.$id;
        foreach ([['amountCents' => -1], ['amountCents' => 0], ['amountCents' => 1.5],
            ['note' => ' '], ['kind' => 'funding'], ['kind' => 'opening']] as $patch) {
            $this->postJson($url.'/entries', $patch + $expense)->assertUnprocessable();
        }
        $this->postJson($url.'/entries', $expense)->assertConflict();
        $this->getJson($url)->assertOk()->assertJsonPath('data.balanceCents', 10000)
            ->assertJsonPath('data.version', 1)->assertJsonCount(1, 'data.entries');
    }
}
