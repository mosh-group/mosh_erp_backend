<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Contracts\Session\Session;

final class SessionIdle
{
    public const MAX_MINUTES = 240;

    public static function policy(array $security): array
    {
        $minutes = (int) ($security['sessionMinutes'] ?? self::MAX_MINUTES);
        $security['sessionMinutes'] = min(self::MAX_MINUTES, max(5, $minutes));

        return $security;
    }

    public static function limitSeconds(): int
    {
        return self::policy(Setting::valueOf('security'))['sessionMinutes'] * 60;
    }

    public static function expiresAt(Session $session): int
    {
        return (int) $session->get('last_activity', 0) + self::limitSeconds();
    }
}
