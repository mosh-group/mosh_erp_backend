<?php

namespace App\Support;

use App\Models\{AuditEvent, Setting, User};
use App\Services\R34\CommandContext;

/** A manager's assignment is evidence for this task only. It never grants read access. */
final class TaskExecutionRoster
{
    private static function executionDepartment(string $department): bool
    {
        return in_array($department, BusinessRules::departments(), true)
            && !in_array($department, ['المهمات', 'الخدمات الإدارية', SocialSubtaskFlow::PUBLISHING], true);
    }

    public static function observe(User $actor, ?array $old, array &$task): void
    {
        $department = $task['department'] ?? '';
        $target = (string) ($task['assigneeId'] ?? '');
        if ($target === '' || !self::executionDepartment($department)
            || ($old && ($old['department'] ?? '') !== $department)
            || ($task['employeeState'] ?? 'new') !== 'new') return;

        $opinionAssignment = TaskHandoff::isOpinion($old ?? []) && !TaskHandoff::isOpinion($task)
            && empty($task['returnedForRevision']) && ManagerTaskDistribution::canDistribute($actor, $department);
        $managerRouting = $opinionAssignment || CommandContext::permits(ManagerTaskRouting::COMMAND, (string) $task['id']);
        if (!empty($task['socialFlow'])) {
            $flow = $task['socialFlow'];
            // Only a manager's assign action may grow the team, never a revision or a direct return.
            if (!CommandContext::permits(SocialSubtaskFlow::COMMAND, $task['id'])
                || ($flow['stage'] ?? '') !== 'production'
                || (!$opinionAssignment && !in_array($old['socialFlow']['stage'] ?? '', ['production_assignment', 'production_review', 'production'], true))
                || (!$managerRouting && ($old['socialFlow']['stage'] ?? '') === 'production' && !empty($old['assigneeId']))
                || (DepartmentManagers::workEffective()[$department] ?? null) !== (string) $actor->employee_id) return;
            $ids = $flow['productionIds'] ?? [$target];
        } else {
            $selfAssignment = ($task['assignmentMode'] ?? '') === 'manager_self'
                && ($old['assignmentMode'] ?? '') !== 'manager_self';
            if (!ManagerTaskDistribution::ordinary($task)
                || (($old['assigneeId'] ?? '') === $target && !$selfAssignment)
                || (!$managerRouting && CommandContext::permits(TaskFollowUp::COMMAND, $task['id']))
                || CommandContext::permits('restore-task', $task['id'])
                || !ManagerTaskDistribution::canDistribute($actor, $department)) return;
            $ids = [$target];
        }
        $roster = $old['executionRoster'] ?? ($old ? (self::legacy([$task['id']])[$task['id']] ?? []) : []);
        $roster[$department] = array_values(array_unique([...($roster[$department] ?? []), ...$ids]));
        $task['executionRoster'] = $roster;
    }

