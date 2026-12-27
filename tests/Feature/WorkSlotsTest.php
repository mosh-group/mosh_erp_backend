<?php

namespace Tests\Feature;

use App\Models\{AuditEvent, Employee, Setting, Task, User, WorkPresence};
use App\Support\DirectWorkBilling;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class WorkSlotsTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->travelTo(now()->setTime(10, 0));
        Setting::create(['id'=>'_direct_work_settings', 'version'=>1, 'value'=>['enabled'=>['التصميم'=>true]]]);
        Employee::create(['id'=>'worker', 'department'=>'التصميم',
            'data'=>['name'=>'worker', 'department'=>'التصميم', 'active'=>true]]);
        $worker = User::create(['id'=>'u-worker', 'name'=>'worker', 'username'=>'worker', 'employee_id'=>'worker',
            'role_id'=>'role_employee', 'department'=>'التصميم', 'active'=>true, 'is_root'=>false,
            'must_change'=>false, 'auth_version'=>1, 'password'=>'test-only-password',
            'data'=>['taskScope'=>'mine', 'moduleOverrides'=>[User::departmentApp('التصميم')=>[
                'view'=>true, 'details'=>true, 'status'=>true, 'edit'=>false, 'list'=>false,
            ]]]]);
        foreach (['A','B','C','D'] as $id) {
            Task::create(['id'=>$id, 'department'=>'التصميم', 'status'=>'in_progress', 'employee_id'=>'worker',
                'version'=>1, 'data'=>['title'=>'Task '.$id, 'department'=>'التصميم', 'status'=>'in_progress',
                    'assigneeId'=>'worker', 'assignee'=>'worker', 'employeeState'=>'received', 'workChat'=>[]]]);
        }
        $this->actingAs($worker)->withSession(['auth_version'=>1, 'last_activity'=>now()->getTimestamp()]);
    }

    private function task(string $id, ?string $slot): array
    {
        $patch = $slot === null ? ['employeeState'=>'paused'] : ['employeeState'=>'working', 'workTiming'=>['_slot'=>$slot]];
        return ['resource'=>'tasks', 'id'=>$id, 'action'=>'update', 'version'=>Task::findOrFail($id)->version, 'data'=>$patch];
    }

    private function presence(?array $order, array $patch = []): array
    {
        $presence = WorkPresence::find('id:worker');
        if ($order !== null) $patch['workOrder'] = $order;
        return ['resource'=>'work-presence', 'id'=>'id:worker', 'action'=>$presence ? 'update' : 'create',
            'data'=>$patch + ['mode'=>'active', 'noWork'=>false]] + ($presence ? ['version'=>$presence->version] : []);
    }

    private function commit(array $ops, ?string $key = null): TestResponse
    {
        return $this->postJson('/api/transactions', ['operations'=>$ops], ['Idempotency-Key'=>$key ?? (string) Str::uuid()]);
    }

    private function day(): array
    {
        return $this->getJson('/api/workday')->assertOk()->json('data.workday');
    }

    private static function elapsed(array $rows): int
    {
        return array_sum(array_column($rows, 'endAt')) - array_sum(array_column($rows, 'startAt'));
    }

    private function breakCommand(?array $slots = null): array
    {
        $op = $this->presence(null);
        $op['data'] = $slots === null ? ['breakCommand'=>'resume'] : ['breakCommand'=>'pause', 'breakSlots'=>$slots];
        return $op;
    }

    public function test_break_resumes_all_slots_in_order_and_excludes_the_break_from_execution(): void
    {
        $order = ['B','C','A'];
        $this->commit([$this->task('A','focus'), $this->task('B','back'), $this->task('C','back'),
            $this->presence($order)])->assertOk();
        $this->travel(2)->minutes();
        $day = $this->day();
        $this->assertTrue($day['breakSupported']);
        $this->assertSame($order, $day['workSlots']);
        $pause = $this->breakCommand($order);
        $response = $this->commit([$pause], 'break-once')->assertOk();
        $presence = collect($response->json('data.changes'))->firstWhere('resource', 'work-presence')['data'];
        $this->assertSame('break', $presence['mode']);
        $this->assertSame($order, $presence['breakSlots']);
        $this->travel(3)->minutes();
        $this->commit([$pause], 'break-once')->assertOk();
        $day = $this->day();
        $this->assertSame([], $day['workSlots']);
        $this->assertSame(['task','break'], array_column($day['activities'], 'kind'));
        $this->assertSame(180000, self::elapsed([$day['activities'][1]]));
        $this->assertSame(240000, self::elapsed($day['backgroundActivities']));
        foreach ($order as $id) {
            $task = Task::findOrFail($id)->data;
            $this->assertSame('paused', $task['employeeState']);
            $this->assertSame(120000, $task['workTiming']['totalMs']);
            $this->assertSame(0, $task['workTiming']['activeStartedAt']);
        }
        $resume = $this->breakCommand();
        $this->commit([$resume], 'resume-once')->assertOk();
        $this->travel(1)->minute();
        $this->commit([$resume], 'resume-once')->assertOk();
        $presence = WorkPresence::findOrFail('id:worker')->data;
        $this->assertSame('active', $presence['mode']);
        $this->assertEmpty($presence['breakSlots'] ?? []);
        $day = $this->day();
        $this->assertSame($order, $day['workSlots']);
        $this->assertSame(['task','break','task'], array_column($day['activities'], 'kind'));
        $this->assertSame(['B','B'], array_column($day['activities'], 'taskId'));
        $this->assertSame(180000, self::elapsed([$day['activities'][0], $day['activities'][2]]));
        $this->assertSame(360000, self::elapsed($day['backgroundActivities']));
        foreach ($order as $id) {
            $task = Task::findOrFail($id)->data;
            $this->assertSame('working', $task['employeeState']);
            $this->assertSame(now()->subMinute()->getTimestampMs(), $task['workTiming']['activeStartedAt']);
            $this->assertCount(1, $task['workTiming']['sessions']);
        }
    }

    public function test_stale_or_incomplete_break_cannot_pause_part_of_the_board(): void
    {
        $this->commit([$this->task('A', 'focus'), $this->presence(['A'])])->assertOk();
        $stale = $this->breakCommand(['A']);
        $this->commit([$this->task('B', 'back'), $this->presence(['A','B'])])->assertOk();
        $this->travel(1)->minute();
        $this->commit([$stale])->assertConflict();
        foreach ([['A'], ['B','A'], ['A','foreign'], ['A','A'], ['A','B','C','D']] as $invalid) {
            $response = $this->commit([$this->breakCommand($invalid)]);
            $this->assertContains($response->status(), [409,422]);
        }
        $this->assertSame(['A','B'], $this->day()['workSlots']);
        $this->assertSame('active', WorkPresence::findOrFail('id:worker')->data['mode']);
        $this->commit([$this->breakCommand(['A','B'])])->assertOk();
        // A second tab cannot silently drop the reserved order or start an unrelated task.
        $this->commit([$this->presence(null)])->assertConflict();
        $this->commit([$this->task('C', 'focus')])->assertUnprocessable();
        $this->assertSame(['A','B'], WorkPresence::findOrFail('id:worker')->data['breakSlots']);
        $this->assertSame([], $this->day()['workSlots']);
        $this->travel(1)->minute();
        $this->commit([$this->breakCommand()])->assertOk();
        $this->commit([$this->breakCommand()])->assertConflict();
        $this->assertSame(['A','B'], $this->day()['workSlots']);
    }

    public function test_resume_skips_reassigned_primary_and_promotes_the_next_slot(): void
    {
        $this->commit([$this->task('A','focus'), $this->task('B','back'), $this->presence(['A','B'])])->assertOk();
        $this->travel(1)->minute();
        $this->assertSame(['A','B'], $this->day()['workSlots']);
        $this->commit([$this->breakCommand(['A','B'])])->assertOk();
        Employee::create(['id'=>'other', 'department'=>'التصميم', 'data'=>['name'=>'other', 'department'=>'التصميم', 'active'=>true]]);
        $task = Task::findOrFail('A');
        $task->update(['employee_id'=>'other', 'version'=>$task->version + 1, 'data'=>[
            'assigneeId'=>'other', 'assignee'=>'other', 'employeeState'=>'received',
        ] + $task->data]);
        $this->travel(1)->minute();
        $this->commit([$this->breakCommand()])->assertOk();
        $this->assertSame(['B'], $this->day()['workSlots']);
        $this->assertSame('received', $task->fresh()->data['employeeState']);
        $this->assertSame('focus', Task::findOrFail('B')->data['workTiming']['activeSlot']);
    }

    public function test_empty_break_returns_to_active_without_starting_any_task(): void
    {
        $this->commit([$this->presence(null)])->assertOk();
        $this->assertSame([], $this->day()['workSlots']);
        $this->commit([$this->breakCommand([])])->assertOk();
        $this->travel(1)->minute();
        $this->commit([$this->breakCommand()])->assertOk();
        $day = $this->day();
        $this->assertSame([], $day['workSlots']);
        $this->assertSame(['break'], array_column($day['activities'], 'kind'));
        $this->assertSame(60000, self::elapsed($day['activities']));
        $this->assertSame('active', WorkPresence::findOrFail('id:worker')->data['mode']);
    }

    public function test_start_answers_survive_reordering_and_breaks_and_bill_once_at_completion(): void
    {
        $this->commit([$this->task('A', 'focus'), $this->presence(['A'])])->assertOk();
        $this->commit([$this->presence(['A','@direct'], ['directWork'=>true, 'directWorkTitle'=>'Comments',
            'directWorkAssignedBy'=>' Lead ', 'directWorkBillable'=>true])])->assertOk();
        $this->travel(1)->minute();
        $order = ['@direct','A'];
        $this->commit([$this->presence($order)])->assertOk();
        $this->travel(1)->minute();
        $this->commit([$this->breakCommand($order)])->assertOk();
        $this->travel(3)->minutes();
        $held = WorkPresence::findOrFail('id:worker')->data;
        $this->assertSame('Lead', $held['directWorkAssignedBy']);
        $this->assertTrue($held['directWorkBillable']);
        $this->commit([$this->presence(null, ['mode'=>'off', 'directWorkBillable'=>false,
            'directWorkDetails'=>['description'=>'Replied']])])->assertUnprocessable();
        $this->commit([$this->breakCommand()])->assertOk();
        $this->assertSame($order, $this->day()['workSlots']);
        $this->travel(1)->minute();
        $reviews = Setting::whereBetween('id', [DirectWorkBilling::PREFIX.'0', DirectWorkBilling::PREFIX.'g']);
        $this->assertFalse($reviews->exists());
        $finish = $this->presence(['A'], ['directWork'=>false, 'directWorkDetails'=>['description'=>' Replied ']]);
        foreach ([1, 2] as $attempt) $this->commit([$finish], 'finish-direct-once')->assertOk();
        $review = $reviews->sole()->value;
        $this->assertSame('Lead', $review['assignedBy']);
        $this->assertSame('Replied', $review['description']);
        $this->assertSame(180000, $review['durationMs']);
        $event = AuditEvent::where('resource','work-presence')->whereNotNull('after_data->directWorkDetails')->sole();
        $this->assertSame(['description'=>'Replied', 'assignedBy'=>'Lead', 'billable'=>true], $event->after_data['directWorkDetails']);
        $closed = WorkPresence::findOrFail('id:worker')->data;
        foreach (['directWorkAssignedBy','directWorkBillable','directWorkTitle','directWorkDetails'] as $key) {
            $this->assertArrayNotHasKey($key, $closed);
        }
    }

    public function test_background_side_task_survives_break_without_early_billing_or_charging_break_time(): void
    {
        $this->commit([$this->task('A', 'focus'), $this->presence(['A'])])->assertOk();
        $order = ['A','@direct'];
        $this->commit([$this->presence($order, ['directWork'=>true, 'directWorkTitle'=>'Comments'])])->assertOk();
        $this->travel(1)->minute();
        $this->assertSame($order, $this->day()['workSlots']);
        $this->commit([$this->breakCommand($order)])->assertOk();
        $this->travel(3)->minutes();
        $presence = WorkPresence::findOrFail('id:worker')->data;
        $this->assertFalse($presence['directWork']);
        $this->assertSame('Comments', $presence['directWorkTitle']);
        $this->assertSame($order, $presence['breakSlots']);
        $this->assertSame(0, AuditEvent::where('resource','work-presence')->whereNotNull('after_data->directWorkDetails')->count());
        $this->assertSame([], $this->day()['workSlots']);
        $this->commit([$this->breakCommand()])->assertOk();
        $this->assertTrue(WorkPresence::findOrFail('id:worker')->data['directWork']);
        $this->assertSame($order, $this->day()['workSlots']);
        $this->travel(2)->minutes();
        $this->commit([$this->presence(null, ['directWork'=>false, 'directWorkDetails'=>[
            'description'=>'Replied to comments', 'assignedBy'=>'Lead', 'billable'=>true,
        ]])])->assertOk();
        $day = $this->day();
        $this->assertSame(['A'], $day['workSlots']);
        $this->assertSame(['direct','direct'], array_column($day['backgroundActivities'], 'kind'));
        $this->assertSame(180000, self::elapsed($day['backgroundActivities']));
        $this->assertSame(1, AuditEvent::where('resource','work-presence')->whereNotNull('after_data->directWorkDetails')->count());
        $review = Setting::whereBetween('id', [DirectWorkBilling::PREFIX.'0', DirectWorkBilling::PREFIX.'g'])->sole()->value;
        $this->assertSame(180000, $review['durationMs']);
    }

    public function test_ending_day_during_second_break_closes_side_task_once_and_only_for_worked_time(): void
    {
        $this->commit([$this->presence(null)])->assertOk();
        $order = ['@direct'];
        $this->commit([$this->presence($order, ['directWork'=>true, 'directWorkTitle'=>'Comments'])])->assertOk();
        $start = now()->getTimestampMs();
        $this->travel(1)->minute();
        $this->assertSame($order, $this->day()['workSlots']);
        $this->commit([$this->breakCommand($order)])->assertOk();
        $this->travel(2)->minutes();
        $this->commit([$this->breakCommand()])->assertOk();
        $this->travel(1)->minute();
        $this->assertSame($order, $this->day()['workSlots']);
        $end = now()->getTimestampMs();
        $this->commit([$this->breakCommand($order)])->assertOk();
        $this->travel(3)->minutes();
        $finish = $this->presence(null, ['mode'=>'off', 'directWork'=>false, 'directWorkDetails'=>[
            'description'=>'Replied to comments', 'assignedBy'=>'Lead', 'billable'=>true,
        ]]);
        $this->commit([$finish])->assertOk();
        $day = $this->day();
        $this->assertSame([], $day['workSlots']);
        $this->assertSame(['direct','break','direct','break'], array_column($day['activities'], 'kind'));
        $this->assertSame(120000, self::elapsed([$day['activities'][0], $day['activities'][2]]));
        $this->assertSame('Replied to comments', $day['activities'][2]['description']);
        $this->assertSame('off', WorkPresence::findOrFail('id:worker')->data['mode']);
        $review = Setting::whereBetween('id', [DirectWorkBilling::PREFIX.'0', DirectWorkBilling::PREFIX.'g'])->sole()->value;
        $this->assertSame($start, $review['startedAt']);
        $this->assertSame($end, $review['endedAt']);
        $this->assertSame(120000, $review['durationMs']);
    }

    public function test_clients_cannot_supply_or_overwrite_direct_work_break_totals(): void
    {
        $this->commit([$this->presence(null)])->assertOk();
        $this->commit([$this->presence(['@direct'], ['directWork'=>true, 'directWorkTitle'=>'Comments'])])->assertOk();
        $this->travel(1)->minute();
        $this->assertSame(['@direct'], $this->day()['workSlots']);
        $this->commit([$this->breakCommand(['@direct'])])->assertOk();
        $this->travel(1)->minute();
        $this->commit([$this->breakCommand()])->assertOk();
        foreach (['directWorkFirstAt', 'directWorkElapsedMs'] as $field) {
            $this->commit([$this->presence(null, [$field=>123])])->assertUnprocessable();
        }
        $presence = WorkPresence::findOrFail('id:worker')->data;
        $this->assertSame(now()->subMinutes(2)->getTimestampMs(), $presence['directWorkFirstAt']);
        $this->assertSame(60000, $presence['directWorkElapsedMs']);
    }

    public function test_start_pause_reorder_and_automatic_promotion_keep_one_primary_clock(): void
    {
        $this->assertSame([], $this->day()['workSlots']);
        $this->commit([$this->task('A', 'focus'), $this->presence(['A'])])->assertOk();
        $this->assertSame(['A'], $this->day()['workSlots']);
        $this->travel(1)->minute();
        $this->commit([$this->task('B', 'back'), $this->presence(['A','B'])])->assertOk();
        $this->travel(1)->minute();
        $this->commit([$this->task('C', 'back'), $this->presence(['A','B','C'])])->assertOk();
        $this->commit([$this->task('D', 'focus')])->assertUnprocessable();
        $this->assertSame('received', Task::findOrFail('D')->data['employeeState']);
        $this->travel(1)->minute();
        $ops = [$this->presence(['B','A','C'])];
        foreach ([1, 2] as $_) $this->commit($ops, 'reorder-once')->assertOk();
        $day = $this->day();
        $this->assertSame(['B','A','C'], $day['workSlots']);
        $this->assertSame(['A','B'], array_column($day['activities'], 'taskId'));
        $this->assertTrue($day['activities'][1]['open']);
        $this->assertArrayNotHasKey('workOrder', WorkPresence::findOrFail('id:worker')->data);
        $this->travel(1)->minute();
        $this->commit([$this->task('B', null)])->assertOk();
        $this->assertSame(['A','C'], $this->day()['workSlots']);
        $this->travel(1)->minute();
        $this->commit([$this->task('A', null)])->assertOk();
        $this->assertSame(['C'], $this->day()['workSlots']);
        $this->travel(1)->minute();
        $this->commit([$this->task('C', null)])->assertOk();
        $day = $this->day();
        $this->assertSame([], $day['workSlots']);
        $this->assertSame(['A','B','A','C'], array_column($day['activities'], 'taskId'));
        $this->assertSame(['B','C','A'], array_column($day['backgroundActivities'], 'taskId'));
        $this->assertSame(360000, self::elapsed($day['activities']));
        $this->assertSame(360000, self::elapsed($day['backgroundActivities']));
        foreach (['A'=>5, 'B'=>3, 'C'=>4] as $id => $elapsed) {
            $clock = Task::findOrFail($id)->data['workTiming'];
            $this->assertSame($elapsed * 60000, $clock['totalMs']);
            $this->assertCount(1, $clock['sessions']);
        }
    }

    public function test_stale_order_rolls_back_start_and_rejects_duplicate_unknown_or_foreign_ids(): void
    {
        $this->commit([$this->task('A', 'focus'), $this->presence(['A'])])->assertOk();
        $this->commit([$this->task('B', 'back'), $this->presence(['A'])])->assertConflict();
        $this->assertSame('received', Task::findOrFail('B')->data['employeeState']);
        $this->commit([$this->presence(['A','A'])])->assertUnprocessable();
        $this->commit([$this->presence(['@direct'])])->assertConflict();
        $this->commit([$this->presence(['foreign'])])->assertConflict();
        $this->commit([$this->presence([])])->assertConflict();
        $this->assertSame(['A'], $this->day()['workSlots']);
    }

    public function test_direct_is_one_of_three_and_closing_records_one_note_across_role_changes(): void
    {
        $this->commit([$this->task('A', 'focus'), $this->presence(['A'])])->assertOk();
        $this->travel(1)->minute();
        $order = ['A','@direct'];
        $this->commit([$this->presence($order, ['directWork'=>true])])->assertUnprocessable();
        $this->commit([$this->presence($order, ['directWork'=>true,'directWorkTitle'=>' Reply to comments '])])->assertOk();
        $this->assertSame($order, $this->day()['workSlots']);
        $this->travel(1)->minute();
        $this->commit([$this->task('B', 'back'), $this->presence(['@direct','A','B'])])->assertOk();
        $this->commit([$this->task('C', 'back')])->assertUnprocessable();
        $this->assertSame(['@direct','A','B'], $this->day()['workSlots']);
        $this->commit([$this->presence(null, ['directWorkTitle'=>'Forged'])])->assertUnprocessable();
        $this->travel(1)->minute();
        $this->commit([$this->presence(null, ['directWork'=>false])])->assertUnprocessable();
        $this->commit([$this->presence(null, ['directWork'=>false, 'directWorkDetails'=>[
            'description'=>'Replied to comments', 'assignedBy'=>'Lead', 'billable'=>true,
        ]])])->assertOk();
        $day = $this->day();
        $this->assertSame(['A','B'], $day['workSlots']);
        $this->assertSame(180000, self::elapsed($day['activities']));
        $front = collect($day['activities'])->firstWhere('kind', 'direct');
        $back = collect($day['backgroundActivities'])->firstWhere('kind', 'direct');
        $this->assertSame($front['id'], $back['id']);
        $this->assertSame('Reply to comments', $front['directWorkTitle']);
        $this->assertSame('Replied to comments', $back['description']);
        $this->assertSame(120000, self::elapsed([$front, $back]));
        $review = Setting::findOrFail(DirectWorkBilling::PREFIX.hash('sha256', $front['id']))->value;
        $this->assertSame(120000, $review['endedAt'] - $review['startedAt']);
        $this->assertSame(1, AuditEvent::where('resource','work-presence')->whereNotNull('after_data->directWorkDetails')->count());
    }

    public function test_sole_direct_work_is_primary_until_another_slot_takes_focus(): void
    {
        $this->commit([$this->presence(null)])->assertOk();
        $this->commit([$this->presence(['@direct'], ['directWork'=>true, 'directWorkTitle'=>'Comments'])])->assertOk();
        $this->travel(1)->minute();
        $day = $this->day();
        $this->assertSame(['@direct'], $day['workSlots']);
        $this->assertSame(['direct'], array_column($day['activities'], 'kind'));
        $this->assertSame(60000, self::elapsed($day['activities']));
        $this->assertSame([], $day['backgroundActivities']);
        $this->commit([$this->task('A', 'focus'), $this->presence(['A','@direct'])])->assertOk();
        $this->travel(1)->minute();
        $this->commit([$this->task('A', null)])->assertOk();
        $day = $this->day();
        $this->assertSame(['@direct'], $day['workSlots']);
        $this->assertSame(['direct','task','direct'], array_column($day['activities'], 'kind'));
        $this->assertSame(120000, self::elapsed($day['activities']));
        $this->assertSame(60000, self::elapsed($day['backgroundActivities']));
    }

    public function test_reorder_before_midnight_applies_to_both_days_without_stray_segments(): void
    {
        $this->travelTo(now()->setTime(23, 57));
        $this->withSession(['last_activity'=>now()->getTimestamp()]);
        $date = now()->toDateString();
        $this->commit([$this->task('A', 'focus'), $this->presence(['A'])])->assertOk();
        $this->travel(1)->minute();
        $this->commit([$this->task('B', 'back'), $this->presence(['A','B'])])->assertOk();
        $this->travel(1)->minute();
        $this->commit([$this->presence(['B','A'])])->assertOk();
        $this->travel(2)->minutes();
        $day = $this->day();
        $this->assertSame(['B','A'], $day['workSlots']);
        $this->assertSame(['B'], array_column($day['activities'], 'taskId'));
        $this->assertSame(['A'], array_column($day['backgroundActivities'], 'taskId'));
        $this->commit([$this->presence(['A','B'])])->assertOk();
        $past = $this->getJson('/api/workday?date='.$date)->assertOk()->json('data.workday');
        $this->assertSame([], $past['workSlots']);
        $this->assertSame(['A','B'], array_column($past['activities'], 'taskId'));
        $this->assertSame(['B','A'], array_column($past['backgroundActivities'], 'taskId'));
    }

    public function test_explicit_repair_while_another_task_runs_never_backfills_missing_time(): void
    {
        $this->commit([$this->task('A', 'focus'), $this->presence(['A'])])->assertOk();
        $this->travel(1)->minute();
        $task = Task::findOrFail('B');
        $task->update(['data'=>['employeeState'=>'working', 'workTiming'=>[
            'activeWorkerId'=>'worker', 'activeStartedAt'=>0, 'totalMs'=>45000,
        ]] + $task->data]);
        $repair = $this->task('B', 'back');
        $repair['data']['workTiming']['_command'] = 'repair_missing';
        $this->commit([$repair, $this->presence(['A','B'])])->assertOk();
        $this->assertSame(['A','B'], $this->day()['workSlots']);
        $this->travel(1)->minute();
        $this->commit([$this->task('B', null)])->assertOk();
        $this->assertSame(105000, $task->fresh()->data['workTiming']['totalMs']);
        $this->assertSame(60000, self::elapsed($this->day()['backgroundActivities']));
    }

    public function test_unmarked_legacy_overlap_is_still_reported_for_review(): void
    {
        foreach (Task::whereIn('id', ['A','B'])->get() as $task) {
            $task->update(['data'=>['employeeState'=>'working', 'workTiming'=>[
                'activeWorkerId'=>'worker', 'activeStartedAt'=>now()->subMinute()->getTimestampMs(),
            ]] + $task->data]);
        }
        $day = $this->day();
        $this->assertCount(2, $day['activities']);
        $this->assertSame([], $day['backgroundActivities']);
    }
}
