<?php

namespace Tests\Feature;

use App\Models\{Employee, Task, User, WorkPresence};
use App\Support\{Audit, LongPrimaryWork, TaskExecutionClock, WorkdayReport};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class LongPrimaryWorkTest extends TestCase
{
    use RefreshDatabase;

    private const H = 3600000;
    private int $start;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setTime(22, 0));
        $this->start = now()->getTimestampMs();
        foreach (['a','b'] as $id) Employee::create(['id'=>$id, 'data'=>['name'=>$id]]);
    }

    private function task(string $id, ?string $slot, array $data = []): Task
    {
        $data += ['title'=>'Task '.$id, 'assigneeId'=>'a', 'status'=>'in_progress', 'employeeState'=>'working',
            'workTiming'=>['activeStartedAt'=>$this->start,'activeWorkerId'=>'a','activeSlot'=>$slot]];
        return Task::create(['id'=>$id, 'employee_id'=>$data['assigneeId'], 'data'=>$data]);
    }

    private function order(array $ids, int $hour): void
    {
        $this->travelTo(now()->setTimestamp(intdiv($this->start + $hour * self::H, 1000)));
        Audit::record(null, 'tasks', 'work-presence', 'id:a', 'update', null, [
            'employeeId'=>'a', 'mode'=>'active', 'workOrder'=>$ids, 'updatedAt'=>now()->getTimestampMs(),
        ]);
    }

    public function test_crosses_limit_once_after_midnight_with_exclusive_upper_date_filter(): void
    {
        $task = $this->task('A', 'focus');
        $before = $task->refresh()->getRawOriginal();
        $at = $this->start + 8*self::H;
        $this->assertSame([], LongPrimaryWork::periods(['a'], $at));
        $this->assertSame([], LongPrimaryWork::periods(['b'], $at+1));
        $this->assertSame([], LongPrimaryWork::periods(['a'], $at+1, null, $at+1));
        $this->assertSame([], LongPrimaryWork::periods(['a'], $at+2, $at+2));
        $periods = LongPrimaryWork::periods(['a'], $at+1, $at+1, $at+2);
        $this->assertSame([['employeeId'=>'a','taskId'=>'A','title'=>'Task A',
            'startAt'=>$this->start,'endAt'=>$at+1,'open'=>true]], $periods);
        $this->assertSame($before, $task->refresh()->getRawOriginal());
    }

    public function test_background_switch_does_not_sum_five_and_four_hours_or_reset_for_reordering_only_backgrounds(): void
    {
        $this->task('A','focus');
        $this->task('B','back');
        $this->task('C','back');
        $this->order(['A','B','C'], 0);
        $this->order(['B','A','C'], 5);
        $this->order(['A','B','C'], 6);
        $this->order(['A','C','B'], 7);
        $now = $this->start + 10*self::H;
        $this->assertSame([], LongPrimaryWork::periods(['a'], $now));
        $this->assertSame([], LongPrimaryWork::periods(['a'], $now + 4*self::H));
        $rows = LongPrimaryWork::periods(['a'], $now + 4*self::H + 1);
        $this->assertCount(1, $rows);
        $this->assertSame('A', $rows[0]['taskId']);
        $this->assertSame($this->start + 6*self::H, $rows[0]['startAt']);
    }

    public function test_pause_and_handoff_keep_independent_periods_under_the_original_worker(): void
    {
        $start = $this->start;
        $this->travel(26)->hours();
        $this->task('A', null, ['assigneeId'=>'b','employeeState'=>'received','workTiming'=>[
            'totalMs'=>24*self::H,
            'sessions'=>[
                ['workerId'=>'a','slot'=>'focus','startAt'=>$start,'endAt'=>$start + 5*self::H],
                ['workerId'=>'a','slot'=>'focus','startAt'=>$start + 5*self::H,'endAt'=>$start + 9*self::H],
                ['workerId'=>'a','slot'=>'back','startAt'=>$start + 10*self::H,'endAt'=>$start + 25*self::H],
            ],
        ]]);
        $this->task('B', null, ['employeeState'=>'paused','workTiming'=>['sessions'=>[
            ['workerId'=>'a','slot'=>'focus','startAt'=>$start + 10*self::H,'endAt'=>$start + 16*self::H],
        ]]]);
        $now = now()->getTimestampMs();
        $rows = LongPrimaryWork::periods(['a'], $now, $start + 24*self::H + 1);
        $this->assertSame([['employeeId'=>'a','taskId'=>'A','title'=>'Task A',
            'startAt'=>$start + 16*self::H,'endAt'=>$start + 25*self::H,'open'=>false]], $rows);
        $this->assertSame([], LongPrimaryWork::periods(['b'], $now));
    }

    public function test_direct_occupies_the_primary_slot_and_production_share_counts_only_its_own_worker(): void
    {
        $start = $this->start;
        $this->task('team', null, ['employeeState'=>'new','workTiming'=>[],
            'socialFlow'=>['stage'=>'production', 'pendingProductionIds'=>['a','b'],
                'productionTimers'=>[
                    'a'=>['state'=>'working','activeStartedAt'=>$start,'activeSlot'=>'focus'],
                    'b'=>['state'=>'working','activeStartedAt'=>$start + self::H,'activeSlot'=>'focus'],
                ]]]);
        $direct = ['id'=>'id:a','employeeId'=>'a','mode'=>'active','directWork'=>true,
            'directWorkTitle'=>'Comments','directWorkAt'=>$start];
        $p = WorkPresence::create(['id'=>'id:a','employee_id'=>'a','data'=>$direct]);
        $this->order(['@direct','team'], 0);
        $this->travel(9)->hours();
        $now = now()->getTimestampMs();
        $rows = LongPrimaryWork::periods(['a','b'], $now);
        $this->assertSame([['employeeId'=>'a','taskId'=>'','title'=>'Comments',
            'startAt'=>$start,'endAt'=>$now,'open'=>true]], $rows);
        $after = ['employeeId'=>'a','mode'=>'active','directWork'=>false,'updatedAt'=>$now];
        $p->update(['data'=>$after]);
        Audit::record(null, 'tasks', 'work-presence', 'id:a', 'update', $direct, $after);
        $rows = LongPrimaryWork::periods(['a','b'], $now + 1);
        $this->assertSame(['','team'], array_column($rows, 'taskId'));
        $this->assertSame([false,true], array_column($rows, 'open'));
        $this->assertSame(['a','b'], array_column($rows, 'employeeId'));
    }

    public function test_older_open_stretch_keeps_earlier_interruption_and_never_changes_daily_accounting(): void
    {
        $task = $this->task('old', 'focus');
        $this->travel(2)->hours();
        $this->task('brief', null, ['employeeState'=>'paused','workTiming'=>['sessions'=>[
            ['workerId'=>'a','slot'=>'focus','startAt'=>$this->start+self::H,'endAt'=>$this->start+2*self::H],
        ]]]);
        $this->travel(72)->hours();
        $now = now()->getTimestampMs();
        $since = $now - 24*self::H;
        $this->assertSame([], LongPrimaryWork::periods(['a'], $now, $since));
        $rows = LongPrimaryWork::periods(['a'], $now, $since, null, true);
        $this->assertCount(1, $rows);
        $this->assertSame($this->start + 2*self::H, $rows[0]['startAt']);
        $day = WorkdayReport::assemble(['id'=>'a'], now()->toDateString(), config('app.timezone'), $now,
            [], [$task->document()], [], []);
        $this->assertSame([], $day['activities']);
        $this->assertNotEmpty($day['issues']);
    }

    public function test_audited_close_after_24h_remains_reviewable_but_is_not_booked_as_credit(): void
    {
        $task = $this->task('old', 'focus')->refresh();
        $before = $task->document();
        $this->travel(26)->hours();
        $now = now()->getTimestampMs();
        $after = array_replace($before, ['employeeState'=>'paused']);
        TaskExecutionClock::apply(new User(['id'=>'actor']), $before, $after);
        $task->update(['data'=>$after, 'version'=>2]);
        $this->assertSame([], LongPrimaryWork::periods(['a'], $now));
        Audit::record(null, 'tasks', 'tasks', 'old', 'update', $before, $task->refresh()->document());
        $this->assertSame([['employeeId'=>'a','taskId'=>'old','title'=>'Task old',
            'startAt'=>$this->start,'endAt'=>$now,'open'=>false]], LongPrimaryWork::periods(['a'], $now));
        $this->assertSame([], $task->refresh()->data['workTiming']['sessions']);
        $this->assertSame(0, $task->data['workTiming']['totalMs']);
    }

    public function test_report_replays_old_order_before_a_recent_promotion_and_ignores_stale_archived_clocks(): void
    {
        $this->task('A','focus');
        $this->task('B','back');
        $this->task('C','focus', ['archivedAt'=>$this->start]);
        $this->task('D','focus', ['deletedAt'=>$this->start]);
        $this->order(['@direct','B','A'], 24);
        $this->travel(51)->hours();
        $promoted = now()->getTimestampMs();
        Audit::record(null, 'tasks', 'work-presence', 'id:a', 'update', [
            'employeeId'=>'a','mode'=>'active','directWork'=>true,
            'directWorkTitle'=>'Comments','directWorkAt'=>$this->start,
        ], ['employeeId'=>'a','mode'=>'active','directWork'=>false,'updatedAt'=>$promoted]);
        $rows = LongPrimaryWork::periods(['a'], $promoted + 9*self::H, $promoted - self::H);
        $this->assertCount(1, $rows);
        $this->assertSame('B', $rows[0]['taskId']);
        $this->assertSame($promoted, $rows[0]['startAt']);
    }

    public function test_ambiguous_overlap_and_incomplete_clocks_never_accuse_the_worker(): void
    {
        $this->task('A', null);
        $this->task('B', null);
        $this->task('C', null, ['assigneeId'=>'b','workTiming'=>['totalMs'=>10*self::H]]);
        $this->assertSame([], LongPrimaryWork::periods(['a','b'], $this->start + 9*self::H));
    }
}
