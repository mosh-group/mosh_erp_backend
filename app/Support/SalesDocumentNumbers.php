<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class SalesDocumentNumbers
{
    private const TYPES = [
        'quotation' => ['quotations', 'number', 'S'],
        'contract' => ['service_contracts', 'contractNumber', 'MSC/'],
    ];
    private const MAX = 9007199254740991;
    private const CONFLICT = 'رقم المستند غير متاح. اطلب رقماً جديداً.';

    public static function reserve(User $actor, string $kind): array
    {
        return DB::transaction(function () use ($actor, $kind) {
            // Same lock order as generic creates. Reserving does not change the business revision.
            $lock = DB::table('app_locks')->where('id', 'business');
            // SQLite ignores FOR UPDATE. Acquire its writer lock before the first read.
            $locked = DB::connection()->getDriverName() === 'sqlite'
                ? $lock->increment('revision', 0) : $lock->lockForUpdate()->first();
            abort_unless($locked, 503);
            $user = $actor->fresh();
            abort_unless($user && $user->active && !$user->must_change
                && $user->auth_version === $actor->auth_version && $user->employee_id === $actor->employee_id
                && ($user->root() || ($user->allows('sales', 'view') && $user->allows('sales', 'create'))
                    || SalesCustomerScope::canWork($user, 'create')), 403);
            $counter = self::counter($kind);
            abort_if($counter >= self::MAX, 409, 'لا تتوفر أرقام مستندات إضافية.');
            $next = $counter + 1;
            DB::table('sequences')->where('id', 'sales-number:'.$kind)->update(['value' => $next]);
            DB::table('sequences')->where('id', 'like', 'sales-hold:%')->where('value', '<=', now()->timestamp)->delete();
            DB::table('sequences')->insert([
                'id' => self::hold($kind, $next).$user->id, 'value' => now()->addDay()->timestamp,
            ]);
            return ['number' => self::format($kind, $next)];
        }, 3);
    }

    /** Called under the existing business lock immediately before the record insert.
     * Old clients may still create unreserved numbers. Never renumber an existing record. */
    public static function registerCreate(User $actor, string $resource, array $data): void
    {
        $kind = $resource === 'quotations' ? 'quotation' : 'contract';
        [$table, $field] = self::TYPES[$kind];
        $numbers = [$data[$field] ?? ''];
        if ($kind === 'contract' && ($data['id'] ?? '') !== $numbers[0]) $numbers[] = $data['id'] ?? '';
        foreach ($numbers as $raw) {
            if (!is_string($raw)) continue;
            $number = self::suffix($raw);
            if (!$number || $raw !== self::format($kind, $number)) continue;
            $counter = self::counter($kind);
            $duplicate = DB::table($table)->where('data->'.$field, $raw);
            if ($kind === 'contract') $duplicate->orWhere('id', $raw);
            abort_if($duplicate->exists(), 409, self::CONFLICT);

            $prefix = self::hold($kind, $number);
            $hold = DB::table('sequences')->where('id', 'like', $prefix.'%')->lockForUpdate()->first();
            if ($hold) {
                abort_if($hold->value > now()->timestamp && $hold->id !== $prefix.$actor->id, 409, self::CONFLICT);
                DB::table('sequences')->where('id', $hold->id)->delete();
            }
            if ($number > $counter) {
                DB::table('sequences')->where('id', 'sales-number:'.$kind)->update(['value' => $number]);
            }
        }
    }

    /** One initial pass over number fields only, including historical contracts keyed by number. */
    private static function counter(string $kind): int
    {
        $id = 'sales-number:'.$kind;
        $current = DB::table('sequences')->where('id', $id)->lockForUpdate()->value('value');
        if ($current !== null) return (int) $current;
        [$table, $field] = self::TYPES[$kind];
        $highest = 0;
        foreach (DB::table($table)->select(['id', 'data->'.$field.' as label'])->cursor() as $row) {
            $highest = max($highest, self::suffix((string) $row->label));
            if ($kind === 'contract' && (!$row->label || str_starts_with($row->id, 'MSC/'))) {
                $highest = max($highest, self::suffix($row->id));
            }
        }
        DB::table('sequences')->insert(['id' => $id, 'value' => $highest]);
        return $highest;
    }

    private static function suffix(string $raw): int
    {
        if (!preg_match('/([0-9]+)$/D', $raw, $match)) return 0;
        $value = (int) $match[1];
        return $value <= self::MAX ? $value : 0;
    }

    private static function format(string $kind, int $number): string
    {
        return self::TYPES[$kind][2].sprintf('%05d', $number);
    }

    private static function hold(string $kind, int $number): string
    {
        return 'sales-hold:'.$kind.':'.$number.':';
    }
}
