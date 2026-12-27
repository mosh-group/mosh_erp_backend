<?php

namespace App\Support;

use App\Models\{Setting, User};
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** One-time import per source currency. Existing task and package data stays untouched. */
trait PublishingCardImport
{
    public static function preview(User $actor, array $query): array
    {
        self::authorize($actor);
        $values = Validator::make($query, [
            'currency' => 'required|string|in:'.CustomerPackages::CURRENCIES,
            'feeBps' => 'required|integer|between:0,10000',
            'usdRateMicros' => 'required_if:currency,JOD|prohibited_unless:currency,JOD|integer|between:1,9999999',
        ])->validate();
        return self::plan($values)[0];
    }

    private static function plan(array $values): array
    {
        $currency = $values['currency'];
        $card = ['currency' => $currency, 'feeBps' => (int) $values['feeBps']];
        if ($currency === 'JOD') $card['usdRateMicros'] = (int) $values['usdRateMicros'];
        $available = $currency === 'JOD' ? ['JOD', 'USD'] : [$currency];
        foreach (R19Store::prefixed(self::CARDS) as $other) {
            $available = array_diff($available, $other['history']['currencies'] ?? []);
        }
        $entries = $sources = [];
        $amount = $fees = 0;
        foreach ($available as $code) {
            foreach (PublishingFundingHistory::unlinked($code) as $receipt) {
                $source = self::convert($card, $receipt['amountCents'], $code);
                $fee = self::fee($source['amountCents'], $card['feeBps']);
                $fees += $fee;
                $amount += $source['amountCents'];
                abort_if($amount + $fees > self::MAX_CENTS, 422, 'مجموع التمويلات يتجاوز الحد المتاح للبطاقة.');
                $sources[$code] = ($sources[$code] ?? 0) + $receipt['amountCents'];
                $entries[] = $source + $receipt + ['feeBps' => $card['feeBps'], 'feeCents' => $fee];
            }
        }
        usort($entries, static fn ($a, $b) => strtotime($a['at']) <=> strtotime($b['at'])
            ?: strcmp($a['sourceId'], $b['sourceId']));
        $summary = ['count' => count($entries), 'amountCents' => $amount, 'feeCents' => $fees,
            'totalCents' => $amount + $fees, 'currencies' => array_keys($sources), 'sources' => $sources,
            'firstAt' => $entries[0]['at'] ?? null, 'lastAt' => $entries[array_key_last($entries)]['at'] ?? null,
            'token' => R19Store::hash([$card, $entries])];
        return [$summary, $entries];
    }

    /** Called under the same business lock used by both publish commands. */
    private static function importHistory(User $actor, array $card, string $token, string $tx): void
    {
        [$summary, $entries] = self::plan($card);
        abort_unless($entries && hash_equals($summary['token'], $token), 409,
            'تغيّرت التمويلات السابقة أو رُبطت ببطاقة أخرى. راجع المعاينة مجدداً.');
        unset($summary['token']);
        $id = $card['id'];
        $card['history'] = $summary;
        $card['balanceCents'] = null;
        $card['openingPending'] = true;
        R19Store::put(self::CARDS.$id, $card, 0);
        $batch = [];
        $now = now();
        foreach ($entries as $i => $entry) {
            $row = $entry + ['id' => (string) Str::ulid(), 'kind' => 'funding', 'imported' => true,
                'note' => '', 'balanceCents' => null];
            $batch[] = ['id' => self::entryKey($id, $i + 2), 'version' => 1,
                'value' => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'created_at' => $now, 'updated_at' => $now];
            if (count($batch) === 100) {
                Setting::insert($batch);
                $batch = [];
            }
        }
        if ($batch) Setting::insert($batch);
        Audit::record($actor, 'social', self::RESOURCE, $id, 'import', after: [
            'count' => $summary['count'], 'totalCents' => $summary['totalCents'], 'currency' => $card['currency'],
        ], transaction: $tx);
    }

    public static function setOpening(User $actor, string $id, array $input): array
    {
        self::authorize($actor);
        $values = Validator::make($input, self::COMMAND + [
            'openingCents' => 'required|integer:strict|between:0,'.self::MAX_CENTS,
        ])->validate();
        return self::edit($actor, $id, 'opening', $values, function (array $card, string $tx) use ($actor, $id, $values) {
            abort_unless($card['openingPending'] ?? false, 409, 'تم تسجيل الرصيد الافتتاحي مسبقاً.');
            $amount = $values['openingCents'];
            $card['balanceCents'] = $amount - $card['history']['totalCents'];
            abort_if($card['balanceCents'] < 0, 409, 'الرصيد الافتتاحي لا يغطي التمويلات السابقة وعمولاتها.');
            $card['history']['openingCents'] = $amount;
            $card['openingPending'] = false;
            $entry = ['id' => (string) Str::ulid(), 'kind' => 'opening', 'amountCents' => $amount,
                'feeBps' => 0, 'feeCents' => 0, 'balanceCents' => $amount, 'note' => '',
                'at' => $card['history']['firstAt'], 'by' => $actor->name, 'actorId' => (string) $actor->id]
                + array_intersect_key($card, ['usdRateMicros' => true]);
            R19Store::put(self::entryKey($id, 1), $entry, 0);
            R19Store::put(self::CARDS.$id, $card, $card['_version']);
            Audit::record($actor, 'social', self::RESOURCE, $id, 'opening', after: ['entryId' => $entry['id']], transaction: $tx);
        });
    }
}
