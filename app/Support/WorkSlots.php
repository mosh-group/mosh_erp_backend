<?php

namespace App\Support;

use App\Models\{Task, User, WorkPresence};
use Illuminate\Support\Facades\Validator;

/** A slot is an ordering of a worker's existing clocks, never a second clock. */
final class WorkSlots
{
    public const DIRECT = '@direct';
    private const LIMIT = 3;

    /** The transaction holds the business write lock. Include work in a shared
     * production task even when someone else is its nominal assignee. */
    private static function tasks(string $worker): array
    {
        $ordinary = Task::where('data->status', 'in_progress')->where('employee_id', $worker)
            ->where('data->employeeState', 'working')->pluck('id')->map(fn ($id) => (string) $id)->all();
        $teams = Task::where('data->status', 'in_progress')->where('data->socialFlow->stage', 'production')
            ->whereJsonContains('data->socialFlow->pendingProductionIds', $worker)
            ->whereNotNull('data->socialFlow->productionTimers')->get(['id', 'data']);
        foreach ($teams as $team) {
            if (array_key_exists($worker, TaskExecutionClock::activeShares($team->data))) $ordinary[] = (string) $team->id;
        }
        return array_values(array_unique($ordinary));
    }

    /** Older clients have no concept of background work. Keep their exclusive
     * starts exclusive, including direct-work switches which require a note. */
    public static function checkStart(string $worker, ?string $taskId, bool $parallel): void
    {
        if (!\App\Services\R34\CommandContext::permits(WorkBreak::RESUME, $worker)) {
            $holding = WorkPresence::where('employee_id', $worker)->where('data->mode', 'break')
                ->whereJsonLength('data->breakSlots', '>', 0)->exists();
            BusinessRules::need(!$holding, 'اضغط «إنهاء الاستراحة» قبل بدء مهمة أخرى.');
        }
        $direct = WorkPresence::where('employee_id', $worker)->where('data->directWork', true)->exists();
        BusinessRules::need(!$direct || ($taskId !== null && $parallel), 'أنهِ المهمة الجانبية وسجّل تفاصيلها أولاً.');
        $other = array_diff(self::tasks($worker), [$taskId]);
        BusinessRules::need($parallel || !$other, 'توجد مهمة أخرى قيد العمل لهذا الموظف. أوقفها مؤقتاً أولاً.');
        BusinessRules::need(count($other) + (int) $direct < self::LIMIT,
            'لا يمكنك تنفيذ ٤ مهام معاً. أعد مهمة إلى المستلمة أولاً.');
        BusinessRules::need($taskId !== self::DIRECT, 'معرّف المهمة محجوز.');
    }

    /** Only exact permutations are accepted. The command goes in the audit
     * entry, so it cannot become a stale list in the worker's live presence. */
    public static function validateOrder(User $actor, array $presence): void
    {
        $worker = (string) $presence['employeeId'];
        abort_unless($worker !== '' && (string) $actor->employee_id === $worker, 403);
        Validator::make($presence, [
            'workOrder' => 'present|array|list|max:'.self::LIMIT,
            'workOrder.*' => 'required|string|max:190|distinct:strict',
        ])->validate();
        $order = $presence['workOrder'];
        BusinessRules::need(!$order || ($presence['mode'] === 'active' && empty($presence['noWork'])),
            'لا يمكن ترتيب المهام خارج حالة العمل.');
        $active = self::tasks($worker);
        BusinessRules::need(!WorkPresence::where('employee_id', $worker)->where('id', '!=', $presence['id'])
            ->where('data->directWork', true)->exists(), 'توجد مهمة جانبية في سجل عمل آخر. حدّث اللوحة.');
        if (!empty($presence['directWork'])) $active[] = self::DIRECT;
        sort($active, SORT_STRING);
        sort($order, SORT_STRING);
        abort_unless($order === $active, 409, 'تغيّرت المهام قيد العمل. حدّث اللوحة ثم أعد المحاولة.');
    }

    /** Replay starts, stops and confirmed reorders. A pause/handoff implicitly
     * promotes the next still-running item at the very same server timestamp.
     * Source sessions (including direct billing IDs and wall time) stay intact.
     * Unmarked legacy overlaps retain the old conflict/review semantics. */
    public static function project(array $activities, array $audit, int $asOf): array
    {
        $events = [];
        $foreground = $background = [];
        foreach ($activities as $i => $row) {
            if (!in_array($row['kind'], ['task', 'direct'], true)) {
                $foreground[] = $row;
                continue;
            }
            $events[$row['startAt']]['begin'][] = $i;
            if (!$row['open']) $events[$row['endAt']]['stop'][] = $i;
        }
        foreach ($audit as $event) {
            $after = $event['after'] ?? [];
            if (!is_array($after['workOrder'] ?? null)) continue;
            $at = TaskExecutionClock::epoch($after['updatedAt'] ?? null);
            if (!empty($after['directWork']) && empty($event['before']['directWork'])) {
                // Start the side assignment in its requested role, even if the
                // audit row was saved a few milliseconds after the start.
                $at = TaskExecutionClock::epoch($after['directWorkAt'] ?? null) ?? $at;
            }
            if ($at !== null && $at <= $asOf) $events[$at]['order'] = $after['workOrder'];
        }
        ksort($events, SORT_NUMERIC);
        $active = $parts = [];
        $id = static fn (int $i): string => $activities[$i]['kind'] === 'direct'
            ? self::DIRECT : (string) $activities[$i]['taskId'];
        $emit = static function (int $index, int $end, bool $open) use (&$parts, &$foreground, &$background): void {
            $slice = $parts[$index];
            unset($parts[$index]);
            if ($slice['startAt'] >= $end && !$open) return;
            $slice['endAt'] = $end;
            $slice['open'] = $open;
            if ($slice['background']) $background[] = $slice;
            else $foreground[] = $slice;
        };
        foreach ($events as $at => $event) {
            foreach ($event['stop'] ?? [] as $i) {
                if (isset($parts[$i])) $emit($i, $at, false);
                unset($active[$i]);
            }
            foreach ($event['begin'] ?? [] as $i) {
                if (($activities[$i]['slot'] ?? '') === 'focus') $active = [$i => $id($i)] + $active;
                else $active[$i] = $id($i);
            }
            if (isset($event['order'])) {
                $rank = array_flip($event['order']);
                // A later same-millisecond start can supersede a prior order.
                if (!array_diff($active, $event['order'])) {
                    uasort($active, static fn ($a, $b) => $rank[$a] <=> $rank[$b]);
                }
            }
            $legacy = array_filter(array_keys($active), static fn ($i) => !isset($activities[$i]['slot']));
            $ordered = count($legacy) <= 1 && count($active) <= self::LIMIT;
            foreach ($active as $i => $_) {
                $behind = $ordered && $i !== array_key_first($active);
                if (isset($parts[$i])) {
                    if ($parts[$i]['background'] === $behind) continue;
                    $emit($i, $at, false);
                }
                $parts[$i] = ['startAt'=>$at, 'background'=>$behind] + $activities[$i];
                unset($parts[$i]['slot']);
            }
        }
        foreach ($active as $i => $_) $emit($i, $asOf, true);
        $sort = static fn ($a, $b) => $a['startAt'] <=> $b['startAt'] ?: strcmp($a['id'], $b['id']);
        usort($foreground, $sort);
        usort($background, $sort);
        return ['activities'=>$foreground, 'backgroundActivities'=>$background, 'workSlots'=>array_values($active)];
    }
}
