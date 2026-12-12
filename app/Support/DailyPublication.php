<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class DailyPublication
{
    public const PREFIX = '_mosh_private_daily_publication_';
    private const RESOURCE = 'daily-publication';
    private const ROW_FIELDS = ['manager', 'day', 'page', 'postType1', 'postType2', 'story', 'notes'];
    private const POST_TYPES = ['Post', 'Reel', 'Post&Motion', 'Motion'];

    public static function monthKey(int $year, int $month): string
    {
        return self::PREFIX.sprintf('%04d_%02d', $year, $month);
    }

    public static function show(User $actor, int $year, int $month): array
    {
        PublishingCalendar::authorize($actor);
        PublishingCalendar::validatePeriod($year, $month);
        $publication = R19Store::get(self::monthKey($year, $month)) ?? [];

        return [
            'year' => $year,
            'month' => $month,
            'version' => $publication['_version'] ?? 0,
            'publishDate' => (string) ($publication['publishDate'] ?? ''),
            'managerCount' => (int) ($publication['managerCount'] ?? 0),
            'pageCount' => (int) ($publication['pageCount'] ?? 0),
            'storyCount' => (int) ($publication['storyCount'] ?? 0),
            'rows' => array_map(self::row(...), $publication['rows'] ?? []),
        ] + (!empty($publication['_periodDeleted']) ? ['deleted' => true] : []);
    }

    public static function save(User $actor, int $year, int $month, array $input): array
    {
        PublishingCalendar::authorize($actor);
        $days = PublishingCalendar::daysInMonth($year, $month);
        $period = sprintf('%04d-%02d-', $year, $month);
        $count = ['nullable', 'integer', 'between:0,2147483647'];
        $values = Validator::make($input, [
            'version' => ['required', 'integer', 'min:0'],
            'publishDate' => [
                'bail', 'nullable', 'string', 'date_format:Y-m-d',
                function (string $attribute, string $value, callable $fail) use ($period) {
                    if (!str_starts_with($value, $period)) $fail('اختَر تاريخ نشر ضمن الشهر المحدد.');
                },
            ],
            'managerCount' => $count,
            'pageCount' => $count,
            'storyCount' => $count,
            'rows' => ['present', 'array', 'list', 'max:500'],
            'rows.*' => ['array:'.implode(',', self::ROW_FIELDS)],
            'rows.*.manager' => ['nullable', 'string', 'max:500'],
            'rows.*.day' => [
                'bail', 'nullable', 'string', 'regex:/\A[0-9]{1,2}\z/',
                function (string $attribute, string $value, callable $fail) use ($days) {
                    if ((int) $value < 1 || (int) $value > $days) $fail('اختَر يوماً ضمن الشهر المحدد.');
                },
            ],
            'rows.*.page' => ['nullable', 'string', 'max:500'],
            'rows.*.postType1' => ['nullable', 'string', Rule::in(self::POST_TYPES)],
            'rows.*.postType2' => ['nullable', 'string', Rule::in(self::POST_TYPES)],
            'rows.*.story' => ['nullable', 'string', 'max:1000'],
            'rows.*.notes' => ['nullable', 'string', 'max:1000'],
            'requestId' => ['required', 'string'],
        ])->validate();
        $key = self::monthKey($year, $month);

        R19Store::commit($actor, self::RESOURCE.':'.$key, $values,
            function (string $transaction) use ($actor, $key, $values) {
                PublishingCalendar::authorize($actor);
                $saved = R19Store::put($key, [
                    'publishDate' => $values['publishDate'] ?? '',
                    'managerCount' => (int) ($values['managerCount'] ?? 0),
                    'pageCount' => (int) ($values['pageCount'] ?? 0),
                    'storyCount' => (int) ($values['storyCount'] ?? 0),
                    'rows' => array_map(self::row(...), $values['rows']),
                ], (int) $values['version']);
                Audit::record($actor, 'social', self::RESOURCE, $key, 'save-month', transaction: $transaction);
                return ['version' => $saved['_version']];
            });

        return self::show($actor, $year, $month);
    }

    private static function row(array $values): array
    {
        $row = [];
        foreach (self::ROW_FIELDS as $field) $row[$field] = (string) ($values[$field] ?? '');
        if ($row['day'] !== '') $row['day'] = (string) (int) $row['day'];
        return $row;
    }
}
