<?php
namespace App\Support;

use App\Models\User;

/**
 * R7: execution is timed by the server from employeeState transitions.
 * Called only inside TransactionController's existing atomic/idempotent transaction.
 * Attendance is deliberately not used. Reads never start or repair a timer.
 */
final class TaskExecutionClock
{
    public const MAX_SESSION_MS = 86400000;
    public const APPROVED_STATUSES = [
        'completed', 'awaiting_invoice', 'invoiced', 'archived_invoiced', 'archived_no_invoice',
    ];

    public static function epoch(mixed $value): ?int
    {
        if (is_bool($value) || (!is_scalar($value) && !($value instanceof \DateTimeInterface))) return null;
        if ($value instanceof \DateTimeInterface) $n=(float)$value->format('U.u')*1000;
        elseif (is_numeric($value)) {
            $n=(float)$value;
            if ($n>=946684800 && $n<4102444800) $n*=1000; // historical seconds -> ms
        } else {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/',trim((string)$value))) return null;
            try { $n=(float)(new \DateTimeImmutable((string)$value))->format('U.u')*1000; }
            catch (\Throwable) { return null; }
        }
        return isset($n)&&is_finite($n)&&$n>=946684800000&&$n<4102444800000 ? (int)round($n) : null;
    }

    private static function duration(mixed $value): ?int
    {
        return !is_bool($value)&&is_numeric($value)&&is_finite((float)$value)&&(float)$value>=0&&(float)$value<PHP_INT_MAX
            ? (int)round((float)$value) : null;
    }

    private static function activeStart(array $w): ?int
    {
        $found=[];
        foreach (['activeStartedAt','active_started_at'] as $key) if (($n=self::epoch($w[$key]??null))!==null) $found[]=$n;
        foreach (['activeSession','active_session'] as $key) {
            $s=$w[$key]??null;
            if (is_array($s)&&empty($s['endAt'])&&empty($s['end_at'])&&empty($s['endedAt'])&&empty($s['ended_at'])) {
                $n=self::epoch($s['startAt']??$s['start_at']??$s['startedAt']??$s['started_at']??null);
                if ($n!==null) $found[]=$n;
            }
        }
        return $found&&max($found)-min($found)<=1 ? $found[0] : null;
    }

    private static function total(array $w): ?int
    {
        $found=[];
        foreach (['totalMs'=>1,'total_ms'=>1,'totalSeconds'=>1000,'total_seconds'=>1000] as $key=>$scale) {
            $raw=$w[$key]??null;
            if (!is_bool($raw)&&is_numeric($raw)&&is_finite((float)$raw)&&(float)$raw>=0&&(float)$raw<PHP_INT_MAX/$scale) {
                $found[]=(int)round((float)$raw*$scale); // scale fractional seconds before rounding
            }
        }
        return $found&&max($found)-min($found)<=1 ? $found[0] : null;
    }

    private static function issue(array &$w,?array $old,int $ms,string $reason,User $actor): void
    {
        $before=is_array($old['workTiming']??null)?$old['workTiming']:[];
        $id=hash('sha256',($old['id']??'').'|'.($old['_version']??'').'|'.($old['assigneeId']??'').'|'.$reason);
        $w['unmeasuredSessions']=is_array($w['unmeasuredSessions']??null)?$w['unmeasuredSessions']:[];
        if (!in_array($id,array_column($w['unmeasuredSessions'],'id'),true)) {
            $w['unmeasuredSessions'][]=[
                'id'=>$id,'reason'=>$reason,'recordedAt'=>$ms,'recordedById'=>(string)$actor->id,
                'workerId'=>(string)($old['assigneeId']??''),'taskVersion'=>$old['_version']??null,
                'originalTiming'=>array_intersect_key($before,array_flip(['activeStartedAt','active_started_at','activeSession','active_session','totalMs','total_ms','totalSeconds','total_seconds'])),
                'durationMs'=>null, // missing historical work is not zero, nor an invented duration
            ];
        }
        $w['historyIncomplete']=true;
    }

