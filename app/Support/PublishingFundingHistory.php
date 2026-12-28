<?php

namespace App\Support;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/** Read historical receipts only. Never republish a task or change the customer's budget. */
final class PublishingFundingHistory
{
    public static function unlinked(string $currency): array
    {
        if (!in_array($currency, explode(',', CustomerPackages::CURRENCIES), true)) return [];
        $rows = $seen = $packages = [];
        $now = now()->getTimestamp();
        foreach (self::audited($currency) as [$task, $receipt, $source, $linked]) {
            $entry = self::entry($task, $receipt, $currency, $now);
            if (!$entry) continue;
            // Even identical amounts paid in the same second are separate transactions.
            // Remember linked receipts too, so a copy on the task cannot reintroduce them.
            if ($task->resource === 'customer-packages') {
                $packages[$entry['taskId']][$entry['actorId']][$entry['amountCents']][$entry['epoch']] = $source;
            } else {
                $seen[$entry['sourceId']] = true;
            }
            if (!$linked) $rows[$source] = ['sourceId' => $source] + $entry;
        }
        foreach (self::stored() as [$task, $receipt]) {
            $entry = self::entry($task, $receipt, $currency, $now);
            if (!$entry || isset($seen[$entry['sourceId']])) continue;
            $seen[$entry['sourceId']] = true;
            // The package debit immediately precedes the publication receipt and may
            // straddle a clock second. Prefer the receipt's task details and exact time.
            $matches = $packages[$entry['taskId']][$entry['actorId']][$entry['amountCents']] ?? [];
            $second = isset($matches[$entry['epoch']]) ? $entry['epoch'] : $entry['epoch'] - 1;
            $source = $matches[$second] ?? null;
            if ($source === null) {
                $rows[$entry['sourceId']] = $entry;
            } else {
                unset($packages[$entry['taskId']][$entry['actorId']][$entry['amountCents']][$second]);
                if (isset($rows[$source])) $rows[$source] = ['sourceId' => $source] + $entry;
            }
        }
        usort($rows, static fn ($a, $b) => $a['epoch'] <=> $b['epoch'] ?: strcmp($a['sourceId'], $b['sourceId']));
        // Pre-card receipts can be imported long after an admin corrected the customer.
        // Keep the original audit event, while the new debit uses the corrected identity.
        $corrected = [];
        foreach (array_chunk(array_unique(array_column($rows, 'taskId')), 400) as $ids) {
            $corrected += DB::table('tasks')->whereIn('id', $ids)->whereNotNull('customer_id')
                ->whereExists(fn ($events) => $events->selectRaw('1')->from('audit_events')
                    ->whereColumn('audit_events.record_id', 'tasks.id')->where('resource', 'tasks')
                    ->where('action', 'correct-customer'))
                ->get(['id', 'customer_id', 'data->customer as customer'])->keyBy('id')->all();
        }
        foreach ($rows as &$entry) {
            unset($entry['epoch']);
            if ($owner = $corrected[$entry['taskId']] ?? null) {
                $entry['customerId'] = (string) $owner->customer_id;
                $entry['customer'] = $owner->customer;
            }
        }
        return $rows;
    }

