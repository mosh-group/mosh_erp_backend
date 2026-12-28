<?php

namespace App\Support;

use App\Models\{Setting, User};
use DateTimeImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class PublishingCalendar
{
    public const CLIENTS_KEY = '_mosh_private_publishing_calendar_clients';
    public const PREFIX = '_mosh_private_publishing_calendar_';
    private const RESOURCE = 'publishing-calendar';
    private const TEXT_FIELDS = ['postText', 'postNotes', 'reelText', 'reelNotes'];
    private const FLAG_FIELDS = ['postPublished', 'reelPublished'];

    public static function canAccess(User $actor): bool
    {
        if ($actor->primaryAdmin()) return true;
        return AccountAccess::allowedActiveEmployee($actor, config('mosh.publishing_calendar_accounts', [])) !== null;
    }

    public static function monthKey(int $year, int $month, string $clientId): string
    {
        return self::PREFIX.sprintf('%04d_%02d_%s', $year, $month, $clientId);
    }

    public static function authorize(User $actor): void
    {
        abort_unless(self::canAccess($actor), 403, 'هذا التقويم متاح للحسابات المصرح لها فقط.');
    }

    private static function catalog(): array
    {
        return R19Store::get(self::CLIENTS_KEY) ?? ['clients' => [], '_version' => 0];
    }

    public static function client(string $id): array
    {
        foreach (self::catalog()['clients'] as $client) {
            if ($client['id'] === $id) return ['id' => $id, 'name' => $client['name']];
        }
        abort(404, 'العميل غير موجود في التقويم.');
    }

    public static function clients(User $actor): array
    {
        self::authorize($actor);
        return ['clients' => array_map(
            fn (array $client) => ['id' => $client['id'], 'name' => $client['name']],
            self::catalog()['clients'],
        )];
    }

    public static function tables(User $actor): array
    {
        self::authorize($actor);
        $clients = array_column(self::catalog()['clients'], 'name', 'id');
        if (!$clients) return ['tables' => []];

        $prefix = strtr(self::PREFIX, ['!' => '!!', '%' => '!%', '_' => '!_']);
        // Padded year and month in each key make this order newest period first.
        // Project only IDs so the saved cells do not enter the menu response.
        $keys = Setting::query()->whereRaw("id LIKE ? ESCAPE '!'", [$prefix.'%'])
            ->whereNull('value->_periodDeleted')
            ->orderByDesc('id')->pluck('id');
        $tables = [];
        foreach ($keys as $key) {
            if (!str_starts_with($key, self::PREFIX)) continue;
            $period = substr($key, strlen(self::PREFIX));
            if (!preg_match('/\A([0-9]{4})_(0[1-9]|1[0-2])_([A-Za-z0-9_-]{1,64})\z/', $period, $parts)) continue;
            [, $year, $month, $clientId] = $parts;
            if ((int) $year === 0 || !isset($clients[$clientId])) continue;
            $tables[] = ['clientId' => $clientId, 'name' => $clients[$clientId], 'year' => (int) $year, 'month' => (int) $month];
        }
        return ['tables' => $tables];
    }

    public static function addClient(User $actor, array $input): array
    {
        self::authorize($actor);
        $values = Validator::make($input, [
            'name' => ['required', 'string', 'max:200'],
            'requestId' => ['required', 'string'],
        ])->validate();

        $receipt = R19Store::commit($actor, self::RESOURCE.':client', $values,
            function (string $transaction) use ($actor, $values) {
                self::authorize($actor);
                $catalog = self::catalog();
                $name = trim($values['name']);
                foreach ($catalog['clients'] as $client) {
                    abort_if(mb_strtolower(trim($client['name'])) === mb_strtolower($name), 409, 'العميل موجود في التقويم.');
                }

                $id = (string) Str::ulid();
                $catalog['clients'][] = ['id' => $id, 'name' => $name];
                R19Store::put(self::CLIENTS_KEY, $catalog, $catalog['_version']);
                Audit::record($actor, 'social', self::RESOURCE, $id, 'create-client', transaction: $transaction);
                return ['id' => $id];
            });

        self::authorize($actor);
        return self::client($receipt['id']);
    }

    public static function validatePeriod(int $year, int $month): void
    {
        abort_unless($year >= 1 && $year <= 9999 && checkdate($month, 1, $year), 422, 'الشهر أو السنة غير صالحين.');
    }

    public static function daysInMonth(int $year, int $month): int
    {
        self::validatePeriod($year, $month);
        return (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->format('t');
    }

    private static function rows(array $rows, int $days): array
    {
        $byDay = array_column($rows, null, 'day');
        $result = [];
        for ($day = 1; $day <= $days; $day++) {
            $stored = $byDay[$day] ?? [];
            $result[] = [
                'day' => $day,
                'postText' => (string) ($stored['postText'] ?? ''),
                'postPublished' => (bool) ($stored['postPublished'] ?? false),
                'postNotes' => (string) ($stored['postNotes'] ?? ''),
                'reelText' => (string) ($stored['reelText'] ?? ''),
                'reelPublished' => (bool) ($stored['reelPublished'] ?? false),
                'reelNotes' => (string) ($stored['reelNotes'] ?? ''),
            ];
        }
        return $result;
    }

    public static function show(User $actor, int $year, int $month, string $clientId): array
    {
        self::authorize($actor);
        $days = self::daysInMonth($year, $month);
        $client = self::client($clientId);
        $calendar = R19Store::get(self::monthKey($year, $month, $clientId)) ?? [];

        return [
            'year' => $year,
            'month' => $month,
            'daysInMonth' => $days,
            'client' => $client,
            'version' => $calendar['_version'] ?? 0,
            'postsTarget' => (int) ($calendar['postsTarget'] ?? 0),
            'reelsTarget' => (int) ($calendar['reelsTarget'] ?? 0),
            'rows' => self::rows($calendar['rows'] ?? [], $days),
        ] + (!empty($calendar['_periodDeleted']) ? ['deleted' => true] : []);
    }

    public static function save(User $actor, int $year, int $month, string $clientId, array $input): array
    {
        self::authorize($actor);
        $days = self::daysInMonth($year, $month);
        $key = self::monthKey($year, $month, $clientId);
        $rules = [
            'version' => ['required', 'integer', 'min:0'],
            'postsTarget' => ['required', 'integer', 'between:0,2147483647'],
            'reelsTarget' => ['required', 'integer', 'between:0,2147483647'],
            'rows' => ['present', 'array', 'list', 'max:'.$days],
            'rows.*' => ['array:day,'.implode(',', [...self::TEXT_FIELDS, ...self::FLAG_FIELDS])],
            'rows.*.day' => ['required', 'integer', 'distinct', 'between:1,'.$days],
            'requestId' => ['required', 'string'],
        ];
        foreach (self::TEXT_FIELDS as $field) $rules['rows.*.'.$field] = ['nullable', 'string', 'max:5000'];
        foreach (self::FLAG_FIELDS as $field) $rules['rows.*.'.$field] = ['boolean'];
        $values = Validator::make($input, $rules)->validate();

        R19Store::commit($actor, self::RESOURCE.':'.$key, $values,
            function (string $transaction) use ($actor, $clientId, $values, $key, $days) {
                self::authorize($actor);
                self::client($clientId);
                $version = (int) $values['version'];
                $saved = R19Store::put($key, [
                    'postsTarget' => (int) $values['postsTarget'],
                    'reelsTarget' => (int) $values['reelsTarget'],
                    'rows' => self::rows($values['rows'], $days),
                ], $version);
                Audit::record($actor, 'social', self::RESOURCE, $key, 'save-month', transaction: $transaction);
                return ['version' => $saved['_version']];
            });

        return self::show($actor, $year, $month, $clientId);
    }
}
