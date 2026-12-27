<?php

namespace App\Support;

use App\Models\User;
use App\Services\R34\CommandContext;

/** Keep the verified receipt separate from the active assignment until Marketing
 *  gets the work back. A handoff is neither a new publication nor a completion. */
final class PostPublication
{
    private const RECEIPT = ['publisherId', 'publisherName', 'publishedBy', 'publishedAt', 'spentAmount', 'currency'];
    private const ROUTE = ['packageSentBy', 'directSentBy', 'approvedBy', 'approvedAt', 'publishingDirect', 'publishingApproved'];

    public static function observe(User $actor, ?array $before, array &$task): void
    {
        if (empty($before['pendingPublication'])
            && ($before['socialFlow']['stage'] ?? $before['followUp']['stage'] ?? '') !== 'published') return;
        $social = !empty($before['socialFlow']);
        $key = $social ? 'socialFlow' : 'followUp';
        $old = $before[$key] ?? [];
        $stage = $task[$key]['stage'] ?? '';
        $pending = $before['pendingPublication'] ?? null;
        $command = $social ? SocialSubtaskFlow::COMMAND : TaskFollowUp::COMMAND;
        $trusted = CommandContext::permits($command, (string) $task['id']);
        if (($old['stage'] ?? '') === 'published' && $trusted && !in_array($stage, ['published', 'completed'], true)) {
            $pending = array_intersect_key($old, array_flip([...self::RECEIPT, ...self::ROUTE, 'previousPublications']));
            $task['pendingPublication'] = $pending;
            if ($stage === 'opinion') {
                // The manager can return or redistribute the request without inheriting a publishing route.
                $task[$key] = array_diff_key($task[$key], $pending);
                $task[$key]['opinionStage'] = $social ? 'key_account' : 'routed';
            }
        }
        if (!$pending) return;
        abort_if(($task['employeeState'] ?? '') === 'finished' || in_array($task['status'] ?? '', TaskExecutionClock::APPROVED_STATUSES, true),
            409, 'أعد المهمة إلى التسويق لتأكيد الإنهاء بعد النشر.');
        if (($task['status'] ?? '') !== 'in_progress' || !$stage) return;
        $flow = &$task[$key];
        if ($task['department'] === SocialSubtaskFlow::PUBLISHING && TaskOpinion::publishing($task)) {
            $flow['additionalPublication'] = true;
            return;
        }
        unset($flow['additionalPublication']);
        if ($task['department'] !== SocialSubtaskFlow::MARKETING || empty($task['assigneeId'])
            || ($task['employeeState'] ?? '') !== 'new') return;

        if ($trusted && $stage === 'published' && TaskOpinion::publishing($before)) {
            // The publisher submitted a fresh report. Retain each earlier report exactly once.
            $flow['previousPublications'] = [...($pending['previousPublications'] ?? []),
                array_intersect_key($pending, array_flip(self::RECEIPT))];
            unset($task['pendingPublication']);
            return;
        }

        // Ordinary queues also support the manager's normal assignment form.
        $assignedFromQueue = !$social && empty($before['assigneeId'])
            && ($before['department'] ?? '') === SocialSubtaskFlow::MARKETING
            && ($old['stage'] ?? '') === 'routed'
            && ManagerTaskDistribution::canDistribute($actor, SocialSubtaskFlow::MARKETING);
        // Keep unanswered questions, publishing corrections, team queues and opinions actionable.
        if ((!$trusted && !$assignedFromQueue) || !empty($flow['needsExecution']) || !empty($flow['returnedForInfo'])
            || !empty($flow['pendingReviews']) || ($before['department'] ?? '') === SocialSubtaskFlow::PUBLISHING
            || ($social ? $stage !== 'key_account' || count($flow['keyAccountIds'] ?? []) > 1
                : !in_array($stage, ['delivered', 'routed', 'returned'], true))) return;

        $id = $task['assigneeId'];
        $route = $social ? ['keyAccountId'=>$id, 'keyAccountIds'=>[$id]] : [
            'senderId'=>$id, 'senderName'=>$task['assignee'], 'senderDepartment'=>SocialSubtaskFlow::MARKETING,
            'marketingOwner'=>$id, 'productionDepartment'=>SocialSubtaskFlow::PUBLISHING,
        ];
        $flow = ['stage'=>'published'] + $route + $pending + array_intersect_key($flow, array_flip([
            'handoffFrom', 'handoffNote', 'note', 'actorName', 'previousIds', 'assignedById', 'assignedByName',
        ]));
        if (empty($flow['handoffFrom']) && $before['department'] !== SocialSubtaskFlow::MARKETING && $actor->employee_id) {
            $flow['handoffFrom'] = ['id'=>(string) $actor->employee_id, 'name'=>$actor->name, 'department'=>$before['department']];
        }
        if (!$social) $task['assignmentMode'] = 'follow_up';
        $task['returnedForRevision'] = false;
        unset($task['pendingPublication']);
    }
}
