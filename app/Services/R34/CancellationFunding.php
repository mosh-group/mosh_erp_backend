<?php

namespace App\Services\R34;

use App\Models\Task;
use App\Support\{PublishingPaymentCards, R19Store};
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Read-only. A corrected or partially refunded debit still counts until its entire chain is reversed. */
final class CancellationFunding
{
    private const ACTIVE = 'يوجد تمويل لم يُعكس بالكامل. راجع حركة التمويل وعمولتها في «بطاقات الدفع» مع المحاسبة ثم حدّث المعاينة.';
    private const UNVERIFIED = 'يوجد صرف لا يطابق الحركات المعكوسة. طابق إيصالات النشر والمبالغ والعملات مع سجل البطاقة أولاً.';

    /** @param Task[] $tasks
     *  @return array{?string, array} Blocking message and proof of fully reversed funding for the confirmation.
     */
    public static function inspect(array $tasks, ?array $package): array
    {
        try {
            [$debits, $reversals] = PublishingPaymentCards::taskEntries(array_map(fn (Task $t) => (string) $t->id, $tasks));
        } catch (HttpExceptionInterface $error) {
            if ($error->getStatusCode() !== 409) throw $error;
            return [self::UNVERIFIED, []];
        }
        $proof = $sources = [];
        $packageCents = 0;
        foreach ($debits as $cardId => $entries) {
            foreach ($entries as $id => $debit) {
                $undo = $reversals[$cardId][$id] ?? null;
                if (!$undo || ($debit['taskId'] ?? null) !== ($undo['taskId'] ?? null)
                    || !is_int($debit['amountCents'] ?? null) || $debit['amountCents'] <= 0
                    || $debit['amountCents'] !== ($undo['amountCents'] ?? null)
                    || !is_int($debit['feeCents'] ?? null) || $debit['feeCents'] !== ($undo['feeCents'] ?? null)
                    || ($debit['allocationDeltaCents'] ?? 0) !== -($undo['allocationDeltaCents'] ?? 0)) {
                    return [self::ACTIVE, []];
                }
                unset($reversals[$cardId][$id]);
                $proof[$id] = R19Store::hash([$cardId, $debit, $undo]);
                // An edit or a transfer creates a replacement, not a second publication receipt.
                if (!empty($debit['replacesId'])) {
                    $original = $entries[$debit['replacesId']] ?? null;
                    if (!$original || $original['taskId'] !== $debit['taskId']) return [self::UNVERIFIED, []];
                    continue;
                }
                $sources[$debit['taskId']][] = $debit;
                if (isset($package['currency']) && ($debit['sourceCurrency'] ?? null) === $package['currency']) {
                    $packageCents += (int) ($debit['sourceCents'] ?? 0);
                }
            }
        }
        if (array_filter($reversals)) return [self::UNVERIFIED, []];
        if ((float) ($package['spentAmount'] ?? 0) > 0
            && (int) bcmul((string) $package['spentAmount'], '100', 0) !== $packageCents) {
            return [self::UNVERIFIED, []];
        }
        foreach ($tasks as $task) {
            if (PublishingPaymentCards::hasRecordedSpend($task->data)
                && !self::receiptsMatched($task->data, $sources[$task->id] ?? [])) return [self::UNVERIFIED, []];
        }
        return [null, $proof];
    }

    /** Receipts are in the original publication currency, before card conversion and fees. */
    private static function receiptsMatched(array $data, array $sources): bool
    {
        $receipts = [$data['socialFlow'] ?? [], $data['followUp'] ?? [], $data['pendingPublication'] ?? []];
        foreach ($data['history'] ?? [] as $event) {
            if (isset($event['previousPublication'])) $receipts[] = $event['previousPublication'];
        }
        while ($receipts) {
            $receipt = array_pop($receipts);
            foreach ($receipt['previousPublications'] ?? [] as $older) $receipts[] = $older;
            $amount = (string) ($receipt['spentAmount'] ?? '0');
            if ((float) $amount <= 0) continue;
            if (!preg_match('/^[0-9]{1,12}(?:\.[0-9]{1,2})?$/D', $amount) || empty($receipt['currency'])) return false;
            $cents = (int) bcmul($amount, '100', 0);
            foreach ($sources as $key => $entry) {
                if (($entry['sourceCurrency'] ?? '') !== $receipt['currency'] || ($entry['sourceCents'] ?? null) !== $cents) continue;
                if (!empty($receipt['publishedBy']) && $receipt['publishedBy'] !== ($entry['actorId'] ?? null)) continue;
                if (!empty($receipt['publishedAt']) && abs(strtotime($receipt['publishedAt']) - strtotime($entry['at'] ?? '')) > 1) continue;
                unset($sources[$key]);
                continue 2;
            }
            return false;
        }
        return true;
    }
}
