<?php

namespace Tests\Feature;

use App\Models\{Employee, HrRequest, Setting, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

final class HrAttendanceCalendarDetailsTest extends TestCase
{
    use RefreshDatabase;

    private const CALENDAR = '/api/r19/hr/attendance-calendar?month=2026-12';

    protected function beforeRefreshingDatabase(): void
    {
        if (!$this->app->environment('testing')
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || filled(config('database.connections.sqlite.url'))) {
            throw new \RuntimeException('Run this test only with isolated in-memory SQLite.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Damascus', 'zkteco.enabled' => false]);
        $this->travelTo(Carbon::parse('2026-12-06T14:00:00+03:00'));
        $this->seed();
    }

    private function employee(string $id, string $department, array $attributes = []): Employee
    {
        return Employee::create([
            'id' => $id,
            'department' => $department,
            'version' => 1,
            'data' => $attributes + [
                'name' => $id,
                'department' => $department,
                'active' => true,
                'employmentStatus' => 'active',
            ],
        ]);
    }

    private function signInAs(string $id, string $department, string $role): void
    {
        $employee = $this->employee($id, $department);
        $user = User::create([
            'id' => 'USR-'.$id,
            'name' => $id,
            'username' => strtolower($id),
            'password' => 'Fixture-password-only12!',
            'role_id' => $role,
            'employee_id' => $employee->id,
            'department' => $department,
            'active' => true,
            'must_change' => false,
            'auth_version' => 1,
            'version' => 1,
            'data' => [],
        ]);

        $this->actingAs($user)->withSession(['auth_version' => 1, 'last_activity' => time()]);
    }

    public function test_calendar_details_require_hr_access(): void
    {
        $this->getJson(self::CALENDAR)->assertUnauthorized();

        $this->signInAs('EMPLOYEE', 'التصميم', 'role_employee');
        $this->getJson(self::CALENDAR)->assertForbidden();

        $this->signInAs('ADMIN', 'الإدارة', 'role_admin');
        $this->getJson(self::CALENDAR)->assertForbidden();

        $this->signInAs('HR', 'الموارد البشرية', 'role_manager');
        $data = $this->getJson(self::CALENDAR)->assertOk()
            ->assertJsonPath('data.timeZone', 'Asia/Damascus')
            ->assertJsonCount(31, 'data.days');
        $this->assertStringContainsString('no-store', $data->headers->get('Cache-Control'));
    }

    public function test_calendar_distinguishes_checkout_matches_exact_times_and_shows_approved_leave_duration(): void
    {
        $this->signInAs('HR', 'الموارد البشرية', 'role_manager');
        $person = $this->employee('PUNCHES', 'التصميم', ['attendanceRecords' => [
            ['date' => '2026-12-03', 'inTime' => '09:15', 'outTime' => '17:15', 'breakMinutes' => 30,
                'source' => 'zkteco', 'status' => 'recorded', 'zktecoEventCount' => 2],
            ['date' => '2026-12-05', 'startAt' => '2026-12-05T22:00:00+03:00', 'endAt' => '2026-12-06T01:45:00+03:00',
                'breakMinutes' => 15, 'source' => 'self_r29', 'status' => 'approved'],
            ['date' => '2026-12-06', 'inTime' => '09:20', 'source' => 'zkteco', 'status' => 'recorded',
                'needsHrReview' => true, 'zktecoEventCount' => 1, 'privateDeviceNote' => 'PRIVATE-PUNCH-NOTE'],
        ]]);
        Setting::create(['id' => 'r29:hr:'.$person->id, 'version' => 1, 'value' => ['schedules' => [[
            'type' => 'weekly',
            'effectiveFrom' => '2026-12-01',
            'rows' => [
                ['day' => 0, 'start' => '09:00', 'end' => '17:00'],
                ['day' => 4, 'start' => '09:00', 'end' => '17:00'],
                ['day' => 6, 'start' => '22:00', 'end' => '02:00'],
            ],
        ]]]]);
        $this->employee('SPLIT', 'التصميم', ['attendanceRecords' => [
            ['date' => '2026-12-06', 'inTime' => '07:00', 'outTime' => '10:00', 'source' => 'hr', 'status' => 'approved'],
            ['date' => '2026-12-06', 'inTime' => '11:00', 'source' => 'hr', 'status' => 'approved'],
        ]]);
        $leave = $this->employee('LEAVE', 'المبيعات', ['leaveRecords' => [
            ['startDate' => '2026-12-01', 'endDate' => '2026-12-03', 'status' => 'approved',
                'type' => 'سنوية', 'days' => 2.5, 'reason' => 'PRIVATE-LEAVE-REASON'],
            ['startDate' => '2026-12-04', 'endDate' => '2026-12-04', 'status' => 'pending', 'type' => 'سنوية'],
        ]]);
        HrRequest::create([
            'id' => 'FIXTURE-SICK',
            'employee_id' => $leave->id,
            'department' => 'المبيعات',
            'status' => 'approved',
            'version' => 1,
            'data' => ['type' => 'sick_leave', 'reason' => 'PRIVATE-SICK-REASON', 'data' => [
                'startDate' => '2026-11-29', 'endDate' => '2026-12-01',
            ]],
        ]);

        $response = $this->getJson(self::CALENDAR)->assertOk();
        foreach (['PRIVATE-PUNCH-NOTE', 'PRIVATE-LEAVE-REASON', 'PRIVATE-SICK-REASON'] as $privateMarker) {
            $this->assertStringNotContainsString($privateMarker, $response->getContent());
        }
        $report = $response->json('data');
        $dates = array_column($report['days'], 'date');
        $employees = array_column($report['employees'], null, 'id');
        $punches = array_combine($dates, $employees['PUNCHES']['days']);
        $split = array_combine($dates, $employees['SPLIT']['days']);
        $leaves = array_combine($dates, $employees['LEAVE']['days']);

        $closed = $punches['2026-12-03'];
        $this->assertSame('checked_out', $closed['attendanceState']);
        $this->assertSame('09:15', $closed['inTime']);
        $this->assertSame('17:15', $closed['outTime']);
        $this->assertSame('zkteco', $closed['source']);
        $this->assertSame(450, $closed['workedMinutes']);
        $this->assertSame(15, $closed['delayMinutes']);

        $open = $punches['2026-12-06'];
        $this->assertSame('present', $open['status']);
        $this->assertSame('checked_in', $open['attendanceState']);
        $this->assertSame('09:20', $open['inTime']);
        $this->assertNull($open['outTime'] ?? null);
        $this->assertNull($open['workedMinutes'] ?? null);
        $this->assertSame(20, $open['delayMinutes']);
        $this->assertSame('checked_in', $split['2026-12-06']['attendanceState']);
        $this->assertSame('10:00', $split['2026-12-06']['outTime']);
        $this->assertNull($split['2026-12-06']['workedMinutes'] ?? null);

        $overnight = $punches['2026-12-05'];
        $this->assertSame('checked_out', $overnight['attendanceState']);
        $this->assertSame('2026-12-05', $overnight['inDate']);
        $this->assertSame('2026-12-06', $overnight['outDate']);
        $this->assertSame('01:45', $overnight['outTime']);
        $this->assertSame(210, $overnight['workedMinutes']);

        $paid = $leaves['2026-12-02'];
        $this->assertSame('leave', $paid['status']);
        $this->assertEquals(2.5, $paid['leaveDays']);
        $this->assertSame('2026-12-01', $paid['leaveStart']);
        $this->assertSame('2026-12-03', $paid['leaveEnd']);
        $sick = $leaves['2026-12-01'];
        $this->assertSame('sick', $sick['status']);
        $this->assertEquals(3, $sick['leaveDays']);
        $this->assertSame('2026-11-29', $sick['leaveStart']);
        $this->assertSame('2026-12-01', $sick['leaveEnd']);
        $this->assertNull($leaves['2026-12-04']['leaveDays'] ?? null);
    }
}

