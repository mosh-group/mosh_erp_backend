<?php

namespace Tests\Feature;

use App\Models\{AuditEvent, Employee, Invoice, Setting, Task, User, WorkPresence};
use App\Support\WorkdayHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class DirectWorkTest extends TestCase
{
    use RefreshDatabase;

    private const ID = 'id:worker';
    private const START = ['mode'=>'active', 'noWork'=>false, 'directWork'=>true];
    private const END = ['directWork'=>false, 'directWorkDetails'=>['description'=>' مراجعة الملفات ', 'assignedBy'=>' وليد ', 'billable'=>false]];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Setting::create(['id'=>'_direct_work_settings','version'=>1,'value'=>['enabled'=>['التصميم'=>true]]]);
        $this->travelTo(now()->setTime(10, 0));
        foreach (['worker', 'other', 'owner'] as $name) {
            $root = $name === 'owner';
            Employee::create(['id'=>$name, 'department'=>'التصميم',
                'data'=>['name'=>$name, 'department'=>'التصميم', 'active'=>true]]);
            User::create(['id'=>'u-'.$name, 'name'=>$name, 'username'=>$name, 'employee_id'=>$name,
                'role_id'=>$root ? 'app_programmer' : 'role_employee', 'department'=>'التصميم',
                'active'=>true, 'is_root'=>$root, 'must_change'=>false, 'auth_version'=>1,
                'password'=>'test-only-password', 'data'=>['taskScope'=>'mine']]);
        }
        $this->signIn('worker');
    }

    private function signIn(string $name): void
    {
        $this->actingAs(User::findOrFail('u-'.$name))
            ->withSession(['auth_version'=>1,'last_activity'=>now()->getTimestamp()]);
    }

    private function write(array $patch, int $version = 0): TestResponse
    {
        return $version ? $this->patchJson('/api/work-presence/'.self::ID, ['_version'=>$version] + $patch)
            : $this->postJson('/api/work-presence', ['id'=>self::ID] + $patch);
    }

    private function commit(array $ops, ?string $key = null): TestResponse
    {
        return $this->postJson('/api/transactions', ['operations'=>$ops], ['Idempotency-Key'=>$key ?? (string) Str::uuid()]);
    }

    public function test_assignment_and_billing_are_private_and_immutable_until_a_matching_close(): void
    {
        $this->write(['mode'=>'active'])->assertCreated();
        $start = self::START + ['directWorkTitle'=>'الملفات', 'directWorkAssignedBy'=>' وليد ',
            'directWorkBillable'=>false, 'workOrder'=>['@direct']];
        $this->write($start, 1)->assertOk();
        $this->getJson('/api/work-presence/'.self::ID)->assertOk()
            ->assertJsonPath('data.directWorkAssignedBy', 'وليد')->assertJsonPath('data.directWorkBillable', false);
        $this->signIn('owner');
        $this->getJson('/api/work-presence/'.self::ID)->assertOk()->assertJsonPath('data.directWork', true)
            ->assertJsonMissingPath('data.directWorkTitle')->assertJsonMissingPath('data.directWorkAssignedBy')
            ->assertJsonMissingPath('data.directWorkBillable');
        $this->signIn('worker');
        $this->travel(1)->minute();
        foreach ([['directWorkAssignedBy'=>'آخر'], ['directWorkBillable'=>true], ['directWorkBillable'=>null]] as $patch) {
            $this->write($patch, 2)->assertUnprocessable();
        }
        foreach ([['assignedBy'=>'آخر'], ['billable'=>true], ['billable'=>0], ['assignedBy'=>null],
            ['description'=>' '], ['customerName'=>'Client']] as $patch) {
            $this->write(['directWork'=>false, 'directWorkDetails'=>$patch + self::END['directWorkDetails']], 2)
                ->assertUnprocessable();
        }
        // Older clients may still echo the original answers.
        $this->write(self::END, 2)->assertOk()->assertJsonMissingPath('data.directWorkAssignedBy')
            ->assertJsonMissingPath('data.directWorkBillable')->assertJsonMissingPath('data.directWorkTitle');
        $this->assertSame(0, AuditEvent::where('resource', 'direct-work-reviews')->count());
        $this->getJson('/api/workday')->assertOk()->assertJsonPath('data.workday.activities.0.billable', false)
            ->assertJsonPath('data.workday.activities.0.assignedBy', 'وليد');
    }

    public function test_start_answers_require_a_pair_and_title_and_cannot_be_added_to_legacy_work(): void
    {
        $this->write(['mode'=>'active'])->assertCreated();
        $answers = ['directWorkAssignedBy'=>'وليد', 'directWorkBillable'=>true];
        $this->write($answers, 1)->assertUnprocessable();
        $this->write(self::START + $answers, 1)->assertUnprocessable();
        $legacy = self::START + ['directWorkTitle'=>'الملفات', 'workOrder'=>['@direct']];
        $this->write($legacy + ['directWorkAssignedBy'=>'وليد'], 1)->assertUnprocessable();
        $this->write($legacy + ['directWorkBillable'=>false], 1)->assertUnprocessable();
        foreach ([null, [], ' ', "\u{200B}", str_repeat('x', 161)] as $invalid) {
            $this->write($legacy + ['directWorkAssignedBy'=>$invalid] + $answers, 1)->assertUnprocessable();
        }
        foreach ([null, 0, 1, '0', 'false'] as $invalid) {
            $this->write($legacy + ['directWorkBillable'=>$invalid] + $answers, 1)->assertUnprocessable();
        }
        $this->write($legacy, 1)->assertOk();
        $this->travel(1)->minute();
        $this->write($answers, 2)->assertUnprocessable();
        $this->write(['directWork'=>false, 'directWorkDetails'=>['description'=>'تم']], 2)->assertUnprocessable();
        $this->write(self::END, 2)->assertOk();
    }

    public function test_private_description_and_assigner_survive_reload_and_retries_without_creating_a_task_or_invoice(): void
    {
        $start = now()->getTimestampMs();
        $this->write(['mode'=>'active'])->assertCreated();
        $this->write(self::START,1)->assertOk()->assertJsonPath('data.directWorkAt',$start);
        $this->assertSame($start, WorkdayHistory::since('worker'));
        $this->travel(2)->minutes();
        $this->write(self::START, 2)->assertOk()->assertJsonPath('data.directWorkAt',$start);
        $this->travel(1)->minute();
        $entry = 'data.workday.activities.0.';
        $id = 'direct:'.self::ID.':'.$start;
        $this->getJson('/api/workday')->assertOk()->assertJsonPath($entry.'id',$id)->assertJsonPath($entry.'open',true);
        $this->signIn('owner');
        $this->getJson('/api/r24/admin/overview')->assertOk()->assertJsonPath('data.totals.direct',1)
            ->assertJsonFragment(['status'=>'direct','sinceAt'=>$start]);
        $this->signIn('worker');
        $close = [['resource'=>'work-presence','id'=>self::ID,'version'=>3,'action'=>'update','data'=>self::END]];
        foreach ([1,2] as $attempt) {
            $this->commit($close,'close-direct-once')->assertOk()
                ->assertJsonPath('data.changes.0.data.directWork',false)
                ->assertJsonMissingPath('data.changes.0.data.directWorkDetails');
        }
        $this->getJson('/api/work-presence/'.self::ID)->assertOk()->assertJsonMissingPath('data.directWorkDetails');
        $this->assertSame(1, AuditEvent::where('resource','work-presence')->whereNotNull('after_data->directWorkDetails')->count());
        $this->assertSame(0, Task::count());
        $this->assertSame(0, Invoice::count());
        $this->signIn('other');
        $this->getJson('/api/workday')->assertOk()->assertJsonCount(0, 'data.workday.activities');
        $this->signIn('worker');
        $this->getJson('/api/workday')->assertOk()->assertJsonCount(1, 'data.workday.activities')
            ->assertJsonPath($entry.'id',$id)->assertJsonPath($entry.'open',false)
            ->assertJsonPath($entry.'kind','direct')->assertJsonPath($entry.'startAt',$start)
            ->assertJsonPath($entry.'endAt',$start+180000)->assertJsonPath($entry.'assignedBy','وليد')
            ->assertJsonPath($entry.'billable',false)->assertJsonMissingPath($entry.'customerName')
            ->assertJsonPath($entry.'description','مراجعة الملفات')->assertJsonCount(0, 'data.workday.attendance');
    }

    public function test_no_stale_write_forged_timer_or_legacy_switch_can_bypass_the_required_note(): void
    {
        $this->write(self::START)->assertUnprocessable();
        $this->write(['mode'=>'active'])->assertCreated();
        $this->write(self::START + ['directWorkAt'=>123],1)->assertUnprocessable();
        $this->write(['noWork'=>true] + self::START,1)->assertUnprocessable();
        $this->write(self::START,1)->assertOk();
        $this->signIn('other');
        $this->write(self::END,2)->assertForbidden();
        $this->signIn('worker');
        $this->write(self::END,1)->assertConflict();
        $this->postJson('/api/work-presence',['id'=>'duplicate','employeeId'=>'worker','mode'=>'break'])->assertUnprocessable();
        foreach ([
            ['mode'=>'off'], ['mode'=>'break'], ['noWork'=>true], ['directWork'=>false],
            ['directWorkAt'=>123], ['employeeId'=>'other'], ['directWork'=>false,'directWorkDetails'=>[]],
        ] as $invalid) {
            $this->write($invalid,2)->assertUnprocessable();
        }
        foreach ([
            ['description'=>' '], ['assignedBy'=>[]], ['assignedBy'=>'   '],
            ['description'=>"\u{200F}"], ['assignedBy'=>"\u{200B}"],
            ['description'=>str_repeat('x',1001)], ['assignedBy'=>str_repeat('x',161)], ['durationMs'=>100],
            ['billable'=>null], ['billable'=>'false'], ['billable'=>'1'], ['billable'=>0],
            ['billable'=>true,'customerName'=>'Client'],
            ['customerName'=>'Client'], ['customerId'=>'client'], ['price'=>20], ['invoiceId'=>'inv'],
        ] as $invalid) {
            $this->write(['directWork'=>false,'directWorkDetails'=>$invalid + self::END['directWorkDetails']],2)->assertUnprocessable();
        }
        $this->write(['directWork'=>false,'directWorkDetails'=>['description'=>'work','assignedBy'=>'Lead']],2)->assertUnprocessable();
        $this->assertSame(2, WorkPresence::findOrFail(self::ID)->version);
        $this->write(self::END + ['mode'=>'off'],2)->assertOk();
        $this->write(self::END,3)->assertUnprocessable();
        $this->write(self::START,3)->assertUnprocessable();
    }

    public function test_employee_billing_opinion_stays_with_one_closing_record_across_midnight(): void
    {
        $this->travelTo(now()->setTime(23,55));
        $this->signIn('worker');
        $day = now()->toDateString();
        $start = now()->getTimestampMs();
        $this->write(['mode'=>'active'])->assertCreated();
        $this->write(self::START,1)->assertOk();
        $this->travel(10)->minutes();
        $details = ['billable'=>true] + self::END['directWorkDetails'];
        $this->write(['directWork'=>false,'directWorkDetails'=>$details],2)->assertOk()
            ->assertJsonMissingPath('data.directWorkDetails');
        $note = AuditEvent::where('resource','work-presence')->whereNotNull('after_data->directWorkDetails')
            ->sole()->after_data['directWorkDetails'];
        $this->assertArrayNotHasKey('customerName',$note);
        $this->assertTrue($note['billable']);
        foreach ([$day, now()->toDateString()] as $date) {
            $this->getJson('/api/workday?date='.$date)->assertOk()->assertJsonCount(1, 'data.workday.activities')
                ->assertJsonPath('data.workday.activities.0.id','direct:'.self::ID.':'.$start)
                ->assertJsonMissingPath('data.workday.activities.0.customerName')
                ->assertJsonPath('data.workday.activities.0.billable',true);
        }
        $this->assertSame(0, Invoice::count());
    }

    public function test_employee_can_suggest_billing_without_selecting_a_customer(): void
    {
        $this->write(['mode'=>'active'])->assertCreated();
        $this->write(self::START,1)->assertOk();
        $this->travel(4)->minutes();
        $details = ['billable'=>true] + self::END['directWorkDetails'];
        $this->write(['directWork'=>false,'directWorkDetails'=>$details],2)->assertOk();
        $this->getJson('/api/workday')->assertOk()->assertJsonPath('data.workday.activities.0.billable',true)
            ->assertJsonMissingPath('data.workday.activities.0.customerName');
        $this->assertSame(0, Invoice::count());
    }

    public function test_direct_work_cannot_be_deleted_or_undone_and_another_employee_cannot_read_the_audit(): void
    {
        $this->write(['mode'=>'active'])->assertCreated();
        $tx = $this->commit([['resource'=>'work-presence','id'=>self::ID,'action'=>'update','version'=>1,'data'=>self::START]])
            ->assertOk()->json('data.transactionId');
        $this->postJson('/api/transactions/'.$tx.'/undo',[],['Idempotency-Key'=>(string)Str::uuid()])->assertConflict();
        $this->commit([['resource'=>'work-presence','id'=>self::ID,'action'=>'delete','version'=>2]])->assertStatus(405);
        $this->assertTrue(WorkPresence::findOrFail(self::ID)->data['directWork']);
        $this->travel(2)->minutes();
        $this->write(self::END,2)->assertOk();
        $audit = AuditEvent::where('resource','work-presence')->whereNotNull('after_data->directWorkDetails')->sole();
        User::findOrFail('u-other')->update(['data'=>['globalOverrides'=>['viewArchive'=>true]]]);
        $this->signIn('other');
        $this->getJson('/api/audit-events/'.$audit->id)->assertNotFound();
        $this->getJson('/api/audit-events?resource=work-presence')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_legacy_task_with_no_presence_still_allows_day_start_but_prevents_direct_work(): void
    {
        Task::create(['id'=>'T', 'department'=>'التصميم', 'employee_id'=>'worker', 'status'=>'in_progress','version'=>1,
            'data'=>['title'=>'Task', 'department'=>'التصميم','status'=>'in_progress','assigneeId'=>'worker',
                'assignee'=>'worker', 'employeeState'=>'working']]);
        $this->write(['mode'=>'active'])->assertCreated();
        $this->write(self::START,1)->assertUnprocessable();
        $this->assertSame('working',Task::findOrFail('T')->data['employeeState']);
    }

    public function test_direct_work_separates_waiting_breaks_and_adjacent_assignments(): void
    {
        $this->write(['mode'=>'active','noWork'=>true])->assertCreated();
        $this->travel(1)->minute();
        $this->write(self::START,1)->assertOk();
        $this->travel(1)->minute();
        $this->write(self::END + ['mode'=>'break'],2)->assertOk();
        $this->travel(1)->minute();
        $this->write(self::START,3)->assertOk();
        $this->travel(1)->minute();
        $this->write(self::END,4)->assertOk();
        $this->write(self::START,5)->assertOk();
        $this->travel(1)->minute();
        $this->write(self::END + ['noWork'=>true],6)->assertOk();
        $this->travel(1)->minute();
        $activities = $this->getJson('/api/workday')->assertOk()->json('data.workday.activities');
        $this->assertSame(['no_work','direct','break','direct','direct','no_work'], array_column($activities,'kind'));
        $this->assertCount(6, array_unique(array_column($activities,'id')));
        foreach ($activities as $entry) $this->assertSame(60000,$entry['endAt'] - $entry['startAt']);
    }

    public function test_switching_between_task_and_direct_work_is_atomic_and_exclusive(): void
    {
        Task::create(['id'=>'T', 'department'=>'التصميم', 'employee_id'=>'worker', 'status'=>'in_progress','version'=>1,
            'data'=>['title'=>'Task', 'department'=>'التصميم','status'=>'in_progress','assigneeId'=>'worker',
                'assignee'=>'worker', 'employeeState'=>'received']]);
        $this->write(['mode'=>'active'])->assertCreated();
        $this->write(self::START,1)->assertOk();
        $this->travel(1)->minute();
        $task = ['resource'=>'tasks','id'=>'T','version'=>1,'action'=>'update','data'=>['employeeState'=>'working']];
        $end = ['resource'=>'work-presence','id'=>self::ID,'action'=>'update','version'=>2,'data'=>self::END];
        $this->commit([$task])->assertUnprocessable();
        $this->commit([$end, ['version'=>99] + $task])->assertConflict();
        $this->assertTrue(WorkPresence::findOrFail(self::ID)->data['directWork']);
        $this->commit([$end, $task])->assertOk();
        $this->travel(1)->minute();
        $this->write(self::START,3)->assertUnprocessable();
        $this->commit([
            ['version'=>2, 'data'=>['employeeState'=>'paused']] + $task,
            ['version'=>3, 'data'=>self::START] + $end,
        ])->assertOk();
        $this->travel(1)->minute();
        $activities = $this->getJson('/api/workday')->assertOk()->json('data.workday.activities');
        $this->assertSame(['direct','task','direct'], array_column($activities,'kind'));
        foreach ($activities as $entry) $this->assertSame(60000,$entry['endAt'] - $entry['startAt']);
    }
}
