<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class ClientPromotionReport
{
    public const PREFIX = '_mosh_private_client_promotion_';
    private const RESOURCE = 'client-promotion';
    private const ROW_FIELDS = ['date', 'page', 'postType1', 'postType2', 'withdrawal'];
    private const POST_TYPES = ['Post', 'Reel', 'Post&Motion', 'Motion'];

    public static function monthKey(int $year, int $month, string $clientId): string
    {
        return self::PREFIX.sprintf('%04d_%02d_%s', $year, $month, $clientId);
    }

    public static function show(User $actor, int $year, int $month, string $clientId): array
    {
        PublishingCalendar::authorize($actor);
        PublishingCalendar::validatePeriod($year, $month);
        $client = PublishingCalendar::client($clientId);
        $report = R19Store::get(self::monthKey($year, $month, $clientId)) ?? [];

        return [
            'year' => $year,
            'month' => $month,
            'version' => $report['_version'] ?? 0,
            'client' => $client,
            'publishDate' => (string) ($report['publishDate'] ?? ''),
            'packageNote' => (string) ($report['packageNote'] ?? ''),
            'rows' => array_map(self::row(...), $report['rows'] ?? []),
        ] + (!empty($report['_periodDeleted']) ? ['deleted' => true] : []);
    }

    public static function save(User $actor, int $year, int $month, string $clientId, array $input): array
    {
        PublishingCalendar::authorize($actor);
        PublishingCalendar::validatePeriod($year, $month);
        $period = sprintf('%04d-%02d-', $year, $month);
        $values = Validator::make($input, [
            'version' => ['required', 'integer', 'min:0'],
            'publishDate' => [
                'bail', 'nullable', 'string', 'date_format:Y-m-d',
                function (string $attribute, string $value, callable $fail) use ($period) {
                    if (!str_starts_with($value, $period)) $fail('اختَر تاريخ نشر ضمن الشهر المحدد.');
                },
            ],
            'packageNote' => ['nullable', 'string', 'max:1000'],
            'rows' => ['present', 'array', 'list', 'max:500'],
            'rows.*' => ['array:'.implode(',', self::ROW_FIELDS)],
            'rows.*.date' => ['nullable', 'string', 'date_format:Y-m-d', 'not_regex:/^0000-/'],
            'rows.*.page' => ['nullable', 'string', 'max:500'],
            'rows.*.postType1' => ['nullable', 'string', Rule::in(self::POST_TYPES)],
            'rows.*.postType2' => ['nullable', 'string', Rule::in(self::POST_TYPES)],
            'rows.*.withdrawal' => ['nullable', 'string', 'max:500'],
            'requestId' => ['required', 'string'],
        ])->validate();
        $key = self::monthKey($year, $month, $clientId);

        R19Store::commit($actor, self::RESOURCE.':'.$key, $values,
            function (string $transaction) use ($actor, $key, $clientId, $values) {
                PublishingCalendar::authorize($actor);
                PublishingCalendar::client($clientId);
                $saved = R19Store::put($key, [
                    'publishDate' => $values['publishDate'] ?? '',
                    'packageNote' => $values['packageNote'] ?? '',
                    'rows' => array_map(self::row(...), $values['rows']),
                ], (int) $values['version']);
                Audit::record($actor, 'social', self::RESOURCE, $key, 'save-month', transaction: $transaction);
                return ['version' => $saved['_version']];
            });

        return self::show($actor, $year, $month, $clientId);
    }

    private static function row(array $values): array
    {
        $row = [];
        foreach (self::ROW_FIELDS as $field) $row[$field] = (string) ($values[$field] ?? '');
        return $row;
    }
}
