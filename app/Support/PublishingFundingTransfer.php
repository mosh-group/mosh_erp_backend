<?php

namespace App\Support;

use App\Models\{Setting, User};

/** Reassign a task's funding without rewriting the original statement or ever charging a card twice. */
trait PublishingFundingTransfer
{
    private const INVALID_FUNDING = 'توجد حركة تمويل غير متطابقة. راجع سجل البطاقة قبل تغيير العميل.';

    /** Internal review only. Return the original entries and their reversals keyed by card and debit ID. */
    public static function taskEntries(array $ids): array
    {
        $groups = $reversed = $seen = [];
        foreach (array_chunk($ids, 400) as $chunk) {
            $rows = Setting::whereRaw('substr(id, 1, ?) = ?', [strlen(self::ENTRIES), self::ENTRIES])
                ->whereIn('value->taskId', array_map('strval', $chunk))->orderBy('id')->get();
            foreach ($rows as $row) {
                $entry = $row->value;
                $suffix = substr($row->id, strlen(self::ENTRIES));
                abort_unless(preg_match('/^([A-Z0-9]{26})_([0-9]{10})$/D', $suffix, $parts)
                    && filled($entry['id'] ?? null) && !isset($seen[$entry['id']]), 409, self::INVALID_FUNDING);
                $seen[$entry['id']] = true;
                $cardId = $parts[1];
                if (($entry['kind'] ?? '') === 'reversal') {
                    abort_unless(($entry['originalKind'] ?? '') === 'funding' && !empty($entry['reversesId'])
                        && !isset($reversed[$cardId][$entry['reversesId']]), 409, self::INVALID_FUNDING);
                    $reversed[$cardId][$entry['reversesId']] = $entry;
                } else {
                    abort_unless(($entry['kind'] ?? '') === 'funding', 409, self::INVALID_FUNDING);
                    $groups[$cardId][$entry['id']] = $entry;
                }
            }
        }
        return [$groups, $reversed];
    }

    /** Only task-linked entries are in scope. Deposits and unrelated customer funding stay put. */
    public static function fundingForCorrection(array $ids, array $before): array
    {
        [$groups, $reversed] = self::taskEntries($ids);
        foreach ($reversed as $cardId => $entries) {
            foreach ($entries as $id => $undo) {
                $original = $groups[$cardId][$id] ?? null;
                abort_unless($original && $original['taskId'] === $undo['taskId']
                    && $original['amountCents'] === $undo['amountCents'], 409, self::INVALID_FUNDING);
                unset($groups[$cardId][$id]);
            }
        }
        $plan = [];
        foreach (array_filter($groups) as $cardId => $entries) {
            $card = self::card($cardId);
            self::requireOpening($card);
            foreach ($entries as $entry) {
                $matches = filled($entry['customerId'] ?? '')
                    ? (string) $entry['customerId'] === $before['customerId']
                    : empty($entry['customer']) || $entry['customer'] === $before['customer'];
                abort_unless($matches && is_int($entry['amountCents'] ?? null) && $entry['amountCents'] > 0
                    && is_int($entry['feeCents'] ?? null) && is_int($entry['feeBps'] ?? null)
                    && ($entry['allocationDeltaCents'] ?? 0) <= 0, 409, self::INVALID_FUNDING);
            }
            ksort($entries);
            $plan[$cardId] = ['version' => $card['_version'], 'entries' => $entries];
        }
        return $plan;
    }

    /** Principal only, in the publication currency. Card fees never belong to the customer. */
    public static function transferFundingAmounts(array $plan, array $tasks, ?array $package): array
    {
        $totals = [];
        $add = static function (string $currency, string $amount) use (&$totals): void {
            $totals[$currency] = bcadd($totals[$currency] ?? '0', $amount, $currency === 'JOD' ? 3 : 2);
        };
        foreach ($plan as $cardId => $group) {
            foreach ($group['entries'] as $debit) {
                $add(...self::transferPrincipal($cardId, $debit));
            }
        }

        // A card edit, refund or customer change leaves the published amount untouched.
        // Reconcile against the first debit, including reversed ones, never the latest replacement.
        $packaged = (float) ($package['spentAmount'] ?? 0) > 0;
        $scope = $packaged ? $tasks : array_filter($tasks, self::hasRecordedSpend(...));
        $originals = [];
        [$groups] = self::taskEntries(array_keys($scope));
        foreach ($groups as $cardId => $entries) {
            foreach ($entries as $debit) {
                if (!empty($debit['replacesId'])) continue;
                [$currency, $amount] = self::transferPrincipal($cardId, $debit);
                $originals[$debit['taskId']][] = [$currency, $amount, $debit['actorId'] ?? '', strtotime($debit['at'] ?? '')];
            }
        }
        if ($packaged) {
            // The package already aggregates its receipts. Only the pre-card remainder
            // is additional spend. Do not estimate a remainder across mismatched currencies.
            $currency = $package['currency'] ?? '';
            $remaining = (string) $package['spentAmount'];
            if (!self::validTransferAmount($currency, $remaining)) return [];
            foreach ($originals as $entries) {
                foreach ($entries as [$code, $amount]) {
                    if ($code !== $currency) return [];
                    $remaining = bcsub($remaining, $amount, 3);
                }
            }
            if (bccomp($remaining, '0', 3) < 0) return [];
            if (bccomp($remaining, '0', 3) > 0) $add($currency, $remaining);
        } else {
            foreach ($scope as $id => $task) {
                $entries = $originals[$id] ?? [];
                $receipts = [$task['socialFlow'] ?? [], $task['followUp'] ?? [], $task['pendingPublication'] ?? []];
                foreach ($task['history'] ?? [] as $event) {
                    if (isset($event['previousPublication'])) $receipts[] = $event['previousPublication'];
                }
                $seen = [];
                while ($receipts) {
                    $receipt = array_pop($receipts);
                    foreach ($receipt['previousPublications'] ?? [] as $older) $receipts[] = $older;
                    $amount = (string) ($receipt['spentAmount'] ?? '0');
                    if ((float) $amount <= 0) continue;
                    $currency = $receipt['currency'] ?? '';
                    if (!self::validTransferAmount($currency, $amount)) return [];
                    $actor = $receipt['publishedBy'] ?? '';
                    $at = strtotime($receipt['publishedAt'] ?? '');
                    $key = R19Store::hash([$currency, bcadd($amount, '0', 3), $actor, $at]);
                    if (isset($seen[$key])) continue;
                    $seen[$key] = true;

                    // A copied receipt and its debit can straddle the same clock second.
                    // A conflicting or undated receipt cannot establish an extra payment.
                    $ambiguous = false;
                    foreach ($entries as $index => [$code, $principal, $by, $when]) {
                        if ($at && $when && abs($at - $when) > 1) continue;
                        if ($actor && $by && $actor !== $by) continue;
                        if ($code === $currency && bccomp($principal, $amount, 3) === 0) {
                            unset($entries[$index]);
                            continue 2;
                        }
                        $ambiguous = true;
                    }
                    if ($ambiguous) return [];
                    $add($currency, $amount);
                }
            }
        }
        ksort($totals);
        return $totals;
    }

