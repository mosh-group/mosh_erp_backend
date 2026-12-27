<?php

namespace Tests\Feature;

use App\Models\{Employee, Setting, Task, User};
use App\Services\R34\Hierarchy;
use App\Support\{LongPrimaryReminder, LongPrimaryWork, R19Notifications};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

final class LongPrimaryReminderTest extends TestCase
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
        $this->travelTo(Carbon::parse('2026-12-27 03:30:00', 'Asia/Damascus'));
    }

    private function account(string $id, bool $manager = false): User
    {
        Employee::create(['id'=>$id, 'department'=>'التصميم', 'data'=>[
            'name'=>$id, 'department'=>'التصميم', 'active'=>true,
        ]]);
        return User::create(['id'=>'user-'.$id, 'employee_id'=>$id, 'name'=>$id, 'username'=>$id,
            'role_id'=>$manager ? 'role_manager' : 'role_employee', 'department'=>'التصميم',
            'active'=>true, 'is_root'=>false, 'must_change'=>false, 'auth_version'=>1,
            'password'=>'test-only-password', 'data'=>['taskScope'=>$manager ? 'all' : 'mine']]);
    }

    private function active(int $start): Task
    {
        return Task::create(['id'=>'CLIENT-JOB', 'employee_id'=>'designer', 'version'=>1, 'department'=>'التصميم',
            'status'=>'in_progress', 'data'=>['title'=>'رسم الإعلان', 'department'=>'التصميم',
                'assigneeId'=>'designer', 'employeeState'=>'working', 'status'=>'in_progress',
                'workTiming'=>['activeWorkerId'=>'designer', 'activeSlot'=>'focus', 'activeStartedAt'=>$start, 'totalMs'=>0]]]);
    }

    private function lead(string $id): void
    {
        Setting::findOrFail('department-managers')->update(['value'=>['التصميم'=>$id]]);
    }

    private function inbox(User $user): array
    {
        $this->actingAs($user)->withSession(['auth_version'=>1, 'last_activity'=>now()->getTimestamp()]);
        return $this->getJson('/api/r19/notifications')->assertOk()->json('data');
    }

    public function test_exact_limit_does_not_alert_then_one_persistent_receipt_across_midnight_and_pause(): void
    {
        $worker = $this->account('designer');
        $lead = $this->account('lead', true);
        $this->lead('lead');
        $start = now()->getTimestampMs() - LongPrimaryWork::LIMIT_MS;
        $task = $this->active($start);
        $original = $task->fresh()->getAttributes();
        $this->assertSame([], $this->inbox($lead)['items']);
        $this->travel(1)->milliseconds();
        $this->assertSame([], $this->inbox($worker)['items']);
        $inbox = $this->inbox($lead);
        $this->assertSame(1, $inbox['unread']);
        $notice = $inbox['items'][0];
        $this->assertSame(LongPrimaryReminder::TYPE, $notice['type']);
        $this->assertSame('designer', $notice['details']['employeeName']);
        $this->assertSame($start, $notice['details']['startAt']);
        $this->assertSame('CLIENT-JOB', $notice['taskId']);
        $this->assertStringContainsString('رسم الإعلان', $notice['body']);
        $this->assertSame($inbox['_version'], $this->inbox($lead)['_version']);
        $this->postJson('/api/r19/notifications/'.$notice['id'].'/acknowledge',
            ['requestId'=>'view-long-primary'])->assertOk()->assertJsonPath('data.inbox.unread', 0);
        $this->travel(10)->minutes();
        $this->assertSame(0, $this->inbox($lead)['unread']);
        $this->assertSame($original, $task->fresh()->getAttributes());

        $closed = ['startAt'=>$start, 'endAt'=>now()->getTimestampMs(), 'workerId'=>'designer', 'slot'=>'focus'];
        $task->update(['data'=>array_replace($task->data, ['employeeState'=>'paused', 'workTiming'=>['sessions'=>[$closed]]])]);
        $after = $this->inbox($lead);
        $this->assertSame(0, $after['unread']);
        $this->assertSame([$notice['id']], array_column($after['items'], 'id'));
        $this->travel(1)->hour();
        $task->update(['data'=>array_replace($task->data, ['employeeState'=>'working', 'workTiming'=>[
            'sessions'=>[$closed], 'activeWorkerId'=>'designer', 'activeSlot'=>'focus', 'activeStartedAt'=>now()->getTimestampMs()]])]);
        $this->travel(8)->hours();
        $this->assertSame(0, $this->inbox($lead)['unread']);
        $this->travel(1)->second();
        $next = $this->inbox($lead);
        $this->assertSame(1, $next['unread']);
        $this->assertCount(2, $next['items']);
        $this->assertNotSame($notice['id'], $next['items'][0]['id']);
    }

    public function test_hierarchy_supersedes_department_and_former_manager_cannot_read_or_acknowledge(): void
    {
        $this->account('designer');
        $head = $this->account('head', true);
        $supervisor = $this->account('supervisor');
        $this->lead('head');
        $this->active(now()->subHours(9)->getTimestampMs());
        $config = Setting::create(['id'=>Hierarchy::KEY, 'value'=>['enabled'=>true,
            'reportsTo'=>['designer'=>'supervisor']], 'version'=>1]);
        $this->assertSame([], $this->inbox($head)['items']);
        $first = $this->inbox($supervisor)['items'][0];
        $this->assertSame('', $first['taskId']);
        $this->assertStringNotContainsString('CLIENT-JOB', json_encode($first));
        $this->assertStringNotContainsString('رسم الإعلان', $first['body']);
        $config->update(['value'=>['enabled'=>true, 'reportsTo'=>['designer'=>'head']]]);
        $this->assertSame([], $this->inbox($supervisor)['items']);
        $this->postJson('/api/r19/notifications/'.$first['id'].'/acknowledge',
            ['requestId'=>'former-manager-ack'])->assertNotFound();
        $this->assertSame(1, $this->inbox($head)['unread']);
    }

    public function test_closed_period_is_not_lost_after_manager_is_offline_for_several_days(): void
    {
        $this->account('designer');
        $manager = $this->account('lead', true);
        $this->lead('lead');
        $this->assertSame([], $this->inbox($manager)['items']);
        $this->travel(3)->hours();
        $start = now()->getTimestampMs();
        $task = $this->active($start);
        $this->travel(9)->hours();
        $task->update(['data'=>array_replace($task->data, ['employeeState'=>'paused', 'workTiming'=>['sessions'=>[
            ['workerId'=>'designer', 'startAt'=>$start, 'endAt'=>now()->getTimestampMs(), 'slot'=>'focus'],
        ]]])]);
        $this->travel(3)->days();
        $notice = $this->inbox($manager);
        $this->assertSame(1, $notice['unread']);
        $this->assertSame($start, $notice['items'][0]['details']['startAt']);
        $this->assertSame($notice['_version'], $this->inbox($manager)['_version']);
    }

    public function test_period_ended_before_first_poll_and_only_eligible_manager_can_read(): void
    {
        $this->account('designer');
        $manager = $this->account('manager', true);
        $employee = Employee::findOrFail('designer');
        $employee->update(['data'=>$employee->data + ['directManager'=>'manager']]);
        $start = now()->subHours(10)->getTimestampMs();
        $task = $this->active($start);
        $task->update(['data'=>array_replace($task->data, ['employeeState'=>'paused', 'workTiming'=>['sessions'=>[
            ['workerId'=>'designer', 'startAt'=>$start, 'endAt'=>now()->subHour()->getTimestampMs(), 'slot'=>'focus'],
        ]]])]);
        $manager->update(['must_change'=>true]);
        $this->assertSame([], R19Notifications::inbox($manager)['items']);
        $manager->update(['must_change'=>false]);
        $this->assertSame(1, R19Notifications::inbox($manager)['unread']);
    }
}