    /** Both publish commands audit the transition in the same transaction as any card debit.
     * A package spend audit is another copy of this payment, not a second payment. */
    private static function audited(string $currency): iterable
    {
        $events = DB::table('audit_events as a')
            ->leftJoin('audit_events as debit', fn ($join) => $join
                ->on('debit.transaction_id', '=', 'a.transaction_id')
                ->where('debit.resource', 'publishing-payment-card')->where('debit.action', 'funding'))
            ->where(function ($query) use ($currency) {
                $query->where(fn ($q) => $q->where('a.resource', 'tasks')->where('a.action', 'update')
                    ->where('a.before_data->department', SocialSubtaskFlow::PUBLISHING)
                    ->where(fn ($q) => $q->where('a.after_data->socialFlow->stage', 'published')
                        ->orWhere('a.after_data->followUp->stage', 'published')))
                    ->orWhere(fn ($q) => $q->where('a.resource', 'customer-packages')->where('a.action', 'publish')
                        ->where('a.after_data->currency', $currency)
                        ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('audit_events as t')
                            ->where('t.resource', 'tasks')->whereColumn('t.transaction_id', 'a.transaction_id')));
            })
            ->select(['a.id as event_id', 'a.transaction_id', 'a.resource', 'a.record_id as id', 'a.created_at',
                'a.actor_id', 'a.actor_name', 'debit.id as linked', 'a.after_data->taskId as package_task',
                'a.after_data->publicationAmount as package_amount', 'a.after_data->title as title',
                'a.after_data->taskNo as task_no', 'a.after_data->number as number', 'a.after_data->customer as customer',
                'a.before_data->socialFlow->stage as prior_social', 'a.before_data->followUp->stage as prior_ordinary',
                'a.after_data->socialFlow as social', 'a.after_data->followUp as ordinary']);
        foreach ($events->lazyById(64, 'a.id', 'event_id') as $event) {
            if ($event->resource === 'customer-packages') {
                $event->id = $event->package_task;
                $receipt = ['spentAmount' => $event->package_amount, 'currency' => $currency,
                    'publishedBy' => $event->actor_id, 'publisherName' => $event->actor_name,
                    'publishedAt' => (new DateTimeImmutable($event->created_at))->format(DATE_ATOM)];
            } else {
                $receipt = json_decode($event->social ?? '', true);
                if (($receipt['stage'] ?? '') === 'published') {
                    if (!in_array($event->prior_social, [null, 'publishing'], true)) continue;
                } else {
                    if (!in_array($event->prior_ordinary, [null, 'routed', 'publishing'], true)) continue;
                    $receipt = json_decode($event->ordinary ?? '', true);
                }
                if (($receipt['stage'] ?? '') !== 'published' || ($receipt['publishedBy'] ?? '') !== $event->actor_id) continue;
                $receipt['publisherName'] ??= $event->actor_name;
            }
            $source = $event->transaction_id ? 'tx:'.$event->transaction_id : 'audit:'.$event->event_id;
            yield [$event, $receipt, $source, $event->linked !== null];
        }
    }

    /** Legacy stores may retain only the task. These fields and the typed reopening
     * event are server-owned (Records / TaskQueueTransfer). Never parse free-form history. */
    private static function stored(): iterable
    {
        $tasks = DB::table('tasks')->where(fn ($q) => $q->whereNotNull('data->socialFlow->publishedAt')
            ->orWhereNotNull('data->followUp->publishedAt')->orWhereNotNull('data->pendingPublication->publishedAt')
            ->orWhere('data->history', 'like', '%package_task_reopened%'))
            ->select(['id', 'data->taskNo as task_no', 'data->number as number', 'data->title as title',
                'data->customer as customer', 'data->socialFlow as social', 'data->followUp as ordinary',
                'data->pendingPublication as pending', 'data->history as history']);
        foreach ($tasks->lazyById(16) as $task) {
            $receipts = [json_decode($task->pending ?? '', true)];
            foreach ([$task->social, $task->ordinary] as $json) {
                $flow = json_decode($json ?? '', true);
                if (in_array($flow['stage'] ?? '', ['published', 'completed'], true)) $receipts[] = $flow;
            }
            foreach ((array) json_decode($task->history ?? '', true) as $event) {
                if (($event['type'] ?? '') === 'package_task_reopened') $receipts[] = $event['previousPublication'] ?? null;
            }
            foreach ($receipts as $receipt) {
                if (!is_array($receipt)) continue;
                yield [$task, $receipt];
                foreach ((array) ($receipt['previousPublications'] ?? []) as $older) {
                    if (is_array($older)) yield [$task, $older];
                }
            }
        }
    }

    private static function entry(object $task, array $receipt, string $currency, int $now): ?array
    {
        $amount = $receipt['spentAmount'] ?? null;
        $actor = $receipt['publishedBy'] ?? null;
        $at = $receipt['publishedAt'] ?? null;
        if (!$task->id || !is_string($actor) || trim($actor) === '' || ($receipt['currency'] ?? '') !== $currency
            || (!is_string($amount) && !is_int($amount)) || !preg_match('/^[0-9]{1,12}(?:\.[0-9]{1,2})?$/D', (string) $amount)
            || !is_string($at) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,6})?(?:Z|[+-](?:(?:0\d|1[0-3]):[0-5]\d|14:00))$/D', $at)) return null;
        $date = DateTimeImmutable::createFromFormat(str_contains($at, '.') ? 'Y-m-d\TH:i:s.uP' : DATE_ATOM, $at);
        if (!$date || DateTimeImmutable::getLastErrors() || $date->getTimestamp() > $now) return null;
        $cents = (int) bcmul((string) $amount, '100', 0);
        if (!$cents) return null;
        return [
            'sourceId' => 'receipt:'.R19Store::hash([$task->id, $actor, $date->format('U.u'), $currency, $cents]),
            'taskId' => (string) $task->id, 'taskNo' => (string) ($task->task_no ?: ($task->number ?: $task->id)),
            'title' => (string) $task->title, 'customer' => (string) $task->customer,
            'epoch' => $date->getTimestamp(), 'at' => $at, 'actorId' => $actor,
            'by' => is_string($receipt['publisherName'] ?? null) ? $receipt['publisherName'] : '',
            'amountCents' => $cents,
        ];
    }
}
