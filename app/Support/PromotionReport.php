<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Validator;

final class PromotionReport
{
    public const PREFIX = '_mosh_private_promotion_report_';
    private const RESOURCE = 'promotion-report';
    private const ROW_FIELDS = ['date', 'page', 'instagram', 'facebook', 'postType', 'price'];

    public static function monthKey(int $year, int $month): string
    {
        return self::PREFIX.sprintf('%04d_%02d', $year, $month);
    }

    public static function show(User $actor, int $year, int $month): array
    {
        PublishingCalendar::authorize($actor);
        PublishingCalendar::validatePeriod($year, $month);
        $report = R19Store::get(self::monthKey($year, $month)) ?? [];

        return [
            'year' => $year,
            'month' => $month,
            'version' => $report['_version'] ?? 0,
            'link' => (string) ($report['link'] ?? ''),
            'balance' => (string) ($report['balance'] ?? ''),
            'rows' => array_map(self::row(...), $report['rows'] ?? []),
        ] + (!empty($report['_periodDeleted']) ? ['deleted' => true] : []);
    }

    public static function save(User $actor, int $year, int $month, array $input): array
    {
        PublishingCalendar::authorize($actor);
        PublishingCalendar::validatePeriod($year, $month);
        $values = Validator::make($input, [
            'version' => ['required', 'integer', 'min:0'],
            'link' => ['nullable', 'string', 'max:2048'],
            'balance' => ['nullable', 'string', 'max:500'],
            'rows' => ['present', 'array', 'list', 'max:500'],
            'rows.*' => ['array:'.implode(',', self::ROW_FIELDS)],
            'rows.*.date' => ['nullable', 'date_format:Y-m-d'],
            'rows.*.page' => ['nullable', 'string', 'max:500'],
            'rows.*.instagram' => ['nullable', 'string', 'max:1000'],
            'rows.*.facebook' => ['nullable', 'string', 'max:1000'],
            'rows.*.postType' => ['nullable', 'string', 'max:500'],
            'rows.*.price' => ['nullable', 'string', 'max:500'],
            'requestId' => ['required', 'string'],
        ])->validate();
        $key = self::monthKey($year, $month);

        R19Store::commit($actor, self::RESOURCE.':'.$key, $values,
            function (string $transaction) use ($actor, $key, $values) {
                PublishingCalendar::authorize($actor);
                $saved = R19Store::put($key, [
                    'link' => $values['link'] ?? '',
                    'balance' => $values['balance'] ?? '',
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
        return $row;
    }
}