    /** A team has one task and several independent live sessions. The ordinary
     * employeeState remains new while the team is handing in its shares. */
    public static function activeShares(array $task): array
    {
        $flow = $task['socialFlow'] ?? [];
        if (($flow['stage'] ?? '') !== 'production' || ($task['status'] ?? '') !== 'in_progress'
            || !empty($task['archivedAt']) || !empty($task['deletedAt'])) return [];
        $starts = [];
        foreach ($flow['pendingProductionIds'] ?? [] as $id) {
            $timer = $flow['productionTimers'][$id] ?? [];
            if (($timer['state'] ?? '') === 'working') $starts[$id] = self::epoch($timer['activeStartedAt'] ?? null);
        }
        return $starts;
    }

    /** Close only departing or paused workers. Store their intervals in the
     * standard ledger so workday reports survive delivery, rerouting and revisions. */
    private static function applyShares(User $actor, array $old, array &$task, array &$timing, int $ms): void
    {
        $previous = $old['socialFlow']['productionTimers'] ?? [];
        $current = $task['socialFlow']['productionTimers'] ?? [];
        if (!$previous && !$current) return;
        $members = ($task['socialFlow']['stage'] ?? '') === 'production'
            ? $task['socialFlow']['pendingProductionIds'] ?? [] : [];
        $active = ($task['status'] ?? '') === 'in_progress' && empty($task['archivedAt']) && empty($task['deletedAt']);
        $timers = [];
        foreach ($previous + $current as $key => $_) {
            $worker = (string) $key;
            $timer = $previous[$key] ?? ['totalMs' => 0, 'activeStartedAt' => 0];
            $retained = in_array($worker, $members, true);
            $running = $active && $retained && ($current[$key]['state'] ?? '') === 'working';
            $started = ($timer['state'] ?? '') === 'working';
            if ($running && !$started) {
                abort_unless($worker === (string) $actor->employee_id && SocialSubtaskFlow::productionMember($actor, $old), 403);
                $slot = $current[$key]['_slot'] ?? null;
                WorkSlots::checkStart($worker, (string) $task['id'], $slot !== null);
                if ($slot !== null) $timer['activeSlot'] = $slot;
                $timer['worker'] = $actor->employee->data['name'] ?? $actor->name;
                $timer['activeStartedAt'] = $ms;
            } elseif ($started && !$running) {
                $start = self::epoch($timer['activeStartedAt'] ?? null);
                if ($start !== null && $start <= $ms && $ms - $start <= self::MAX_SESSION_MS) {
                    $duration = $ms - $start;
                    $timing['sessions'][] = [
                        'id' => 'TS-'.hash('sha256', implode('|', [$task['id'], $old['_version'], $worker, $start, $ms])),
                        'startAt' => $start, 'endAt' => $ms, 'durationMs' => $duration,
                        'workerId' => $worker, 'worker' => $timer['worker'] ?? '',
                        'reason' => !$active ? 'closed' : ($retained ? 'paused' : 'reassigned'),
                    ] + (isset($timer['activeSlot']) ? ['slot' => $timer['activeSlot']] : []);
                    $timing['totalMs'] += $duration;
                    $timer['totalMs'] += $duration;
                } else {
                    $history = array_replace($old, ['assigneeId' => $worker, 'workTiming' => $timer]);
                    self::issue($timing, $history, $ms, 'جلسة تنفيذ جماعي بتوقيت غير صالح، لم تُحتسب مدتها.', $actor);
                }
                $timer['activeStartedAt'] = 0;
                unset($timer['activeSlot']);
            }
            if ($retained) {
                $timer['state'] = $running ? 'working' : 'paused';
                $timers[$key] = $timer;
            }
        }
        if ($timers) $task['socialFlow']['productionTimers'] = $timers;
        else unset($task['socialFlow']['productionTimers']);
    }

