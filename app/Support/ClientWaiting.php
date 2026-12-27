<?php

namespace App\Support;

use App\Models\{Setting, Task, User};
use Illuminate\Support\Facades\DB;

/** Personal inbox flags. Neither the task nor its approval or clock is edited. */
final class ClientWaiting
{
    private static function key(User $user): string
    {
        return '_client_waiting:'.hash('sha256', (string) $user->id);
    }

    public static function forget(User $user): void
    {
        Setting::whereKey(self::key($user))->delete();
    }

    private static function guard(User $user): void
    {
        $staff = $user->employee;
        abort_unless($user->active && !$user->must_change && DepartmentManagers::eligibleEmployee($staff)
            && empty($staff->data['deletedAt']) && (($staff->data['department'] ?? '') === 'المبيعات'
                || SocialDepartments::marketingStaff($staff, $user)), 403);
    }

    private static function flags(User $user, ?array $row): array
    {
        return ($row['employeeId'] ?? null) === (string) $user->employee_id ? $row['flags'] : [];
    }

    public static function taskIds(User $user): array
    {
        self::guard($user);
        $flags = self::flags($user, R19Store::get(self::key($user)));
        if (!$flags) return [];

        return Setting::readOnlySnapshot(function () use ($user, $flags) {
            $held = ReceivedInbox::held($user);
            $ids = [];
            foreach (array_chunk(array_keys($flags), 250) as $batch) {
                foreach (Task::whereKey($batch)->where('data->status', 'in_progress')->get() as $row) {
                    if (ReceivedInbox::receiptFor($user, $row->document(), $held) === ($flags[$row->id] ?? '')) {
                        $ids[] = (string) $row->id;
                    }
                }
            }
            return $ids;
        });
    }

    public static function set(User $actor, string $taskId, int $version, bool $waiting): void
    {
        // Serialize this account's writes, including concurrent first marks from two devices.
        DB::transaction(function () use ($actor, $taskId, $version, $waiting) {
            $user = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            abort_unless($actor->auth_version === $user->auth_version, 401);
            self::guard($user);
            $task = Task::whereKey($taskId)->lockForUpdate()->firstOrFail();
            $receipt = ReceivedInbox::receiptFor($user, $task->document(), ReceivedInbox::held($user));
            abort_unless($task->id === $taskId && $receipt !== null, 404, 'المهمة غير متاحة في مهامك المستلمة.');
            abort_unless($task->version === $version, 409, 'تغيّرت المهمة. حدّث القائمة ثم أعد المحاولة.');

            $key = self::key($user);
            $row = R19Store::get($key);
            $flags = self::flags($user, $row);
            if ($waiting) {
                if (($flags[$taskId] ?? null) === $receipt) return;
                // Bound the list to active tasks while keeping a flag when its timer starts.
                $open = Task::whereKey(array_keys($flags))->where('data->status', 'in_progress')->pluck('id')->all();
                $flags = array_intersect_key($flags, array_flip($open));
                $flags[$taskId] = $receipt;
            } else {
                if (!isset($flags[$taskId])) return;
                unset($flags[$taskId]);
            }
            if (!$flags) self::forget($user);
            else R19Store::put($key, ['employeeId' => (string) $user->employee_id, 'flags' => $flags], $row['_version'] ?? 0);
        }, 3);
    }
}
