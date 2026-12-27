<?php

namespace App\Support;

use App\Models\{Employee, Setting, Task, User};
use App\Services\R34\Hierarchy;
use Illuminate\Support\Carbon;

/** A time review for the direct manager, independent of task assignment or HR sanctions. */
final class LongPrimaryReminder
{
    public const TYPE = 'long-primary';

    /** One scoped lookup for arrivals, retained notices and receipts. Never
     * substitute general admin access or a manual work delegation for HR lines. */
    private static function team(User $user): array
    {
        $manager = (string) $user->employee_id;
        if (!$user->active || $user->must_change || $manager === '') return [];
        return Setting::memoizedRead('@primary-team:'.$user->id, function () use ($manager, $user) {
            $hierarchy = Hierarchy::get();
            $departments = array_keys(DepartmentManagers::effective(), $manager, true);
            $ids = array_keys($hierarchy['reportsTo'], $manager, true);
            if ($hierarchy['enabled'] && !$departments && !$ids) return [];
            $profile = Employee::find($manager);
            if (!DepartmentManagers::eligibleEmployee($profile) || !empty($profile->data['deletedAt'])) return [];

            // Limit the employee query even for ordinary accounts polling their inbox.
            // The HR resolver below remains authoritative for leave cover and names.
            $people = Employee::where('id', '!=', $manager)->where(function ($q) use ($manager, $profile, $hierarchy, $departments, $ids) {
                if ($departments) {
                    $q->whereIn('data->department', array_merge($departments, SocialDepartments::FORMER));
                }
                if ($hierarchy['enabled']) {
                    $q->orWhereIn('id', $ids);
                } else {
                    $key = $q->getQuery()->getGrammar()->wrap('data->directManager');
                    $q->orWhereRaw("trim($key) in (?, ?)", [$manager, $profile->data['name'] ?? $manager]);
                }
            });
            $members = [];
            foreach ($people->cursor() as $person) {
                if (!DepartmentManagers::eligibleEmployee($person) || !empty($person->data['deletedAt'])) continue;
                if (R19HrAccess::directManagerId($person) === $manager) {
                    $members[(string) $person->id] = (string) ($person->data['name'] ?? $person->id);
                }
            }
            if (!$members) return [];
            $account = Hierarchy::userFor($manager);
            return $account && !$account->must_change && (string) $account->id === (string) $user->id ? $members : [];
        });
    }

    /** Track scans separately from the inbox version. A manager returning
     * after a weekend should see the periods that ended while offline, but
     * first use should not deliver a backlog of old completed work. */
    public static function due(User $user, array $stored): array
    {
        $members = self::team($user);
        if (!$members) return [];
        $now = now()->getTimestampMs();
        $dayAgo = $now - 86400000;
        $key = '_primary_scan_'.R19Store::hash([$user->id, $user->employee_id]);
        $scan = Setting::find($key);
        $checkedAt = $scan?->value['at'] ?? $dayAgo;
        $since = $scan ? min($checkedAt, $now) - 60000 : $dayAgo;
        $periods = LongPrimaryWork::periods(array_keys($members), $now, $since, null, true);
        $rows = [];
        foreach ($periods as $period) {
            $worker = $period['employeeId'];
            $start = $period['startAt'];
            $taskId = $period['taskId'];
            // Same key when an open clock becomes a saved session. Neither a
            // refresh nor changing the task title should rearm this reminder.
            $id = 'N19-'.R19Store::hash([self::TYPE, $user->id, $worker, $taskId, $start]);
            $at = Carbon::createFromTimestampMs($start + LongPrimaryWork::LIMIT_MS + 1, 'Asia/Damascus');
            $rows[$id] = [
                'id'=>$id, 'type'=>self::TYPE, 'sourceId'=>$worker, 'taskId'=>$taskId,
                'title'=>'تجاوزت مهمة أساسية ٨ ساعات متواصلة', 'source'=>'متابعة وقت المهام',
                'recipientIds'=>[(string) $user->employee_id], 'urgent'=>false, 'createdAt'=>$at->toISOString(),
                'details'=>['employeeName'=>$members[$worker], 'startAt'=>$start, 'side'=>$taskId === '',
                    'taskTitle'=>$taskId === '' ? $period['title'] : ''],
            ];
        }
        // Advance only after all due IDs are durable. Concurrent polls may
        // repeat a scan, never skip an arrival or increment the inbox version.
        if (!$scan) {
            $at = array_diff_key($rows, $stored) ? $since : $now;
            Setting::firstOrCreate(['id'=>$key], ['value'=>['at'=>$at], 'version'=>1]);
        } elseif ($checkedAt <= $dayAgo && !array_diff_key($rows, $stored)) {
            Setting::whereKey($key)->where('version', $scan->version)
                ->update(['value'=>json_encode(['at'=>$now]), 'version'=>$scan->version + 1]);
        }
        return $rows;
    }

    public static function visible(User $user, array $notice): bool
    {
        return ($notice['recipientIds'] ?? []) === [(string) $user->employee_id]
            && isset(self::team($user)[$notice['sourceId'] ?? '']);
    }

    /** A manager can receive a time alert without authorization to open the
     * underlying task. Do not persist its title or expose an inaccessible ID. */
    public static function project(User $user, array $notice, ?Task $task): array
    {
        $details = $notice['details'];
        if (!$details['side']) {
            $data = $task?->document();
            if ($data && empty($data['deletedAt']) && RecordAccess::readable($user, 'tasks', $data, 'details')) {
                $details['taskTitle'] = (string) (($data['title'] ?? '') ?: $task->id);
            } else {
                $notice['taskId'] = '';
            }
        }
        $name = $details['taskTitle'] !== '' ? '«'.$details['taskTitle'].'»' : ($details['side'] ? 'مهمة جانبية' : 'مهمة');
        $start = Carbon::createFromTimestampMs($details['startAt'], 'Asia/Damascus')->format('Y-m-d H:i');
        $notice['body'] = 'بقيت '.$name.' أساسية لدى '.$details['employeeName'].' لأكثر من ٨ ساعات متواصلة. بدأت الفترة في '.$start.'.';
        $notice['details'] = $details;
        return $notice;
    }
}