    public static function apply(User $actor,?array $old,array &$d,?int $transitionAt=null): void
    {
        $before=is_array($old['workTiming']??null)?$old['workTiming']:[];
        $candidate=is_array($d['workTiming']??null)?$d['workTiming']:[];
        $command=$candidate['_command']??null;
        BusinessRules::need($command===null||$command==='repair_missing','أمر توقيت غير صالح.');
        $repair=$command==='repair_missing';
        $ms=$transitionAt ?? now()->getTimestampMs();
        $prior=$old['employeeState']??'new';$state=$d['employeeState']??'new';
        $wasRunning=$prior==='working'&&($old['status']??'in_progress')==='in_progress';
        $assigned=(string)($old['assigneeId']??'')!==(string)($d['assigneeId']??'');
        $start=self::activeStart($before);
        $validStart=$start!==null&&$start<=$ms&&$ms-$start<=self::MAX_SESSION_MS;
        $total=self::total($before);
        $running=$state==='working'&&($d['status']??'in_progress')==='in_progress';
        $begin=$running&&($prior!=='working'||$repair);

        if ($repair) {
            abort_unless($old&&trim((string)$actor->employee_id)!==''&&
                (string)$actor->employee_id===(string)($old['assigneeId']??'')&&
                RecordAccess::canChangeTaskState($actor, $old),
                403,'إصلاح الجلسة للموظف المكلف بصلاحية التنفيذ فقط.');
            BusinessRules::need($prior==='working'&&$running&&!$assigned,'إصلاح التوقيت متاح للمهمة الجاري تنفيذها فقط.');
            abort_if($validStart&&$total!==null,409,'توقيت المهمة سليم بالفعل؛ حدّث البيانات دون إعادة تشغيله.');
        }
        $slot = $candidate['_slot'] ?? null;
        if (array_key_exists('_slot', $candidate)) {
            BusinessRules::need($begin && in_array($slot, ['focus', 'back'], true), 'اختر موضعاً صالحاً عند بدء المهمة.');
            abort_unless((string) $actor->employee_id === (string) ($d['assigneeId'] ?? ''), 403);
        }
        if ($begin) {
            BusinessRules::need(!empty($d['assigneeId']),'أسند المهمة قبل بدء العمل.');
            WorkSlots::checkStart((string) $d['assigneeId'], (string) $d['id'], $slot !== null);
        }
        BusinessRules::need(!($assigned&&$running),'أوقف التنفيذ قبل نقل المهمة إلى موظف آخر.');

        // Preserve business metadata; all clock values below are server-owned.
        $protected=['_command','_slot','activeSlot','sessions','totalMs','total_ms','totalSeconds','total_seconds',
            'activeStartedAt','active_started_at','activeSession','active_session','activeWorker','activeWorkerId',
            'receivedAt','lastReceivedAt','finishedAt','receiptEvents','historyIncomplete','unmeasuredSessions',
            'clockVersion','confirmedExecution','approvedExecutions','activity'];
        $w=array_merge($before,array_diff_key($candidate,array_flip($protected)));
        unset($w['_command'], $w['_slot']);

        // Old tabs send a new marker on automatic pause. Reject that operation
        // with its history entry. A manual pause can echo an existing marker.
        $activity = is_array($before['activity'] ?? null) ? $before['activity'] : [];
        $updates = is_array($candidate['activity'] ?? null) ? $candidate['activity'] : [];
        abort_if($wasRunning && $state === 'paused' && !$assigned && !empty($updates['pendingIdle'])
            && $updates['pendingIdle'] != ($activity['pendingIdle'] ?? null),
            409, 'تم إلغاء الإيقاف التلقائي للمهام. حدّث الصفحة لمتابعة العمل.');
        unset($updates['pendingIdle'], $updates['warningAt']);
        $activity = array_replace($activity, $updates);
        if (($assigned || $repair || $prior !== $state) && (isset($activity['pendingIdle']) || !empty($activity['warningAt']))) {
            $activity['pendingIdle'] = null;
            $activity['warningAt'] = 0;
        }
        if ($activity) $w['activity'] = $activity;

        $w['sessions']=is_array($before['sessions']??null)?$before['sessions']:[];
        if ($total===null) {
            $total=0;
            foreach ($w['sessions'] as $session) {
                if (!is_array($session)) continue;
                $a=self::epoch($session['startAt']??null);$b=self::epoch($session['endAt']??null);
                $duration=self::duration($session['durationMs']??null);
                if ($a!==null&&$b!==null&&$b>=$a&&$b-$a<=self::MAX_SESSION_MS) $total+=$b-$a;
                elseif ($duration!==null&&$duration<=self::MAX_SESSION_MS) $total+=$duration;
            }
            if ($old&&($before||!in_array($prior,['new','received'],true))) {
                self::issue($w,$old,$ms,'الإجمالي السابق غير متاح؛ المعروض يجمع الفترات المسجلة فقط.',$actor);
            }
        }
        $w['totalMs']=$total;
        $w['activeStartedAt']=$start??0;
        $w['activeWorker']=$before['activeWorker']??'';
        $w['activeWorkerId']=$before['activeWorkerId']??'';

        // Close a real session on pause / submission / reassignment / cancellation.
        // A corrupt legacy start is recorded for review, never counted from epoch zero.
        if (!$running&&($wasRunning||$start!==null)) {
            if ($wasRunning&&$validStart) {
                $duration=$ms-$start;
                $w['sessions'][]=['id'=>'TS-'.hash('sha256',($d['id']??'').'|'.($old['_version']??'').'|'.$start.'|'.$ms),
                    'startAt'=>$start,'endAt'=>$ms,'durationMs'=>$duration,
                    'worker'=>($before['activeWorker']??'')?:($old['assignee']??$actor->name),
                    'workerId'=>($before['activeWorkerId']??'')?:($old['assigneeId']??''),
                    'reason'=>$assigned?'reassigned':($state==='submitted'?'submitted':(($d['status']??'')!=='in_progress'?'closed':'paused'))]
                    + (isset($before['activeSlot']) ? ['slot' => $before['activeSlot']] : []);
                $w['totalMs']+=$duration;
            } elseif ($old) self::issue($w,$old,$ms,'جلسة سابقة بلا بداية صالحة؛ لم تُحتسب مدتها تلقائياً.',$actor);
            $w['activeStartedAt']=0;$w['activeWorker']='';$w['activeWorkerId']='';
        }
        if ($begin) {
            // Repair only after an explicit confirmed action. Never on GET or unrelated edit.
            if ($repair&&!$validStart) self::issue($w,$old,$ms,'بدأت جلسة جديدة بتأكيد الموظف؛ بداية الجلسة السابقة غير قابلة للحساب.',$actor);
            $w['activeStartedAt']=($repair&&$validStart)?$start:$ms;
            if ($slot !== null) $w['activeSlot'] = $slot;
            $w['activeWorker']=$d['assignee']??$actor->name;
            $w['activeWorkerId']=(string)$d['assigneeId'];
        }
        if (!$running) {$w['activeStartedAt']=0;$w['activeWorker']='';$w['activeWorkerId']='';unset($w['activeSlot']);}
        if ($old) self::applyShares($actor, $old, $d, $w, $ms);

        // An acknowledgement may leave a returned task in 'paused'; record it without starting.
        $known=array_column($old['workChat']??[],null,'id');$receiptId=null;
        foreach ($d['workChat']??[] as $message) {
            $id=$message['id']??'';
            if (is_string($id)&&str_starts_with($id,'MR49/receive/')&&!isset($known[$id])) $receiptId=$id;
        }
        if (($state==='received'&&$prior==='new')||$receiptId!==null||($prior==='new'&&$running)) {
            if (empty($before['receivedAt'])) $w['receivedAt']=$ms;
            $w['lastReceivedAt']=$ms;
            $w['receiptEvents']=is_array($before['receiptEvents']??null)?$before['receiptEvents']:[];
            $w['receiptEvents'][]=['id'=>$receiptId??'received-'.$d['id'].'-'.$ms,'at'=>$ms,'workerId'=>(string)($d['assigneeId']??'')];
        }
        if ($assigned && !in_array($state, ['submitted', 'finished'], true)) {
            unset($w['confirmedExecution']);
        }
        if ($state === 'finished' && ($old['followUp']['stage'] ?? '') === 'published'
            && ($d['followUp']['stage'] ?? '') === 'completed'
            && \App\Services\R34\CommandContext::permits(TaskFollowUp::COMMAND, (string) $d['id'])) {
            // Older submissions credited Marketing at approval. A direct handoff
            // earns that credit only when the Marketing recipient confirms publication.
            $flow = $old['followUp'];
            if (($flow['publishingDirect'] ?? false) === true) {
                $w['approvedExecutions'] = array_values(array_filter($w['approvedExecutions'] ?? [],
                    fn ($entry) => ($entry['employeeId'] ?? '') !== $flow['senderId']
                        || ($entry['department'] ?? '') !== SocialSubtaskFlow::MARKETING));
                $w['approvedExecutions'][] = self::executionSnapshot($old, $ms);
            }
            $w['finishedAt'] = $ms;
            self::creditPublishers($w, $old, $flow, publisherFinishes: true);
        } elseif ($state === 'finished' && ($old['socialFlow']['stage'] ?? '') === 'published'
            && ($d['socialFlow']['stage'] ?? '') === 'completed') {
            // Only the Marketing confirmation approves both contributions. No extra work session.
            self::creditPublishers($w, $old, $old['socialFlow'], publisherFinishes: false);
            $w['finishedAt'] = $ms;
            $w['confirmedExecution'] = self::executionSnapshot($old, $ms);
        } elseif ($state === 'submitted' && $prior !== 'submitted') {
            $w['finishedAt'] = $ms;
            $w['confirmedExecution'] = self::executionSnapshot($old, $ms);
        } elseif ($state === 'finished' && $prior === 'submitted' && empty($w['confirmedExecution'])) {
            // Older submitted tasks can still change department when approved.
            $w['confirmedExecution'] = self::executionSnapshot($old, self::epoch($before['finishedAt'] ?? null));
        }
        // Drop competing aliases after canonicalization; the audit log retains the original row.
        foreach (['active_started_at','activeSession','active_session','total_ms','totalSeconds','total_seconds'] as $key) unset($w[$key]);
        $w['clockVersion']='server-r7';$d['workTiming']=$w;
    }

