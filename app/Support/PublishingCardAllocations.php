<?php

namespace App\Support;

use App\Models\{Customer, User};
use App\Services\R29\CustomerWork;
use Illuminate\Support\Facades\Validator;

/** A customer's remaining entitlement is independent of the cash currently covering it. */
trait PublishingCardAllocations
{
    private static function customerOption(User $actor, ?Customer $customer): ?array
    {
        if (!$customer || !($customer->data['active'] ?? true) || !filled($customer->data['name'] ?? null)
            || !CustomerWork::canReadCustomer($actor, $customer->document())) return null;
        return ['id' => (string) $customer->id, 'name' => $customer->data['name']];
    }

    public static function customers(User $actor): array
    {
        self::authorize($actor);
        $customers = [];
        foreach (Customer::select('id', 'data')->orderBy('data->name')->orderBy('id')->cursor() as $row) {
            if ($option = self::customerOption($actor, $row)) $customers[] = $option;
        }
        return ['customers' => $customers];
    }

    private static function balances(array $card): array
    {
        $reserved = array_sum(array_column($card['allocations'] ?? [], 'amountCents'));
        return ['reservedCents' => $reserved, 'availableCents' => isset($card['balanceCents'])
            ? $card['balanceCents'] - $reserved : null];
    }

    public static function addEntry(User $actor, string $id, array $input): array
    {
        self::authorize($actor);
        $values = Validator::make($input, self::COMMAND + [
            'kind' => 'required|in:deposit,expense,funding',
            'amountCents' => 'required|integer:strict|between:1,'.self::MAX_CENTS,
            'note' => ['required_if:kind,expense,funding', 'nullable', 'string', 'max:500', 'regex:/[^\s\p{C}]/u'],
            'customerId' => 'required_if:kind,funding|prohibited_if:kind,expense|nullable|string|max:190',
            'allocationCents' => 'prohibited_unless:kind,deposit|integer:strict|between:0,'.self::MAX_CENTS,
            'sourceCurrency' => 'prohibited_unless:kind,funding,expense|in:USD,JOD',
            'usdRateMicros' => self::SOURCE_RATE,
            'confirmReserved' => 'boolean:strict',
        ])->validate();
        return self::edit($actor, $id, 'entry', $values, function (array $card, string $tx) use ($actor, $values) {
            $entry = self::manualMovement($actor, $card, $values);
            self::post($actor, $card, $tx, [$entry], $values['confirmReserved'] ?? false);
        });
    }

    private static function manualMovement(User $actor, array $card, array $values, ?array $original = null): array
    {
        $kind = $original['kind'] ?? $values['kind'];
        $customerId = $values['customerId'] ?? '';
        $amount = $values['amountCents'];
        $note = trim($values['note'] ?? '');
        $source = ['note' => $note];
        if ($kind === 'deposit') {
            $allocation = $values['allocationCents'] ?? null;
            abort_if(($customerId !== '' && $allocation === null) || ($customerId === '' && $allocation > 0)
                || $allocation > $amount, 422, 'حدّد العميل والمبلغ المخصّص له ضمن قيمة الإيداع.');
            $source['allocationDeltaCents'] = $allocation ?? 0;
        } else {
            abort_if(isset($values['allocationCents']) || $note === '', 422, 'حدد بيان الدفعة دون تخصيص جديد.');
            abort_unless(($kind === 'funding') === ($customerId !== ''), 422, 'يُحدّد العميل للتمويل فقط.');
        }
        if ($customerId !== '') {
            $customer = self::customerOption($actor, Customer::find($customerId));
            abort_unless($customer && $customer['id'] === $customerId, 422, 'حدّد عميلاً موجوداً ونشطاً.');
            $source += ['customerId' => $customerId, 'customer' => $customer['name']];
        }
        // Native JOD is already in fils. Only a foreign amount needs conversion.
        // Older edit requests omit the selector and keep the original input unit.
        $snapshot = ($original ?? []) + $card;
        $currency = $values['sourceCurrency'] ?? $original['sourceCurrency'] ?? null;
        if (isset($values['sourceCurrency'])) {
            abort_unless($card['currency'] === 'JOD' && ($kind === 'expense' || ($kind === 'funding' && $currency === 'USD')),
                422, 'عملة الشراء متاحة لمصاريف البطاقة بالدينار الأردني.');
            if ($currency === 'USD') {
                abort_unless($values['usdRateMicros'] === ($snapshot['usdRateMicros'] ?? null), 409,
                    'تغيّر سعر الصرف. حدّث بيانات البطاقة وراجع الخصم.');
            }
        }
        if ($currency && !($kind === 'expense' && $currency === 'JOD')) {
            $source += self::convert($snapshot, $amount, $currency);
            $amount = $source['amountCents'];
        }
        return self::movement($card, $kind, $amount, $source, $original);
    }

