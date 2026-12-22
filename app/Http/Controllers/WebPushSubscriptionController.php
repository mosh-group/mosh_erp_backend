<?php

namespace App\Http\Controllers;

use App\Models\WebPushSubscription;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class WebPushSubscriptionController extends Controller
{
    public function show(Request $request)
    {
        $available = WebPushSubscription::configured();
        $bindingId = $available
            ? WebPushSubscription::query()
                ->where('session_hash', WebPushSubscription::sessionHash($request->session()->getId()))
                ->where('user_id', $request->user()->id)
                ->where('auth_version', $request->user()->auth_version)
                ->where('expires_at', '>', now())
                ->value('id')
            : null;

        return $this->ok([
            'available' => $available,
            'publicKey' => $available ? (string) config('web_push.public_key') : null,
            'bindingId' => $bindingId,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request)
    {
        abort_unless(WebPushSubscription::configured(), 503, 'إشعارات المتصفح بالخلفية غير مفعّلة على الخادم.');
        $input = $request->validate([
            'endpoint' => ['required', 'string', 'max:2048'],
            'keys' => ['required', 'array:p256dh,auth'],
            'keys.p256dh' => ['required', 'string', 'size:87'],
            'keys.auth' => ['required', 'string', 'size:22'],
            'language' => ['required', 'in:ar,en'],
            'sound' => ['required', 'boolean'],
        ]);
        $endpoint = WebPushSubscription::canonicalEndpoint($input['endpoint']);
        $publicKey = WebPushSubscription::decodeKey($input['keys']['p256dh']);
        $authToken = WebPushSubscription::decodeKey($input['keys']['auth']);
        if ($endpoint === null || strlen($publicKey ?? '') !== 65 || $publicKey[0] !== "\x04"
            || strlen($authToken ?? '') !== 16) {
            throw ValidationException::withMessages(['subscription' => 'اشتراك إشعارات المتصفح غير صالح.']);
        }

        $actor = $request->user();
        $sessionHash = WebPushSubscription::sessionHash($request->session()->getId());
        $endpointHash = hash('sha256', $endpoint);
        $expiry = WebPushSubscription::sessionExpiry($request->session());
        $binding = DB::transaction(function () use ($actor, $sessionHash, $endpointHash, $endpoint, $input, $expiry) {
            // Serialize updates so a provider endpoint can never stay bound to two accounts.
            abort_unless(DB::table('app_locks')->where('id', 'business')->increment('revision') === 1, 503);
            $current = $actor->fresh();
            abort_unless($current?->active && !$current->must_change && $current->auth_version === $actor->auth_version, 401);
            $binding = WebPushSubscription::query()->where('session_hash', $sessionHash)->first();
            if (!$binding || $binding->user_id !== $actor->id || $binding->auth_version !== (int) $actor->auth_version
                || $binding->endpoint_hash !== $endpointHash) {
                WebPushSubscription::query()->where('session_hash', $sessionHash)
                    ->orWhere('endpoint_hash', $endpointHash)->delete();
                $binding = new WebPushSubscription([
                    'id' => (string) Str::ulid(),
                    'user_id' => $actor->id,
                    'session_hash' => $sessionHash,
                    'auth_version' => $actor->auth_version,
                    'endpoint_hash' => $endpointHash,
                    'bound_at' => now(),
                ]);
            }

            $binding->fill([
                'endpoint' => $endpoint,
                'public_key' => $input['keys']['p256dh'],
                'auth_token' => $input['keys']['auth'],
                'language' => $input['language'],
                'sound' => (bool) $input['sound'],
                'expires_at' => $expiry,
            ])->save();

            return $binding;
        }, 3);
        WebPushSubscription::rememberIn($request->session(), $binding->id);

        return $this->ok(['bindingId' => $binding->id])->header('Cache-Control', 'private, no-store');
    }

    public function destroy(Request $request)
    {
        WebPushSubscription::revokeSession($request->session());
        return $this->ok(null)->header('Cache-Control', 'private, no-store');
    }
}
