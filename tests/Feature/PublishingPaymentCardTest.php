<?php

namespace Tests\Feature;

use App\Models\{Employee, Setting, Task, User};
use App\Support\Audit;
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
        $opened = $this->postJson($path.'/opening', ['openingCents' => 100000, 'version' => $card['version'],
            'requestId' => 'open-dinar'])->assertOk()->assertJsonPath('data.balanceCents', 24466)
            ->assertJsonPath('data.entries.1.balanceCents', 25518)->json('data');
        $this->postJson($path.'/exchange', ['version' => $opened['version'], 'usdRateMicros' => 710000,
            'requestId' => 'update-rate'])->assertOk()->assertJsonPath('data.balanceCents', 24466)
            ->assertJsonPath('data.usdRateMicros', 710000)->assertJsonPath('data.entries.1.usdRateMicros', 708000)
            ->assertJsonPath('data.entries.1.balanceCents', 25518);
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