    /** Marketing confirms all reports together. Credit each publisher once for this task. */
    private static function creditPublishers(array &$timing, array $task, array $flow, bool $publisherFinishes): void
    {
        $publishers = [];
        foreach ([...($flow['previousPublications'] ?? []), $flow] as $report) {
            $publishers[$report['publisherId']] = array_replace(self::executionSnapshot($task, self::epoch($report['publishedAt'])), [
                'department'=>SocialSubtaskFlow::PUBLISHING,
                'employeeId'=>$report['publisherId'], 'employeeName'=>$report['publisherName'],
            ]);
        }
        // For ordinary tasks the normal completion hook records the final publisher.
        // For marketing tasks it records the Marketing recipient instead.
        if ($publisherFinishes) {
            $timing['confirmedExecution'] = $publishers[$flow['publisherId']];
            unset($publishers[$flow['publisherId']]);
        }
        if (!$publishers) return;
        $other = array_filter($timing['approvedExecutions'] ?? [], fn ($row) =>
            ($row['department'] ?? '') !== SocialSubtaskFlow::PUBLISHING || !isset($publishers[$row['employeeId'] ?? '']));
        $timing['approvedExecutions'] = [...array_values($other), ...array_values($publishers)];
    }

    private static function executionSnapshot(array $task, ?int $completedAt): array
    {
        return [
            'employeeId' => (string) ($task['assigneeId'] ?? ''),
            'employeeName' => (string) ($task['assignee'] ?? ''),
            'department' => (string) ($task['department'] ?? ''),
            'title' => (string) ($task['title'] ?? ''),
            'customer' => (string) ($task['customer'] ?? ''),
            'taskNo' => (string) (($task['taskNo'] ?? '') ?: ($task['number'] ?? '')),
            'completedAt' => $completedAt,
        ];
    }