    private static function validTransferAmount(string $currency, string $amount): bool
    {
        return in_array($currency, explode(',', CustomerPackages::CURRENCIES), true)
            && preg_match('/^[0-9]+(?:\.[0-9]{1,'.($currency === 'JOD' ? 3 : 2).'})?$/D', $amount);
    }

    private static function transferPrincipal(string $cardId, array $debit): array
    {
        // Source cents always use two places, including JOD. A JOD ledger uses fils.
        if (!empty($debit['sourceCurrency']) && ($debit['sourceCents'] ?? 0) > 0) {
            return [$debit['sourceCurrency'], bcdiv((string) $debit['sourceCents'], '100', 2)];
        }
        $currency = self::card($cardId)['currency'];
        $scale = $currency === 'JOD' ? 3 : 2;
        return [$currency, bcdiv((string) $debit['amountCents'], (string) (10 ** $scale), $scale)];
    }

    /** A dry run calculates the exact additional exposure for the selected customer. */
    public static function transferFunding(User $actor, array $plan, array $before, array $after,
        ?string $tx = null, string $reason = '', bool $confirmed = false): string
    {
        abort_unless($actor->primaryAdmin(), 403);
        $warnings = [];
        foreach ($plan as $cardId => $group) {
            $card = self::card($cardId);
            abort_unless($card['_version'] === $group['version'], 409, 'تغيّر رصيد البطاقة. أعد فتح تغيير العميل.');
            $simulation = $card;
            $changes = [];
            foreach ($group['entries'] as $entry) {
                $terms = array_intersect_key($entry, array_flip(['taskId', 'taskNo', 'title', 'amountCents',
                    'feeCents', 'feeBps', 'sourceCurrency', 'sourceCents', 'usdRateMicros', 'note']));
                $undo = $before + $terms + ['kind' => 'reversal', 'originalKind' => 'funding',
                    'reversesId' => $entry['id'], 'reason' => $reason, 'action' => 'edit', 'keepFee' => false,
                    'allocationDeltaCents' => -($entry['allocationDeltaCents'] ?? 0)];
                self::applyMovement($simulation, $undo);
                // Reuse the original minor units, exchange rate and exact fee even after a rate change.
                $replacement = $after + $terms + ['replacesId' => $entry['id'], 'reason' => $reason]
                    + self::movement($simulation, 'funding', $entry['amountCents'], $after, $entry);
                $balances = self::applyMovement($simulation, $replacement);
                $changes[] = $undo;
                $changes[] = $replacement;
            }
            abort_unless($card['balanceCents'] === $simulation['balanceCents'], 409, self::INVALID_FUNDING);
            $coverage = self::checkCoverage($simulation, self::balances($card)['availableCents'], $balances, true);
            foreach ($coverage['affectedCustomers'] ?? [] as $affected) {
                $scale = $card['currency'] === 'JOD' ? 3 : 2;
                $amount = bcdiv((string) $affected['amountCents'], (string) (10 ** $scale), $scale);
                $warnings[] = $affected['customer'].' ('.$amount.' '.$card['currency'].'، بطاقة '.$card['last4'].')';
            }
            if ($tx !== null) {
                self::post($actor, $card, $tx, $changes, $confirmed);
                Audit::record($actor, 'social', self::RESOURCE, $cardId, 'correct-customer',
                    $before + ['entryIds' => array_keys($group['entries'])], $after, $tx, $reason);
            }
        }
        return $warnings ? 'سيستخدم النقل جزءاً من المخصّصات التالية مع بقاء حق أصحابها محفوظاً. '.implode('، ', $warnings) : '';
    }
}
