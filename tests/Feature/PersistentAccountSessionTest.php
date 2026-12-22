<?php

namespace Tests\Feature;

use App\Models\{Employee, Setting, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

final class PersistentAccountSessionTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Fixture-Session-Password123!';
    private const ACCOUNT_HEADER = 'X-Mosh-Account';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        config(['session.driver' => 'database']);
        $this->withCredentials();
    }

    private function account(string $suffix): User
    {
        $employee = Employee::create([
            'id' => 'EMP-REOPEN-'.$suffix,
            'department' => 'التصميم',
            'data' => ['name' => 'Employee '.$suffix, 'department' => 'التصميم', 'active' => true],
        ]);

        return User::create([
            'id' => 'USR-REOPEN-'.$suffix, 'name' => 'Employee '.$suffix, 'username' => 'reopen-'.$suffix,
            'password' => self::PASSWORD, 'role_id' => 'role_employee', 'employee_id' => $employee->id,
            'department' => $employee->department, 'active' => true, 'is_root' => false, 'must_change' => false,
            'auth_version' => 1, 'version' => 1, 'data' => [],
        ]);
    }

    private function signIn(User $account, array $headers = []): TestResponse
    {
        return $this->postJson('/api/auth/login', ['username' => $account->username, 'password' => self::PASSWORD], $headers)
            ->assertOk()->assertJsonPath('data.user.id', $account->id);
    }

    private function reuseCookie(TestResponse $response): Cookie
    {
        $name = config('session.cookie');
        $cookie = $response->getCookie($name, false);
        $this->assertNotNull($cookie);
        $this->withUnencryptedCookie($name, $cookie->getValue());
        Auth::forgetGuards();

        return $cookie;
    }

    public function test_legacy_recaller_never_opens_an_account_and_is_cleared_on_status(): void
    {
        $account = $this->account('legacy');
        $account->setRememberToken('legacy-fixture-token');
        $account->save();
        $name = Auth::getRecallerName();
        $this->withCookie($name, implode('|', [
            $account->id, $account->getRememberToken(), Auth::hashPasswordForCookie($account->getAuthPassword()),
        ]));

        $probe = $this->getJson('/api/auth/session?idle=1')->assertOk()
            ->assertJsonPath('data.authenticated', false)->assertJsonPath('data.idleSeconds', 0);
        $this->assertEmpty($probe->headers->getCookies());
        $this->assertFalse(Auth::viaRemember());
        Auth::forgetGuards();
        $this->getJson('/api/auth/status')->assertOk()
            ->assertJsonPath('data.authenticated', false)->assertJsonPath('data.accountId', null)
            ->assertCookieExpired($name);
        $this->assertFalse(Auth::viaRemember());
        Auth::forgetGuards();
        $this->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_only_activity_for_the_right_account_renews_a_live_session(): void
    {
        $this->freezeTime();
        $account = $this->account('activity');
        $headers = [self::ACCOUNT_HEADER => $account->id];
        $this->reuseCookie($this->signIn($account));
        $start = now()->getTimestamp();
        $this->travel(14399)->seconds();

        $probe = $this->getJson('/api/auth/session?idle=1')->assertOk()
            ->assertJsonPath('data.idleSeconds', 1)->assertSessionHas('last_activity', $start);
        $this->assertEmpty($probe->headers->getCookies());
        $this->getJson('/api/auth/status')->assertOk()->assertSessionHas('last_activity', $start);
        $this->getJson('/api/bootstrap')->assertOk()->assertSessionHas('last_activity', $start);
        $this->postJson('/api/auth/activity')->assertConflict()->assertSessionHas('last_activity', $start);
        $this->postJson('/api/auth/activity', [], [self::ACCOUNT_HEADER => 'wrong'])
            ->assertConflict()->assertSessionHas('last_activity', $start);

        $this->postJson('/api/auth/activity', ['last_activity' => $start + 86400], $headers)
            ->assertOk()->assertJsonPath('data.idleSeconds', 14400)
            ->assertSessionHas('last_activity', $start + 14399);
        $this->travel(14399)->seconds();
        $this->getJson('/api/auth/session?idle=1')->assertOk()->assertJsonPath('data.idleSeconds', 1);
        $this->travel(1)->second();
        $this->getJson('/api/auth/session?idle=1')->assertOk()
            ->assertJsonPath('data.authenticated', false)->assertJsonPath('data.idleSeconds', 0);
        $this->getJson('/api/auth/status')->assertOk()->assertJsonPath('data.authenticated', false);
        $this->postJson('/api/auth/activity', [], $headers)->assertUnauthorized()->assertSessionMissing('last_activity');
    }

    public function test_a_shorter_security_policy_still_applies(): void
    {
        $this->freezeTime();
        Setting::findOrFail('security')->update(['value' => ['sessionMinutes' => 15]]);
        $account = $this->account('short');
        $this->reuseCookie($this->signIn($account));
        $this->postJson('/api/auth/activity', [], [self::ACCOUNT_HEADER => $account->id])
            ->assertOk()->assertJsonPath('data.idleSeconds', 900);
        $this->travel(15)->minutes();
        $this->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_existing_settings_and_legacy_clients_are_capped_at_four_hours(): void
    {
        $account = $this->account('admin');
        $account->update(['is_root' => true, 'role_id' => 'app_programmer']);
        $settings = Setting::findOrFail('security');
        $settings->update(['value' => array_replace($settings->value, ['sessionMinutes' => 480])]);
        $this->reuseCookie($this->signIn($account));
        $this->getJson('/api/auth/security')->assertOk()->assertJsonPath('data.sessionMinutes', 240);
        $this->getJson('/api/bootstrap')->assertOk()->assertJsonPath('data.security.sessionMinutes', 240);
        $this->patchJson('/api/auth/security', ['sessionMinutes' => 480])
            ->assertOk()->assertJsonPath('data.sessionMinutes', 240);
        $this->assertSame(240, $settings->fresh()->value['sessionMinutes']);
    }

    public function test_password_change_rotates_the_session_and_freeze_revokes_access(): void
    {
        $account = $this->account('revoke');
        $login = $this->signIn($account);
        $this->reuseCookie($login);
        $changed = $this->patchJson('/api/auth/password', [
            'current_password' => self::PASSWORD, 'password' => 'Changed-fixture-123!',
            'password_confirmation' => 'Changed-fixture-123!',
        ])->assertOk()->assertCookieMissing(Auth::getRecallerName());
        app('session.store')->flush();
        $this->reuseCookie($login);
        $this->getJson('/api/auth/status')->assertOk()->assertJsonPath('data.authenticated', false);
        $this->reuseCookie($changed);
        $this->getJson('/api/auth/status')->assertOk()->assertJsonPath('data.authenticated', true);
        $account->refresh()->update(['active' => false]);
        $this->reuseCookie($changed);
        $this->getJson('/api/auth/session?idle=1')->assertJsonPath('data.frozen', true)
            ->assertJsonPath('data.idleSeconds', 0);
        $account->update(['active' => true]);
        $this->reuseCookie($changed);
        $this->getJson('/api/auth/status')->assertJsonPath('data.authenticated', false);
    }

    public function test_temporary_password_allows_activity_only_within_the_restricted_session(): void
    {
        $account = $this->account('temporary');
        $account->update(['must_change' => true]);
        $this->reuseCookie($this->signIn($account)->assertCookieMissing(Auth::getRecallerName()));
        $this->postJson('/api/auth/activity', [], [self::ACCOUNT_HEADER => $account->id])->assertOk();
        $this->getJson('/api/communication/directory')->assertForbidden();
    }

    public function test_session_cookie_is_browser_only_and_explicit_logout_prevents_reuse(): void
    {
        $account = $this->account('first');
        $login = $this->postJson('/api/auth/login', [
            'username' => $account->username, 'password' => self::PASSWORD, 'remember' => true,
        ])->assertOk()->assertCookieMissing(Auth::getRecallerName());
        $cookie = $this->reuseCookie($login);
        $this->assertSame(0, $cookie->getExpiresTime());
        $this->assertTrue($cookie->isHttpOnly());

        $status = $this->getJson('/api/auth/status')->assertOk()
            ->assertJsonPath('data.authenticated', true)->assertJsonPath('data.accountId', $account->id);
        $this->assertSame(0, $status->getCookie(config('session.cookie'), false)->getExpiresTime());
        $this->getJson('/api/auth/me', [self::ACCOUNT_HEADER => $account->id])->assertOk()
            ->assertJsonPath('data.id', $account->id);

        $this->postJson('/api/auth/logout', [], [self::ACCOUNT_HEADER => $account->id])->assertOk();
        $this->reuseCookie($login);
        $this->getJson('/api/auth/status')->assertOk()
            ->assertJsonPath('data.authenticated', false)->assertJsonPath('data.accountId', null);
        $this->getJson('/api/auth/me', [self::ACCOUNT_HEADER => $account->id])->assertUnauthorized();
    }

    public function test_an_old_tab_cannot_read_or_sign_out_a_new_account_on_the_same_browser(): void
    {
        $first = $this->account('first');
        $second = $this->account('second');
        $firstLogin = $this->signIn($first);
        $this->reuseCookie($firstLogin);
        $secondLogin = $this->signIn($second, [self::ACCOUNT_HEADER => $first->id]);
        $this->assertNotSame($firstLogin->getCookie(config('session.cookie'))->getValue(),
            $secondLogin->getCookie(config('session.cookie'))->getValue());
        $this->reuseCookie($secondLogin);

        $lastActivity = time() - 90;
        $session = app('session.store');
        $session->put('last_activity', $lastActivity);
        $session->save();

        $this->getJson('/api/bootstrap', [self::ACCOUNT_HEADER => $first->id])->assertConflict()
            ->assertJsonPath('reason', 'account_changed')->assertSessionHas('last_activity', $lastActivity);
        $this->postJson('/api/auth/logout', [], [self::ACCOUNT_HEADER => $first->id])->assertConflict()
            ->assertJsonPath('reason', 'account_changed')->assertSessionHas('last_activity', $lastActivity);

        $this->reuseCookie($secondLogin);
        $this->getJson('/api/auth/status')->assertOk()
            ->assertJsonPath('data.authenticated', true)->assertJsonPath('data.accountId', $second->id);
        $this->getJson('/api/auth/me', [self::ACCOUNT_HEADER => $second->id])->assertOk()
            ->assertJsonPath('data.id', $second->id);
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.id', $second->id);
    }

    public function test_allowed_frontend_origin_can_send_the_account_header(): void
    {
        $origin = 'https://frontend.example.test';
        config(['cors.allowed_origins' => [$origin]]);

        $response = $this->call('OPTIONS', '/api/bootstrap', server: [
            'HTTP_ORIGIN' => $origin,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => strtolower(self::ACCOUNT_HEADER),
        ])->assertNoContent()->assertHeader('Access-Control-Allow-Origin', $origin);

        $allowed = array_map('trim', explode(',', strtolower($response->headers->get('Access-Control-Allow-Headers', ''))));
        $this->assertContains(strtolower(self::ACCOUNT_HEADER), $allowed);
    }
}
