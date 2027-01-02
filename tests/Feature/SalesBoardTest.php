<?php

namespace Tests\Feature;

use App\Models\{Employee, Setting, User};
use App\Services\R34\Hierarchy;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\{Http, Schema};
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class SalesBoardTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/sales/boards';
    private const HOST = 'http://127.0.0.1:8765';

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
        config(['services.sales_boards.driver' => 'proxy', 'services.sales_boards.password' => '']);
        Http::preventStrayRequests();
    }

    private function account(string $id, string $role = 'role_employee', string $department = 'الإدارة', array $data = []): User
    {
        Employee::create(['id' => $id, 'department' => $department, 'version' => 1,
            'data' => ['name' => $id, 'department' => $department, 'active' => true]]);
        return User::create(['id' => 'board-'.$id, 'employee_id' => $id, 'username' => $id,
            'name' => $id, 'password' => 'Fixture-only12!', 'role_id' => $role, 'is_root' => $role === 'app_programmer',
            'department' => $department, 'active' => true, 'must_change' => false,
            'auth_version' => 1, 'version' => 1, 'data' => $data])->refresh();
    }

    private function login(User $user): void
    {
        $this->actingAs($user)->withSession(['auth_version' => 1, 'last_activity' => time()]);
    }

    private function appoint(?User $general, ?User $executive): void
    {
        Setting::updateOrCreate(['id' => Hierarchy::KEY], ['version' => 1, 'value' => [
            'enabled' => true, 'generalManagerId' => $general?->employee_id ?? '',
            'executiveId' => $executive?->employee_id ?? '',
        ]]);
    }

    private function saveSalesPermissions(User $target, array $permissions): TestResponse
    {
        return $this->putJson('/api/users/'.$target->id.'/permissions', [
            '_version' => $target->fresh()->version,
            'globalOverrides' => $target->data['globalOverrides'] ?? [],
            'moduleOverrides' => ['sales' => $permissions],
        ]);
    }

    private function assertDenied(User $user): void
    {
        $this->login($user);
        $this->assertFalse($user->canManageSalesBoards());
        $this->assertFalse($user->document()['canManageSalesBoards']);
        $this->getJson(self::API.'/state')->assertForbidden();
        $this->putJson(self::API.'/state', ['revision' => 1])->assertForbidden();
        $this->getJson(self::API.'/revision')->assertForbidden();
        $this->postJson(self::API.'/media')->assertForbidden();
        $this->getJson(self::API.'/media/'.str_repeat('a', 48))->assertForbidden();
    }

    public function test_the_three_designated_accounts_can_open_the_boards_by_default(): void
    {
        Http::fake([self::HOST.'/api/revision' => Http::response(['revision' => 4])]);
        $admin = $this->account('mosh_admin', 'app_programmer');
        $admin->update(['employee_id' => null]);
        $general = $this->account('gm', 'role_admin');
        $exec = $this->account('exec', 'role_employee', 'الإدارة',
            ['moduleOverrides' => ['sales' => ['view' => false]]]);
        $this->appoint($general, $exec);
        foreach ([$admin, $general, $exec] as $user) {
            $this->login($user);
            $this->assertTrue($user->canManageSalesBoards());
            $this->assertTrue($user->document()['canManageSalesBoards']);
            $this->getJson(self::API.'/revision')->assertOk()->assertJsonPath('data.revision', 4);
            foreach (['active' => false, 'must_change' => true] as $key => $value) {
                $blocked = clone $user;
                $blocked->$key = $value;
                $this->assertFalse($blocked->canManageSalesBoards());
            }
        }
        Http::assertSentCount(3);
    }

    public function test_saved_account_permission_grants_and_revokes_employee_board_access(): void
    {
        Http::fake([self::HOST.'/api/revision' => Http::response(['revision' => 2])]);
        $admin = $this->account('mosh_admin', 'app_programmer');
        $staff = $this->account('sales_employee', 'role_employee', 'المبيعات');
        $this->login($admin);
        $this->saveSalesPermissions($staff, ['roadsideBoards' => true, 'view' => false])
            ->assertOk()->assertJsonPath('data.canManageSalesBoards', true);
        // A permission editor opened on an older client can still save unrelated changes.
        $this->saveSalesPermissions($staff, ['view' => false])
            ->assertOk()->assertJsonPath('data.moduleOverrides.sales.roadsideBoards', true);

        $this->login($staff->fresh());
        $this->getJson(self::API.'/revision')->assertOk()->assertJsonPath('data.revision', 2);
        $this->assertFalse($staff->fresh()->allows('sales', 'view'));

        $this->login($admin);
        $this->saveSalesPermissions($staff, ['roadsideBoards' => false])
            ->assertOk()->assertJsonPath('data.canManageSalesBoards', false);
        $this->saveSalesPermissions($staff, [])->assertOk()->assertJsonPath('data.moduleOverrides.sales.roadsideBoards', false);
        $this->assertDenied($staff->fresh());
        Http::assertSentCount(1);
    }

    public function test_board_denial_can_be_reset_to_the_executive_default_only_by_a_permitted_editor(): void
    {
        Http::fake();
        $admin = $this->account('mosh_admin', 'app_programmer');
        $executive = $this->account('exec');
        $this->appoint(null, $executive);
        $this->login($admin);
        $this->saveSalesPermissions($executive, ['roadsideBoards' => false])->assertOk();
        $this->assertDenied($executive->fresh());

        $editor = $this->account('editor', 'role_employee', 'الإدارة', ['globalOverrides' => ['managePermissions' => true]]);
        $this->login($editor);
        $this->saveSalesPermissions($editor, ['roadsideBoards' => true])->assertForbidden();
        $this->saveSalesPermissions($executive, ['roadsideBoards' => null])->assertForbidden();
        $this->assertFalse($executive->fresh()->canManageSalesBoards());

        $this->login($admin);
        $this->saveSalesPermissions($executive, ['roadsideBoards' => '1'])->assertUnprocessable();
        $this->saveSalesPermissions($editor, ['roadsideBoards' => true])->assertOk();
        $this->login($editor->fresh());
        $this->saveSalesPermissions($executive, ['roadsideBoards' => null])->assertOk()->assertJsonPath('data.canManageSalesBoards', true);
        $this->assertArrayNotHasKey('roadsideBoards', $executive->fresh()->data['moduleOverrides']['sales']);
        $this->appoint(null, null);
        $this->assertDenied($executive->fresh());
        Http::assertNothingSent();
    }

    public function test_guests_sales_managers_extra_admins_and_employees_are_denied_even_with_full_sales_rights(): void
    {
        Http::fake();
        $this->getJson(self::API.'/state')->assertUnauthorized();
        $this->appoint($this->account('gm', 'role_admin'), $this->account('exec'));
        $manager = $this->account('manager', 'role_manager', 'المبيعات', [
            'moduleOverrides' => ['sales' => array_fill_keys(['view','list','details','create','edit','delete','approve'], true)],
            'canManageSalesBoards' => true,
        ]);
        Setting::updateOrCreate(['id' => 'department-managers'], [
            'value' => ['المبيعات' => $manager->employee_id], 'version' => 1,
        ]);
        $this->assertTrue($manager->manages('المبيعات'));
        $this->assertDenied($manager);
        $this->assertDenied($this->account('other_root', 'app_programmer'));
        $this->assertDenied($this->account('other_admin', 'role_admin'));
        $this->assertDenied($this->account('staff', 'role_employee', 'المبيعات', ['taskScope' => 'mine']));
        Http::assertNothingSent();
    }

    public function test_assignments_are_required_and_revoked_immediately(): void
    {
        Http::fake();
        $gm = $this->account('gm', 'role_admin');
        $exec = $this->account('exec');
        $this->assertDenied($gm);
        $this->assertDenied($exec);
        $this->appoint($gm, $exec);
        $this->assertTrue($gm->canManageSalesBoards());
        $this->assertTrue($exec->canManageSalesBoards());
        $this->appoint($this->account('next_gm'), $this->account('next_exec'));
        $this->assertDenied($gm);
        $this->assertDenied($exec);
        Http::assertNothingSent();
    }

    public function test_inactive_or_archived_employees_cannot_use_an_active_login(): void
    {
        Http::fake();
        $gm = $this->account('gm');
        $exec = $this->account('exec');
        $this->appoint($gm, $exec);
        $gm->employee->update(['data' => ['active' => false]]);
        $exec->employee->update(['data' => ['active' => true, 'archivedAt' => '2026-01-01']]);
        $this->assertDenied($gm->fresh());
        $this->assertDenied($exec->fresh());
        $gm->employee->update(['data' => ['active' => true, 'deletedAt' => '2026-01-01']]);
        $this->assertDenied($gm->fresh());
        Http::assertNothingSent();
    }

    public function test_ambiguous_legacy_links_fail_closed_for_both_users(): void
    {
        Http::fake();
        $exec = $this->account('exec');
        $other = $this->account('other');
        $this->appoint(null, $exec);
        // Reproduce an inconsistent legacy import only in the isolated in-memory SQLite test transaction.
        Schema::table('users', fn (Blueprint $table) => $table->dropUnique(['employee_id']));
        $other->update(['employee_id' => $exec->employee_id]);
        $this->assertDenied($exec);
        $this->assertDenied($other);
        Http::assertNothingSent();
    }

    public function test_state_read_and_lost_update_preserve_shape_and_origin(): void
    {
        $general = $this->account('gm', 'role_admin');
        $this->appoint($general, null);
        $this->login($general);
        Http::fake([self::HOST.'/api/state' => Http::sequence()
            ->push(['revision' => 3, 'map' => (object) [], 'boards' => []])
            ->push(['error' => 'stale'], 409)]);
        $response = $this->getJson(self::API.'/state')->assertOk()->assertJsonPath('data.revision', 3);
        $this->assertIsObject(json_decode($response->getContent())->data->map);
        $input = '{"revision":2,"map":{},"label":"  x  "}';
        $this->call('PUT', self::API.'/state', [], [], [], ['CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json'], $input)->assertConflict();
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && $request->hasHeader('Origin', self::HOST) && !$request->hasHeader('X-Forwarded-For')
            && !$request->hasHeader('Cookie') && $request->body() === $input);
    }

    public function test_media_upload_and_private_download_are_binary_and_bounded(): void
    {
        $executive = $this->account('exec');
        $this->appoint(null, $executive);
        $this->login($executive);
        $jpg = "\xff\xd8\xff\x00\xff\xd9";
        $path = '/media/'.str_repeat('a', 48);
        Http::fake([self::HOST.'/api/media' => Http::response(['url' => $path]),
            self::HOST.$path => Http::response($jpg, 200, ['Content-Type' => 'image/jpeg'])]);
        $this->call('POST', self::API.'/media', [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'],
            $jpg)->assertOk()->assertJsonPath('data.url', $path);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Content-Type', 'image/jpeg')
            && $request->body() === $jpg && $request->hasHeader('Origin', self::HOST));
        $download = $this->get(self::API.$path)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame($jpg, $download->getContent());
        $this->getJson(self::API.'/media/not-a-key')->assertNotFound();
        Http::assertSentCount(2);
    }

    public function test_service_auth_failure_does_not_end_the_erp_session(): void
    {
        $this->login($this->account('mosh_admin', 'app_programmer'));
        Http::fake([self::HOST.'/api/revision' => Http::response(['error' => 'sensitive'], 401)]);
        $this->getJson(self::API.'/revision')->assertStatus(502)->assertDontSee('sensitive');
        $this->assertAuthenticated();
    }

    public function test_unprivileged_requests_do_not_initialize_private_storage(): void
    {
        config(['services.sales_boards.driver' => 'embedded']);
        $disk = \Illuminate\Support\Facades\Storage::fake('local');
        $api = '/api/public/sales-boards/';
        $token = str_repeat('4', 64);
        $this->getJson($api.'ready')->assertExactJson(['ready' => true])->assertOk();
        $this->postJson($api.'offer', ['token' => $token])->assertNotFound();
        $this->postJson($api.'image', ['token' => $token, 'index' => 0])->assertNotFound();
        $this->postJson($api.'submit', ['token' => $token, 'selected' => [0], 'itemCount' => 1])->assertNotFound();
        $this->postJson($api.'offer?token='.$token, [])->assertNotFound();
        $this->getJson(self::API.'/state')->assertUnauthorized();
        $this->assertDenied($this->account('sales_lead', 'role_manager', 'المبيعات'));
        $disk->assertMissing('sales-boards/mosh.sqlite3');
    }

    private function bookingState(bool $paired = false): object
    {
        config(['services.sales_boards.driver' => 'embedded']);
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->login($this->account('mosh_admin', 'app_programmer'));
        $state = json_decode($this->getJson(self::API.'/state')->assertOk()->getContent())->data;
        $state->boards = [['id'=>'board', 'company'=>'mu', 'code'=>'TEST', 'paired'=>$paired,
            'faces'=>[['id'=>'f1'], ['id'=>'f2']]]];
        return $state;
    }

    private function saveBoardState(object $state): TestResponse
    {
        return $this->call('PUT', self::API.'/state', [], [], [], [
            'CONTENT_TYPE'=>'application/json', 'HTTP_X_MOSH_ACCOUNT'=>'board-mosh_admin',
        ], json_encode($state, JSON_THROW_ON_ERROR));
    }

    private function uploadProof(): string
    {
        return $this->call('POST', self::API.'/media', [], [], [], [
            'CONTENT_TYPE'=>'image/jpeg', 'HTTP_X_MOSH_ACCOUNT'=>'board-mosh_admin',
        ], "\xff\xd8\xff\x00\xff\xd9")->assertOk()->json('data.url');
    }

    public function test_pending_pair_blocks_other_reservations_until_confirmed_for_one_day(): void
    {
        $state = $this->bookingState(true);
        $token = str_repeat('c', 64);
        $pair = fn ($start, $end, $status = null) => array_map(fn ($face) =>
            ['face'=>$face, 'start'=>$start, 'end'=>$end] + ($status ? ['status'=>$status] : []), ['f1', 'f2']);
        $cycles = [...$pair('2027-01-01', '2027-01-14'), ...$pair('2027-01-15', '2027-01-28')];
        $state->offers = [['id'=>'offer', 'token'=>$token, 'fields'=>['period'], 'items'=>$cycles]];
        $state->bookings = [['id'=>'hold', 'durationMode'=>'pending', 'items'=>$pair('', '', 'hold')]];
        $this->saveBoardState($state)->assertOk()->assertJsonPath('data.revision', 1);
        $state->revision = 1;
        $public = fn () => $this->postJson('/api/public/sales-boards/offer', ['token'=>$token])->assertOk();
        $public()->assertJsonPath('items.0.available', true);

        $state->bookings[] = ['id'=>'competing', 'items'=>$pair('2029-01-26', '2029-02-08', 'hold')];
        $this->saveBoardState($state)->assertConflict();
        array_pop($state->bookings);
        $state->bookings[0]['items'] = $pair('2027-01-01', '2027-01-14', 'confirmed');
        unset($state->bookings[0]['durationMode']);
        $this->saveBoardState($state)->assertBadRequest();
        $state->bookings[0]['durationMode'] = 'days';
        $state->bookings[0]['items'] = $pair('2027-01-14', '2027-01-14', 'hold');
        $this->saveBoardState($state)->assertBadRequest();
        $state->bookings[0]['items'] = $pair('2027-01-14', '2027-01-14', 'confirmed');
        $state->boards[0]['faces'][1]['out'] = true;
        $this->saveBoardState($state)->assertConflict();
        $state->boards[0]['faces'][1]['out'] = false;
        $this->saveBoardState($state)->assertOk()->assertJsonPath('data.revision', 2);
        $this->saveBoardState($state)->assertConflict();
        $public()->assertJsonPath('items.0.available', false)->assertJsonPath('items.1.available', false)
            ->assertJsonPath('items.2.available', true);
        $this->postJson('/api/public/sales-boards/submit', ['token'=>$token, 'selected'=>[0,1], 'itemCount'=>4])
            ->assertConflict();
    }

    public function test_only_automatic_faces_allow_undated_holds_without_installation_data(): void
    {
        $state = $this->bookingState();
        $hold = ['face'=>'f1', 'start'=>'', 'end'=>'', 'status'=>'hold'];
        $state->bookings = [['id'=>'booking', 'durationMode'=>'pending', 'items'=>[$hold]]];
        $photo = $this->uploadProof();
        foreach ([['status'=>'confirmed'], ['start'=>'2027-01-01'], ['end'=>'2027-01-14'],
                  ['photo'=>$photo], ['date'=>'2020-01-01']] as $invalid) {
            $state->bookings[0]['items'] = [$invalid + $hold];
            $this->saveBoardState($state)->assertBadRequest();
        }
        $state->bookings[0]['items'] = [$hold, $hold];
        $this->saveBoardState($state)->assertConflict();
        $state->bookings[0]['items'] = [$hold];
        $state->companies[0]->auto = false;
        $this->saveBoardState($state)->assertBadRequest();
        $state->companies[0]->auto = true;
        $state->boards[0]['paired'] = true;
        $this->saveBoardState($state)->assertBadRequest();
    }

    public function test_confirming_a_cycle_hold_for_days_checks_every_touched_manual_cycle_and_overlap(): void
    {
        $state = $this->bookingState();
        $state->companies[0]->auto = false;
        $state->manual = ['mu@2027-01-01'=>['f1']];
        $state->bookings = [['id'=>'legacy', 'items'=>[
            ['face'=>'f1', 'start'=>'2027-01-01', 'end'=>'2027-01-14', 'status'=>'hold']]]];
        $this->saveBoardState($state)->assertOk();
        $state->revision = 1;
        $state->bookings[0]['durationMode'] = 'days';
        $state->bookings[0]['items'] = [['face'=>'f1', 'start'=>'2027-01-14', 'end'=>'2027-01-29', 'status'=>'confirmed']];
        $state->manual['mu@2027-01-29'] = ['f1'];
        $this->saveBoardState($state)->assertConflict();
        $state->manual['mu@2027-01-15'] = ['f1'];
        $state->manual['mu@2027-01-29'] = ['f2'];
        $this->saveBoardState($state)->assertConflict();
        $state->manual['mu@2027-01-29'] = ['f1'];
        unset($state->manual['mu@2027-01-01']);
        $this->saveBoardState($state)->assertConflict();
        $state->manual['mu@2027-01-01'] = ['f1'];
        $this->saveBoardState($state)->assertOk();
        $state->revision = 2;
        $state->bookings[] = ['id'=>'next', 'durationMode'=>'days', 'items'=>[
            ['face'=>'f1', 'start'=>'2027-01-29', 'end'=>'2027-01-31', 'status'=>'hold']]];
        $this->saveBoardState($state)->assertConflict();
        $state->bookings[1]['items'][0]['start'] = '2027-01-30';
        $this->saveBoardState($state)->assertOk();
        $this->getJson(self::API.'/state')->assertOk()->assertJsonPath('data.bookings.0.durationMode', 'days')
            ->assertJsonPath('data.bookings.0.items.0.end', '2027-01-29');
    }

    public function test_arbitrary_dates_require_an_explicit_day_booking_and_a_valid_inclusive_range(): void
    {
        $state = $this->bookingState();
        $item = ['face'=>'f1', 'start'=>'2027-01-02', 'end'=>'2027-01-04', 'status'=>'confirmed'];
        $state->bookings = [['id'=>'booking', 'items'=>[$item]]];
        $this->saveBoardState($state)->assertBadRequest();
        foreach (['cycles', 'unknown', null] as $mode) {
            $state->bookings[0]['durationMode'] = $mode;
            $this->saveBoardState($state)->assertBadRequest();
        }
        $state->bookings[0]['durationMode'] = 'days';
        foreach ([['start'=>'2026-12-31'], ['end'=>'2027-01-01'], ['end'=>'2027-02-29'],
                  ['end'=>''], ['durationMode'=>'days']] as $invalid) {
            $state->bookings[0]['items'] = [$invalid + $item];
            $this->saveBoardState($state)->assertBadRequest();
        }
        $state->bookings = [];
        unset($item['status']);
        $doc = ['id'=>'document', 'fields'=>['period'], 'items'=>[$item], 'durationMode'=>'days'];
        $state->offers = [$doc + ['token'=>str_repeat('b', 64)]];
        $this->saveBoardState($state)->assertBadRequest();
        $state->offers = [];
        $state->quotes = [$doc + ['pricing'=>['rent'=>[], 'print'=>[]]]];
        $this->saveBoardState($state)->assertBadRequest();
    }

    public function test_maintenance_confirmations_require_an_explicit_import_of_a_new_automatic_board_and_faces(): void
    {
        $state = $this->bookingState();
        $this->saveBoardState($state)->assertOk();
        $state->revision = 1;
        $state->boards[0]['out'] = true;
        $state->boards[0]['bookingDuringMaintenance'] = true;
        $state->boards[0]['faces'] = [['id'=>'imported'], ['id'=>'other']];
        $item = ['face'=>'imported', 'start'=>'2027-01-03', 'end'=>'2027-01-05', 'status'=>'confirmed'];
        $state->bookings = [['id'=>'reservation', 'durationMode'=>'days', 'items'=>[$item]]];
        $this->saveBoardState($state)->assertConflict(); // Reused board ID.
        $state->boards[0]['id'] = 'new-board';
        $state->boards[0]['faces'][1]['id'] = 'f2';
        $this->saveBoardState($state)->assertConflict(); // Reused face ID.
        $state->boards[0]['faces'][1]['id'] = 'other';
        unset($state->boards[0]['bookingDuringMaintenance']);
        $this->saveBoardState($state)->assertConflict();
        $state->boards[0]['bookingDuringMaintenance'] = true;
        $state->boards[0]['faces'][0]['out'] = true;
        $this->saveBoardState($state)->assertConflict();
        $state->boards[0]['faces'][0]['out'] = false;
        $state->companies[0]->auto = false;
        $state->manual = ['mu@2027-01-01'=>['imported']];
        $this->saveBoardState($state)->assertConflict();
        $state->companies[0]->auto = true;
        $state->bookings[0]['items'] = [['status'=>'hold'] + $item];
        $this->saveBoardState($state)->assertConflict();
        $state->bookings[0]['items'] = [['date'=>'2020-01-01'] + $item];
        $this->saveBoardState($state)->assertConflict();
        $state->bookings[0]['items'] = [$item];
        $this->saveBoardState($state)->assertOk()->assertJsonPath('data.revision', 2);
        $state->revision = 2;
        $this->getJson(self::API.'/state')->assertJsonPath('data.boards.0.out', true)
            ->assertJsonPath('data.bookings.0.items.0.status', 'confirmed');
        $state->bookings[] = ['id'=>'later', 'durationMode'=>'days', 'items'=>[['face'=>'other'] + $item]];
        $this->saveBoardState($state)->assertConflict(); // The saved import flag cannot be reused.
    }

    public function test_maintenance_allows_retaining_or_removing_proof_but_no_new_installation_or_confirmation(): void
    {
        $state = $this->bookingState();
        $installed = ['face'=>'f1', 'start'=>'2027-01-01', 'end'=>'2027-01-14', 'status'=>'confirmed',
            'photo'=>$this->uploadProof(), 'date'=>'2020-01-01'];
        $replacement = $this->uploadProof();
        $state->bookings = [['id'=>'installed', 'items'=>[$installed]], ['id'=>'held', 'items'=>[
            ['face'=>'f2', 'start'=>'2027-01-01', 'end'=>'2027-01-14', 'status'=>'hold']]]];
        $this->saveBoardState($state)->assertOk();
        $state->revision = 1;
        $state->boards[0]['out'] = true;
        $this->saveBoardState($state)->assertOk();
        $state->revision = 2;
        $state->bookings[1]['items'][0]['status'] = 'confirmed';
        $this->saveBoardState($state)->assertConflict();
        $state->bookings[1]['items'][0]['status'] = 'hold';
        $state->bookings[0]['items'][0]['photo'] = $replacement;
        $this->saveBoardState($state)->assertConflict();
        $state->boards[0]['out'] = false;
        $state->boards[0]['faces'][0]['out'] = true;
        $state->bookings[0]['items'][0] = ['date'=>'2020-01-02'] + $installed;
        $this->saveBoardState($state)->assertConflict();
        $state->bookings[0]['items'][0] = ['photo'=>'', 'date'=>''] + $installed;
        $this->saveBoardState($state)->assertOk();
        $state->revision = 3;
        $state->bookings[0]['items'][0]['photo'] = $replacement;
        $this->saveBoardState($state)->assertConflict();
        $state->boards[0]['faces'][0]['out'] = false;
        $this->saveBoardState($state)->assertOk();
    }

    public function test_embedded_offers_are_scoped_and_preserve_selections_and_revisions(): void
    {
        config(['services.sales_boards.driver' => 'embedded']);
        $disk = \Illuminate\Support\Facades\Storage::fake('local');
        $api = '/api/public/sales-boards/';
        $this->login($this->account('mosh_admin', 'app_programmer'));
        $read = fn () => json_decode($this->getJson(self::API.'/state')->assertOk()->getContent())->data;
        $state = $read();
        $disk->assertExists('sales-boards/mosh.sqlite3');
        $this->assertSame('erp', $state->publicBase);
        $this->assertSame([], $state->boards);
        $this->assertSame('mu', $state->companies[0]->id);
        $this->assertSame(14, $state->companies[0]->days);
        $this->assertIsObject($state->manual);
        $jpg = "\xff\xd8\xff".str_repeat("test\0", 240000)."\xff\xd9";
        $photo = $this->call('POST', self::API.'/media', [], [], [], [
            'CONTENT_TYPE'=>'image/jpeg','HTTP_X_MOSH_ACCOUNT'=>'board-mosh_admin',
        ], $jpg)->assertOk()->json('data.url');
        $this->assertSame($jpg, $this->get(self::API.$photo)->assertOk()->getContent());
        $state->boards = [['id' => 'demo', 'company' => 'mu', 'code' => 'TEST1', 'ref' => 'secret-ref',
            'size' => '6 × 3', 'paired' => true, 'note' => 'private note', 'publicNote' => 'public note',
            'faces' => [['id'=>'f1','label'=>'North','image'=>$photo],['id'=>'f2','label'=>'South']]]];
        $token = str_repeat('a', 64);
        $items = array_map(fn ($face) => ['face'=>$face,'start'=>'2027-01-01','end'=>'2027-01-14'], ['f1','f2']);
        $state->offers = [['id'=>'demo-offer', 'client'=>'QA', 'token'=>$token, 'fields'=>['code','image','note','period'],
            'selected'=>[], 'submitted'=>'', 'closed'=>false, 'items'=>$items]];
        $this->saveBoardState($state)->assertOk()->assertJsonPath('data.revision', 1);
        $this->saveBoardState($state)->assertConflict();
        $this->getJson(self::API.'/revision')->assertJsonPath('data.revision', 1);
        $this->postJson($api.'offer', ['token'=>str_repeat('b',64)])->assertNotFound();
        $this->postJson($api.'offer', compact('token'))->assertOk()->assertJsonPath('items.0.note','public note')
            ->assertJsonPath('items.0.paired',true)->assertDontSee('private note')->assertDontSee('secret-ref')
            ->assertDontSee('companies')->assertDontSee('quotes')->assertDontSee('bookings');
        $this->postJson($api.'image', compact('token')+['index'=>1])->assertNotFound();
        $this->postJson($api.'image', compact('token')+['index'=>-1])->assertNotFound();
        $image = $this->postJson($api.'image', compact('token')+['index'=>0])->assertOk()->assertHeader('Content-Type','image/jpeg');
        $this->assertSame($jpg, $image->getContent());
        $this->postJson($api.'submit', compact('token')+['selected'=>[0],'itemCount'=>2])->assertBadRequest();
        $submit = fn () => $this->postJson($api.'submit', ['token'=>$token]+['selected'=>[0,1],'itemCount'=>2]);
        $submit()->assertOk();
        $submit()->assertConflict();
        $saved = $read();
        $this->assertSame(2, $saved->revision);
        $this->assertSame([0,1], $saved->offers[0]->selected);
        $this->assertSame([], $saved->bookings);
        $saved->offers[0]->closed = true;
        $this->saveBoardState($saved)->assertOk();
        $this->postJson($api.'offer', compact('token'))->assertStatus(410);
        $this->postJson($api.'image', compact('token')+['index'=>0])->assertStatus(410);
        $submit()->assertStatus(410);
    }
}