    public static function approvedExecution(array $task): bool
    {
        if (!empty($task['returnedForRevision'])) return false;
        $status = $task['status'] ?? '';
        $state = $task['employeeState'] ?? '';

        return ($status === 'in_progress' && $state === 'finished')
            || (in_array($status, self::APPROVED_STATUSES, true) && in_array($state, ['', 'finished'], true));
    }

    public static function recordApprovedExecution(?array $before, array &$after): void
    {
        if (!$before) return;
        $stage = $before['followUp']['stage'] ?? '';
        $command = null;
        if (\App\Services\R34\CommandContext::permits(TaskFollowUp::COMMAND, (string) $after['id'])) {
            $history = $after['history'] ?? [];
            $command = end($history)['command'] ?? null;
            if ($stage === 'delivered' && $command === 'request_changes') {
                // Reopen only this contribution, preserving all sessions and the
                // original delivery event. The next delivery records it again.
                $flow = $before['followUp'];
                $after['workTiming']['approvedExecutions'] = array_values(array_filter(
                    $after['workTiming']['approvedExecutions'] ?? [],
                    fn ($row) => ($row['employeeId'] ?? '') !== $flow['workerId']
                        || ($row['department'] ?? '') !== $flow['productionDepartment']));
                return;
            }
        }
        $wasApproved = self::approvedExecution($before);
        $isApproved = self::approvedExecution($after);
        if (\App\Services\R34\CommandContext::permits(TaskQueueTransfer::APPROVE_PUBLISHING, (string) $after['id'])) {
            $snapshot = self::completedSnapshot($before);
        } elseif ($command === 'request_review' && in_array($stage, ['routed', 'changes'], true)
            && in_array($after['followUp']['stage'] ?? '', ['delivered', 'review'], true)) {
            // The authenticated worker's handoff completes their contribution immediately.
            $snapshot = self::executionSnapshot($before, now()->getTimestampMs());
        } elseif ($stage === 'final' && $command === 'deliver'
            && in_array($after['followUp']['stage'] ?? '', ['delivered', 'review'], true)) {
            // A legacy final delivery still belongs to the original worker.
            $flow = $before['followUp'];
            $snapshot = self::executionSnapshot($before, self::epoch($flow['submittedAt'] ?? null));
            $snapshot['employeeId'] = $flow['workerId'] ?? '';
            $snapshot['employeeName'] = $flow['workerName'] ?? '';
            $snapshot['department'] = $flow['productionDepartment'] ?? $snapshot['department'];
        } else {
            if (!$wasApproved && !$isApproved) return;
            // A legacy approved phase is still available in the previous record when
            // the next assignment resets the current execution fields.
            $snapshot = self::completedSnapshot($wasApproved ? $before : $after);
        }
        $employeeId = $snapshot['employeeId'] ?? '';
        if ($employeeId === '') return;
        $records = $after['workTiming']['approvedExecutions'] ?? [];
        if (!is_array($records)) $records = [];
        if ($wasApproved && in_array($employeeId, array_column($records, 'employeeId'), true)) return;

        // An employee can be the submitter and publisher of the same approved task.
        $published = ($after['followUp']['stage'] ?? '') === 'completed' && !empty($after['followUp']['publishedAt']);
        $records = array_values(array_filter($records, fn ($row) => !empty($row['employeeId'])
            && ($row['employeeId'] !== $employeeId || ($published && ($row['department'] ?? '') !== $snapshot['department']))));
        $records[] = $snapshot;
        $after['workTiming']['approvedExecutions'] = $records;
    }

