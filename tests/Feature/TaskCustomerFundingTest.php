<?php

namespace Tests\Feature;

use App\Models\{AuditEvent, Customer, Task, User};
use App\Support\{CustomerPackages, PublishingPaymentCards};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class TaskCustomerFundingTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/task-customer-correction';
    private const CARDS = '/api/publishing-payment-cards';
    private const PREVIEW = self::API.'?taskId=promotion';
    private const CLIENTS = ['old' => 'الأول', 'new' => 'الثاني'];
    private User $admin;
    private string $card;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->admin = $this->login('mosh_admin');
        foreach (self::CLIENTS as $id => $name) {
            Customer::create(['id' => $id, 'data' => ['name' => $name, 'active' => true]]);
        }
        foreach (['promotion', 'unrelated'] as $id) {
            Task::create(['id' => $id, 'customer_id' => 'old', 'status' => 'in_progress', 'department' => 'النشر',
                'version' => 1, 'data' => ['id' => $id, 'title' => 'نشر '.$id, 'customerId' => 'old',
                    'customer' => self::CLIENTS['old'], 'status' => 'in_progress', 'department' => 'النشر',
                    'employeeState' => 'received']]);
        }
    }

    private function login(string $name, string $role = 'app_programmer'): User
    {
        $actor = User::create(['id' => 'u-'.$name, 'username' => $name, 'name' => $name, 'role_id' => $role,
            'department' => 'الإدارة', 'active' => true, 'is_root' => $role === 'app_programmer', 'must_change' => false,
            'auth_version' => 1, 'password' => 'Test-only-password-123!', 'data' => []]);
        $this->actingAs($actor)->withSession(['auth_version' => 1, 'last_activity' => time()]);
        return $actor;
    }

    private function openCard(string $currency = 'USD', int $opening = 1000): void
    {
        $this->card = self::CARDS.'/'.$this->postJson(self::CARDS, [
            'requestId' => 'open-funding-card', 'currency' => $currency, 'openingCents' => $opening,
            'bank' => 'مصرف تجريبي', 'last4' => '0017', 'feeBps' => 520,
            ...($currency === 'JOD' ? ['usdRateMicros' => 708000] : []),
        ])->assertCreated()->json('data.id');
    }

    private function statement(): array
    {
        return $this->getJson($this->card)->assertOk()->json('data');
    }

    private function allocate(string $id, int $amount): void
    {
        $this->postJson($this->card.'/entries', ['requestId' => 'deposit-'.$id, 'version' => $this->statement()['version'],
            'kind' => 'deposit', 'customerId' => $id, 'amountCents' => $amount, 'allocationCents' => $amount])->assertOk();
    }

    private function fund(string $amount, string $task = 'promotion'): void
    {
        $card = $this->statement();
        PublishingPaymentCards::recordFunding($this->admin, Task::findOrFail($task)->document(),
            ['paymentCardId' => $card['id'], 'paymentCardVersion' => $card['version'], 'paymentFeeBps' => $card['feeBps'],
                'paymentUsdRateMicros' => $card['usdRateMicros'] ?? null, 'currency' => 'USD', 'spentAmount' => $amount],
            'fund-'.$task.'-'.$card['version']);
    }

    private function command(string $target = 'new', string $request = 'correct-funding'): array
    {
        $key = $this->getJson(self::PREVIEW)->assertOk()->assertJsonPath('data.fundingCount', 1)->json('data.previewKey');
        return ['taskId' => 'promotion', 'customerId' => $target, 'customerName' => self::CLIENTS[$target],
            'requestId' => $request, 'previewKey' => $key, 'confirmFinancial' => true, 'reason' => 'تصحيح إسناد التمويل'];
    }

    public function test_correction_moves_only_active_funding_and_preserves_price_rate_fee_balance_and_audit(): void
    {
        $this->openCard('JOD', 20000);
        $this->allocate('old', 120000);
        $this->allocate('new', 90000);
        $this->fund('5.00', 'unrelated');
        $this->fund('100.00');
        $this->getJson(self::PREVIEW)->assertOk()->assertJsonPath('data.financialAmounts.funding', ['USD' => '100.00']);
        $stale = $this->command();
        $version = $this->postJson($this->card.'/exchange', ['version' => $this->statement()['version'],
            'requestId' => 'later-exchange', 'usdRateMicros' => 710000])->assertOk()->json('data.version');
        $before = $this->postJson($this->card.'/fee', ['version' => $version, 'requestId' => 'later-fee',
            'feeBps' => 250])->assertOk()->json('data');
        $this->postJson(self::API, $stale)->assertConflict();
        $input = $this->command();
        $this->assertNotSame($stale['previewKey'], $input['previewKey']);
        $this->postJson(self::API, ['confirmFinancial' => false] + $input)->assertConflict();
        $this->postJson(self::API, ['reason' => ' '] + $input)->assertUnprocessable();
        $this->assertSame($before, $this->statement());
        $this->assertSame('old', Task::findOrFail('promotion')->customer_id);

        $this->postJson(self::API, $input)->assertOk()->assertJsonPath('data.customerId', 'new');
        $after = $this->statement();
        $this->assertSame('new', Task::findOrFail('promotion')->customer_id);
        $this->assertSame('old', Task::findOrFail('unrelated')->customer_id);
        $this->assertSame($before['balanceCents'], $after['balanceCents']);
        $this->assertSame($before['availableCents'], $after['availableCents']);
        $this->assertSame($before['entries'], array_slice($after['entries'], 2));
        $this->assertSame(['old' => 116460, 'new' => 19200], array_column($after['allocations'], 'amountCents', 'customerId'));
        [$issued, $undo, $original] = $after['entries'];
        $this->assertSame(['funding', 'new', -70800, $original['id']],
            [$issued['kind'], $issued['customerId'], $issued['allocationDeltaCents'], $issued['replacesId']]);
        $this->assertSame(['reversal', 'old', 70800, $original['id']],
            [$undo['kind'], $undo['customerId'], $undo['allocationDeltaCents'], $undo['reversesId']]);
        foreach ([$issued, $undo] as $entry) {
            $this->assertSame(['promotion', 'USD', 10000, 708000, 70800, 520, 3682, $input['reason']],
                [$entry['taskId'], $entry['sourceCurrency'], $entry['sourceCents'], $entry['usdRateMicros'],
                    $entry['amountCents'], $entry['feeBps'], $entry['feeCents'], $entry['reason']]);
        }
        $events = AuditEvent::where('action', 'correct-customer')->get();
        $this->assertCount(2, $events);
        $this->assertCount(1, $events->pluck('transaction_id')->filter()->unique());
        $this->postJson(self::API, $input)->assertOk();
        $this->assertSame($after, $this->statement());

        // A second correction should reverse only the latest active replacement, never both debits.
        $this->getJson(self::PREVIEW)->assertOk()->assertJsonPath('data.financialAmounts.funding', ['USD' => '100.00']);
        $this->postJson(self::API, $this->command('old', 'correct-again'))->assertOk();
        $restored = $this->statement();
        $this->assertSame($before['allocations'], $restored['allocations']);
        $this->assertSame($before['balanceCents'], $restored['balanceCents']);
        $this->assertSame($issued['id'], $restored['entries'][1]['reversesId']);
        $this->assertCount(count($before['entries']) + 4, $restored['entries']);
    }

    public function test_preview_reconciles_legacy_receipt_copies_once_and_keeps_currencies_separate(): void
    {
        $this->openCard('JOD', 100000);
        $this->fund('25.15');
        $debit = $this->statement()['entries'][0];
        $paid = ['currency' => 'USD', 'spentAmount' => '25.15', 'publishedAt' => $debit['at'], 'publishedBy' => $debit['actorId']];
        $older = ['publishedAt' => now()->subDays(3)->toIso8601String()] + $paid;
        $legacy = ['currency' => 'JOD', 'spentAmount' => '1.30', 'publishedAt' => now()->subDays(5)->toIso8601String()];
        $task = Task::findOrFail('promotion');
        $task->update(['data' => [
            'pendingPublication' => $paid + ['previousPublications' => [$legacy, $older]],
            'history' => [['type' => 'package_task_reopened', 'previousPublication' => $older]],
        ] + $task->data]);
        $this->getJson(self::PREVIEW)->assertOk()
            ->assertJsonPath('data.financialAmounts.funding', ['JOD' => '1.300', 'USD' => '50.30']);
        $task->update(['data' => ['pendingPublication' => ['spentAmount' => '50.00'] + $paid] + $task->data]);
        $this->getJson(self::PREVIEW)->assertOk()->assertJsonPath('data.financialAmounts.funding', []);
    }

    public function test_preview_uses_fils_for_legacy_card_principal_without_source_currency(): void
    {
        $this->openCard('JOD', 100000);
        $this->fund('12.01');
        $entry = \App\Models\Setting::where('value->taskId', 'promotion')->sole();
        $entry->update(['value' => array_diff_key($entry->value, ['sourceCurrency' => true, 'sourceCents' => true])]);
        $this->getJson(self::PREVIEW)->assertOk()->assertJsonPath('data.financialAmounts.funding', ['JOD' => '8.503']);
    }

    public function test_historical_debit_without_customer_and_its_reversal_stay_in_the_original_statement(): void
    {
        $this->openCard('USD', 10000);
        $this->fund('12.00');
        $entry = \App\Models\Setting::where('value->taskId', 'promotion')->sole();
        $original = array_diff_key($entry->value, ['customerId' => true, 'customer' => true]);
        $entry->update(['value' => $original]);
        $this->postJson(self::API, $this->command())->assertOk();
        $this->assertSame($original, $entry->fresh()->value);
        [$new, $reversal, $old] = $this->statement()['entries'];
        $this->assertSame('new', $new['customerId']);
        $this->assertSame('old', $reversal['customerId']);
        $this->assertSame('old', $old['reportCustomerId']);
        $this->assertSame(self::CLIENTS['old'], $old['reportCustomer']);
    }

    public function test_shortfall_preview_is_read_only_and_separate_consent_protects_customer_allocations(): void
    {
        $this->openCard();
        $this->allocate('old', 10000);
        $this->fund('50.00');
        $before = $this->statement();
        $input = $this->command();
        $warning = $this->getJson(self::PREVIEW.'&customerId=new')->assertOk()
            ->assertJsonPath('data.previewKey', $input['previewKey'])->assertJsonPath('data.targetCustomerId', 'new')
            ->json('data.coverageWarning');
        $this->assertStringContainsString('42.60 USD', $warning);
        $this->assertStringContainsString(self::CLIENTS['old'], $warning);
        $this->postJson(self::API, $input)->assertConflict();
        $this->postJson(self::API, ['confirmReserved' => 'true'] + $input)->assertUnprocessable();
        $this->assertSame($before, $this->statement());
        $this->assertSame('old', Task::findOrFail('promotion')->customer_id);
        $this->postJson(self::API, ['confirmReserved' => true] + $input)->assertOk();
        $after = $this->statement();
        $this->assertSame(5740, $after['balanceCents']);
        $this->assertSame(10000, $after['reservedCents']);
        $this->assertSame(['old' => 10000], array_column($after['allocations'], 'amountCents', 'customerId'));
        $this->assertSame(4260, $after['entries'][0]['shortfallCents']);
    }

    public function test_admin_cancellation_requires_a_matching_full_reversal_for_each_publication_and_keeps_the_ledger(): void
    {
        $this->openCard('JOD', 20000);
        $this->allocate('old', 120000);
        $this->fund('100.00');
        $debit = $this->statement()['entries'][0];
        $task = Task::findOrFail('promotion');
        $receipt = ['spentAmount' => '100.00', 'currency' => 'USD', 'publishedAt' => $debit['at'],
            'publishedBy' => $debit['actorId']];
        $save = function (array $receipt) use ($task) {
            $task->update(['data' => ['history' => [['type' => 'package_task_reopened',
                'previousPublication' => $receipt]]] + $task->data]);
        };
        $save($receipt);
        $this->getJson(self::PREVIEW)->assertOk()->assertJsonPath('data.financialAmounts.funding', ['USD' => '100.00']);
        $preview = fn () => $this->getJson('/api/r34/chat?taskId=promotion&cancellationPreview=1')
            ->assertOk()->json('data.cancellationPreview');
        $this->assertNotEmpty($preview()['blockedReason']);
        $adjusted = $this->postJson($this->card.'/corrections', [
            'requestId' => 'correct-before-refund', 'entryId' => $debit['id'], 'action' => 'edit', 'amountCents' => 8000,
            'reason' => 'تعديل قيمة التمويل', 'version' => $this->statement()['version'],
        ])->assertOk()->json('data');
        $this->getJson(self::PREVIEW)->assertOk()->assertJsonPath('data.financialAmounts.funding', ['USD' => '80.00']);
        // With an older $15 package payment, only that gap and the edited $80 remain.
        $plan = PublishingPaymentCards::fundingForCorrection(['promotion'], ['customerId' => 'old', 'customer' => self::CLIENTS['old']]);
        $tasks = ['promotion' => $task->data];
        $this->assertSame(['USD' => '95.00'], PublishingPaymentCards::transferFundingAmounts($plan, $tasks,
            ['currency' => 'USD', 'spentAmount' => '115.00']));
        $this->assertSame([], PublishingPaymentCards::transferFundingAmounts($plan, $tasks,
            ['currency' => 'USD', 'spentAmount' => '99.00']));
        $this->assertSame([], PublishingPaymentCards::transferFundingAmounts($plan, $tasks,
            ['currency' => 'JOD', 'spentAmount' => '115.00']));
        $this->assertNotEmpty($preview()['blockedReason']);
        $ledger = $this->postJson($this->card.'/corrections', [
            'requestId' => 'void-after-correction', 'entryId' => $adjusted['entries'][0]['id'], 'action' => 'void',
            'reason' => 'لم يتم الدفع', 'version' => $adjusted['version'],
        ])->assertOk()->json('data');
        $this->getJson(self::PREVIEW)->assertOk()->assertJsonPath('data.financialAmounts.funding', []);
        $save(['currency' => 'JOD'] + $receipt);
        $this->assertNotEmpty($preview()['blockedReason']);
        $save(['spentAmount' => '120.00'] + $receipt);
        $this->assertNotEmpty($preview()['blockedReason']);
        $save(['previousPublications' => [$receipt]] + $receipt);
        $this->assertNotEmpty($preview()['blockedReason']);
        $save($receipt);
        $check = $preview();
        $this->assertNull($check['blockedReason']);
        $this->assertStringContainsString('عُكس التمويل بالكامل', $check['pricingWarning']);
        $command = ['taskId' => 'promotion', 'requestId' => 'cancel-after-refund', 'reason' => 'تم إلغاء الدفع',
            'cascadeToken' => $check['token'], '_version' => $task->version];
        $this->postJson('/api/r34/cancelled-tasks/cancel', $command)->assertConflict();
        $this->postJson('/api/r34/cancelled-tasks/cancel', ['confirmPricing' => true] + $command)
            ->assertOk()->assertJsonPath('data.task.status', 'cancelled');
        $this->assertSame($ledger, $this->statement());
        $this->assertSame($receipt, $task->fresh()->data['history'][0]['previousPublication']);
    }

    public function test_priced_package_archives_only_after_all_recorded_spend_is_covered_by_a_full_reversal(): void
    {
        $package = $this->postJson('/api/customer-packages', [
            'name' => 'باقة نشر', 'customerId' => 'old', 'budget' => '100.00', 'currency' => 'USD',
            'serviceFee' => '20', 'adFee' => '100', 'targets' => ['reel' => 1, 'post' => 0, 'story' => 0],
            'requestId' => 'create-funded-package',
        ])->assertCreated()->json('data.id');
        $task = Task::findOrFail('promotion');
        $task->update(['data' => ['customerPackageId' => $package, 'packageItemType' => 'reel'] + $task->data]);
        CustomerPackages::recordPublication($this->admin, $task->document(), [
            'spentAmount' => '50.00', 'currency' => 'USD',
        ], 'package-publication');
        $this->getJson(self::PREVIEW)->assertOk()->assertJsonPath('data.financialAmounts.funding', ['USD' => '50.00']);
        $url = '/api/customer-packages/'.$package;
        $this->assertNotEmpty($this->getJson($url)->assertOk()->json('data.archivePreview.blockedReason'));
        $this->openCard('JOD', 100000);
        $this->fund('50.00');
        $this->getJson(self::PREVIEW)->assertOk()->assertJsonPath('data.financialAmounts.funding', ['USD' => '50.00']);
        $this->assertNotEmpty($this->getJson($url)->assertOk()->json('data.archivePreview.blockedReason'));
        $card = $this->statement();
        $ledger = $this->postJson($this->card.'/corrections', ['action' => 'refund', 'keepFee' => false,
            'entryId' => $card['entries'][0]['id'], 'version' => $card['version'],
            'requestId' => 'full-package-refund', 'reason' => 'استرداد كامل'])->assertOk()->json('data');
        $this->getJson(self::PREVIEW)->assertOk()->assertJsonPath('data.financialAmounts.funding', []);
        $preview = $this->getJson($url)->assertOk()->assertJsonMissingPath('data.archivePreview.blockedReason')
            ->json('data.archivePreview');
        $this->assertStringContainsString('عُكس التمويل بالكامل', $preview['pricingWarning']);
        $this->postJson($url.'/archive', ['previewKey' => $preview['key'], 'confirmPricing' => true,
            'requestId' => 'archive-refunded-package', 'reason' => 'ألغى العميل الطلب'])->assertOk();
        $this->assertSame($ledger, $this->statement());
        $this->assertSame('cancelled', $task->fresh()->status);
    }

    public function test_admin_cannot_cancel_when_refund_retained_the_fee(): void
    {
        $this->openCard('USD', 10000);
        $this->fund('15.00');
        $card = $this->statement();
        $this->postJson($this->card.'/corrections', ['action' => 'refund', 'keepFee' => true,
            'entryId' => $card['entries'][0]['id'], 'version' => $card['version'],
            'requestId' => 'partial-fee-refund', 'reason' => 'ردّ القيمة فقط'])->assertOk();
        $this->assertNotEmpty($this->getJson('/api/r34/chat?taskId=promotion&cancellationPreview=1')
            ->assertOk()->json('data.cancellationPreview.blockedReason'));
    }

    public function test_only_primary_admin_may_preview_or_move_linked_funding(): void
    {
        $this->openCard('USD', 10000);
        $this->fund('15.00');
        $input = $this->command();
        $before = $this->statement();
        foreach (['role_admin', 'app_programmer'] as $role) {
            $this->login('other-'.$role, $role);
            $this->getJson(self::PREVIEW.'&customerId=new')->assertForbidden();
            $this->postJson(self::API, $input)->assertForbidden();
            $this->assertSame($before, $this->statement());
        }
    }
}
