<?php

namespace App\Support;

use App\Models\{FinancialDocument, Setting, SupportRequest, Task};
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Internal projection for executive pricing only. The caller authorizes the
 * pricing queue first. No quote, supplier or private note enters a task. */
final class TaskPurchaseCosts
{
    private const REQUEST = '_ops_request:';
    private const FINANCE = '_ops_finance:';

    /** Walk only execution steps belonging to each requested pricing unit. */
    public static function forPricing(array $taskIds): array
    {
        $ids = array_unique(array_filter(array_map('strval', $taskIds), 'strlen'));
        $owners = $next = [];
        $fields = ['id', 'parent_id', 'customer_id', 'quotation_id', 'data->customerId as client',
            'data->parentTaskId as parentRef', 'data->pricingStatus as pricing', 'data->salesOrderId as orderRef',
            'data->salesOrderNo as orderNo', 'data->customerPackageId as packageRef', 'data->packageItemType as itemType'];
        foreach (array_chunk($ids, 300) as $batch) {
            foreach (Task::whereKey($batch)->get($fields) as $row) {
                $id = (string) $row->id;
                if (!in_array($id, $batch, true)) continue;
                $owners[$id] = $id;
                $client = self::customer($row);
                if ($client !== null) $next[$id] = $client;
            }
        }
        // Mark all roots up front, so overlapping queues and cycles never double count.
        while ($next) {
            $parents = $next;
            $next = [];
            foreach (array_chunk(array_map('strval', array_keys($parents)), 300) as $batch) {
                $rows = Task::whereIn('parent_id', $batch)->orWhere(fn ($q) => $q->whereNull('parent_id')
                    ->whereIn(self::jsonId('data->parentTaskId'), $batch))->select($fields)->cursor();
                foreach ($rows as $row) {
                    $id = (string) $row->id;
                    if (isset($owners[$id]) || self::value($row->pricing) !== '') continue;
                    $ref = self::value($row->parentRef);
                    $parent = (string) ($row->parent_id ?? $ref);
                    if (!isset($parents[$parent]) || ($ref !== '' && $ref !== $parent)
                        || self::customer($row) !== $parents[$parent]) continue;
                    $owners[$id] = $owners[$parent];
                    $next[$id] = $parents[$parent];
                }
            }
        }
        return self::collect($owners);
    }

    private static function customer(Task $row): ?string
    {
        if (filled($row->quotation_id) || self::value($row->orderRef) !== '' || self::value($row->orderNo) !== ''
            || self::value($row->packageRef) !== '' || self::value($row->itemType) !== ''
            || $row->pricing === SalesOrderWork::PRICING) return null;
        $ref = self::value($row->client);
        $id = (string) ($row->customer_id ?? $ref);
        return $id !== '' && ($ref === '' || $ref === $id) ? $id : null;
    }

    /** MySQL's JSON_UNQUOTE can return the literal text null for JSON null. */
    private static function value(mixed $value): string
    {
        return $value === 'null' ? '' : (string) $value;
    }

    /** SQLite returns numeric JSON IDs as integers, while relational IDs are strings. */
    private static function jsonId(string $path): string|\Illuminate\Database\Query\Expression
    {
        $db = DB::connection();
        return $db->getDriverName() === 'sqlite'
            ? DB::raw('CAST('.$db->getQueryGrammar()->wrap($path).' AS TEXT)') : $path;
    }

    public static function summaries(array $taskIds): array
    {
        $ids = array_filter(array_map('strval', $taskIds), 'strlen');
        return self::collect(array_combine($ids, $ids));
    }

    private static function collect(array $owners): array
    {
        $costs = $result = [];
        foreach (array_chunk(array_map('strval', array_keys($owners)), 300) as $batch) {
            self::operations($batch, $owners, $costs);
            self::legacy($batch, $owners, $costs);
        }
        foreach ($costs as $task => $cost) {
            $references = array_values($cost['references']);
            sort($references, SORT_STRING);
            ksort($cost['minor']);
            $totals = [];
            foreach ($cost['minor'] as $currency => $sum) {
                $places = $currency === 'JOD' ? 3 : 2;
                $totals[] = ['currency'=>$currency, 'amount'=>bcdiv($sum, (string)(10 ** $places), $places)];
            }
            $result[$task] = ['count'=>count($references), 'totals'=>$totals, 'references'=>$references];
        }
        return $result;
    }

