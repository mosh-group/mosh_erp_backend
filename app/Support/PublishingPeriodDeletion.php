<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class PublishingPeriodDeletion
{
    public static function delete(User $actor, array $input): array
    {
        PublishingCalendar::authorize($actor);
        $values = Validator::make($input, [
            'kind' => ['required', Rule::in(['calendar', 'promotion', 'publication', 'clientPromotion', 'collections', 'selaCollections'])],
            'year' => ['required', 'integer', 'between:1,9999'],
            'month' => ['required', 'integer', 'between:1,12'],
            'clientId' => ['required_if:kind,calendar,clientPromotion', 'prohibited_unless:kind,calendar,clientPromotion',
                'string', 'regex:/\A[A-Za-z0-9_-]{1,64}\z/'],
            'version' => ['required', 'integer', 'min:1'],
            'requestId' => ['required', 'string'],
        ])->validate();
        $year = (int) $values['year'];
        $month = (int) $values['month'];
        $clientId = $values['clientId'] ?? '';
        $ledger = in_array($values['kind'], ['collections', 'selaCollections'], true);
        $key = match ($values['kind']) {
            'calendar' => PublishingCalendar::monthKey($year, $month, $clientId),
            'clientPromotion' => ClientPromotionReport::monthKey($year, $month, $clientId),
            'promotion' => PromotionReport::monthKey($year, $month),
            'publication' => DailyPublication::monthKey($year, $month),
            'collections', 'selaCollections' => SponsoredCollections::yearKey($year, $values['kind'] === 'selaCollections'),
        };

        $result = R19Store::commit($actor, 'publishing-period-delete:'.$key, $values,
            function (string $transaction) use ($actor, $key, $clientId, $values, $ledger, $year, $month) {
                PublishingCalendar::authorize($actor);
                if ($clientId !== '') PublishingCalendar::client($clientId);
                $record = R19Store::get($key);
                $version = (int) $values['version'];
                abort_if($record === null || (int) $record['_version'] !== $version || !empty($record['_periodDeleted']),
                    409, 'تغيّر الجدول. حدّثه قبل الحذف.');

                $remaining = $ledger ? self::withoutMonth($record, $year, $month) : ['_periodDeleted' => true];
                R19Store::put($key, $remaining, $version);
                Audit::record($actor, 'social', 'publishing-calendar', $key, 'delete-period',
                    after: ['kind' => $values['kind'], 'year' => $year, 'month' => $month], transaction: $transaction);
                return ['deleted' => true];
            });
        PublishingCalendar::authorize($actor);
        return $result;
    }

    private static function withoutMonth(array $record, int $year, int $month): array
    {
        $prefix = sprintf('%04d-%02d-', $year, $month);
        $rows = $record['rows'] ?? [];
        $cards = $record['cards'] ?? [];
        $remainingRows = array_values(array_filter($rows,
            fn (array $row) => !str_starts_with((string) ($row['date'] ?? ''), $prefix)));
        $remainingCards = array_values(array_filter($cards, fn (array $card) => (int) ($card['month'] ?? 0) !== $month));
        abort_if(count($remainingRows) === count($rows) && count($remainingCards) === count($cards),
            409, 'لا يوجد جدول محفوظ لهذا الشهر.');
        return array_replace($record, ['rows' => $remainingRows, 'cards' => $remainingCards]);
    }
}
