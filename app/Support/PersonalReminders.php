<?php

namespace App\Support;

use App\Models\{Setting, User};
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\{Crypt, DB};
use Illuminate\Support\Str;

/** An account's private list. Never add it to ERP resources, notifications or undo history. */
final class PersonalReminders
{
    public const MAX_OPEN = 1000;
    private const MAX_ITEMS = 5000;
    private const FIELDS = ['id', 'title', 'dueAt', 'repeat', 'completedAt'];
    private const UTC = 'Y-m-d\TH:i:s.v\Z';
    private const ZONE = 'Asia/Damascus';

    private static function key(User $user): string
    {
        return '_mosh_private_reminders:'.hash('sha256', (string) $user->id);
    }

    public static function forget(User $user): void
    {
        Setting::whereKey(self::key($user))->delete();
    }

    private static function load(User $user): array
    {
        $row = R19Store::get(self::key($user));
        if (!$row) return ['version' => 0, 'items' => []];

        $data = json_decode(Crypt::decryptString($row['sealed']), true, 512, JSON_THROW_ON_ERROR);
        abort_unless($data['owner'] === (string) $user->id && $data['version'] === $row['_version'], 409,
            'تعذّر التحقق من المفكّرة الشخصية.');
        return $data;
    }

    private static function project(array $data): array
    {
        return ['version' => $data['version'],
            'items' => array_map(fn ($item) => Arr::only($item, self::FIELDS), $data['items'])];
    }

    public static function read(User $user): array
    {
        return self::project(self::load($user));
    }

    public static function change(User $user, array $command): array
    {
        // Serialize only this account, including the first write. The ordinary business
        // transaction log is shared with auditors and must never receive this payload.
        return DB::transaction(function () use ($user, $command) {
            $owner = User::whereKey($user->id)->lockForUpdate()->first();
            abort_unless($owner?->active && !$owner->must_change && $owner->auth_version === $user->auth_version, 401);
            $current = self::load($owner);
            abort_unless($command['version'] === $current['version'], 409, 'تغيّرت المفكّرة. حدّث القائمة ثم أعد المحاولة.');
            $next = [
                'owner' => (string) $owner->id,
                'version' => $current['version'] + 1,
                'items' => self::apply($current['items'], $command),
            ];
            $sealed = Crypt::encryptString(json_encode($next, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            R19Store::put(self::key($owner), ['sealed' => $sealed], $current['version']);

            return self::project($next);
        }, 3);
    }

    private static function apply(array $items, array $command): array
    {
        $open = $done = [];
        foreach ($items as $item) {
            if ($item['completedAt'] === null) $open[$item['id']] = $item;
            else $done[$item['id']] = $item;
        }
        $action = $command['action'];
        $id = $command['id'] ?? null;
        $item = $open[$id] ?? $done[$id] ?? null;
        if ($id !== null) abort_unless($item, 404, 'لم يعد التذكير موجوداً.');

        $now = CarbonImmutable::now('UTC');
        switch ($action) {
            case 'create':
            case 'edit':
                $id ??= (string) Str::ulid();
                abort_if(isset($done[$id]) && $command['repeat'] !== 'none', 422, 'أعد فتح المهمة قبل تكرارها.');
                $dueAt = $command['dueAt'] ? CarbonImmutable::parse($command['dueAt'])->utc()->format(self::UTC) : null;
                if ($item && ($item['dueAt'] !== $dueAt || $item['repeat'] !== $command['repeat'])) {
                    unset($item['monthDay'], $item['scheduledAt']);
                }
                $item = ['id' => $id, 'title' => trim($command['title']), 'dueAt' => $dueAt,
                    'repeat' => $command['repeat'], 'completedAt' => $item['completedAt'] ?? null] + ($item ?? []);
                if (isset($done[$id])) $done[$id] = $item;
                else $open[$id] = $item;
                break;

            case 'reorder':
                // Only an exact permutation can change priority, never client-supplied content.
                $ordered = [];
                foreach ($command['ids'] as $key) {
                    abort_unless(is_string($key) && isset($open[$key]) && !isset($ordered[$key]), 422,
                        'ترتيب المهمات غير صالح.');
                    $ordered[$key] = $open[$key];
                }
                abort_unless(count($ordered) === count($open), 422, 'رتّب كل المهمات المفتوحة.');
                $open = $ordered;
                break;

            case 'snooze':
                abort_unless(isset($open[$id]), 422, 'المهمة منجزة.');
                $due = CarbonImmutable::parse($command['dueAt'])->utc();
                abort_unless($due->gt($now), 422, 'اختر موعداً لاحقاً للوقت الحالي.');
                if ($item['repeat'] !== 'none') $open[$id]['scheduledAt'] ??= $item['dueAt'];
                $open[$id]['dueAt'] = $due->format(self::UTC);
                break;

            case 'complete':
                abort_unless(isset($open[$id]), 422, 'المهمة منجزة بالفعل.');
                if ($item['repeat'] === 'none') {
                    unset($open[$id]);
                } else {
                    // Advance the series in place. Its completed occurrence is independent,
                    // so reopening a past occurrence cannot produce two active series.
                    $open[$id] = self::nextOccurrence($item, $now);
                    $item = Arr::only($item, self::FIELDS);
                    $item['id'] = (string) Str::ulid();
                    $item['repeat'] = 'none';
                }
                $item['completedAt'] = $now->format(self::UTC);
                $done = [$item['id'] => $item] + $done;
                break;

            case 'reopen':
                abort_unless(isset($done[$id]), 422, 'المهمة مفتوحة بالفعل.');
                unset($done[$id]);
                $item['completedAt'] = null;
                $open[$id] = $item;
                break;

            case 'delete':
                unset($open[$id], $done[$id]);
                break;
        }

        abort_if(count($open) > self::MAX_OPEN, 422, 'أنجز بعض المهمات أو احذفها قبل إضافة مهمة جديدة.');
        abort_if(count($open) + count($done) > self::MAX_ITEMS, 422, 'احذف بعض المهمات القديمة لتوفير مساحة في المفكّرة.');
        return array_values($open + $done);
    }

    private static function nextOccurrence(array $item, CarbonImmutable $now): array
    {
        $slot = CarbonImmutable::parse($item['scheduledAt'] ?? $item['dueAt'])->setTimezone(self::ZONE);
        $after = $slot->max($now->setTimezone(self::ZONE));
        unset($item['scheduledAt']);
        if ($item['repeat'] === 'monthly') {
            // A January 31 series can land on February 28 and still return to March 31.
            $day = $item['monthDay'] ??= $slot->day;
            $next = $after->startOfMonth()->setTimeFrom($slot);
            $next = $next->day(min($day, $next->daysInMonth));
            if ($next->lte($after)) {
                $next = $next->addMonthNoOverflow();
                $next = $next->day(min($day, $next->daysInMonth));
            }
        } else {
            $step = $item['repeat'] === 'weekly' ? 7 : 1;
            $days = (int) $slot->startOfDay()->diffInDays($after->startOfDay());
            $next = $slot->addDays(intdiv($days, $step) * $step);
            if ($next->lte($after)) $next = $next->addDays($step);
        }
        $item['dueAt'] = $next->utc()->format(self::UTC);
        return $item;
    }
}
