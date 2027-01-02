<?php

namespace App\Support;

use App\Models\{Setting, User};
use Illuminate\Support\Facades\Validator;

/** Corrections are new ledger entries. They never edit publication receipts or trigger another publication. */
trait PublishingCardCorrections
{
    public static function correct(User $actor, string $id, array $input): array
    {
        self::authorize($actor);
        $values = Validator::make($input, self::COMMAND + [
            'entryId' => 'required|string|ulid',
            'action' => 'required|in:void,refund,edit',
            'reason' => ['required', 'string', 'max:500', 'regex:/[^\s\p{C}]/u'],
            'amountCents' => 'required_if:action,edit|prohibited_unless:action,edit|integer:strict|between:1,'.self::MAX_CENTS,
            'note' => ['prohibited_unless:action,edit', 'nullable', 'string', 'max:500', 'regex:/[^\s\p{C}]/u'],
            'customerId' => 'prohibited_unless:action,edit|nullable|string|max:190',
            'allocationCents' => 'prohibited_unless:action,edit|integer:strict|between:0,'.self::MAX_CENTS,
            'sourceCurrency' => 'prohibited_unless:action,edit|in:USD,JOD',
            'usdRateMicros' => self::SOURCE_RATE,
            'keepFee' => 'prohibited_unless:action,refund|boolean:strict',
            'confirmReserved' => 'boolean:strict',
        ])->validate();
        return self::edit($actor, $id, 'correction', $values, function (array $card, string $tx) use ($actor, $values) {
            $original = self::correctableEntry($card, $values['entryId']);
            $kind = $original['kind'];
            $action = $values['action'];
            abort_if(isset($values['sourceCurrency']) && $kind !== 'expense', 422,
                'يمكن تغيير عملة الشراء عند تعديل مصروف فقط.');
            $keepFee = $values['keepFee'] ?? false;
            abort_if($kind === 'deposit' && $action === 'refund', 422, 'اختر إلغاء الإيداع أو تعديله.');
            $details = array_intersect_key($original, array_flip(['taskId', 'taskNo', 'title', 'customer', 'customerId',
                'sourceCurrency', 'sourceCents', 'usdRateMicros']));
            $entries = [[
                'kind' => 'reversal', 'originalKind' => $kind, 'reversesId' => $original['id'],
                'action' => $action, 'reason' => trim($values['reason']), 'note' => $original['note'] ?? '',
                'amountCents' => $original['amountCents'], 'feeBps' => $original['feeBps'],
                'keepFee' => $keepFee, 'feeCents' => $keepFee ? 0 : $original['feeCents'],
                'allocationDeltaCents' => -($original['allocationDeltaCents'] ?? 0),
            ] + $details + ['customerId' => '', 'customer' => '']];
            if ($action === 'edit') {
                if (isset($original['taskId'])) {
                    // The task and its customer remain the original snapshot even if
                    // the live task changed, closed or was imported with no customer ID.
                    abort_if(isset($values['allocationCents']) || (isset($values['customerId'])
                        && $values['customerId'] !== ($original['customerId'] ?? '')), 422, 'لا يمكن تغيير عميل تمويل المهمة.');
                    $source = self::convert($original + $card, $values['amountCents'], $original['sourceCurrency']);
                    $replacement = self::movement($card, 'funding', $source['amountCents'],
                        $source + $details + ['note' => trim($values['note'] ?? '')], $original);
                } else {
                    $replacement = self::manualMovement($actor, $card, $values, $original);
                }
                $replacement['replacesId'] = $original['id'];
                // Credit the replacement deposit before removing the original so a
                // partially spent deposit can be corrected without a negative interim balance.
                if ($kind === 'deposit') array_unshift($entries, $replacement);
                else $entries[] = $replacement;
            }
            self::post($actor, $card, $tx, $entries, $values['confirmReserved'] ?? false);
        });
    }

    private static function correctableEntry(array $card, string $entryId): array
    {
        $last = $card['_version'] + ($card['history']['count'] ?? 0);
        $entries = Setting::whereBetween('id', [self::entryKey($card['id'], 1), self::entryKey($card['id'], $last)])
            ->where(fn ($q) => $q->where('value->id', $entryId)->orWhere('value->reversesId', $entryId))
            ->get(['value']);
        $original = null;
        foreach ($entries as $row) {
            abort_if(($row->value['reversesId'] ?? '') === $entryId, 409, 'سبق تصحيح هذه الحركة. حدّث سجل البطاقة.');
            if ($row->value['id'] === $entryId) $original = $row->value;
        }
        abort_unless($original, 404, 'الحركة غير موجودة على هذه البطاقة.');
        abort_unless(in_array($original['kind'], ['expense', 'funding', 'deposit'], true), 422, 'لا يمكن تصحيح هذه الحركة.');
        return $original;
    }
}
