<?php

namespace App\Support;

use App\Models\{Task, User, WorkPresence};
use App\Services\R34\CommandContext;
use Illuminate\Support\Facades\Validator;

/** One employee, one transaction and one server timestamp across all clocks. */
final class WorkBreak
{
    public const RESUME = 'resume-work-break';

    private function __construct(
        public readonly bool $pausing,
        public readonly array $slots,
        public readonly int $at,
    ) {}

    /** Called under the same business lock and idempotency key as other board actions. */
    public static function change(User $actor, array $op, string $tx): array
    {
        $worker = (string) $actor->employee_id;
        $id = $op['id'] ?? null;
        abort_unless($worker !== '' && is_string($id) && $op['action'] === 'update', 422);
        $record = WorkPresence::find($id);
        abort_unless($record && (string) $record->employee_id === $worker, 403);
        abort_unless($record->version === (int) ($op['version'] ?? 0), 409, 'تغيّرت حالة العمل. حدّث اللوحة.');
        $data = $op['data'];
        $pause = $data['breakCommand'] === 'pause';
        Validator::make($op, [
            'data' => $pause ? 'array:breakCommand,breakSlots' : 'array:breakCommand',
            'data.breakCommand' => 'required|string|in:pause,resume',
            'data.breakSlots' => $pause ? 'present|array|list|max:3' : 'missing',
            'data.breakSlots.*' => 'required|string|max:190|distinct:strict',
        ])->validate();
        $old = $record->document();
        abort_unless($pause ? $old['mode'] === 'active' : ($old['mode'] === 'break' && isset($old['breakSlots'])),
            409, 'تغيّرت حالة الاستراحة. حدّث اللوحة.');
        $slots = $pause ? $data['breakSlots'] : $old['breakSlots'];
        // Validate the entire active set, including shares and a side assignment.
        // Before resuming there must be no intervening active clock.
        WorkSlots::validateOrder($actor, ['workOrder'=>$pause ? $slots : []] + $old);
        if ($pause && count($slots) > 1) {
            $day = WorkdayReport::forUser($actor, now(config('app.timezone'))->toDateString());
            $order = $day['workSlots'] ?? [];
            // A historical clock issue may exclude a task from today's report.
            if (count($order) === count($slots)) {
                abort_unless($slots === $order, 409, 'تغيّر ترتيب المهام. حدّث اللوحة.');
            }
        }
        $transition = new self($pause, $slots, now()->getTimestampMs());
        $apply = fn () => $transition->move($actor, $op, $tx);
        return $pause ? $apply() : CommandContext::run(self::RESUME, $worker, $apply);
    }

    private function move(User $actor, array $op, string $tx): array
    {
        $worker = (string) $actor->employee_id;
        $changes = $order = [];
        foreach ($this->slots as $id) {
            if ($id === WorkSlots::DIRECT) {
                $order[] = $id;
                continue;
            }
            $task = Task::find($id)?->document();
            $patch = null;
            $share = false;
            if (($task['status'] ?? '') === 'in_progress' && empty($task['archivedAt']) && empty($task['deletedAt'])) {
                $slot = $order ? 'back' : 'focus';
                $share = SocialSubtaskFlow::productionMember($actor, $task);
                if ($share) {
                    $patch = SocialSubtaskFlow::breakShare($actor, $task, $this->pausing, $slot);
                } elseif ((string) ($task['assigneeId'] ?? '') === $worker
                    && ($task['employeeState'] ?? '') === ($this->pausing ? 'working' : 'paused')
                    && ($this->pausing || RecordAccess::canChangeTaskState($actor, $task))) {
                    $patch = $this->pausing ? ['employeeState'=>'paused']
                        : ['employeeState'=>'working', 'workTiming'=>['_slot'=>$slot]];
                }
            }
            if (!$patch) {
                // Don't reclaim a task returned, delivered or reassigned during a break.
                abort_if($this->pausing, 409, 'تغيّرت مهامك قبل بدء الاستراحة. حدّث اللوحة.');
                continue;
            }
            $update = fn () => Records::change($actor, [
                'resource'=>'tasks', 'id'=>$id, 'action'=>'update', 'version'=>$task['_version'], 'data'=>$patch,
            ], $tx, $this);
            $changes[] = $share ? CommandContext::run(SocialSubtaskFlow::COMMAND, $id, $update) : $update();
            $order[] = $id;
        }
        $op['data'] = [
            'mode'=>$this->pausing ? 'break' : 'active', 'noWork'=>false, 'pausedTaskId'=>'',
            'directWork'=>!$this->pausing && in_array(WorkSlots::DIRECT, $order, true),
            'workOrder'=>$this->pausing ? [] : $order,
        ];
        $changes[] = Records::change($actor, $op, $tx, $this);
        return $changes;
    }
}