    private static function movement(array $card, string $kind, int $amount, array $source = [], ?array $original = null): array
    {
        $rate = in_array($kind, ['expense', 'funding'], true) ? ($original['feeBps'] ?? $card['feeBps']) : 0;
        $source += ['customerId' => '', 'customer' => '', 'allocationDeltaCents' => 0, 'note' => ''];
        if ($kind === 'funding' && $source['customerId'] !== '') {
            $current = 0;
            foreach ($card['allocations'] ?? [] as $row) {
                if ($row['customerId'] === $source['customerId']) {
                    $current = $row['amountCents'];
                    if ($source['customer'] === '') $source['customer'] = $row['customer'];
                    break;
                }
            }
            // An edit restores the old share before spending the new one. A note-only
            // correction must never draw on deposits made after the original funding.
            $same = $source['customerId'] === ($original['customerId'] ?? null);
            $prior = $same ? -($original['allocationDeltaCents'] ?? 0) : 0;
            $extra = $same ? max(0, $amount - $original['amountCents']) : $amount;
            $source['allocationDeltaCents'] = -(min($amount, $prior) + min($current, $extra));
        }
        return [
            'kind' => $kind, 'amountCents' => $amount, 'feeBps' => $rate, 'feeCents' => self::fee($amount, $rate),
        ] + $source + array_intersect_key(($original ?? []) + $card, ['usdRateMicros' => true]);
    }

    private static function applyMovement(array &$card, array $entry): array
    {
        $debit = in_array($entry['kind'], ['expense', 'funding'], true)
            || ($entry['kind'] === 'reversal' && $entry['originalKind'] === 'deposit');
        $card['balanceCents'] += ($debit ? -1 : 1) * ($entry['amountCents'] + $entry['feeCents']);
        abort_if($card['balanceCents'] < 0, 409, 'رصيد البطاقة لا يكفي لتغطية المبلغ والعمولة. أودع مبلغاً أو اختر بطاقة أخرى.');
        if ($delta = $entry['allocationDeltaCents']) {
            $rows = $card['allocations'] ?? [];
            $i = array_search($entry['customerId'], array_column($rows, 'customerId'), true);
            if ($i === false) {
                $i = count($rows);
                $rows[] = ['customerId' => $entry['customerId'], 'customer' => $entry['customer'], 'amountCents' => 0];
            }
            $rows[$i]['amountCents'] += $delta;
            abort_if($rows[$i]['amountCents'] < 0, 409, 'استُخدم جزء من مخصّص العميل. راجع التمويلات المرتبطة قبل تخفيض الإيداع.');
            if ($rows[$i]['amountCents'] === 0) unset($rows[$i]);
            $card['allocations'] = array_values($rows);
        }
        return ['balanceCents' => $card['balanceCents']] + self::balances($card);
    }

    private static function checkCoverage(array $card, int $before, array $entry, bool $confirmed): array
    {
        abort_if(max($entry['balanceCents'], $entry['reservedCents']) > self::MAX_CENTS, 422,
            'يتجاوز الرصيد أو المخصّصات الحد المتاح للبطاقة.');
        $skip = max(0, -$before);
        $shortfall = max(0, -$entry['availableCents']) - $skip;
        if ($shortfall <= 0) return [];
        abort_unless($confirmed, 409, 'ستستخدم الدفعة جزءاً من مخصّصات العملاء. راجع الأسماء والمبالغ وأكّد المتابعة.');
        // Cash covers reservations in their insertion order. Identify only the
        // additional exposure, without reducing any customer's entitlement.
        $new = $shortfall;
        $affected = [];
        foreach (array_reverse($card['allocations']) as $row) {
            $covered = max(0, $row['amountCents'] - $skip);
            $skip = max(0, $skip - $row['amountCents']);
            if (!$covered) continue;
            $row['amountCents'] = min($new, $covered);
            $affected[] = $row;
            $new -= $row['amountCents'];
            if (!$new) break;
        }
        return ['shortfallCents' => $shortfall, 'affectedCustomers' => $affected];
    }
}
