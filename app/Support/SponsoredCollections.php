<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class SponsoredCollections
{
    public const PREFIX = '_mosh_private_sponsored_collections_';
    private const RESOURCE = 'sponsored-collections';
    public const SELA_PREFIX = '_mosh_private_sela_store_collections_';
    private const SELA_RESOURCE = 'sela-store-collections';
    private const MAX_CENTS = 99999999999;
    private const ROW_TEXT = ['platform' => 500, 'nature' => 150, 'client' => 500, 'instagram' => 2048, 'facebook' => 2048];

    public static function yearKey(int $year, bool $selaStore = false): string
    {
        return ($selaStore ? self::SELA_PREFIX : self::PREFIX).sprintf('%04d', $year);
    }

    public static function show(User $actor, int $year, bool $selaStore = false): array
    {
        PublishingCalendar::authorize($actor);
        PublishingCalendar::validatePeriod($year, 1);
        $ledger = R19Store::get(self::yearKey($year, $selaStore)) ?? [];

        return [
            'year' => $year,
            'version' => $ledger['_version'] ?? 0,
            'rows' => $ledger['rows'] ?? [],
            'cards' => $ledger['cards'] ?? [],
        ];
    }

    public static function save(User $actor, int $year, array $input, bool $selaStore = false): array
    {
        PublishingCalendar::authorize($actor);
        PublishingCalendar::validatePeriod($year, 1);
        $values = Validator::make($input, [
            'version' => ['required', 'integer', 'min:0'],
            'rows' => ['present', 'array', 'list', 'max:10000'],
            'cards' => ['present', 'array', 'list', 'max:12'],
            'requestId' => ['required', 'string'],
        ])->validate();

        // Validate each row directly so a full ledger does not require expanding thousands of wildcard rules.
        $rows = [];
        foreach ($values['rows'] as $index => $row) {
            $rows[] = self::row($row, $year, 'rows.'.$index, $selaStore);
        }
        $cards = [];
        $seen = [];
        foreach ($values['cards'] as $index => $inputCard) {
            $card = self::card($inputCard, 'cards.'.$index, $selaStore);
            if (isset($seen[$card['month']])) self::invalid('cards.'.$index.'.month', 'بطاقة الشهر مكررة.');
            $seen[$card['month']] = true;
            $cards[] = $card;
        }

        $key = self::yearKey($year, $selaStore);
        $resource = $selaStore ? self::SELA_RESOURCE : self::RESOURCE;
        $ledger = ['rows' => $rows, 'cards' => $cards];
        $version = (int) $values['version'];
        R19Store::commit($actor, $resource.':'.$key, $ledger + [
            'version' => $version, 'requestId' => $values['requestId'],
        ], function (string $transaction) use ($actor, $key, $ledger, $version, $resource) {
            PublishingCalendar::authorize($actor);
            $saved = R19Store::put($key, $ledger, $version);
            Audit::record($actor, 'social', $resource, $key, 'save-year', transaction: $transaction);
            return ['version' => $saved['_version']];
        });

        return self::show($actor, $year, $selaStore);
    }

    private static function row(mixed $row, int $year, string $path, bool $selaStore): array
    {
        $row = self::record($row, ['date', ...array_keys(self::ROW_TEXT), 'payment', 'amountCents', 'usdCents'], $path);
        $date = self::date($row['date'] ?? '', $path.'.date', $year);
        $result = ['date' => $date];
        foreach (self::ROW_TEXT as $field => $limit) {
            $result[$field] = self::text($row[$field] ?? '', $limit, $path.'.'.$field);
        }
        if ($selaStore && !in_array($result['nature'], ['', 'Post', 'Reel'], true)) {
            self::invalid($path.'.nature', 'طبيعة العمل يجب أن تكون Post أو Reel.');
        }
        $payment = $row['payment'] ?? '';
        if (!in_array($payment, ['', 'Unpaid', 'Paid'], true)) self::invalid($path.'.payment', 'حالة التحصيل غير صالحة.');
        $amount = self::cents($row['amountCents'] ?? null, $path.'.amountCents');
        $usd = $selaStore ? ($payment === 'Paid' ? ($amount ?? 0) : 0)
            : self::cents($row['usdCents'] ?? null, $path.'.usdCents');
        return $result + [
            'payment' => $payment,
            'amountCents' => $amount,
            'usdCents' => $usd,
        ];
    }

    private static function card(mixed $card, string $path, bool $selaStore): array
    {
        $fields = ['month', 'creditDate', 'balanceCents', 'funding'];
        if ($selaStore) $fields[] = 'creditCents';
        $card = self::record($card, $fields, $path);
        $month = $card['month'] ?? null;
        if (!is_int($month) || $month < 1 || $month > 12) self::invalid($path.'.month', 'اختَر شهراً من 1 إلى 12.');
        $funding = $card['funding'] ?? [];
        if (!is_array($funding) || !array_is_list($funding) || count($funding) > 30) {
            self::invalid($path.'.funding', 'الحد الأقصى 30 دفعة تمويل لكل شهر.');
        }
        $entries = [];
        foreach ($funding as $index => $entry) {
            $entryPath = $path.'.funding.'.$index;
            $entry = self::record($entry, ['label', 'date', 'amountCents', 'note'], $entryPath);
            $entries[] = [
                'label' => self::text($entry['label'] ?? '', 200, $entryPath.'.label'),
                'date' => self::date($entry['date'] ?? '', $entryPath.'.date'),
                'amountCents' => self::cents($entry['amountCents'] ?? null, $entryPath.'.amountCents'),
                'note' => self::text($entry['note'] ?? '', 1000, $entryPath.'.note'),
            ];
        }
        $result = [
            'month' => $month,
            'creditDate' => self::date($card['creditDate'] ?? '', $path.'.creditDate'),
            'balanceCents' => self::cents($card['balanceCents'] ?? null, $path.'.balanceCents'),
            'funding' => $entries,
        ];
        if ($selaStore) $result['creditCents'] = self::cents($card['creditCents'] ?? null, $path.'.creditCents');
        return $result;
    }

    private static function record(mixed $value, array $fields, string $path): array
    {
        if (!is_array($value) || array_diff_key($value, array_flip($fields))) self::invalid($path, 'حقول السجل غير صالحة.');
        return $value;
    }

    private static function text(mixed $value, int $limit, string $path): string
    {
        if (!is_string($value) || mb_strlen($value) > $limit) self::invalid($path, 'النص أطول من المسموح أو غير صالح.');
        return $value;
    }

    private static function cents(mixed $value, string $path): ?int
    {
        if ($value !== null && (!is_int($value) || $value < -self::MAX_CENTS || $value > self::MAX_CENTS)) {
            self::invalid($path, 'أدخل مبلغاً صالحاً ضمن النطاق المسموح.');
        }
        return $value;
    }

    private static function date(mixed $value, string $path, ?int $year = null): string
    {
        if ($value === '' && $year === null) return '';
        if (!is_string($value) || !preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts)
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            || ($year !== null && (int) $parts[1] !== $year)) {
            self::invalid($path, $year === null ? 'التاريخ غير صالح.' : 'أدخل تاريخاً صالحاً ضمن السنة المحددة.');
        }
        return $value;
    }

    private static function invalid(string $path, string $message): never
    {
        throw ValidationException::withMessages([$path => $message]);
    }
}
