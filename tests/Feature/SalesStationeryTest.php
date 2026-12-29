<?php

namespace Tests\Feature;

use App\Models\{AuditEvent, Employee, Setting, User};
use App\Support\RecordAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class SalesStationeryTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/ui/sales-stationery';
    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+rWDcAAAAASUVORK5CYII=';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertEmpty(config('database.connections.sqlite.url'));
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function login(string $name, bool $view = true, bool $edit = true, bool $customize = false): User
    {
        Employee::create(['id' => $name, 'department' => 'المبيعات', 'version' => 1,
            'data' => ['name' => $name, 'department' => 'المبيعات', 'active' => true]]);
        $user = User::create([
            'id' => 'user-'.$name, 'username' => $name, 'name' => $name, 'employee_id' => $name,
            'department' => 'المبيعات', 'role_id' => $name === 'root' ? 'app_programmer' : 'role_employee',
            'password' => 'Test-Fixture123!', 'is_root' => $name === 'root', 'active' => true,
            'must_change' => false, 'auth_version' => 1, 'version' => 1,
            'data' => [
                'globalOverrides' => ['systemCustomization' => $customize],
                'moduleOverrides' => [
                    'sales' => ['view' => $view, 'list' => $view, 'edit' => $edit],
                    'accounting' => ['view' => !$view, 'list' => !$view, 'edit' => !$view],
                ],
            ],
        ])->refresh();
        $this->actingAs($user)->withSession(['auth_version' => 1, 'last_activity' => time()]);

        return $user;
    }

    private function payload(int $version = 0): array
    {
        $base = ['head' => 'brand', 'sheet' => 'brand', 'foot' => 'brand', 'inset' => '0', 'memo' => '', 'contact' => ''];
        return ['_version' => $version, 'styles' => [
            'quote' => $base,
            'first' => ['memo' => 'نسخة أولى'] + $base,
            'middle' => ['head' => 'simple', 'sheet' => 'plain', 'foot' => 'short', 'inset' => '0.044'] + $base,
            'last' => ['foot' => 'custom', 'contact' => 'للتوقيع', 'inset' => '-0.025'] + $base,
        ]];
    }

    public function test_read_and_change_permissions_are_checked_independently(): void
    {
        $this->getJson(self::API)->assertUnauthorized();
        $this->putJson(self::API, $this->payload())->assertUnauthorized();
        $this->login('accountant', false, false);
        $this->getJson(self::API)->assertForbidden();
        $this->putJson(self::API, $this->payload())->assertForbidden();
        $this->login('reader', true, false);
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.canEdit', false)
            ->assertJsonPath('data.styles', null)->assertJsonPath('data._version', 0);
        $this->putJson(self::API, $this->payload())->assertForbidden();
        $this->login('hidden', false, true);
        $this->putJson(self::API, $this->payload())->assertForbidden();
        $this->login('customizer', false, false, true);
        $this->putJson(self::API, $this->payload())->assertOk()->assertJsonPath('data.canEdit', true);
        $this->login('root', false, false);
        $this->putJson(self::API, $this->payload(1))->assertOk()->assertJsonPath('data._version', 2);
    }

    public function test_sales_editor_can_save_all_profiles_without_accounting_and_stale_changes_are_rejected(): void
    {
        $this->login('sales');
        $data = $this->payload();
        $this->putJson(self::API, $data)->assertOk()->assertJsonPath('data._version', 1)
            ->assertJsonPath('data.styles', $data['styles']);
        $updated = $this->payload(1);
        $updated['styles']['middle']['memo'] = 'وسط العقد';
        $this->putJson(self::API, $updated)->assertOk()->assertJsonPath('data._version', 2);
        $this->putJson(self::API, $this->payload(1))->assertConflict();
        $this->login('read', true, false);
        $this->getJson(self::API)->assertOk()->assertJsonPath('data._version', 2)
            ->assertJsonPath('data.canEdit', false)->assertJsonPath('data.styles', $updated['styles']);
        $this->assertSame(2, AuditEvent::where('resource', 'sales-stationery')->count());
    }

    public function test_images_are_deduplicated_and_omitted_from_audit_and_bootstrap(): void
    {
        $this->login('sales');
        $payload = $this->payload();
        $payload['styles']['first']['head'] = 'custom';
        $payload['styles']['first']['newLogo'] = self::PNG;
        $payload['styles']['last']['sheet'] = 'custom';
        $payload['styles']['last']['newMark'] = self::PNG;
        $this->putJson(self::API, $payload)->assertOk()->assertJsonPath('data.styles.last.newMark', self::PNG);
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.styles.first.newLogo', self::PNG);
        $this->assertCount(1, Setting::findOrFail('sales-stationery')->value['images']);
        $audit = AuditEvent::where('resource', 'sales-stationery')->firstOrFail();
        $this->assertStringNotContainsString('data:image', json_encode($audit->after_data));
        $this->getJson('/api/bootstrap?section=sales')->assertOk()->assertJsonMissingPath('data.settings.sales-stationery')
            ->assertDontSee(self::PNG, false);
        $this->putJson(self::API, $this->payload(1))->assertOk()->assertJsonMissingPath('data.styles.last.newMark');
        $this->assertEmpty(Setting::findOrFail('sales-stationery')->value['images']);
    }

    public function test_invalid_styles_or_image_payloads_cannot_replace_a_saved_layout(): void
    {
        $this->login('sales');
        $this->putJson(self::API, $this->payload())->assertOk();
        $large = base64_decode(explode(',', self::PNG)[1]).str_repeat('a', 200 * 1024);
        foreach ([
            ['head' => 'custom'], ['foot' => 'unknown'], ['memo' => str_repeat('م', 51)],
            ['inset' => '0.5'], ['head' => 'custom', 'newLogo' => 'https://example.invalid'],
            ['sheet' => 'custom', 'newMark' => 'data:image/svg+xml;base64,PHN2Zy8+'],
            ['head' => 'custom', 'newLogo' => 'data:image/png;base64,'.base64_encode($large)],
            ['sheet' => 'custom', 'newMark' => str_replace('image/png', 'image/jpeg', self::PNG)],
            ['unexpected' => true],
        ] as $bad) {
            $payload = $this->payload(1);
            $payload['styles']['first'] = $bad + $payload['styles']['first'];
            $this->putJson(self::API, $payload)->assertUnprocessable();
        }
        $missing = $this->payload(1);
        unset($missing['styles']['last']);
        $this->putJson(self::API, $missing)->assertUnprocessable();
        $this->getJson(self::API)->assertOk()->assertJsonPath('data._version', 1)
            ->assertJsonPath('data.styles.first.head', 'brand');
    }

    public function test_generic_settings_and_transactions_cannot_overwrite_the_private_setting(): void
    {
        $this->login('root');
        $this->putJson(self::API, $this->payload())->assertOk();
        $this->getJson('/api/settings/sales-stationery')->assertNotFound();
        $this->putJson('/api/settings/sales-stationery', ['value' => [], '_version' => 1])->assertNotFound();
        $this->postJson('/api/transactions', ['operations' => [[
            'resource' => 'settings/sales-stationery', 'action' => 'update', 'version' => 1, 'data' => ['styles' => []],
        ]]], ['Idempotency-Key' => 'stationery-setting-test'])->assertNotFound();
        $this->getJson(self::API)->assertOk()->assertJsonPath('data._version', 1);
    }

    public function test_sales_contract_uses_sales_permissions_in_both_languages(): void
    {
        $editor = $this->login('sales');
        $accountant = $this->login('finance', false, false);
        foreach (['عقد مبيعات', 'service-contract', 'عرض مبيعات'] as $family) {
            $this->assertTrue(RecordAccess::printFamily($editor, $family));
            $this->assertTrue(RecordAccess::readable($editor, 'print-layouts', ['family' => $family]));
            $this->assertFalse(RecordAccess::printFamily($accountant, $family));
        }
        $this->assertFalse(RecordAccess::printFamily($editor, 'invoice'));
        $this->assertTrue(RecordAccess::printFamily($accountant, 'invoice'));
    }
}
