<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Str;

/** An optional consultation pauses the current handoff, without completing or approving it. */
final class TaskOpinion
{
    public static function publishing(array $task): bool
    {
        return ($task['socialFlow']['stage'] ?? '') === 'publishing'
            || (($task['followUp']['stage'] ?? '') === 'routed' && TaskFollowUp::publishingRoute($task['followUp']));
    }

    /** Reconstruct the execution context without copying a second task or nesting previous rounds. */
    public static function source(array $task): array
    {
        if (!TaskHandoff::isOpinion($task)) return $task;
        $field = !empty($task['socialFlow']) ? 'socialFlow' : 'followUp';
        $flow = $task[$field];
        $task['assigneeId'] = $flow['opinionFrom']['id'];
        $task['assignee'] = $flow['opinionFrom']['name'];
        $task['assignmentMode'] = $flow['opinionMode'];
        $flow['stage'] = $flow['opinionStage'];
        unset($flow['opinionStage'], $flow['opinionMode'], $flow['opinionFrom'], $flow['opinionNote']);
        $task[$field] = $flow;
        return $task;
    }

    /** Routing outside the department continues to use the normal distribution and publication rules. */
    public static function recipients(User $actor, array $task, array $source, array &$teams): void
    {
        $department = $task['department'];
        $self = (string) $actor->employee_id;
        $pending = TaskHandoff::isOpinion($task);
        $manager = DepartmentManagers::workEffective()[$department] ?? '';
        $publishing = self::publishing($source);
        if ($publishing || ($department === SocialSubtaskFlow::PUBLISHING && empty($source['socialFlow']))) {
            // An approved publication can change publisher but cannot bypass its protected workflow.
            $candidate = $source;
            if ($pending) $candidate['assigneeId'] = '';
            $teams[$department] = ['employees'=>array_values(ManagerTaskRouting::employees($actor, $candidate))];
        }
        if ($pending) {
            $candidate = array_replace($source, ['assigneeId'=>$self, 'employeeState'=>'new']);
            $eligible = RecordAccess::canExecuteTaskFromDetails($actor, $candidate)
                && BusinessRules::taskEmployeeEligible($actor->employee, $department)
                && (!$publishing || empty($task['socialFlow']) || PersonalTask::canPublish($actor))
                && ($department !== SocialSubtaskFlow::MARKETING || empty($task['socialFlow'])
                    || SocialSubtaskFlow::canExecuteMarketingAssignment($actor));
            if ($eligible) {
                $teams[$department]['employees'][] = ['id'=>$self, 'name'=>$actor->name, 'self'=>true];
            }
            return;
        }

        if ($self === $manager || $manager === '' || ($task['assigneeId'] ?? '') !== $self
            || ($actor->employee->data['department'] ?? '') !== $department
            || !empty($task['socialFlow']['pendingProductionIds'])
            || count($task['socialFlow']['keyAccountIds'] ?? []) > 1) return;
        // The same department never offers a second, competing distribution choice.
        unset($teams[$department]['manager'], $teams[$department]['managerId'], $teams[$department]['approval']);
        $canReceive = User::with(['employee','role'])->where('employee_id', $manager)->where('active', true)
            ->where('must_change', false)->get()->contains(fn (User $u) => ManagerTaskDistribution::canDistribute($u, $department));
        if ($canReceive) {
            $teams[$department] = ['managerId'=>$manager, 'manager'=>ManagerTaskDistribution::managerName($manager),
                'opinion'=>true, 'employees'=>array_values(array_filter($teams[$department]['employees'] ?? [],
                    fn ($person) => $person['id'] !== $manager))];
        } elseif (empty($teams[$department]['employees'])) {
            unset($teams[$department]);
        }
    }

    public static function request(User $actor, array $task, array $team, string $note): array
    {
        $social = !empty($task['socialFlow']);
        $field = $social ? 'socialFlow' : 'followUp';
        $flow = $task[$field] ?? [];
        $flow['opinionStage'] = $flow['stage'] ?? 'routed';
        $flow['opinionMode'] = $task['assignmentMode'] ?? 'direct';
        $flow['opinionFrom'] = self::contact($actor, $task);
        $flow['opinionNote'] = $note;
        $flow['stage'] = 'opinion';
        $patch = [$field=>$flow, 'assigneeId'=>$team['managerId'], 'assignee'=>$team['manager'],
            'assignmentMode'=>$social ? 'direct' : 'follow_up', 'employeeState'=>'new',
            'returnedForRevision'=>false, 'reviewManager'=>''];
        return self::record($actor, $task, $patch, 'طلب إبداء الرأي من '.$team['manager'], $note);
    }

    public static function assign(User $actor, array $task, array $person, string $note): array
    {
        $source = self::source($task);
        $id = $person['id'];
        $return = $id === $source['assigneeId'] && $id !== (string) $actor->employee_id;
        $social = !empty($task['socialFlow']);
        $field = $social ? 'socialFlow' : 'followUp';
        $flow = $source[$field];
        if (!$return) {
            // Reassignment preserves the original requester, marketing owner and any existing publishing approval.
            if ($social && $flow['stage'] === 'requester_review') {
                $source['socialFlow']['stage'] = 'key_account';
            }
            $flow = ManagerTaskRouting::assign($actor, $source, $person)[$field];
            if (!$social && in_array($flow['stage'], ['returned','delivered'], true)) {
                $flow['senderId'] = $id;
                $flow['senderName'] = $person['name'];
            }
            if (!$social && !isset($flow['viaDistribution'])) $flow['viaDistribution'] = TaskFollowUp::requiresReview($source);
        }
        $flow['handoffFrom'] = self::contact($actor, $task);
        $flow[$social ? 'handoffNote' : 'note'] = $note;
        $mode = $id === (string) $actor->employee_id ? 'manager_self' : 'manager_assigned';
        $patch = [$field=>$flow, 'assigneeId'=>$id, 'assignee'=>$person['name'], 'employeeState'=>'new',
            'assignmentMode'=>$return ? $source['assignmentMode'] : ($social ? 'direct' : $mode),
            'returnedForRevision'=>$return, 'reviewManager'=>''];
        $text = $return ? 'أعاد المهمة إلى '.$person['name'].' للمتابعة بعد إبداء الرأي'
            : ($mode === 'manager_self' ? 'اختار تنفيذ المهمة بنفسه' : 'أسند المهمة إلى '.$person['name']);
        return self::record($actor, $task, $patch, $text, $note);
    }

    private static function contact(User $actor, array $task): array
    {
        return ['id'=>(string) $actor->employee_id, 'name'=>$actor->name, 'department'=>$task['department']];
    }

    private static function record(User $actor, array $task, array $patch, string $text, string $note): array
    {
        $patch['history'] = [...($task['history'] ?? []), [
            'type'=>isset($patch['socialFlow']) ? 'social_handoff' : 'task_follow_up',
            'command'=>'handoff', 'fromEmployeeId'=>(string) $actor->employee_id, 'toEmployeeId'=>$patch['assigneeId'],
            'text'=>$text.($note === '' ? '' : "\n".$note),
        ]];
        // Give every return a distinct receipt cycle, even when the note is empty or repeated.
        $return = $patch['returnedForRevision'];
        if ($return || $note !== '') $patch['workChat'] = [...($task['workChat'] ?? []),
            ['id'=>($return ? 'MR49/return/opinion-' : 'MSG/').Str::ulid(),
                'kind'=>'text', 'text'=>$note === '' ? $text : $note]];
        return $patch;
    }
}