    public static function completedSnapshot(array $task): array
    {
        $timing = is_array($task['workTiming'] ?? null) ? $task['workTiming'] : [];
        $snapshot = $timing['confirmedExecution'] ?? null;
        if (is_array($snapshot) && ($timing['clockVersion'] ?? '') === 'server-r7') return $snapshot;

        $finishedAt = self::epoch($timing['finishedAt'] ?? null);
        $snapshot = self::executionSnapshot($task, $finishedAt ?? self::epoch($task['completedAt'] ?? $task['closedAt'] ?? null));
        $snapshot['employeeId'] = (string) (array_key_exists('assigneeId', $task) ? $task['assigneeId'] : ($task['employeeId'] ?? ''));
        $snapshot['department'] = ($task['followUpFromDepartment'] ?? '') ?: (($task['closedFromDepartment'] ?? '') ?: $snapshot['department']);

        if ($finishedAt !== null && ($timing['clockVersion'] ?? '') === 'server-r7' && is_array($timing['sessions'] ?? null)) {
            foreach ($timing['sessions'] as $session) {
                if (is_array($session) && ($session['reason'] ?? '') === 'submitted' && !empty($session['workerId'])
                    && self::epoch($session['endAt'] ?? null) === $finishedAt) {
                    $snapshot['employeeId'] = (string) $session['workerId'];
                    $snapshot['employeeName'] = (string) ($session['worker'] ?? '');
                    break;
                }
            }
        }

        return $snapshot;
    }
}
