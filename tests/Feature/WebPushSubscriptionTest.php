<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WebPushSubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class WebPushSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    private const ROUTE = '/api/notification-push/subscription';
    private const PASSWORD = 'Notification-Test-Password123!';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'session.driver' => 'database',
            'web_push.subject' => 'mailto:notifications@example.com',
            'web_push.public_key' => $this->key("\x04".str_repeat('a', 64)),
            'web_push.private_key' => $this->key(str_repeat('b', 32)),
        ]);
        $this->withCredentials();
    }

    public function test_subscription_requires_an_authenticated_session(): void
    {
        $this->getJson(self::ROUTE)->assertUnauthorized();
        $this->postJson(self::ROUTE, $this->subscription())->assertUnauthorized();
        $this->deleteJson(self::ROUTE)->assertUnauthorized();
    }

    public function test_disabled_push_has_no_public_key_or_binding(): void
    {
        $this->signIn($this->makeUser('alice'));
        config(['web_push.private_key' => null]);

        $this->getJson(self::ROUTE)->assertOk()->assertJsonPath('data', [
            'available' => false, 'publicKey' => null, 'bindingId' => null,
        ]);
        $this->postJson(self::ROUTE, $this->subscription())->assertStatus(503);
    }

    public function test_same_session_updates_the_subscription_without_extending_its_deadline(): void
    {
        $this->signIn($this->makeUser('alice'));
        $input = $this->subscription();
        $id = $this->postJson(self::ROUTE, $input)->assertOk()->json('data.bindingId');
        $before = WebPushSubscription::findOrFail($id);

        $this->getJson(self::ROUTE)->assertOk()->assertJsonPath('data', [
            'available' => true, 'publicKey' => config('web_push.public_key'), 'bindingId' => $id,
        ]);
        $this->assertSame($input['endpoint'], $before->endpoint);
        $this->assertSame($input['keys']['p256dh'], $before->public_key);
        $this->assertSame($input['keys']['auth'], $before->auth_token);
        $raw = DB::table('web_push_subscriptions')->where('id', $id)->first();
        $this->assertNotSame($input['endpoint'], $raw->endpoint);
        $this->assertNotSame($input['keys']['p256dh'], $raw->public_key);
        $this->assertNotSame($input['keys']['auth'], $raw->auth_token);

        $this->travel(1)->minutes();
        $this->postJson(self::ROUTE, array_replace($input, ['language' => 'en', 'sound' => false]))
            ->assertOk()->assertJsonPath('data.bindingId', $id);
        $after = $before->fresh();
        $this->assertTrue($after->bound_at->equalTo($before->bound_at));
        $this->assertTrue($after->expires_at->equalTo($before->expires_at));
        $this->assertSame('en', $after->language);
        $this->assertFalse($after->sound);

        $this->deleteJson(self::ROUTE)->assertOk();
        $this->getJson(self::ROUTE)->assertOk()->assertJsonPath('data.bindingId', null);
        $this->assertDatabaseCount('web_push_subscriptions', 0);
    }

    public function test_switching_accounts_and_signing_out_remove_the_old_binding(): void
    {
        $this->signIn($this->makeUser('alice'));
        $bob = $this->makeUser('bob');
        $id = $this->postJson(self::ROUTE, $this->subscription())->assertOk()->json('data.bindingId');

        $this->signIn($bob);
        $this->assertDatabaseMissing('web_push_subscriptions', ['id' => $id]);
        $this->getJson(self::ROUTE)->assertOk()->assertJsonPath('data.bindingId', null);
        $newId = $this->postJson(self::ROUTE, $this->subscription())->assertOk()->json('data.bindingId');
        $this->assertNotSame($id, $newId);
        $this->assertDatabaseHas('web_push_subscriptions', ['id' => $newId, 'user_id' => 'USR-PUSH-bob']);

        $this->postJson('/api/auth/logout')->assertOk();
        $this->assertDatabaseCount('web_push_subscriptions', 0);
    }

    public function test_foreground_activity_renews_the_binding_without_counting_background_polls(): void
    {
        $this->signIn($this->makeUser('alice'));
        $id = $this->postJson(self::ROUTE, $this->subscription())->assertOk()->json('data.bindingId');
        $before = WebPushSubscription::findOrFail($id);

        $this->travel(2)->minutes();
        $this->getJson('/api/r19/notifications?background=1')->assertOk();
        $this->getJson('/api/communication/counts?background=1')->assertOk();
        $this->getJson('/api/auth/me')->assertOk();
        $this->assertTrue($before->fresh()->expires_at->equalTo($before->expires_at));

        $this->postJson('/api/auth/activity', [], ['X-Mosh-Account' => 'USR-PUSH-alice'])->assertOk();
        $after = $before->fresh();
        $this->assertTrue($after->bound_at->equalTo($before->bound_at));
        $this->assertTrue($after->expires_at->greaterThan($before->expires_at));

        $this->travel(10)->seconds();
        $this->postJson('/api/auth/activity', [], ['X-Mosh-Account' => 'USR-PUSH-alice'])->assertOk();
        $this->assertTrue($after->fresh()->expires_at->equalTo($after->expires_at));
    }

    public function test_subscription_rejects_unrecognized_endpoints_and_malformed_keys(): void
    {
        $this->signIn($this->makeUser('alice'));
        foreach ([
            'https://127.0.0.1/push',
            'https://fcm.googleapis.com.example.com/push',
            'https://fcm.googleapis.com:8443/push',
            'https://example.com@fcm.googleapis.com/push',
            'http://fcm.googleapis.com/push',
        ] as $endpoint) {
            $this->postJson(self::ROUTE, array_replace($this->subscription(), ['endpoint' => $endpoint]))
                ->assertUnprocessable();
        }
        $input = $this->subscription();
        $input['keys']['p256dh'] = str_repeat('!', 87);
        $this->postJson(self::ROUTE, $input)->assertUnprocessable();
        $this->assertDatabaseCount('web_push_subscriptions', 0);
    }

    private function subscription(): array
    {
        return [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/example',
            'keys' => [
                'p256dh' => $this->key("\x04".str_repeat('c', 64)),
                'auth' => $this->key(str_repeat('d', 16)),
            ],
            'language' => 'ar',
            'sound' => true,
        ];
    }

    private function makeUser(string $username): User
    {
        return User::create([
            'id' => "USR-PUSH-$username", 'name' => $username, 'username' => $username,
            'password' => self::PASSWORD, 'role_id' => 'role_employee', 'department' => 'التصميم',
            'active' => true, 'is_root' => false, 'must_change' => false,
            'auth_version' => 1, 'version' => 1, 'data' => [],
        ]);
    }

    private function signIn(User $user): void
    {
        $response = $this->postJson('/api/auth/login', ['username' => $user->username, 'password' => self::PASSWORD])
            ->assertOk()->assertJsonPath('data.user.id', $user->id);
        $cookie = $response->getCookie(config('session.cookie'), false);
        $this->assertNotNull($cookie);
        $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
        Auth::forgetGuards();
    }

    private function key(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
