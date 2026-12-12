<?php

namespace Tests\Feature;

use App\Models\{Employee, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PackagePromotionCardTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/publishing-calendar/promotion-cards';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        config(['mosh.publishing_calendar_accounts' => ['U-FIRAS' => 'E-FIRAS']]);
    }

    private function account(string $name): User
    {
        $employee = Employee::create([
            'id' => 'E-'.$name, 'status' => 'active', 'department' => 'السوشال ميديا',
            'data' => ['name' => $name, 'department' => 'السوشال ميديا', 'employmentStatus' => 'active', 'active' => true],
        ]);
        return User::create([
            'id' => 'U-'.$name, 'name' => $name, 'username' => strtolower($name), 'password' => 'Card-fixture-pass-123!',
            'role_id' => 'role_employee', 'employee_id' => $employee->id, 'department' => $employee->department,
            'active' => true, 'is_root' => false, 'must_change' => false, 'auth_version' => 1, 'version' => 1, 'data' => [],
        ]);
    }

    private function signInAs(User $user): void
    {
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'last_activity' => time()]);
    }

    private function client(string $name, string $requestId): string
    {
        return $this->postJson('/api/publishing-calendar/clients', ['name' => $name, 'requestId' => $requestId])
            ->assertCreated()->json('data.id');
    }

    public function test_card_tracks_five_promotions_and_settled_draws_without_double_charging(): void
    {
        $this->signInAs($this->account('FIRAS'));
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.cards', []);
        $opening = ['name' => 'بطاقة الترويج', 'initialAmountCents' => 20000, 'initialDate' => '2026-12-10',
            'requestId' => 'promo-card-opening'];
        $id = $this->postJson(self::API, $opening)->assertCreated()->assertJsonPath('data.balanceCents', 20000)
            ->assertJsonPath('data.version', 1)->assertJsonPath('data.entries.0.kind', 'topup')
            ->assertJsonPath('data.entries.0.date', '2026-12-10')->json('data.id');
        $this->postJson(self::API, $opening)->assertCreated()->assertJsonPath('data.id', $id);
        $base = self::API.'/'.$id.'/entries';
        $remaining = 20000;
        $promotions = [];
        foreach ([2000, 1000, 3000, 2500, 1500] as $i => $price) {
            $client = $this->client('عميل '.($i + 1), 'promo-card-client-'.$i);
            $entry = ['kind' => 'promotion', 'clientId' => $client, 'amountCents' => $price, 'date' => '2026-12-11',
                'version' => $i + 1, 'requestId' => 'promo-card-price-'.$i];
            $remaining -= $price;
            $response = $this->postJson($base, $entry)->assertCreated()->assertJsonPath('data.balanceCents', $remaining)
                ->assertJsonPath('data.entries.'.($i + 1).'.clientName', 'عميل '.($i + 1));
            $promotions[] = $response->json('data.entries.'.($i + 1).'.id');
        }
        $response->assertJsonPath('data.balanceCents', 10000)->assertJsonPath('data.totalActualWithdrawalCents', 0);

        $settlement = ['actualAmountCents' => 2000, 'actualDate' => '2026-12-12', 'version' => 6, 'requestId' => 'promo-card-settlement'];
        $url = $base.'/'.$promotions[0].'/settlement';
        $this->postJson($url, $settlement)->assertOk()->assertJsonPath('data.balanceCents', 10000)
            ->assertJsonPath('data.entries.1.actualDate', '2026-12-12')->assertJsonPath('data.entries.1.effectiveAmountCents', 2000)
            ->assertJsonPath('data.totalActualWithdrawalCents', 2000);
        $this->postJson($url, $settlement)->assertOk()->assertJsonPath('data.version', 7)->assertJsonCount(6, 'data.entries');

        $this->postJson($base.'/'.$promotions[1].'/settlement', ['actualAmountCents' => 750, 'actualDate' => '2026-12-12',
            'version' => 7, 'requestId' => 'promo-card-price-corrected'])->assertOk()->assertJsonPath('data.balanceCents', 10250);
        $this->postJson($base, ['kind' => 'withdrawal', 'date' => '2026-12-12', 'amountCents' => 250,
            'version' => 8, 'requestId' => 'promo-card-separate-fee'])->assertCreated()->assertJsonPath('data.balanceCents', 10000)
            ->assertJsonPath('data.totalWithdrawalCents', 250)->assertJsonPath('data.totalActualWithdrawalCents', 3000);
        $this->getJson(self::API)->assertOk()->assertJsonCount(1, 'data.cards')
            ->assertJsonPath('data.cards.0.balanceCents', 10000)->assertJsonPath('data.cards.0.version', 9);
    }

    public function test_card_is_private_and_rejects_bad_dates_or_stale_writes(): void
    {
        $this->getJson(self::API)->assertUnauthorized();
        $firas = $this->account('FIRAS');
        $sharif = $this->account('SHARIF');
        $this->signInAs($firas);
        $this->postJson(self::API, ['name' => 'حركة ناقصة', 'initialAmountCents' => 500, 'requestId' => 'promo-card-no-date'])
            ->assertUnprocessable();
        $id = $this->postJson(self::API, ['name' => 'بطاقة', 'requestId' => 'private-promo-card'])
            ->assertCreated()->assertJsonPath('data.balanceCents', 0)->json('data.id');
        $base = self::API.'/'.$id.'/entries';
        $fund = ['kind' => 'topup', 'date' => '2026-12-09', 'amountCents' => 1000, 'version' => 1, 'requestId' => 'private-card-topup'];

        $this->signInAs($sharif);
        $this->getJson(self::API)->assertForbidden();
        $this->postJson(self::API, ['name' => 'خاص', 'requestId' => 'private-sharif-create'])->assertForbidden();
        $this->postJson($base, $fund)->assertForbidden();
        $this->postJson($base.'/'.str_repeat('A', 26).'/settlement', [])->assertForbidden();

        $this->signInAs($firas);
        $this->postJson($base, [...$fund, 'date' => '2026-02-31'])->assertUnprocessable();
        $this->postJson($base, [...$fund, 'actualAmountCents' => 10, 'actualDate' => '2026-12-09'])->assertUnprocessable();
        $this->postJson($base, [...$fund, 'kind' => 'promotion', 'clientId' => 'missing'])->assertNotFound();
        $entryId = $this->postJson($base, $fund)->assertCreated()->assertJsonPath('data.balanceCents', 1000)->json('data.entries.0.id');
        $this->postJson($base, [...$fund, 'requestId' => 'different-stale-topup'])->assertConflict();
        $this->postJson($base.'/'.$entryId.'/settlement', ['actualAmountCents' => 500, 'actualDate' => '2026-12-10',
            'version' => 2, 'requestId' => 'cannot-settle-topup'])->assertNotFound();
        $this->getJson(self::API)->assertOk()->assertJsonCount(1, 'data.cards.0.entries');
    }
}
