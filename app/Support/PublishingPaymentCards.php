<?php

namespace App\Support;

use App\Models\{Setting, User};
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Private publishing ledger. It stores only the bank and four display digits. */
final class PublishingPaymentCards
{
    use PublishingCardImport;

    private const CARDS = '_mosh_private_publishing_payment_card_';
    private const ENTRIES = '_mosh_private_publishing_payment_entry_';
    private const RESOURCE = 'publishing-payment-card';
    // Monetary *Cents fields are integer card minor units, i.e. fils for JOD.
    // A source amount from a publishing form always has at most two decimal places.
    private const MAX_CENTS = 99_999_999_999_999;
    private const FX = 'integer:strict|between:1,9999999';
    private const RATE = 'integer:strict|between:0,10000';
    private const COMMAND = ['requestId' => 'required|string', 'version' => 'required|integer:strict|min:1'];

    public static function permissions(User $actor): array
    {
        $active = $actor->active && !$actor->must_change;
        $employee = $actor->employee;
        $eligible = $active && $employee && DepartmentManagers::eligibleEmployee($employee) && empty($employee->data['deletedAt']);
        $department = $eligible ? ($employee->data['department'] ?? $employee->department) : '';
        // An assignment-only delegation does not grant access to the financial ledger.
        $manage = ($active && ($actor->root() || $actor->role_id === 'role_admin'))
            || ($eligible && ($department === SocialSubtaskFlow::PUBLISHING || $actor->manages(SocialSubtaskFlow::PUBLISHING))
                && $actor->allows('social', 'view'));
        $report = $department === 'المحاسبة' && $actor->allows('accounting', 'view') && $actor->allows('accounting', 'list');
        return [
            'canManagePublishingCards' => $manage,
            'canUsePublishingCards' => $manage,
            'canViewPublishingCards' => $manage || $report,
        ];
    }

    private static function authorize(User $actor, bool $readOnly = false): array
    {
        $permissions = self::permissions($actor);
        abort_unless($permissions[$readOnly ? 'canViewPublishingCards' : 'canManagePublishingCards'], 403,
            'لا تملك صلاحية هذا الإجراء على بطاقات الدفع.');
        return $permissions;
    }

    private static function summary(array $card): array
    {
        return array_intersect_key($card, array_flip(['id','bank','last4','currency','feeBps','balanceCents',
                'openingPending','usdRateMicros','history']))
            + ['version' => $card['_version']];
    }

    private static function card(string $id): array
    {
        $card = R19Store::get(self::CARDS.$id);
        abort_unless($card && $card['id'] === $id, 404, 'بطاقة الدفع غير موجودة.');
        return $card;
    }

    public static function list(User $actor): array
    {
        $permissions = self::authorize($actor, true);
        return [
            'canManage' => $permissions['canManagePublishingCards'],
            'cards' => array_map(self::summary(...), array_reverse(R19Store::prefixed(self::CARDS))),
        ];
    }

    public static function options(User $actor): array
    {
        self::authorize($actor);
        return ['cards' => array_map(self::summary(...), array_reverse(R19Store::prefixed(self::CARDS)))];
    }

    private static function entryKey(string $id, int $version): string
    {
        return self::ENTRIES.$id.'_'.sprintf('%010d', $version);
    }

    public static function show(User $actor, string $id): array
    {
        self::authorize($actor, true);
        $card = self::card($id);
        // Only include entries through the observed balance version, even across concurrent payments.
        $last = ($card['history']['count'] ?? 0) + $card['_version'];
        $entries = Setting::whereBetween('id', [self::entryKey($id, 1), self::entryKey($id, $last)])
            ->orderByDesc('id')->get(['value'])->map(fn (Setting $row) => $row->value)->all();
        if (isset($card['history'])) {
            // Slot 1 is reserved for the deferred opening. Do not show an opening
            // committed after this read or rewrite the historical debit records.
            if ($card['openingPending']) {
                if (($entries[array_key_last($entries)]['kind'] ?? '') === 'opening') array_pop($entries);
            } else {
                $balance = $card['history']['openingCents'];
                for ($i = count($entries) - 2; $i >= 0 && !empty($entries[$i]['imported']); --$i) {
                    $balance -= $entries[$i]['amountCents'] + $entries[$i]['feeCents'];
                    $entries[$i]['balanceCents'] = $balance;
                }
            }
        }
        return self::summary($card) + ['entries' => $entries];
    }

