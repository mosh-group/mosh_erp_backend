<?php

namespace App\Support;

use App\Models\{User, WorkPresence};

/** Shared personal inbox eligibility for private flags and priority order. */
final class ReceivedInbox
{
    /** A task paused for a break still occupies its original slot. */
    public static function held(User $user): array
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

    public static function receiptFor(User $user, array $task, array $held, bool $includeNewShares = false): ?string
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
            // A shared production assignment is startable immediately, without
            // a separate receipt. Its priority belongs to this employee only.
            if ($includeNewShares && $state === 'new') return self::receipt($task);
        } else {
            if (!RecordAccess::taskOwn($user, $task)) return null;
            $state = $task['employeeState'] ?? 'new';
        }
        return in_array($state, ['received', 'paused'], true) ? self::receipt($task) : null;
    }
}
