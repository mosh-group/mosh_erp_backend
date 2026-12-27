<?php

namespace App\Support;

use App\Models\{Setting, Task, User};
use Illuminate\Support\Facades\DB;

/** A private preference, independent of work slots, task revisions and timers. */
final class ReceivedTaskOrder
{
    private static function key(User $user): string
    {
        return '_received_order:'.hash('sha256', (string) $user->id);
    }

    public static function forget(User $user): void
    {
        Setting::whereKey(self::key($user))->delete();
    }

    private static function current(User $user): ?array
    {
        abort_unless($user->active && !$user->must_change && DepartmentManagers::eligibleEmployee($user->employee)
            && empty($user->employee->data['deletedAt']), 403);

        return R19Store::get(self::key($user));
    }

    /** Re-evaluate access on each read. Completing, handing off or starting a
     * task must hide its old position even if no new drag has been saved. */
    private static function receipts(User $user, array $ids): array
    {
        if (!$ids) return [];
        return Setting::readOnlySnapshot(function () use ($user, $ids) {
            $held = ReceivedInbox::held($user);
            $receipts = [];
            foreach (array_chunk($ids, 250) as $batch) {
                foreach (Task::whereKey($batch)->where('data->status', 'in_progress')->get() as $row) {
                    $receipt = ReceivedInbox::receiptFor($user, $row->document(), $held, includeNewShares: true);
                    if ($receipt !== null) $receipts[$row->id] = $receipt;
                }
            }
            return $receipts;
        });
    }

    public static function read(User $user): array
    {
        $row = self::current($user);
        $items = ($row['employeeId'] ?? null) === (string) $user->employee_id ? $row['items'] : [];
        $receipts = self::receipts($user, array_column($items, 'id'));
        $ids = [];
        foreach ($items as $item) {
            if (($receipts[$item['id']] ?? null) === $item['receipt']) $ids[] = $item['id'];
        }
        return ['taskIds' => $ids, 'version' => $row['_version'] ?? 0];
    }

    public static function save(User $actor, array $ids, int $version): array
    {
        // Serialize the first write and concurrent drags from multiple devices
        // for this account alone. New arrivals keep their default due-date order.
        return DB::transaction(function () use ($actor, $ids, $version) {
            $user = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            abort_unless($user->auth_version === $actor->auth_version && $user->employee_id === $actor->employee_id, 401);
            $row = self::current($user);
            abort_unless(($row['_version'] ?? 0) === $version, 409, 'تغيّر ترتيب المهام. حدّث القائمة ثم أعد المحاولة.');

            $receipts = self::receipts($user, $ids);
            $items = [];
            foreach ($ids as $id) {
                abort_unless(isset($receipts[$id]), 409, 'تغيّرت المهام المستلمة. حدّث القائمة ثم أعد المحاولة.');
                $items[] = ['id' => $id, 'receipt' => $receipts[$id]];
            }
            // JSON object key order is not stable in MySQL. Keep an explicit list.
            $saved = R19Store::put(self::key($user), [
                'employeeId' => (string) $user->employee_id, 'items' => $items,
            ], $version);
            return ['taskIds' => $ids, 'version' => $saved['_version']];
        }, 3);
    }
}
