<?php

namespace Tests\Feature;

use App\Models\{Employee, Setting, User};
use App\Support\{ClientPromotionReport, DailyPublication, PromotionReport, PublishingCalendar, SponsoredCollections};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PublishingCalendarTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/publishing-calendar';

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

    private function account(string $id, bool $root = false): User
    {
        $employee = Employee::create([
            'id' => 'E-'.$id, 'status' => 'active', 'department' => 'السوشال ميديا',
            'data' => ['name' => $id, 'department' => 'السوشال ميديا', 'employmentStatus' => 'active', 'active' => true],
        ]);
        return User::create([
            'id' => 'U-'.$id, 'name' => $id, 'username' => strtolower($id), 'password' => 'Calendar-fixture-pass-123!',
            'role_id' => $root ? 'app_programmer' : 'role_employee',
            'employee_id' => $employee->id, 'department' => $employee->department,
            'active' => true, 'is_root' => $root, 'must_change' => false, 'auth_version' => 1,
            'version' => 1, 'data' => [],
        ]);
    }

    private function signInAs(User $user): void
    {
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'last_activity' => time()]);
    }

    public function test_saved_period_directory_lists_every_table_kind_and_requires_firas(): void
    {
        $firas = $this->account('FIRAS');
        $sharif = $this->account('SHARIF');
        $this->signInAs($firas);
        $client = $this->postJson(self::API.'/clients', ['name' => 'عميل محفوظ', 'requestId' => 'picker-client'])
            ->assertCreated()->json('data.id');
        $month = [
            'calendar' => PublishingCalendar::monthKey(2028, 2, $client),
            'promotion' => PromotionReport::monthKey(2028, 2),
            'publication' => DailyPublication::monthKey(2028, 2),
            'clientPromotion' => ClientPromotionReport::monthKey(2028, 2, $client),
        ];
        foreach ($month as $key) Setting::create(['id' => $key, 'version' => 3, 'value' => ['rows' => []]]);
        Setting::create(['id' => DailyPublication::monthKey(2028, 1), 'version' => 2, 'value' => ['_periodDeleted' => true]]);
        foreach ([false, true] as $sela) {
            Setting::create(['id' => SponsoredCollections::yearKey(2028, $sela), 'version' => 4,
                'value' => ['rows' => [['date' => '2028-02-29', 'client' => 'private']], 'cards' => [['month' => 2]]]]);
        }
        $path = self::API.'/saved-periods';
        $tables = $this->getJson($path)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonCount(6, 'data.tables')->json('data.tables');
        $this->assertEqualsCanonicalizing([...array_keys($month), 'collections', 'selaCollections'], array_column($tables, 'kind'));
        foreach ($tables as $table) {
            $this->assertSame(2, $table['month']);
            $this->assertArrayNotHasKey('rows', $table);
            if (in_array($table['kind'], ['calendar', 'clientPromotion'], true)) $this->assertSame($client, $table['clientId']);
        }
        $this->signInAs($sharif);
        $this->getJson($path)->assertForbidden();
        $this->deleteJson($path, ['kind' => 'calendar', 'year' => 2028, 'month' => 2, 'clientId' => $client,
            'version' => 3, 'requestId' => 'picker-denied-delete'])->assertForbidden();
    }

    public function test_deletion_is_versioned_idempotent_and_preserves_unrelated_periods(): void
    {
        $this->signInAs($this->account('FIRAS'));
        $client = $this->postJson(self::API.'/clients', ['name' => 'أول عميل', 'requestId' => 'delete-period-client'])
            ->assertCreated()->json('data.id');
        $path = self::API.'/saved-periods';
        $month = self::API.'/2028/2/'.$client;
        $calendar = ['version' => 0, 'postsTarget' => 7, 'reelsTarget' => 0, 'rows' => [], 'requestId' => 'delete-calendar-seed'];
        $this->putJson($month, $calendar)->assertOk()->assertJsonPath('data.version', 1);
        $change = ['kind' => 'calendar', 'year' => 2028, 'month' => 2, 'clientId' => $client,
            'version' => 1, 'requestId' => 'delete-calendar-confirm'];
        $this->deleteJson($path, [...$change, 'version' => 2, 'requestId' => 'delete-calendar-stale'])->assertConflict();
        $this->deleteJson($path, $change)->assertOk()->assertJsonPath('data.deleted', true);
        $this->getJson($path)->assertOk()->assertJsonCount(0, 'data.tables');
        $this->getJson(self::API.'/tables')->assertOk()->assertJsonCount(0, 'data.tables');
        $this->getJson(self::API.'/clients')->assertOk()->assertJsonPath('data.clients.0.id', $client);
        $this->getJson($month)->assertOk()->assertJsonPath('data.postsTarget', 0)
            ->assertJsonPath('data.deleted', true)->assertJsonPath('data.version', 2);
        $this->putJson($month, [...$calendar, 'version' => 1, 'requestId' => 'delete-stale-before-recreate'])->assertConflict();
        $this->putJson($month, [...$calendar, 'version' => 2, 'requestId' => 'delete-recreate-calendar'])->assertOk();
        $this->deleteJson($path, $change)->assertOk()->assertJsonPath('data.deleted', true);
        $this->getJson($month)->assertOk()->assertJsonPath('data.postsTarget', 7)->assertJsonPath('data.version', 3);

        $january = ['date' => '2028-01-02', 'client' => 'January entry'];
        $february = ['date' => '2028-02-02', 'client' => 'February entry'];
        foreach (['collections' => false, 'selaCollections' => true] as $kind => $sela) {
            $key = SponsoredCollections::yearKey(2028, $sela);
            Setting::create(['id' => $key, 'version' => 1, 'value' => ['rows' => [$january, $february],
                'cards' => [['month' => 1], ['month' => 2]]]]);
            $this->deleteJson($path, ['kind' => $kind, 'year' => 2028, 'month' => 2, 'version' => 1,
                'requestId' => 'delete-Feb-'.$kind])->assertOk()->assertJsonPath('data.deleted', true);
            $saved = Setting::findOrFail($key);
            $this->assertSame(2, $saved->version);
            $this->assertSame(['rows' => [$january], 'cards' => [['month' => 1]]], $saved->value);
        }
        $directories = $this->getJson($path)->assertOk()->assertJsonCount(3, 'data.tables')->json('data.tables');
        $this->assertSame([2, 1, 1], array_column($directories, 'month'));
    }

    public function test_all_six_tables_require_firas_active_pair_and_keep_generic_settings_private(): void
    {
        $this->getJson(self::API.'/clients')->assertUnauthorized();
        $this->getJson(self::API.'/tables')->assertUnauthorized();
        $authorized = $this->account('FIRAS');
        $sharif = $this->account('SHARIF');
        $other = $this->account('OTHER');
        $root = $this->account('ROOT', true);
        $this->signInAs($authorized);
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.canAccessPublishingCalendar', true);
        $clientId = $this->postJson(self::API.'/clients', ['name' => 'عميل خاص', 'requestId' => 'private-create-test'])
            ->assertCreated()->json('data.id');
        $paths = [
            '/2026/12/'.$clientId,
            '/promotion-reports/2026/12',
            '/daily-publication/2026/12',
            '/client-promotion/2026/12/'.$clientId,
            '/sponsored-collections/2026',
            '/sela-store-collections/2026',
        ];
        foreach ($paths as $path) $this->getJson(self::API.$path)->assertOk();

        foreach ([$sharif, $other, $root] as $unauthorized) {
            $this->signInAs($unauthorized);
            $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.canAccessPublishingCalendar', false);
            $this->getJson(self::API.'/clients')->assertForbidden();
            $this->getJson(self::API.'/tables')->assertForbidden();
            $this->postJson(self::API.'/clients', [])->assertForbidden();
            foreach ($paths as $path) {
                $this->getJson(self::API.$path)->assertForbidden();
                $this->putJson(self::API.$path, [])->assertForbidden();
            }
        }

        $key = PublishingCalendar::CLIENTS_KEY;
        $this->getJson('/api/settings/'.$key)->assertNotFound();
        $this->postJson('/api/transactions', ['operations' => [
            ['resource' => 'settings/'.$key, 'action' => 'update', 'version' => 1, 'data' => ['clients' => []]],
        ]], ['Idempotency-Key' => 'private-calendar-settings'])->assertNotFound();

        $employee = $authorized->employee;
        $employee->update(['data' => array_replace($employee->data, ['archivedAt' => '2026-12-01'])]);
        $this->signInAs($authorized);
        $this->getJson(self::API.'/clients')->assertForbidden();
        $employee->update(['data' => array_replace($employee->data, ['archivedAt' => null])]);
        $replacement = $other->employee_id;
        $other->update(['employee_id' => null]);
        $authorized->update(['employee_id' => $replacement]);
        $this->signInAs($authorized->fresh());
        $this->getJson(self::API.'/clients')->assertForbidden();
    }

    public function test_firas_can_open_and_edit_months_previously_saved_by_sharif(): void
    {
        $first = $this->account('FIRAS');
        $second = $this->account('SHARIF');
        config(['mosh.publishing_calendar_accounts' => [$first->id => $first->employee_id, $second->id => $second->employee_id]]);
        $this->signInAs($second);
        $this->getJson(self::API.'/clients')->assertOk()->assertExactJson(['success' => true, 'data' => ['clients' => []]]);
        $this->assertFalse(Setting::whereKey(PublishingCalendar::CLIENTS_KEY)->exists());

        $name = ['name' => 'عميل تجريبي', 'requestId' => 'client-calendar-first'];
        $clientId = $this->postJson(self::API.'/clients', $name)->assertCreated()->json('data.id');
        $this->postJson(self::API.'/clients', $name)->assertCreated()->assertJsonPath('data.id', $clientId);
        $this->postJson(self::API.'/clients', [...$name, 'requestId' => 'client-another-duplicate'])->assertConflict();
        $otherClient = $this->postJson(self::API.'/clients', ['name' => 'عميل آخر', 'requestId' => 'client-calendar-second'])
            ->assertCreated()->json('data.id');
        $path = self::API.'/2028/2/'.$clientId;
        $this->getJson($path)->assertOk()->assertJsonPath('data.version', 0)->assertJsonPath('data.daysInMonth', 29)
            ->assertJsonCount(29, 'data.rows')->assertJsonPath('data.rows.28.postPublished', false);

        $key = PublishingCalendar::monthKey(2028, 2, $clientId);
        $this->assertFalse(Setting::whereKey($key)->exists());
        $row = ['day' => 29, 'postText' => "فكرة جديدة\nتفاصيل المنشور", 'postPublished' => true, 'postNotes' => 'تمت المراجعة',
            'reelText' => 'فيديو تعريفي', 'reelPublished' => false, 'reelNotes' => 'قيد التحضير'];
        $values = ['version' => 0, 'postsTarget' => 12, 'reelsTarget' => 5, 'rows' => [$row], 'requestId' => 'calendar-save-first'];
        $this->putJson($path, $values)->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.rows.28', $row);
        $this->putJson($path, $values)->assertOk()->assertJsonPath('data.version', 1);
        $this->putJson($path, [...$values, 'postsTarget' => 13])->assertConflict();
        $this->putJson($path, [...$values, 'requestId' => 'calendar-save-stale'])->assertConflict();

        config(['mosh.publishing_calendar_accounts' => [$first->id => $first->employee_id]]);
        $this->getJson($path)->assertForbidden();
        $this->signInAs($first);
        $this->getJson(self::API.'/clients')->assertOk()->assertJsonCount(2, 'data.clients');
        $this->getJson($path)->assertOk()->assertJsonPath('data.postsTarget', 12)
            ->assertJsonPath('data.reelsTarget', 5)->assertJsonPath('data.rows.28', $row);
        $this->getJson(self::API.'/2027/2/'.$clientId)->assertOk()->assertJsonPath('data.daysInMonth', 28)
            ->assertJsonPath('data.version', 0)->assertJsonPath('data.postsTarget', 0);
        $this->getJson(self::API.'/2028/2/'.$otherClient)->assertOk()->assertJsonPath('data.version', 0);
        $this->getJson(self::API.'/2040/12/'.$clientId)->assertOk()->assertJsonPath('data.daysInMonth', 31);

        $this->putJson($path, [...$values, 'version' => 1, 'reelsTarget' => 7, 'requestId' => 'firas-edit'])
            ->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.reelsTarget', 7);
        $this->putJson($path, [...$values, 'version' => 2, 'rows' => [$row, $row], 'requestId' => 'duplicate-day-edit'])->assertUnprocessable();
        $this->putJson($path, [...$values, 'version' => 2, 'rows' => [['day' => 30]], 'requestId' => 'invalid-day-edit'])->assertUnprocessable();
        $this->getJson(self::API.'/2028/13/'.$clientId)->assertUnprocessable();
        $this->getJson(self::API.'/0/2/'.$clientId)->assertUnprocessable();
        $this->getJson(self::API.'/2028/2/nonexistent')->assertNotFound();
        $this->assertSame(2, Setting::findOrFail($key)->version);
    }

    public function test_saved_table_list_returns_only_valid_saved_catalog_periods_and_no_cells(): void
    {
        $first = $this->account('FIRAS');
        $this->signInAs($first);
        $this->getJson(self::API.'/tables')->assertOk()->assertExactJson(['success' => true, 'data' => ['tables' => []]]);
        $older = $this->postJson(self::API.'/clients', ['name' => 'عميل كانون الأول', 'requestId' => 'table-old-client'])
            ->assertCreated()->json('data.id');
        $newer = $this->postJson(self::API.'/clients', ['name' => 'عميل شباط', 'requestId' => 'table-new-client'])
            ->assertCreated()->json('data.id');
        $this->getJson(self::API.'/2030/1/'.$older)->assertOk()->assertJsonPath('data.version', 0);
        $this->getJson(self::API.'/tables')->assertOk()->assertJsonCount(0, 'data.tables');

        $values = ['version' => 0, 'postsTarget' => 2, 'reelsTarget' => 3, 'rows' => [
            ['day' => 1, 'postText' => 'نص خاص في خلية الجدول', 'postPublished' => true],
        ]];
        $this->putJson(self::API.'/2029/2/'.$newer, [...$values, 'requestId' => 'table-save-newer'])->assertOk();
        $this->putJson(self::API.'/2028/12/'.$older, [...$values, 'requestId' => 'table-save-older'])->assertOk();
        Setting::create(['id' => PublishingCalendar::monthKey(2031, 1, 'missing-client'), 'version' => 1, 'value' => $values]);
        Setting::create(['id' => PublishingCalendar::monthKey(2032, 13, $older), 'version' => 1, 'value' => $values]);

        $response = $this->getJson(self::API.'/tables')->assertOk()->assertExactJson(['success' => true, 'data' => ['tables' => [
            ['clientId' => $newer, 'name' => 'عميل شباط', 'year' => 2029, 'month' => 2],
            ['clientId' => $older, 'name' => 'عميل كانون الأول', 'year' => 2028, 'month' => 12],
        ]]]);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_promotion_report_is_private_blank_until_saved_and_independent_from_publishing_tables(): void
    {
        $path = self::API.'/promotion-reports/2028/2';
        $key = PromotionReport::monthKey(2028, 2);
        $this->getJson($path)->assertUnauthorized();
        $this->putJson($path, [])->assertUnauthorized();
        $first = $this->account('FIRAS');
        $this->signInAs($first);

        $default = ['year' => 2028, 'month' => 2, 'version' => 0, 'link' => '', 'balance' => '', 'rows' => []];
        $response = $this->getJson($path)->assertOk()->assertExactJson(['success' => true, 'data' => $default]);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertFalse(Setting::whereKey($key)->exists());

        $rows = [
            ['date' => '2028-03-01', 'page' => 'صفحة أولى', 'instagram' => 'سطر ترويج', 'facebook' => 'FB-001',
                'postType' => 'ريل', 'price' => '010.00 USD'],
            ['date' => '2028-02-29', 'page' => 'صفحة ثانية', 'instagram' => 'yes', 'facebook' => '',
                'postType' => 'منشور', 'price' => 'ألف ليرة'],
        ];
        $data = ['version' => 0, 'link' => 'https://example.test/source', 'balance' => '250.50 USD', 'rows' => $rows,
            'requestId' => 'promotion-report-save'];
        $this->putJson($path, $data)->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.rows', $rows);
        $this->putJson($path, $data)->assertOk()->assertJsonPath('data.version', 1);
        $this->putJson($path, [...$data, 'balance' => 'different'])->assertConflict();
        $this->putJson($path, [...$data, 'requestId' => 'promotion-stale-save'])->assertConflict();

        $this->getJson($path)->assertOk()->assertJsonPath('data.balance', '250.50 USD')
            ->assertJsonPath('data.link', 'https://example.test/source')->assertJsonPath('data.rows', $rows);
        $this->getJson(self::API.'/promotion-reports/2028/3')->assertOk()->assertJsonPath('data.version', 0);
        $this->getJson(self::API.'/promotion-reports/2027/2')->assertOk()->assertJsonPath('data.version', 0);
        $this->getJson(self::API.'/tables')->assertOk()->assertJsonCount(0, 'data.tables');
        $this->getJson(self::API.'/promotion-reports/2028/13')->assertUnprocessable();
        $this->putJson($path, [...$data, 'version' => 1, 'rows' => [['date' => '2027-02-29']],
            'requestId' => 'promotion-invalid-date'])->assertUnprocessable();
        $this->putJson($path, [...$data, 'version' => 1, 'rows' => array_fill(0, 501, ['page' => 'صفحة']),
            'requestId' => 'promotion-too-many-rows'])->assertUnprocessable();

        $this->putJson($path, ['version' => 1, 'rows' => [['page' => 'صفحة فقط']], 'requestId' => 'promotion-next-version'])
            ->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.link', '')
            ->assertJsonPath('data.balance', '')->assertJsonPath('data.rows.0', [
                'date' => '', 'page' => 'صفحة فقط', 'instagram' => '', 'facebook' => '', 'postType' => '', 'price' => '',
            ]);

        foreach ([$this->account('OTHER'), $this->account('ROOT', true)] as $unauthorized) {
            $this->signInAs($unauthorized);
            $this->getJson($path)->assertForbidden();
            $this->putJson($path, ['version' => 2, 'rows' => [], 'requestId' => 'promotion-forbidden'])->assertForbidden();
            $this->getJson('/api/settings/'.$key)->assertNotFound();
        }
        $this->assertSame(2, Setting::findOrFail($key)->version);
    }

    public function test_daily_publication_saves_private_ordered_rows_with_month_specific_days(): void
    {
        $path = self::API.'/daily-publication/2028/2';
        $key = DailyPublication::monthKey(2028, 2);
        $this->getJson($path)->assertUnauthorized();
        $first = $this->account('FIRAS');
        $this->signInAs($first);

        $response = $this->getJson($path)->assertOk()->assertExactJson(['success' => true, 'data' => [
            'year' => 2028, 'month' => 2, 'version' => 0, 'publishDate' => '',
            'managerCount' => 0, 'pageCount' => 0, 'storyCount' => 0, 'rows' => [],
        ]]);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertFalse(Setting::whereKey($key)->exists());

        $rows = [
            ['manager' => 'مدير أول', 'day' => '29', 'page' => 'صفحة أولى', 'postType1' => 'Post&Motion',
                'postType2' => '', 'story' => 'Story 1', 'notes' => "ملاحظة أولى\nسطر آخر"],
            ['manager' => 'مدير ثانٍ', 'day' => '01', 'page' => 'صفحة ثانية', 'postType1' => 'Reel',
                'postType2' => 'Motion', 'story' => '', 'notes' => ''],
            ['manager' => 'مدير ثالث', 'day' => '29', 'page' => 'صفحة ثالثة', 'postType1' => 'Post',
                'postType2' => 'Post', 'story' => '', 'notes' => 'يوم مكرر مسموح'],
        ];
        $data = ['version' => 0, 'publishDate' => '2028-02-29', 'managerCount' => 4, 'pageCount' => 9, 'storyCount' => 12,
            'rows' => $rows, 'requestId' => 'daily-publication-save'];
        $rows[1]['day'] = '1';
        $this->putJson($path, $data)->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.rows', $rows);
        $this->putJson($path, $data)->assertOk()->assertJsonPath('data.version', 1);
        $this->putJson($path, [...$data, 'rows' => []])->assertConflict();
        $this->putJson($path, [...$data, 'requestId' => 'daily-publication-stale'])->assertConflict();

        $this->getJson($path)->assertOk()->assertJsonPath('data.publishDate', '2028-02-29')->assertJsonPath('data.rows', $rows)
            ->assertJsonPath('data.managerCount', 4)->assertJsonPath('data.pageCount', 9)->assertJsonPath('data.storyCount', 12);
        $this->getJson(self::API.'/daily-publication/2028/3')->assertOk()->assertJsonPath('data.version', 0);
        $this->getJson(self::API.'/daily-publication/2027/2')->assertOk()->assertJsonPath('data.version', 0);
        $this->getJson(self::API.'/promotion-reports/2028/2')->assertOk()->assertJsonPath('data.version', 0);
        $this->getJson(self::API.'/tables')->assertOk()->assertJsonCount(0, 'data.tables');
        $this->getJson(self::API.'/daily-publication/2028/13')->assertUnprocessable();
        $this->putJson(self::API.'/daily-publication/2027/2', [...$data, 'publishDate' => '2027-02-28'])->assertUnprocessable();
        $this->putJson($path, [...$data, 'version' => 1, 'publishDate' => '2028-03-01',
            'requestId' => 'daily-wrong-header-date'])->assertUnprocessable();
        $this->putJson($path, [...$data, 'version' => 1, 'publishDate' => '2028-02-30',
            'requestId' => 'daily-invalid-header-date'])->assertUnprocessable();
        $this->putJson($path, [...$data, 'version' => 1, 'managerCount' => -1,
            'requestId' => 'daily-negative-counter'])->assertUnprocessable();
        $this->putJson($path, [...$data, 'version' => 1, 'storyCount' => 2147483648,
            'requestId' => 'daily-out-of-range-counter'])->assertUnprocessable();
        foreach ([
            [['day' => '0']],
            [['day' => 15]],
            [['postType1' => 'post']],
            [['postType2' => 'Other']],
            [['manager' => str_repeat('أ', 501)]],
            array_fill(0, 501, ['page' => 'صفحة']),
        ] as $index => $invalidRows) {
            $this->putJson($path, ['version' => 1, 'rows' => $invalidRows, 'requestId' => 'daily-invalid-'.$index])
                ->assertUnprocessable();
        }

        $this->putJson($path, ['version' => 1, 'rows' => [['page' => 'صفحة فقط', 'day' => '']], 'requestId' => 'daily-next-version'])
            ->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.publishDate', '')
            ->assertJsonPath('data.storyCount', 0)->assertJsonPath('data.rows.0', [
                'manager' => '', 'day' => '', 'page' => 'صفحة فقط', 'postType1' => '', 'postType2' => '', 'story' => '', 'notes' => '',
            ]);

        foreach ([$this->account('OTHER'), $this->account('ROOT', true)] as $unauthorized) {
            $this->signInAs($unauthorized);
            $this->getJson($path)->assertForbidden();
            $this->putJson($path, ['version' => 2, 'rows' => [], 'requestId' => 'daily-forbidden'])->assertForbidden();
            $this->getJson('/api/settings/'.$key)->assertNotFound();
        }
        $this->assertSame(2, Setting::findOrFail($key)->version);
    }

    public function test_client_promotion_report_is_private_and_saves_independently_per_client_and_period(): void
    {
        $reports = self::API.'/client-promotion';
        $this->getJson($reports.'/2028/2/missing')->assertUnauthorized();
        $first = $this->account('FIRAS');
        $this->signInAs($first);

        $client = $this->postJson(self::API.'/clients', ['name' => 'عميل ترويج', 'requestId' => 'client-promo-new'])
            ->assertCreated()->json('data');
        $otherClient = $this->postJson(self::API.'/clients', ['name' => 'عميل آخر', 'requestId' => 'client-promo-other'])
            ->assertCreated()->json('data.id');
        $path = $reports.'/2028/2/'.$client['id'];
        $key = ClientPromotionReport::monthKey(2028, 2, $client['id']);
        $response = $this->getJson($path)->assertOk()->assertExactJson(['success' => true, 'data' => [
            'year' => 2028, 'month' => 2, 'version' => 0, 'client' => $client,
            'publishDate' => '', 'packageNote' => '', 'rows' => [],
        ]]);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertFalse(Setting::whereKey($key)->exists());

        $rows = [
            ['date' => '2028-03-01', 'page' => 'صفحة أولى', 'postType1' => 'Post', 'postType2' => 'Reel', 'withdrawal' => '010.00 USD'],
            ['date' => '2028-03-01', 'page' => 'صفحة ثانية', 'postType1' => 'Post&Motion', 'postType2' => 'Motion', 'withdrawal' => 'تسوية'],
        ];
        $data = ['version' => 0, 'publishDate' => '2028-02-29', 'packageNote' => "باقة خاصة\nسطر آخر",
            'rows' => $rows, 'requestId' => 'client-report-save'];
        $this->putJson($path, $data)->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.rows', $rows);
        $this->putJson($path, $data)->assertOk()->assertJsonPath('data.version', 1);
        $this->putJson($path, [...$data, 'rows' => []])->assertConflict();
        $this->putJson($path, [...$data, 'requestId' => 'client-report-stale'])->assertConflict();

        $this->getJson($path)->assertOk()->assertJsonPath('data.publishDate', '2028-02-29')
            ->assertJsonPath('data.packageNote', "باقة خاصة\nسطر آخر")->assertJsonPath('data.rows', $rows);
        $this->getJson($reports.'/2028/2/'.$otherClient)->assertOk()->assertJsonPath('data.version', 0);
        $this->getJson($reports.'/2028/3/'.$client['id'])->assertOk()->assertJsonPath('data.version', 0);
        $this->getJson($reports.'/2027/2/'.$client['id'])->assertOk()->assertJsonPath('data.version', 0);
        $this->getJson(self::API.'/2028/2/'.$client['id'])->assertOk()->assertJsonPath('data.version', 0);
        $this->getJson(self::API.'/promotion-reports/2028/2')->assertOk()->assertJsonPath('data.version', 0);
        $this->getJson(self::API.'/daily-publication/2028/2')->assertOk()->assertJsonPath('data.version', 0);
        $this->getJson(self::API.'/tables')->assertOk()->assertJsonCount(0, 'data.tables');
        $this->getJson($reports.'/2028/2/missing')->assertNotFound();
        $this->putJson($reports.'/2028/2/missing', [...$data, 'requestId' => 'client-report-unknown'])->assertNotFound();

        foreach ([
            ['publishDate' => '2028-03-01'],
            ['publishDate' => '2028-02-31'],
            ['packageNote' => str_repeat('أ', 1001)],
            ['rows' => [['date' => '2027-02-29']]],
            ['rows' => [['postType1' => 'post']]],
            ['rows' => [['postType2' => 'Other']]],
            ['rows' => [['withdrawal' => str_repeat('أ', 501)]]],
            ['rows' => array_fill(0, 501, ['page' => 'صفحة'])],
        ] as $index => $invalidFields) {
            $this->putJson($path, [...$data, ...$invalidFields, 'version' => 1, 'requestId' => 'client-report-invalid-'.$index])
                ->assertUnprocessable();
        }

        $this->putJson($path, ['version' => 1, 'rows' => [['page' => 'صفحة فقط']], 'requestId' => 'client-report-edit'])
            ->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.publishDate', '')
            ->assertJsonPath('data.packageNote', '')->assertJsonPath('data.rows.0', [
                'date' => '', 'page' => 'صفحة فقط', 'postType1' => '', 'postType2' => '', 'withdrawal' => '',
            ]);

        foreach ([$this->account('OTHER'), $this->account('ROOT', true)] as $unauthorized) {
            $this->signInAs($unauthorized);
            $this->getJson($path)->assertForbidden();
            $this->putJson($path, ['version' => 2, 'rows' => [], 'requestId' => 'client-report-forbidden'])->assertForbidden();
            $this->getJson('/api/settings/'.$key)->assertNotFound();
        }
        $this->assertSame(2, Setting::findOrFail($key)->version);
    }

    public function test_sponsored_collections_is_a_private_versioned_annual_ledger(): void
    {
        $path = self::API.'/sponsored-collections/2028';
        $key = SponsoredCollections::yearKey(2028);
        $this->getJson($path)->assertUnauthorized();
        $this->putJson($path, [])->assertUnauthorized();
        $first = $this->account('FIRAS');
        $this->signInAs($first);

        $response = $this->getJson($path)->assertOk()->assertExactJson(['success' => true, 'data' => [
            'year' => 2028, 'version' => 0, 'rows' => [], 'cards' => [],
        ]]);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertFalse(Setting::whereKey($key)->exists());

        $rows = [
            ['date' => '2028-12-01', 'platform' => 'إنستغرام', 'nature' => 'حملة', 'client' => 'عميل أول',
                'instagram' => 'https://example.test/instagram', 'facebook' => '', 'payment' => 'Paid',
                'amountCents' => -99999999999, 'usdCents' => 99999999999],
            ['date' => '2028-02-29', 'platform' => '', 'nature' => '', 'client' => 'عميل آخر',
                'instagram' => '', 'facebook' => 'https://example.test/facebook', 'payment' => 'Unpaid',
                'amountCents' => null, 'usdCents' => 0],
        ];
        $cards = [
            ['month' => 12, 'creditDate' => '2029-01-01', 'balanceCents' => -12000, 'funding' => [
                ['label' => 'رصيد مرحّل', 'date' => '2027-12-31', 'amountCents' => 1200, 'note' => "ترحيل\nالتاريخ الأصلي"],
                ['label' => '', 'date' => '', 'amountCents' => null, 'note' => ''],
            ]],
            ['month' => 1, 'creditDate' => '', 'balanceCents' => null, 'funding' => []],
        ];
        $data = ['version' => 0, 'rows' => $rows, 'cards' => $cards, 'requestId' => 'sponsored-ledger-create'];
        $this->putJson($path, $data)->assertOk()->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.rows', $rows)->assertJsonPath('data.cards', $cards);
        $this->putJson($path, $data)->assertOk()->assertJsonPath('data.version', 1);
        $this->putJson($path, [...$data, 'rows' => []])->assertConflict();
        $this->putJson($path, [...$data, 'requestId' => 'sponsored-ledger-stale'])->assertConflict();

        $this->getJson($path)->assertOk()->assertJsonPath('data.rows', $rows)->assertJsonPath('data.cards', $cards);
        $this->getJson(self::API.'/sponsored-collections/2029')->assertOk()->assertJsonPath('data.version', 0);
        $this->getJson(self::API.'/sponsored-collections/0')->assertUnprocessable();
        $this->getJson(self::API.'/tables')->assertOk()->assertJsonCount(0, 'data.tables');
        foreach ([
            ['rows' => [['date' => '2027-12-31']]],
            ['rows' => [['date' => '2028-02-30']]],
            ['rows' => [['date' => '']]],
            ['rows' => [['date' => '2028-01-01', 'amountCents' => '500']]],
            ['rows' => [['date' => '2028-01-01', 'usdCents' => 100000000000]]],
            ['rows' => [['date' => '2028-01-01', 'payment' => 'paid']]],
            ['rows' => [['date' => '2028-01-01', 'instagram' => str_repeat('أ', 2049)]]],
            ['cards' => [['month' => '1']]],
            ['cards' => [['month' => 1], ['month' => 1]]],
            ['cards' => [['month' => 13]]],
            ['cards' => [['month' => 1, 'creditDate' => '2028-12-32']]],
            ['cards' => [['month' => 1, 'funding' => array_fill(0, 31, ['label' => 'تمويل'])]]],
            ['cards' => [['month' => 1, 'funding' => [['date' => '2029-02-29']]]]],
        ] as $index => $invalidFields) {
            $this->putJson($path, [...$data, ...$invalidFields, 'version' => 1, 'requestId' => 'sponsored-bad-'.$index])
                ->assertUnprocessable();
        }

        $this->putJson($path, ['version' => 1, 'rows' => [['date' => '2028-05-01']], 'cards' => [['month' => 5]],
            'requestId' => 'sponsored-next-version'])->assertOk()->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.rows.0.amountCents', null)->assertJsonPath('data.rows.0.payment', '')
            ->assertJsonPath('data.cards.0', ['month' => 5, 'creditDate' => '', 'balanceCents' => null, 'funding' => []]);
        $this->assertSame(['rows', 'cards'], array_keys(Setting::findOrFail($key)->value));

        foreach ([$this->account('OTHER'), $this->account('ROOT', true)] as $unauthorized) {
            $this->signInAs($unauthorized);
            $this->getJson($path)->assertForbidden();
            $this->putJson($path, ['version' => 2, 'rows' => [], 'cards' => [], 'requestId' => 'sponsored-forbidden'])
                ->assertForbidden();
            $this->getJson('/api/settings/'.$key)->assertNotFound();
        }
        $this->assertSame(2, Setting::findOrFail($key)->version);
    }

    public function test_sponsored_ledger_accepts_its_full_row_limit(): void
    {
        $this->signInAs($this->account('FIRAS'));
        $path = self::API.'/sponsored-collections/2030';
        $rows = array_fill(0, 10000, ['date' => '2030-01-01']);
        $rows[9999]['client'] = 'عميل في السطر الأخير';
        $data = ['version' => 0, 'rows' => $rows, 'cards' => [], 'requestId' => 'sponsored-max-rows'];
        $this->putJson($path, [...$data, 'rows' => [...$rows, ['date' => '2030-01-02']]])->assertUnprocessable();
        $this->putJson($path, $data)->assertOk()->assertJsonPath('data.version', 1)->assertJsonCount(10000, 'data.rows')
            ->assertJsonPath('data.rows.9999.client', 'عميل في السطر الأخير');
    }

    public function test_sela_store_ledger_is_private_separate_and_computes_usd_from_paid_amount(): void
    {
        $year = 2028;
        $path = self::API.'/sela-store-collections/'.$year;
        $sponsored = self::API.'/sponsored-collections/'.$year;
        $key = SponsoredCollections::yearKey($year, selaStore: true);
        $this->getJson($path)->assertUnauthorized();
        $this->putJson($path, [])->assertUnauthorized();
        $first = $this->account('FIRAS');
        $this->signInAs($first);

        $response = $this->getJson($path)->assertOk()->assertExactJson(['success' => true, 'data' => [
            'year' => $year, 'version' => 0, 'rows' => [], 'cards' => [],
        ]]);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertFalse(Setting::whereKey($key)->exists());

        $ordinary = ['version' => 0, 'rows' => [
            ['date' => '2028-01-03', 'nature' => 'حملة', 'payment' => 'Unpaid', 'amountCents' => 500, 'usdCents' => 1600],
        ], 'cards' => [['month' => 1]], 'requestId' => 'ordinary-sponsored-still-manual'];
        $this->putJson($sponsored, $ordinary)->assertOk()->assertJsonPath('data.rows.0.usdCents', 1600)
            ->assertJsonMissingPath('data.cards.0.creditCents');
        $this->getJson($path)->assertOk()->assertJsonPath('data.version', 0);

        $rows = [
            ['date' => '2028-02-29', 'nature' => 'Post', 'payment' => 'Paid', 'amountCents' => -1200, 'usdCents' => 99999],
            ['date' => '2028-01-05', 'nature' => 'Reel', 'payment' => 'Unpaid', 'amountCents' => 1500, 'usdCents' => 100],
            ['date' => '2028-11-15', 'nature' => '', 'payment' => 'Paid', 'amountCents' => null],
            ['date' => '2028-11-19', 'nature' => 'Post', 'payment' => '', 'amountCents' => 600],
        ];
        $cards = [['month' => 12, 'creditDate' => '2029-01-01', 'creditCents' => 2400, 'balanceCents' => -300, 'funding' => [
            ['label' => 'رصيد مرحّل', 'date' => '2027-12-31', 'amountCents' => 1000, 'note' => 'دفعة'],
        ]], ['month' => 1, 'creditCents' => null]];
        $data = ['version' => 0, 'rows' => $rows, 'cards' => $cards, 'requestId' => 'sela-annual-create'];
        $saved = $this->putJson($path, $data)->assertOk()->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.cards.0.creditCents', 2400)->assertJsonPath('data.cards.1.creditCents', null)->json('data');
        $this->assertSame([-1200, 0, 0, 0], array_column($saved['rows'], 'usdCents'));
        $this->assertSame($cards[0]['funding'], $saved['cards'][0]['funding']);
        $this->putJson($path, $data)->assertOk()->assertJsonPath('data.version', 1);
        $this->putJson($path, [...$data, 'rows' => [], 'requestId' => 'sela-stale-version'])->assertConflict();
        $this->putJson($sponsored, [...$ordinary, 'version' => 1, 'requestId' => $data['requestId']])->assertConflict();
        $this->putJson($sponsored, [...$ordinary, 'version' => 1, 'cards' => [['month' => 1, 'creditCents' => 100]],
            'requestId' => 'ordinary-credit-rejected'])->assertUnprocessable();

        $this->getJson($path)->assertOk()->assertJsonPath('data.rows.0.usdCents', -1200)->assertJsonPath('data.cards.0.creditCents', 2400);
        $this->getJson($sponsored)->assertOk()->assertJsonPath('data.rows.0.usdCents', 1600)
            ->assertJsonMissingPath('data.cards.0.creditCents');
        $this->getJson(self::API.'/sela-store-collections/2029')->assertOk()->assertJsonPath('data.version', 0);
        foreach ([
            ['rows' => [['date' => '2028-01-01', 'nature' => 'حملة']]],
            ['rows' => [['date' => '2028-01-01', 'nature' => 'post']]],
            ['cards' => [['month' => 1, 'creditCents' => 100000000000]]],
            ['cards' => [['month' => 1, 'creditCents' => '100']]],
        ] as $index => $invalidFields) {
            $this->putJson($path, [...$data, ...$invalidFields, 'version' => 1, 'requestId' => 'sela-bad-'.$index])
                ->assertUnprocessable();
        }
        $this->putJson($path, ['version' => 1, 'rows' => [
            ['date' => '2028-06-01', 'nature' => 'Post', 'payment' => 'Paid', 'amountCents' => 730],
        ], 'cards' => [['month' => 6]], 'requestId' => 'sela-next-version'])->assertOk()
            ->assertJsonPath('data.version', 2)->assertJsonPath('data.rows.0.usdCents', 730)->assertJsonPath('data.cards.0.creditCents', null);

        foreach ([$this->account('OTHER'), $this->account('ROOT', true)] as $unauthorized) {
            $this->signInAs($unauthorized);
            $this->getJson($path)->assertForbidden();
            $this->putJson($path, ['version' => 2, 'rows' => [], 'cards' => [], 'requestId' => 'sela-forbidden'])
                ->assertForbidden();
            $this->getJson('/api/settings/'.$key)->assertNotFound();
        }
        $this->assertSame(2, Setting::findOrFail($key)->version);
        $this->assertSame(1, Setting::findOrFail(SponsoredCollections::yearKey($year))->version);
    }
}
