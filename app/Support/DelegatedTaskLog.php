<?php

namespace App\Support;

use App\Models\{AuditEvent, User};
use App\Services\R34\CommandContext;

/** Record verified workflow transitions, not client-supplied history labels. */
final class DelegatedTaskLog
{
    public static function forTask(string $id): array
    {
        return AuditEvent::where('resource', WorkDelegations::ACTIONS)
            ->where('after_data->taskId', $id)->orderByDesc('created_at')->orderByDesc('id')
            ->get(['after_data'])->pluck('after_data')->all();
    }

    /** Called after validation inside the same transaction as the task. */
    public static function observe(User $actor, ?array $old, array &$new, string $tx): void
    {
        $dept = $old['department'] ?? $new['department'] ?? '';
        if (!$dept || !$actor->employee_id) return;
        $id = (string)$new['id'];
        $social = $old['socialFlow'] ?? [];
        $stage = $social['stage'] ?? '';
        $next = $new['socialFlow']['stage'] ?? '';
        $follow = $old['followUp'] ?? [];
        $was = $follow['stage'] ?? '';
        $now = $new['followUp']['stage'] ?? '';
        $prior = $old['employeeState'] ?? '';
        $state = $new['employeeState'] ?? '';
        $worker = $old['assigneeId'] ?? '';
        $assigned = $new['assigneeId'] ?? '';
        $changeDept = $dept !== ($new['department'] ?? '');
        $approval = false;

        $history = $new['history'] ?? [];
        if ((CommandContext::permits(TaskFollowUp::COMMAND, $id) || CommandContext::permits(SocialSubtaskFlow::COMMAND, $id))
            && count($history) > count($old['history'] ?? []) && (end($history)['command'] ?? '') === 'handoff') {
            $action = match (true) {
                $changeDept => 'تحويل المهمة',
                ($stage === 'opinion' || $was === 'opinion') && $assigned === (string) $actor->employee_id
                    => 'إسناد المهمة لنفسي بعد الاطلاع',
                ($stage === 'opinion' || $was === 'opinion') && !empty($new['returnedForRevision'])
                    => 'إعادة المهمة بعد إبداء الرأي',
                default => 'إعادة توزيع المهمة',
            };
        } elseif (CommandContext::permits(TaskQueueTransfer::APPROVE_PUBLISHING, $id)) {
            $action = 'اعتماد المهمة للنشر';
            $approval = true;
        } elseif (CommandContext::permits(SocialSubtaskFlow::COMMAND, $id)) {
            // At final review the assignee is the manager. The worker is
            // stored separately in the social route.
            $action = match (true) {
                $stage === 'approval' && $next === 'publishing' => 'اعتماد المهمة للنشر',
                $stage === 'production_approval' && $next === 'key_account' => 'الاعتماد النهائي والتسليم',
                $stage === 'production_review' && $next === 'requester_review' => 'اعتماد العمل للمراجعة',
                in_array($stage, ['distribution','production_assignment','production_review'], true)
                    && in_array($next, ['key_account','production'], true) && !$changeDept => 'توزيع المهمة',
                in_array($stage, ['production_assignment','production_review','production_approval','approval','distribution'], true)
                    && $stage !== $next => $next === 'production_assignment' ? 'تحويل المهمة' : 'إعادة المهمة للمتابعة',
                default => null,
            };
            $approval = ($stage === 'approval' && $next === 'publishing')
                || ($stage === 'production_approval' && $next === 'key_account')
                || ($stage === 'production_review' && $next === 'requester_review');
            $worker = $stage === 'approval' ? ($social['keyAccountId'] ?? '') : ($social['producerId'] ?? '');
        } elseif (CommandContext::permits(TaskFollowUp::COMMAND, $id)) {
            $finished = $was === 'delivered' && $now === 'completed';
            $approval = $finished || ($was === 'final' && in_array($now, ['delivered','review'], true));
            $action = match (true) {
                $finished => 'اعتماد المهمة دون نشر',
                $was === 'delivered' && $now === 'delivered' && $assigned !== $worker => 'إعادة توزيع المهمة',
                $approval => 'الاعتماد النهائي والتسليم',
                $was === 'final' && $now === 'changes' => 'إعادة المهمة للتعديل',
                $now === 'returned' => 'إعادة المهمة للمتابعة',
                $changeDept && $now === 'routed' => 'تحويل المهمة',
                default => null,
            };
            if (!$finished) $worker = $follow['workerId'] ?? '';
        } else {
            $approval = ($state === 'finished' && $prior !== 'finished')
                || ($prior === 'submitted' && ($new['status'] ?? '') === 'completed' && ($old['status'] ?? '') !== 'completed');
            $action = match (true) {
                $approval => 'اعتماد المهمة',
                $prior === 'submitted' && $state === 'paused' && !empty($new['returnedForRevision']) => 'إعادة المهمة للتعديل',
                $changeDept => 'تحويل المهمة',
                $assigned !== '' && ($assigned !== $worker || ($new['assignmentMode'] ?? '') !== ($old['assignmentMode'] ?? ''))
                    => $worker !== '' ? 'إعادة توزيع المهمة' : 'توزيع المهمة',
                $worker !== '' && $assigned === '' => 'إعادة المهمة للتوزيع',
                default => null,
            };
        }
        if (!$action) return;
        $row = DepartmentManagers::workCoverage()['manual'][$dept] ?? null;
        if (!$row || $row['delegateUserId'] !== (string)$actor->id) return;
        $self = $approval && ((string)$worker === $row['delegateId']
            || (in_array($stage, ['production_approval','production_review'], true)
                && in_array($row['delegateId'], $social['productionIds'] ?? [], true)));
        $entry = [
            'at'=>now()->toIso8601String(), 'action'=>$action,
            'taskId'=>$id, 'taskNo'=>($new['taskNo'] ?? '') ?: (($new['number'] ?? '') ?: $id),
            'title'=>$new['title'] ?? '', 'department'=>$dept, 'actorName'=>$actor->name,
            'managerName'=>$row['managerName'], 'selfApproval'=>$self,
            'toDepartment'=>$new['department'] ?? '', 'assigneeName'=>$new['assignee'] ?? '',
        ];
        Audit::record($actor, 'tasks', WorkDelegations::ACTIONS, $row['id'], 'action', null, $entry, $tx,
            $action.' بواسطة '.$actor->name.' بتفويض من '.$row['managerName']);
        $new['_workDelegated'] = true;
    }
}
