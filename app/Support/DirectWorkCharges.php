<?php

namespace App\Support;

use App\Models\{Setting, User};
use Illuminate\Support\Str;

/** Separate side items. Only the authorization and currency rules are shared with task billing. */
final class DirectWorkCharges
{
    private const STAGES = ['pricing'=>'approved', 'accounting'=>'priced', 'received'=>'received'];

    public static function listing(User $actor, string $stage, int $page): array
    {
        abort_unless(isset(self::STAGES[$stage]), 422);
        abort_unless($stage === 'pricing' ? TaskPricing::canApprove($actor) : TaskPricing::canBill($actor), 403);
        $prefix = DirectWorkBilling::PREFIX;
        $rows = Setting::whereBetween('id', [$prefix.'0', $prefix.'g'])
            ->where('value->status', self::STAGES[$stage]);
        $total = $rows->count();
        $lastPage = max(1, (int) ceil($total / 25));
        $page = max(1, min($lastPage, $page));
        $fields = ['id','description','employeeName','department','startedAt','endedAt','durationMs','customer','assignedBy','reviewer'];
        if ($stage !== 'pricing') array_push($fields, 'amount', 'currency');
        if ($stage === 'received') array_push($fields, 'receivedAt', 'receivedBy');
        $items = $rows->orderBy('updated_at', $stage === 'received' ? 'desc' : 'asc')->orderBy('id')
            ->forPage($page, 25)->get(['value'])
            ->map(fn (Setting $row) => array_intersect_key($row->value, array_flip($fields)))->all();
        return compact('items', 'page', 'lastPage', 'total');
    }

    public static function price(User $actor, array $input): array
    {
        abort_unless(TaskPricing::canApprove($actor), 403);
        return R19Store::commit($actor, 'direct-work:price', $input, function (string $tx) use ($actor, $input) {
            abort_unless(TaskPricing::canApprove($actor), 403);
            $currency = $input['currency'];
            $minor = Money::minor($input['amount'], $currency);
            $precision = $currency === 'JOD' ? 3 : 2;
            $reason = Str::trim($input['reason'] ?? '');
            abort_if(!$minor && !preg_match('/[^\s\p{C}]/u', $reason), 422, 'اكتب سبب اعتماد المهمة الجانبية مجاناً.');
            return self::advance($actor, $input['id'], 'approved', [
                'status'=>$minor ? 'priced' : 'free',
                'amount'=>bcdiv((string) $minor, (string) (10 ** $precision), $precision),
                'currency'=>$currency, 'pricingReason'=>$reason,
                'pricedBy'=>(string) $actor->id, 'pricedAt'=>now()->toIso8601String(),
            ], $tx);
        });
    }

    public static function receive(User $actor, array $input): array
    {
        abort_unless(TaskPricing::canBill($actor), 403);
        return R19Store::commit($actor, 'direct-work:receive', $input, function (string $tx) use ($actor, $input) {
            abort_unless(TaskPricing::canBill($actor), 403);
            return self::advance($actor, $input['id'], 'priced', [
                'status'=>'received', 'receivedBy'=>$actor->name, 'receivedById'=>(string) $actor->id,
                'receivedAt'=>now()->toIso8601String(),
            ], $tx);
        });
    }

    private static function advance(User $actor, string $id, string $expected, array $patch, string $tx): array
    {
        $key = DirectWorkBilling::PREFIX.$id;
        $record = R19Store::get($key);
        abort_unless(($record['status'] ?? '') === $expected, 409, 'تغيّرت حالة البند. حدّث القائمة قبل المتابعة.');
        R19Store::put($key, array_replace($record, $patch), $record['_version']);
        // Keep prices out of general activity logs and idempotent response caches.
        $status = $patch['status'];
        Audit::record($actor, 'accounting', 'direct-work-charges', $id, $status,
            ['status'=>$expected], ['status'=>$status], $tx);
        return compact('id', 'status');
    }
}
