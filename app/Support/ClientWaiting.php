<?php

namespace App\Support;

use App\Models\{Setting, Task, User, WorkPresence};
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

    /** A task paused for a break still occupies its original slot. */
    private static function held(User $user): array
    {
        return WorkPresence::where('employee_id', $user->employee_id)->where('data->mode', 'break')
            ->get(['data'])->flatMap(fn ($row) => $row->data['breakSlots'] ?? [])->all();
    }

    /** Match the current MR49 receipt cycle. A return starts a new cycle even
     * when both the old and new assignment are paused for the same person. */
    private static function receipt(array $task): ?string
    {
        $cycle = empty($task['returnedForRevision']) ? 'initial' : null;
        $receipt = null;
        foreach ($task['workChat'] ?? [] as $message) {
            $id = $message['id'] ?? '';
            if (is_string($id) && preg_match('~^MR49/(return|receive)/([^/]+)(?:/[^/]+)?$~D', $id, $event)) {
                if ($event[1] === 'return') {
                    $cycle = $event[2];
                    $receipt = null;
                } elseif ($cycle === $event[2] || ($cycle === null && str_starts_with($event[2], 'legacy-'))) {
                    $receipt = $id;
                }
            } elseif (!empty($message['system']) && is_string($message['text'] ?? null)
                && preg_match('/أعيدت المهمة للتعديل|أُعيدت المهمة للتعديل/u', $message['text'])) {
                $cycle = $receipt = null;
            }
        }
        if (!empty($task['returnedForRevision']) && $receipt === null) return null;
        $timing = $task['workTiming'] ?? [];
        $events = $timing['receiptEvents'] ?? [];
        $latest = $events ? end($events) : [];
        return R19Store::hash([$task['department'] ?? '', $receipt, $latest['id'] ?? null,
            $timing['lastReceivedAt'] ?? $timing['receivedAt'] ?? null]);
    }

    private static function received(User $user, array $task, array $held): ?string
    {
        $flow = $task['socialFlow'] ?? [];
        $followUp = $task['followUp']['stage'] ?? '';
        // Task::document() already projects a delivered review onto the original
        // requester's board. The remaining manager and confirmation queues are separate.
        if (($task['status'] ?? '') !== 'in_progress' || !empty($task['archivedAt']) || !empty($task['deletedAt'])
            || !empty($task['sharedTeamContainer']) || ($task['sharedNodeType'] ?? '') === 'team'
            || in_array($task['id'], $held, true) || ManagerTaskDistribution::pending($user, $task)
            || in_array($flow['stage'] ?? '', [...ManagerTaskDistribution::REVIEW_STAGES, 'published', 'completed'], true)
            || in_array($followUp, [...ManagerTaskDistribution::FOLLOW_UP_MANAGER_STAGES, 'review', 'published', 'completed'], true)
            || !RecordAccess::readable($user, 'tasks', $task, 'details')) return null;

        if (($flow['stage'] ?? '') === 'production' && !empty($flow['pendingProductionIds'])) {
            if (!SocialSubtaskFlow::productionMember($user, $task)) return null;
            $state = $flow['productionTimers'][$user->employee_id]['state'] ?? 'new';
        } else {
            if (!RecordAccess::taskOwn($user, $task)) return null;
            $state = $task['employeeState'] ?? 'new';
        }
        return in_array($state, ['received', 'paused'], true) ? self::receipt($task) : null;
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
            $held = self::held($user);
            $ids = [];
            foreach (array_chunk(array_keys($flags), 250) as $batch) {
                foreach (Task::whereKey($batch)->where('data->status', 'in_progress')->get() as $row) {
                    if (self::received($user, $row->document(), $held) === ($flags[$row->id] ?? '')) {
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
            $receipt = self::received($user, $task->document(), self::held($user));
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
