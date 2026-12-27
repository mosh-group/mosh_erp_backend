<?php

namespace Tests\Feature;

use App\Models\{Employee, Task, User, WorkPresence};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

final class LongPrimaryReportTest extends TestCase
{
    use RefreshDatabase;

    private const REPORT = '/api/r24/admin/reports?type=long-primary';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        config(['app.timezone' => 'Asia/Damascus']);
        $this->travelTo(Carbon::parse('2026-09-29T08:01:02+03:00'));
        foreach (['A' => 'التصميم', 'B' => 'التصوير'] as $id => $dept) {
            Employee::create(['id' => $id, 'department' => $dept, 'version' => 1,
                'data' => ['name' => 'Worker '.$id, 'department' => $dept, 'active' => true]]);
        }
        $this->signIn(true);
    }

    private function signIn(bool $root): void
    {
        $id = $root ? 'root' : 'manager';
        $user = User::create(['id' => $id, 'name' => $id, 'username' => 'report_'.$id,
            'role_id' => $root ? 'app_programmer' : 'role_manager', 'is_root' => $root, 'department' => 'التصميم',
            'password' => 'Test-only-password-123!', 'active' => true, 'must_change' => false,
            'auth_version' => 1, 'version' => 1, 'data' => ['moduleOverrides' => [
                'admin' => ['reports' => false], 'design' => ['reports' => true]]]]);
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'last_activity' => time()]);
    }

    private function task(string $id, string $assignee, array $timing, bool $open = false): void
    {
        $dept = $assignee === 'A' ? 'التصميم' : 'التصوير';
        Task::create(['id' => $id, 'department' => $dept, 'employee_id' => $assignee,
            'status' => 'in_progress', 'version' => 1, 'data' => [
                'title' => 'Task '.$id, 'taskNo' => 'TASK/'.$id, 'department' => $dept,
                'status' => 'in_progress', 'employeeState' => $open ? 'working' : 'paused',
                'assigneeId' => $assignee, 'workTiming' => $timing]]);
    }

    public function test_report_excludes_exactly_eight_hours_and_shows_the_first_extra_millisecond(): void
    {
        $this->task('just-started', 'A', ['activeStartedAt'=>now()->subHours(8)->getTimestampMs(), 'activeWorkerId'=>'A'], true);
        $this->getJson(self::REPORT)->assertOk()->assertJsonPath('data.count', 0);
        $this->travel(1)->milliseconds();
        $this->getJson(self::REPORT)->assertOk()->assertJsonPath('data.rows.0.5', '08:00:00.001');
    }

    public function test_dates_refer_to_local_threshold_crossing_and_do_not_clip_the_duration(): void
    {
        $start = Carbon::parse('2026-09-28T16:00:00+03:00')->getTimestampMs();
        $this->task('live', 'A', ['activeStartedAt' => $start, 'activeWorkerId' => 'A'], true);
        $this->getJson(self::REPORT.'&to=2026-09-28')->assertOk()->assertJsonPath('data.count', 0);
        $this->getJson(self::REPORT.'&from=2026-09-29&to=2026-09-29')->assertOk()
            ->assertJsonPath('data.rows', [['Worker A', 'التصميم', 'TASK/live', 'Task live',
                '2026-09-28 16:00:00', '16:01:02', 'مستمرة']]);
        $this->getJson(self::REPORT.'&from=2026-09-30')->assertOk()->assertJsonPath('data.count', 0);
    }

    public function test_original_worker_owns_the_period_and_department_scope_hides_transferred_task_details(): void
    {
        $end = now()->getTimestampMs();
        $this->task('secret', 'B', ['sessions' => [['id' => 'old', 'workerId' => 'A',
            'startAt' => $end - 28801000, 'endAt' => $end, 'durationMs' => 28801000]]]);
        $this->task('other', 'B', ['activeStartedAt' => $end - 32400000, 'activeWorkerId' => 'B'], true);
        $this->getJson(self::REPORT.'&employeeId=A')->assertOk()->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.rows.0.0', 'Worker A')->assertJsonPath('data.rows.0.2', 'TASK/secret')
            ->assertJsonPath('data.rows.0.5', '08:00:01')->assertJsonPath('data.rows.0.6', 'انتهت');

        $this->signIn(false);
        $this->getJson(self::REPORT)->assertOk()->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.rows.0.0', 'Worker A')->assertJsonPath('data.rows.0.2', '—')
            ->assertDontSee('secret')->assertDontSee('Worker B');
        $this->getJson(self::REPORT.'&employeeId=B')->assertOk()->assertJsonPath('data.count', 0);
        $this->getJson(self::REPORT.'&department='.urlencode('التصوير'))->assertForbidden();
    }

    public function test_primary_side_task_is_labelled_and_duration_does_not_wrap_after_a_day(): void
    {
        WorkPresence::create(['id' => 'id:A', 'employee_id' => 'A', 'data' => [
            'employeeId' => 'A', 'mode' => 'active', 'directWork' => true,
            'directWorkTitle' => 'Comments', 'directWorkAt' => now()->subHours(25)->getTimestampMs()]]);
        $this->getJson(self::REPORT)->assertOk()->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.rows.0.2', 'جانبية')->assertJsonPath('data.rows.0.3', 'Comments')
            ->assertJsonPath('data.rows.0.5', '25:00:00');
    }

    public function test_preset_saves_the_report_type_and_employee_filter(): void
    {
        $filters = ['type' => 'long-primary', 'employeeId' => 'A', 'from' => '2026-09-29'];
        $this->postJson('/api/r24/admin/presets', ['name' => 'Over 8 hours', 'filters' => $filters,
            'requestId' => 'report-save-1'])->assertOk();
        $items = $this->getJson('/api/r24/admin/presets')->assertOk()->json('data.items');
        $this->assertSame($filters, array_values($items)[0]['filters']);
    }
}
