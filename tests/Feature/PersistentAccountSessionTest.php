<?php

namespace Tests\Feature;

use App\Models\{Employee, User};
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

    public function test_valid_session_cookie_can_resume_and_explicit_logout_prevents_it(): void
    {
        $account = $this->account('first');
        $login = $this->signIn($account);
        $cookie = $this->reuseCookie($login);
        $this->assertGreaterThan(time(), $cookie->getExpiresTime());
        $this->assertTrue($cookie->isHttpOnly());

        $this->getJson('/api/auth/status')->assertOk()
            ->assertJsonPath('data.authenticated', true)->assertJsonPath('data.accountId', $account->id);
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
