<?php

namespace App\Models;

use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

final class WebPushSubscription extends Model
{
    private const SESSION_MARKER = 'web_push_subscription';
    private const RENEWAL_INTERVAL_SECONDS = 60;

    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];
    protected $hidden = ['session_hash', 'endpoint_hash', 'endpoint', 'public_key', 'auth_token'];

    protected function casts(): array
    {
        return [
            'endpoint' => 'encrypted',
            'public_key' => 'encrypted',
            'auth_token' => 'encrypted',
            'auth_version' => 'integer',
            'sound' => 'boolean',
            'bound_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function configured(): bool
    {
        $publicKey = self::decodeKey((string) config('web_push.public_key'));
        $privateKey = self::decodeKey((string) config('web_push.private_key'));
        $subject = (string) config('web_push.subject');
        $validSubject = str_starts_with($subject, 'mailto:')
            ? filter_var(substr($subject, 7), FILTER_VALIDATE_EMAIL) !== false
            : str_starts_with($subject, 'https://') && filter_var($subject, FILTER_VALIDATE_URL) !== false;

        return $validSubject && strlen($privateKey ?? '') === 32
            && strlen($publicKey ?? '') === 65 && $publicKey[0] === "\x04";
    }

    public static function decodeKey(string $value): ?string
    {
        if (!preg_match('/\A[A-Za-z0-9_-]+\z/', $value)) {
            return null;
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        return $decoded !== false && rtrim(strtr(base64_encode($decoded), '+/', '-_'), '=') === $value
            ? $decoded
            : null;
    }

    public static function canonicalEndpoint(string $endpoint): ?string
    {
        if (strlen($endpoint) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $endpoint)
            || filter_var($endpoint, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        $parts = parse_url($endpoint);
        if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || ($parts['port'] ?? 443) !== 443 || empty($parts['path'])) {
            return null;
        }
        $host = strtolower($parts['host'] ?? '');
        $knownProvider = in_array($host, ['fcm.googleapis.com', 'updates.push.services.mozilla.com'], true)
            || preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+(?:push\.apple\.com|notify\.windows\.com)\z/', $host);

        return $knownProvider
            ? 'https://'.$host.$parts['path'].(isset($parts['query']) ? '?'.$parts['query'] : '')
            : null;
    }

    public static function allowsEndpoint(string $endpoint): bool
    {
        return self::canonicalEndpoint($endpoint) !== null;
    }

    public static function sessionHash(string $sessionId): string
    {
        return hash('sha256', $sessionId);
    }

    public static function sessionExpiry(): Carbon
    {
        $security = Setting::valueOf('security', ['sessionMinutes' => 480]);
        $appMinutes = max(5, (int) ($security['sessionMinutes'] ?? 480));
        $cookieMinutes = max(1, (int) config('session.lifetime'));

        return now()->addMinutes(min($appMinutes, $cookieMinutes));
    }

    public static function rememberIn(Session $session, string $bindingId): void
    {
        $session->put(self::SESSION_MARKER, [
            'id' => $bindingId,
            'renewAfter' => now()->getTimestamp() + self::RENEWAL_INTERVAL_SECONDS,
        ]);
    }

    public static function extendFromSession(Session $session, User $user): void
    {
        $marker = $session->get(self::SESSION_MARKER);
        if (!$marker || $marker['renewAfter'] > now()->getTimestamp()) {
            return;
        }

        $updated = self::configured() && self::query()->whereKey($marker['id'])
            ->where('session_hash', self::sessionHash($session->getId()))
            ->where('user_id', $user->id)
            ->where('auth_version', $user->auth_version)
            ->where('expires_at', '>', now())
            ->update(['expires_at' => self::sessionExpiry()]);

        if ($updated) {
            self::rememberIn($session, $marker['id']);
        } else {
            $session->forget(self::SESSION_MARKER);
        }
    }

    public static function revokeSession(Session $session): void
    {
        if ($session->getId() !== '' && Schema::hasTable('web_push_subscriptions')) {
            self::query()->where('session_hash', self::sessionHash($session->getId()))->delete();
        }
        $session->forget(self::SESSION_MARKER);
    }
}