    /** Older tasks have no roster. Consult audited assignments, never names, chat or editable history. */
    private static function legacy(array $ids): array
    {
        if (!$ids) return [];
        $events = AuditEvent::where('resource', 'tasks')->whereIn('record_id', $ids)
            ->where('action', 'update')->whereColumn('before_data->department', 'after_data->department')
            ->where('after_data->employeeState', 'new')
            ->where(function ($query) {
                $query->whereIn('before_data->socialFlow->stage', ['production_assignment', 'production_review'])
                    ->orWhereIn('after_data->assignmentMode', ['manager_assigned', 'manager_self']);
            })
            ->orderBy('created_at')->orderBy('id')
            ->get(['record_id', 'actor_id', 'after_data->department as target_department',
                'before_data->assigneeId as prior_worker', 'after_data->assigneeId as worker',
                'before_data->assignmentMode as prior_mode', 'after_data->assignmentMode as mode',
                'before_data->socialFlow->stage as prior_stage', 'after_data->socialFlow->stage as stage',
                'after_data->socialFlow->assignedBy as assigned_by', 'after_data->socialFlow->productionIds as members']);
        if ($events->isEmpty()) return [];
        // Historical assignments predate manual work delegation. Today's
        // temporary manager never replaces the assigning manager in that audit.
        $managers = DepartmentManagers::effective();
        $actors = User::whereKey($events->pluck('actor_id')->all())->pluck('employee_id', 'id');
        $rosters = [];
        foreach ($events as $event) {
            $department = (string) $event->target_department;
            if (!$event->worker || !$event->actor_id || !self::executionDepartment($department)) continue;
            $actor = $actors->get($event->actor_id);
            $members = [$event->worker];
            if ($event->stage === 'production' && in_array($event->prior_stage, ['production_assignment', 'production_review'], true)) {
                // Older single assignments did not record assignedBy. Check who held the queue.
                if ($event->assigned_by ? $event->assigned_by !== $event->actor_id
                    : (!$actor || ($actor !== $event->prior_worker && $actor !== ($managers[$department] ?? null)))) continue;
                if ($event->members) {
                    $team = json_decode($event->members, true);
                    if (is_array($team) && array_is_list($team) && in_array($event->worker, $team, true)) $members = $team;
                }
            } elseif ($event->stage || $event->prior_stage
                || ($event->worker === $event->prior_worker && ($event->mode !== 'manager_self' || $event->prior_mode === 'manager_self'))
                || empty($managers[$department]) || $actor !== $managers[$department]) continue;
            foreach ($members as $id) {
                if (is_string($id) && $id !== '' && !in_array($id, $rosters[$event->record_id][$department] ?? [], true)) {
                    $rosters[$event->record_id][$department][] = $id;
                }
            }
        }
        return $rosters;
    }

    public static function employees(array $task): array
    {
        return self::forTasks([$task])[$task['id']] ?? [];
    }

    /** Resolve active accounts once for a list, and resolve again inside the transfer transaction. */
    public static function forTasks(array $tasks): array
    {
        if (!$tasks) return [];
        return Setting::readOnlySnapshot(function () use ($tasks) {
            $missing = $rosters = $ids = [];
            foreach ($tasks as $task) {
                if (isset($task['executionRoster'])) $rosters[$task['id']] = $task['executionRoster'];
                else $missing[] = $task['id'];
            }
            $rosters += self::legacy($missing);
            foreach ($rosters as $roster) {
                foreach ($roster as $members) foreach ($members as $id) $ids[$id] = true;
            }
            if (!$ids) return [];
            $accounts = User::with(['employee', 'role'])->whereIn('employee_id', array_keys($ids))
                ->where('active', true)->where('must_change', false)->get()->groupBy('employee_id');
            $result = [];
            foreach ($tasks as $task) {
                foreach ($rosters[$task['id']] ?? [] as $department => $members) {
                    if ($department === $task['department'] || !self::executionDepartment($department)) continue;
                    foreach ($members as $id) {
                        if ($id === ($task['assigneeId'] ?? '')) continue;
                        foreach ($accounts->get($id, []) as $account) {
                            $person = $account->employee;
                            if (!$person || !BusinessRules::taskEmployeeEligible($person, $department)) continue;
                            if (!empty($task['socialFlow'])) {
                                if (RecordAccess::taskDepartmentAccess($account, $department, 'details') === 'none') continue;
                            } elseif (!RecordAccess::canExecuteTaskFromDetails($account, array_replace(
                                $task, ['department' => $department, 'assigneeId' => $id, 'assignee' => $person->data['name'],
                                    'assignmentMode' => 'follow_up', 'employeeState' => 'new', 'reviewManager' => '', 'returnedForRevision' => false]
                            ))) continue;
                            $result[$task['id']][] = ['id' => $id, 'name' => $person->data['name'], 'department' => $department];
                            break;
                        }
                    }
                }
            }
            return $result;
        });
    }
}
