<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class PackagePromotionCards
{
    private const PREFIX = '_mosh_private_package_promotion_card_';
    private const RESOURCE = 'package-promotion-card';
    private const MAX_CENTS = 99999999999;
    private const DATE = 'date_format:Y-m-d';
    private const KINDS = ['topup', 'promotion', 'withdrawal'];

    public static function list(User $actor): array
    {
        PublishingCalendar::authorize($actor);

        return ['cards' => array_map(self::view(...), array_reverse(R19Store::prefixed(self::PREFIX)))];
    }

    public static function create(User $actor, array $input): array
    {
        PublishingCalendar::authorize($actor);
        $input['name'] = is_string($input['name'] ?? null) ? trim($input['name']) : ($input['name'] ?? null);
        $values = Validator::make($input, [
            'name' => ['required', 'string', 'max:120'],
            'initialAmountCents' => ['required_with:initialDate', 'nullable', 'integer', 'between:1,'.self::MAX_CENTS],
            'initialDate' => ['required_with:initialAmountCents', 'nullable', self::DATE],
            'requestId' => ['required', 'string'],
        ])->validate();

        $receipt = R19Store::commit($actor, self::RESOURCE.':create', $values,
            function (string $transaction) use ($actor, $values): array {
                PublishingCalendar::authorize($actor);
                $id = (string) Str::ulid();
                $entries = [];
                if (isset($values['initialAmountCents'])) {
                    $entries[] = [
                        'id' => (string) Str::ulid(),
                        'kind' => 'topup',
                        'date' => $values['initialDate'],
                        'amountCents' => (int) $values['initialAmountCents'],
                    ];
                }
                R19Store::put(self::PREFIX.$id, ['id' => $id, 'name' => $values['name'], 'entries' => $entries], 0);
                Audit::record($actor, 'social', self::RESOURCE, $id, 'create', transaction: $transaction);

                return ['id' => $id];
            });

        PublishingCalendar::authorize($actor);
        return self::view(self::card($receipt['id']));
    }

    public static function addEntry(User $actor, string $cardId, array $input): array
    {
        PublishingCalendar::authorize($actor);
        $values = Validator::make($input, [
            'version' => ['required', 'integer', 'min:1'],
            'requestId' => ['required', 'string'],
            'kind' => ['required', Rule::in(self::KINDS)],
            'date' => ['required', self::DATE],
            'amountCents' => ['required', 'integer', 'between:1,'.self::MAX_CENTS],
            'clientId' => ['required_if:kind,promotion', 'prohibited_unless:kind,promotion', 'string', 'regex:/\A[A-Za-z0-9_-]{1,64}\z/'],
            'note' => ['nullable', 'string', 'max:500'],
            'actualAmountCents' => ['required_with:actualDate', 'prohibited_unless:kind,promotion', 'nullable', 'integer', 'between:0,'.self::MAX_CENTS],
            'actualDate' => ['required_with:actualAmountCents', 'prohibited_unless:kind,promotion', 'nullable', self::DATE],
        ])->validate();

        return self::updateCard($actor, $cardId, 'add-entry', $values, function (array &$card) use ($values): string {
            $entry = [
                'id' => (string) Str::ulid(),
                'kind' => $values['kind'],
                'date' => $values['date'],
                'amountCents' => (int) $values['amountCents'],
            ];
            if ($values['kind'] === 'promotion') {
                $client = PublishingCalendar::client($values['clientId']);
                $entry += ['clientId' => $client['id'], 'clientName' => $client['name']];
                if (isset($values['actualAmountCents'])) {
                    $entry += ['actualAmountCents' => (int) $values['actualAmountCents'], 'actualDate' => $values['actualDate']];
                }
            }
            if (isset($values['note']) && $values['note'] !== '') $entry['note'] = $values['note'];
            $card['entries'][] = $entry;
            return $entry['id'];
        });
    }

    public static function settle(User $actor, string $cardId, string $entryId, array $input): array
    {
        PublishingCalendar::authorize($actor);
        $values = Validator::make($input, [
            'version' => ['required', 'integer', 'min:1'],
            'requestId' => ['required', 'string'],
            'actualAmountCents' => ['required', 'integer', 'between:0,'.self::MAX_CENTS],
            'actualDate' => ['required', self::DATE],
        ])->validate();
        $values['entryId'] = $entryId;

        return self::updateCard($actor, $cardId, 'settle-promotion', $values,
            function (array &$card) use ($entryId, $values): string {
                $index = array_search($entryId, array_column($card['entries'], 'id'), true);
                abort_if($index === false || $card['entries'][$index]['kind'] !== 'promotion', 404, 'عملية الترويج غير موجودة في هذه البطاقة.');
                $card['entries'][$index]['actualAmountCents'] = (int) $values['actualAmountCents'];
                $card['entries'][$index]['actualDate'] = $values['actualDate'];
                return $entryId;
            });
    }

    private static function updateCard(User $actor, string $cardId, string $action, array $values, callable $update): array
    {
        R19Store::commit($actor, self::RESOURCE.':'.$action.':'.$cardId, $values,
            function (string $transaction) use ($actor, $cardId, $action, $values, $update): array {
                PublishingCalendar::authorize($actor);
                $card = self::card($cardId);
                $version = (int) $values['version'];
                abort_if((int) $card['_version'] !== $version, 409, 'تغيّرت البطاقة. حدّث بياناتها قبل الحفظ.');
                $entryId = $update($card);
                R19Store::put(self::PREFIX.$cardId, $card, $version);
                Audit::record($actor, 'social', self::RESOURCE, $cardId, $action,
                    after: ['entryId' => $entryId], transaction: $transaction);
                return ['id' => $cardId, 'entryId' => $entryId];
            });

        PublishingCalendar::authorize($actor);
        return self::view(self::card($cardId));
    }

    private static function card(string $id): array
    {
        $card = R19Store::get(self::PREFIX.$id);
        abort_if($card === null, 404, 'بطاقة الترويج غير موجودة.');
        return $card;
    }

    private static function view(array $card): array
    {
        $totals = array_fill_keys(self::KINDS, 0);
        $settled = 0;
        $entries = [];
        foreach ($card['entries'] as $entry) {
            $effective = $entry['kind'] === 'promotion' ? ($entry['actualAmountCents'] ?? $entry['amountCents']) : $entry['amountCents'];
            $totals[$entry['kind']] += $effective;
            if ($entry['kind'] === 'promotion') $settled += $entry['actualAmountCents'] ?? 0;
            $entries[] = $entry + ['effectiveAmountCents' => $effective];
        }

        return [
            'id' => $card['id'],
            'name' => $card['name'],
            'version' => $card['_version'],
            'entries' => $entries,
            'balanceCents' => $totals['topup'] - $totals['promotion'] - $totals['withdrawal'],
            'totalTopupCents' => $totals['topup'],
            'totalPromotionCents' => $totals['promotion'],
            'totalWithdrawalCents' => $totals['withdrawal'],
            'totalActualWithdrawalCents' => $totals['withdrawal'] + $settled,
        ];
    }
}