    public static function create(User $actor, array $input): array
    {
        self::authorize($actor);
        $values = Validator::make($input, [
            'requestId' => 'required|string',
            'bank' => ['required','string','max:100','regex:/\p{L}/u','not_regex:/(?:\p{Nd}[\s-]*){12}/u'],
            'last4' => ['required','string','regex:/^[0-9]{4}$/D'],
            'currency' => 'required|string|in:'.CustomerPackages::CURRENCIES,
            'openingCents' => 'required_without:historyToken|prohibits:historyToken|integer:strict|between:0,'.self::MAX_CENTS,
            'historyToken' => 'required_without:openingCents|string|size:64',
            'usdRateMicros' => 'required_if:currency,JOD|prohibited_unless:currency,JOD|'.self::FX,
            'feeBps' => 'sometimes|'.self::RATE,
        ])->validate();
        $receipt = R19Store::commit($actor, self::RESOURCE.':create', $values, function (string $tx) use ($actor, $values) {
            self::authorize($actor);
            $id = (string) Str::ulid();
            $card = [
                'id' => $id, 'bank' => trim($values['bank']), 'last4' => $values['last4'],
                'currency' => $values['currency'], 'feeBps' => $values['feeBps'] ?? 520,
                'balanceCents' => 0, '_version' => 0,
            ];
            if ($values['currency'] === 'JOD') $card['usdRateMicros'] = $values['usdRateMicros'];
            if (isset($values['historyToken'])) {
                self::importHistory($actor, $card, $values['historyToken'], $tx);
            } else {
                self::post($actor, $card, 'opening', $values['openingCents'], $tx);
            }
            return ['id' => $id];
        });
        return self::show($actor, $receipt['id']);
    }

    private static function edit(User $actor, string $id, string $action, array $values, callable $apply): array
    {
        R19Store::commit($actor, self::RESOURCE.':'.$action.':'.$id, $values,
            function (string $tx) use ($actor, $id, $values, $apply, $action) {
                self::authorize($actor);
                $card = self::card($id);
                abort_unless($card['_version'] === $values['version'], 409, 'تغيّرت بيانات البطاقة. حدّثها قبل الحفظ.');
                if ($action !== 'opening') self::requireOpening($card);
                $apply($card, $tx);
                return ['id' => $id];
            });
        return self::show($actor, $id);
    }

    public static function changeFee(User $actor, string $id, array $input): array
    {
        self::authorize($actor);
        $values = Validator::make($input, self::COMMAND + ['feeBps' => 'required|'.self::RATE])->validate();
        return self::edit($actor, $id, 'fee', $values, function (array $card, string $tx) use ($actor, $id, $values) {
            $previous = $card['feeBps'];
            $card['feeBps'] = $values['feeBps'];
            R19Store::put(self::CARDS.$id, $card, $card['_version']);
            Audit::record($actor, 'social', self::RESOURCE, $id, 'fee', ['feeBps' => $previous], ['feeBps' => $card['feeBps']], $tx);
        });
    }

    public static function changeExchange(User $actor, string $id, array $input): array
    {
        self::authorize($actor);
        $values = Validator::make($input, self::COMMAND + ['usdRateMicros' => 'required|'.self::FX])->validate();
        return self::edit($actor, $id, 'exchange', $values, function (array $card, string $tx) use ($actor, $id, $values) {
            abort_unless($card['currency'] === 'JOD', 422, 'سعر الصرف متاح للبطاقات بالدينار الأردني.');
            $previous = $card['usdRateMicros'];
            $card['usdRateMicros'] = $values['usdRateMicros'];
            R19Store::put(self::CARDS.$id, $card, $card['_version']);
            Audit::record($actor, 'social', self::RESOURCE, $id, 'exchange',
                ['usdRateMicros' => $previous], ['usdRateMicros' => $card['usdRateMicros']], $tx);
        });
    }

    private static function requireOpening(array $card): void
    {
        abort_if($card['openingPending'] ?? false, 409, 'أدخل الرصيد الافتتاحي أولاً أو اختر بطاقة أخرى.');
    }

    private static function fee(int $minor, int $bps): int
    {
        return intdiv($minor * $bps + 5000, 10000);
    }