    private static function add(array &$costs, string $task, string $key, string $reference, string $currency, string $minor): void
    {
        $costs[$task]['references'][$key] = $reference;
        $costs[$task]['minor'][$currency] = bcadd($costs[$task]['minor'][$currency] ?? '0', $minor, 0);
    }

    private static function operations(array $ids, array $owners, array &$costs): void
    {
        // A completed delivery by itself does not prove a purchase. A recorded
        // purchase remains a cost even if delivery subsequently failed.
        $requests = Setting::whereBetween('id', [self::REQUEST.'0', self::REQUEST.'8'])
            ->whereIn(self::jsonId('value->taskId'), $ids)->where('value->type', 'purchase')
            ->whereIn('value->status', ['active','done','failed'])->where('value->financeStatus', 'purchased')
            ->get(['id','value->id as requestId','value->taskId as taskId','value->orderNo as orderNo',
                'value->requestNo as requestNo','value->ownerId as ownerId'])
            ->filter(fn ($r) => $r->id === self::REQUEST.$r->requestId && in_array((string)$r->taskId, $ids, true))
            ->keyBy('requestId');
        foreach ($requests->chunk(300) as $batch) {
            $keys = $batch->map(fn ($r) => self::FINANCE.$r->requestId)->values()->all();
            $records = Setting::whereKey($keys)->where('value->status','purchased')
                ->withCasts(['offers'=>'array'])->get(['id','value->id as requestId','value->officerId as officerId',
                    'value->currency as currency','value->chosen as chosen','value->quotes as offers']);
            foreach ($records as $f) {
                $r = $batch->get($f->requestId);
                if (!$r || $f->id !== self::FINANCE.$r->requestId || $f->officerId !== $r->ownerId) continue;
                $value = $f->offers[$f->chosen]['amount'] ?? null;
                if (!is_string($f->currency) || !is_scalar($value)) continue;
                try {
                    $minor = Money::minor($value, $f->currency);
                } catch (HttpExceptionInterface) {
                    continue; // Never substitute a recommended or original offer for an invalid final price.
                }
                if ($minor > 0) self::add($costs, $owners[$r->taskId], $r->id, $r->orderNo ?: $r->requestNo, $f->currency, (string)$minor);
            }
        }
    }

    private static function legacy(array $ids, array $owners, array &$costs): void
    {
        // Only posted supplier documents are actual historical costs. Partial
        // bills sum to one purchase. Neither advances nor settlements add cost.
        $requests = SupportRequest::whereIn('task_id', $ids)->where('data->type','purchase')
            ->whereIn('data->operation18->phase', ['approved','ordered','partial','completed'])
            ->get(['id','task_id','data->taskId as taskId','data->requestNo as requestNo',
                'data->operation18->orderNo as orderNo','data->operation18->approval->id as approvalId',
                'data->operation18->approval->quote->supplierId as supplierId',
                'data->operation18->approval->quote->currency as currency'])
            ->filter(fn ($r) => in_array($r->task_id, $ids, true)
                && (blank($r->taskId) || $r->task_id === (string)$r->taskId) && filled($r->supplierId))
            ->keyBy('id');
        foreach ($requests->chunk(300) as $batch) {
            $documents = FinancialDocument::where('data->kind','vendor')->where('data->status','posted')
                ->whereIn(self::jsonId('data->sourceId'), $batch->modelKeys())
                ->get(['data->sourceId as sourceId','data->partyId as supplierId','data->approvalId as approvalId',
                    'data->currency as currency','data->total as minor']);
            foreach ($documents as $doc) {
                $r = $batch->get($doc->sourceId);
                // R24 has no separate approval ID. In that case both must be empty.
                if (!$r || (string)$doc->approvalId !== (string)$r->approvalId || (string)$doc->supplierId !== (string)$r->supplierId
                    || !is_string($doc->currency) || $doc->currency !== $r->currency
                    || !preg_match('/^[1-9][0-9]{0,13}$/D', (string)$doc->minor)) continue;
                try {
                    Money::currency($doc->currency);
                } catch (HttpExceptionInterface) {
                    continue;
                }
                self::add($costs, $owners[$r->task_id], 'legacy:'.$r->id, $r->orderNo ?: ($r->requestNo ?: $r->id),
                    $doc->currency, (string)$doc->minor);
            }
        }
    }
}