    /** Round the net debit to card minor units first, then calculate the fee on that debit. */
    private static function convert(array $card, int $cents, string $currency): array
    {
        $amount = $cents;
        if ($card['currency'] === 'JOD' && $currency === 'USD') {
            // Split the multiplication so even the maximum spend at the highest rate fits in int64.
            $rate = $card['usdRateMicros'];
            $amount = intdiv($cents, 100000) * $rate + intdiv(($cents % 100000) * $rate + 50000, 100000);
        } else {
            abort_unless($card['currency'] === $currency, 422, 'اختر بطاقة متوافقة مع عملة التمويل.');
            if ($currency === 'JOD') $amount *= 10;
        }
        abort_if($amount < 1 || $amount > self::MAX_CENTS, 422, 'قيمة التمويل خارج حدود البطاقة بعد التحويل.');
        return ['amountCents' => $amount, 'sourceCurrency' => $currency, 'sourceCents' => $cents]
            + array_intersect_key($card, ['usdRateMicros' => true]);
    }

    public static function addEntry(User $actor, string $id, array $input): array
    {
        self::authorize($actor);
        $values = Validator::make($input, self::COMMAND + [
            'kind' => 'required|in:deposit,expense',
            'note' => ['required_if:kind,expense', 'nullable', 'string', 'max:500', 'regex:/[^\s\p{C}]/u'],
            'amountCents' => 'required|integer:strict|between:1,'.self::MAX_CENTS,
        ])->validate();
        return self::edit($actor, $id, 'entry', $values, function (array $card, string $tx) use ($actor, $values) {
            self::post($actor, $card, $values['kind'], $values['amountCents'], $tx, trim($values['note'] ?? ''));
        });
    }

    /** Called from the same transaction as publication, after checking task ownership and version. */
    public static function recordFunding(User $actor, array $task, array $input, string $tx): void
    {
        $amount = (int) bcmul($input['spentAmount'], '100', 0);
        if (!$amount) return;
        $id = $input['paymentCardId'] ?? '';
        // Sites without any configured payment cards keep the existing reporting flow.
        if (!$id && !R19Store::prefixed(self::CARDS)) return;
        self::authorize($actor);
        abort_unless($id && isset($input['paymentFeeBps']), 422, 'اختر بطاقة الدفع لتسجيل التمويل.');
        $card = self::card($id);
        self::requireOpening($card);
        $source = self::convert($card, $amount, $input['currency']);
        if ($input['currency'] !== $card['currency']) {
            abort_unless(($input['paymentUsdRateMicros'] ?? null) === $card['usdRateMicros'], 409,
                'تغيّر سعر الصرف. حدّث قائمة البطاقات وراجع الخصم.');
        }
        abort_unless($card['feeBps'] === $input['paymentFeeBps'], 409, 'تغيّرت عمولة البطاقة. راجع مبلغ الخصم قبل النشر.');
        self::post($actor, $card, 'funding', $source['amountCents'], $tx, '', $source + [
            'taskId' => (string) $task['id'],
            'taskNo' => (string) (($task['taskNo'] ?? '') ?: ($task['number'] ?? $task['id'])),
            'title' => $task['title'] ?? '', 'customer' => $task['customer'] ?? '',
        ]);
    }

    private static function post(User $actor, array $card, string $kind, int $amount, string $tx, string $note = '', array $source = []): void
    {
        $debit = in_array($kind, ['expense', 'funding'], true);
        $rate = $debit ? $card['feeBps'] : 0;
        // Round once, half up, in cents. Both values fit signed 64-bit arithmetic.
        $fee = self::fee($amount, $rate);
        $balance = $card['balanceCents'] + ($debit ? -$amount - $fee : $amount);
        abort_if($balance < 0, 409, 'رصيد البطاقة لا يكفي لتغطية المبلغ والعمولة. أودع مبلغاً أو اختر بطاقة أخرى.');
        abort_if($balance > self::MAX_CENTS, 422, 'يتجاوز الرصيد الحد المتاح للبطاقة.');
        $card['balanceCents'] = $balance;
        $id = $card['id'];
        $entry = [
            'id' => (string) Str::ulid(), 'kind' => $kind, 'amountCents' => $amount, 'feeBps' => $rate,
            'feeCents' => $fee, 'balanceCents' => $balance, 'note' => $note, 'at' => now()->toIso8601String(),
            'by' => $actor->name, 'actorId' => (string) $actor->id,
        ] + $source + array_intersect_key($card, ['usdRateMicros' => true]);
        $updated = R19Store::put(self::CARDS.$id, $card, $card['_version']);
        R19Store::put(self::entryKey($id, $updated['_version'] + ($card['history']['count'] ?? 0)), $entry, 0);
        Audit::record($actor, 'social', self::RESOURCE, $id, $kind, after: ['entryId' => $entry['id']], transaction: $tx);
    }
}
