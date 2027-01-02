<?php

namespace Tests\Feature;

use App\Models\{Employee, Setting, User};
use App\Support\{OperationsRequests, R19Notifications};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OperationsDispatchTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/operations/dispatch';
    private const REQUESTS = '/api/operations/requests';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        foreach (['manager','coordinator','first','second','repair','other','requester'] as $name) {
            $dept = $name==='requester' ? 'التسويق' : ($name==='first' ? 'اللوجستيات' : 'الخدمات الإدارية');
            Employee::create(['id'=>$name, 'department'=>$dept, 'data'=>['name'=>$name, 'active'=>true,'department'=>$dept]]);
            User::create(['id'=>'account-'.$name,'name'=>$name,'employee_id'=>$name,
                'username'=>'account-'.$name,'department'=>$dept,'role_id'=>'role_employee',
                'active'=>true,'must_change'=>false,'auth_version'=>1,'password'=>'Fixture-only-dispatch!',
                'data'=>['moduleOverrides'=>['logistics'=>['view'=>$name!=='requester']]]]);
        }
        Setting::updateOrCreate(['id'=>'department-managers'], ['value'=>['الخدمات الإدارية'=>'manager'],'version'=>1]);
        $this->login('manager');
        $this->command('config', 0, $this->roster())->assertOk();
    }

    private function roster(): array
    {
        return ['vehicles'=>['سيارة 123','سيارة 456'],'workers'=>[
            ['id'=>'account-first','specialty'=>'driver'], ['id'=>'account-second','specialty'=>'driver'],
            ['id'=>'account-repair','specialty'=>'maintenance'],
        ]];
    }

    private function login(string $name): void
    {
        $this->actingAs(User::findOrFail('account-'.$name))->withSession(['auth_version'=>1,'last_activity'=>time()]);
    }

    private function command(string $action, int $version, array $input = [])
    {
        return $this->postJson(self::PATH, $input + ['action'=>$action,'version'=>$version,'requestId'=>(string) Str::ulid()]);
    }

    private function task(): string
    {
        $this->login('requester');
        $id = $this->postJson(self::REQUESTS, ['type'=>'logistics','title'=>'توصيل',
            'destination'=>'المعرض','neededTime'=>'11:00','requestId'=>(string)Str::ulid()])->assertCreated()->json('data.id');
        $this->login('coordinator');
        $this->postJson(self::REQUESTS.'/'.$id,['action'=>'take','version'=>1,'requestId'=>(string)Str::ulid()])->assertOk();
        return $id;
    }

    private function assign(string $id, string $worker, string $specialty='driver'): void
    {
        $this->login($worker);
        $this->command('presence',0,['inside'=>true])->assertOk();
        $this->login('coordinator');
        $input = ['id'=>$id,'workerId'=>'account-'.$worker,'specialty'=>$specialty,'destination'=>'كتاكيت'];
        $this->command('assign',2,$input)->assertOk();
        $alerts = R19Notifications::inbox(User::findOrFail('account-requester'));
        $notice = collect($alerts['items'])->firstWhere('sourceId', $id);
        $this->assertSame('تم إسناد الطلب إلى '.$worker, $notice['body']);
        $this->login($worker);
        $this->assertArrayHasKey($id,R19Notifications::operationUnread(auth()->user()));
    }

    public function test_return_records_mileage_elapsed_time_and_private_report_and_releases_car_and_worker(): void
    {
        $this->freezeTime();
        $id=$this->task();
        $this->assign($id,'first');
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('data.job.destination','كتاكيت')
            ->assertJsonPath('data.job.creatorName','requester')->assertJsonPath('data.job.time','11:00')
            ->assertJsonCount(2,'data.vehicles');
        $this->command('start',2,['id'=>$id,'vehicle'=>'سيارة 123'])->assertUnprocessable();
        $this->command('start',2,['id'=>$id,'vehicle'=>'سيارة 123','reading'=>1200])->assertOk();
        $this->command('presence',3,['inside'=>false])->assertConflict();
        $this->travel(8)->minutes();
        $this->command('finish',3,['id'=>$id,'reading'=>1199])->assertUnprocessable();
        $this->command('finish',3,['id'=>$id,'reading'=>1211,'flags'=>['extra']])->assertUnprocessable();
        $return = ['id'=>$id,'reading'=>1211,'flags'=>['fuel','maintenance','extra','accident'],
            'notes'=>'خاص بالإدارة','extraBy'=>'خالد','extraRoute'=>'المطار','requestId'=>'unique-dispatch-finish'];
        $this->command('finish',3,$return)->assertOk();
        $this->command('finish',3,$return)->assertOk();
        $this->getJson(self::PATH)->assertJsonPath('data.inside',true)->assertJsonPath('data.job',null);
        $this->getJson(self::PATH.'/history')->assertJsonCount(1,'data.entries')->assertJsonPath('data.entries.0.distance',11)
            ->assertJsonPath('data.entries.0.seconds',480)->assertJsonPath('data.entries.0.extraBy','خالد');
        $this->command('presence',4,['inside'=>false])->assertOk();
        $this->login('requester');
        $this->getJson(self::PATH.'/history')->assertForbidden();
        $this->getJson(self::REQUESTS)->assertOk()->assertJsonPath('data.items.0.status','active')
            ->assertJsonMissingPath('data.items.0.dispatch')->assertDontSee('خاص بالإدارة',false);
        $this->assertTrue(OperationsRequests::get($id)['pendingConfirmation']);
        $this->assertStringNotContainsString('المطار', json_encode(OperationsRequests::get($id),JSON_UNESCAPED_UNICODE));
        $this->login('manager');
        $this->getJson(self::PATH.'?mode=settings')->assertOk()->assertJsonPath('data.vehicles.0.away',false)
            ->assertJsonPath('data.vehicles.0.reading',1211);
        $this->login('coordinator');
        $this->getJson(self::PATH.'/history?vehicle='.urlencode('سيارة 123'))->assertJsonPath('data.entries.0.notes','خاص بالإدارة');
        $this->getJson(self::PATH.'/history?vehicle='.urlencode('سيارة 456'))->assertJsonCount(0,'data.entries');
        $this->login('other');
        $this->getJson(self::PATH.'/history')->assertJsonCount(0,'data.entries');
    }

    public function test_only_authorized_available_worker_can_be_reserved_and_released(): void
    {
        $id=$this->task();
        $data=['id'=>$id,'workerId'=>'account-first','specialty'=>'driver','destination'=>'المعرض'];
        $this->command('assign',2,$data)->assertConflict();
        $this->command('assign',2,array_replace($data,['workerId'=>'account-repair']))->assertConflict();
        $this->command('assign',2,array_replace($data,['workerId'=>'account-requester']))->assertUnprocessable();
        $this->login('other');
        $this->command('assign',2,$data)->assertForbidden();
        $this->getJson(self::PATH.'?mode=settings')->assertForbidden();
        $this->command('config',1,$this->roster())->assertForbidden();
        $this->command('presence',0,['inside'=>true])->assertOk();
        $this->login('requester');
        $this->command('presence',0,['inside'=>true])->assertForbidden();
        $this->login('manager');
        $this->command('config',1,['workers'=>[['id'=>'account-requester','specialty'=>'driver']],'vehicles'=>[]])->assertUnprocessable();
        $this->assign($id,'first');
        $next=$this->task();
        $this->command('assign',2,array_replace($data,['id'=>$next]))->assertConflict();
        $this->postJson(self::REQUESTS.'/'.$id,['action'=>'transfer','version'=>3,'requestId'=>(string)Str::ulid()])->assertForbidden();
        $this->command('release',3,['id'=>$id])->assertOk();
        $released = User::findOrFail('account-first');
        $notice = collect(R19Notifications::inbox($released)['items'])->firstWhere('sourceId',$id);
        $this->assertTrue($notice['details']['released']);
        $this->assertStringNotContainsString('توصيل', $notice['title']);
        $this->assertFalse(\App\Support\OperationsRequests::readable($released, \App\Support\OperationsRequests::get($id)));
        $this->command('assign',2,array_replace($data,['id'=>$next]))->assertOk();
        $this->login('first');
        $this->command('start',2,['id'=>$id,'vehicle'=>'سيارة 123','reading'=>1])->assertConflict();
        $this->getJson(self::PATH)->assertJsonPath('data.job.id',$next);
    }

    public function test_car_cannot_be_checked_out_twice_or_removed_mid_trip(): void
    {
        $first=$this->task();
        $this->assign($first,'first');
        $this->command('start',2,['id'=>$first,'vehicle'=>'سيارة 123','reading'=>10])->assertOk();
        $second=$this->task();
        $this->assign($second,'second');
        $this->getJson(self::PATH)->assertJsonCount(1,'data.vehicles');
        $this->command('start',2,['id'=>$second,'vehicle'=>'سيارة 123','reading'=>10])->assertConflict();
        $this->login('manager');
        $this->command('release',4,['id'=>$first])->assertConflict();
        $this->command('config',1,array_replace($this->roster(),['vehicles'=>[]]))->assertConflict();
        $this->command('config',1,array_replace($this->roster(),['workers'=>[]]))->assertConflict();
        $this->login('first');
        $this->command('finish',3,['id'=>$first,'reading'=>15])->assertOk();
        $this->login('second');
        $this->command('start',2,['id'=>$second,'vehicle'=>'سيارة 123','reading'=>14])->assertUnprocessable();
        $this->command('start',2,['id'=>$second,'vehicle'=>'سيارة 123','reading'=>15])->assertOk();
    }

    public function test_service_jobs_have_no_vehicle_and_authenticated_worker_can_only_finish_own_assignment(): void
    {
        $id=$this->task();
        $this->assign($id,'repair','maintenance');
        $this->getJson(self::PATH)->assertJsonCount(0,'data.vehicles');
        $this->command('start',2,['id'=>$id])->assertOk();
        $this->login('first');
        $this->command('finish',0,['id'=>$id])->assertConflict();
        $this->login('repair');
        $this->command('finish',3,['id'=>$id,'notes'=>'غيّرنا الوصلة.'])->assertOk();
        $this->getJson(self::PATH.'/history')->assertJsonMissingPath('data.entries.0.vehicle')
            ->assertJsonPath('data.entries.0.specialty','maintenance');
    }

    public function test_service_timer_excludes_waiting_and_all_pauses_and_keeps_confirmation_separate(): void
    {
        $this->freezeTime();
        $id = $this->task();
        // A former driver can also perform maintenance without a trip form.
        $this->assign($id, 'first', 'maintenance');
        $this->getJson(self::PATH)->assertJsonPath('data.specialty','maintenance')->assertJsonCount(0,'data.vehicles');
        $reason = 'بانتظار قطعة من المشتريات';
        $this->command('pause',2,compact('id','reason'))->assertConflict();
        $this->travel(5)->minutes();
        $this->command('start',2,compact('id'))->assertOk();
        $this->command('resume',3,compact('id'))->assertConflict();
        $this->command('pause',3,['id'=>$id,'reason'=>'   '])->assertUnprocessable();
        $this->travel(2)->minutes();
        $this->command('pause',3,compact('id','reason'))->assertOk();
        $this->command('pause',4,compact('id','reason'))->assertConflict();
        $this->command('finish',4,compact('id'))->assertConflict();
        $this->command('resume',3,compact('id'))->assertConflict();
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('data.job.pauseReason',$reason);
        $this->login('manager');
        $this->getJson(self::REQUESTS)->assertOk()->assertJsonPath('data.items.0.dispatch.pauseReason',$reason);
        $this->login('requester');
        $this->getJson(self::REQUESTS)->assertOk()->assertJsonMissingPath('data.items.0.dispatch')->assertDontSee($reason,false);
        $this->login('first');
        $this->travel(30)->minutes();
        $this->command('resume',4,compact('id'))->assertOk();
        $this->travel(3)->minutes();
        $this->command('pause',5,['id'=>$id,'reason'=>'تأخر تركيب القطعة'])->assertOk();
        $this->travel(10)->minutes();
        $this->command('resume',6,compact('id'))->assertOk();
        $this->travel(1)->minute();
        $this->command('finish',7,compact('id'))->assertOk();
        $this->getJson(self::PATH.'/history')->assertJsonPath('data.entries.0.waitSeconds',300)
            ->assertJsonPath('data.entries.0.pausedSeconds',2400)->assertJsonPath('data.entries.0.seconds',360)
            ->assertJsonPath('data.entries.0.totalSeconds',3060)->assertJsonPath('data.entries.0.pauses.0.reason',$reason)
            ->assertJsonPath('data.entries.0.pauses.1.seconds',600);
        $this->login('coordinator');
        $this->travel(4)->minutes();
        $this->postJson(self::REQUESTS.'/'.$id,['action'=>'done','version'=>OperationsRequests::get($id)['_version'],
            'requestId'=>(string)Str::ulid()])->assertOk();
        $this->getJson(self::PATH.'/history')->assertJsonPath('data.entries.0.confirmationWaitSeconds',240)
            ->assertJsonPath('data.entries.0.confirmedByName','coordinator')
            ->assertJsonPath('data.entries.0.seconds',360);
    }

    public function test_vehicle_is_reserved_up_front_and_can_be_stopped_and_restored_only_by_manager(): void
    {
        $this->freezeTime();
        foreach (['repair','other'] as $employee) {
            $this->login($employee);
            $this->command('presence',0,['inside'=>true])->assertOk();
        }
        $this->login('manager');
        $this->command('config',1,['vehicles'=>['سيارة 123','سيارة 456']])->assertOk();
        $this->getJson(self::PATH.'?mode=assignment')->assertOk()->assertJsonPath('data.version',0)
            ->assertJsonCount(6,'data.workers');
        $trip = ['workerId'=>'account-repair','specialty'=>'driver','details'=>'توصيل المصوّر','destination'=>'كتاكيت'];
        $this->command('assign',0,$trip)->assertUnprocessable();
        $trip['vehicle']='سيارة 123';
        $id = $this->command('assign',0,$trip)->assertOk()->json('data.id');
        $this->getJson(self::PATH.'?mode=settings')->assertJsonPath('data.vehicles.0.reserved',true)
            ->assertJsonPath('data.vehicles.0.away',false);
        $this->command('assign',0,['workerId'=>'account-other']+$trip)->assertConflict();
        $this->command('config',2,['vehicles'=>[]])->assertConflict();
        $this->command('release',1,compact('id'))->assertOk();
        $this->getJson(self::PATH.'?mode=settings')->assertJsonPath('data.vehicles.0.reserved',false);
        $this->command('assign',2,['id'=>$id,'workerId'=>'account-other']+$trip)->assertOk();
        $this->login('other');
        $this->getJson(self::PATH)->assertJsonPath('data.job.vehicle','سيارة 123')
            ->assertJsonCount(1,'data.vehicles')->assertJsonPath('data.vehicles.0.name','سيارة 123');
        $this->command('start',2,['id'=>$id,'vehicle'=>'سيارة 456','reading'=>20])->assertUnprocessable();
        $this->command('start',2,['id'=>$id,'reading'=>20])->assertOk();
        $this->command('pause',3,['id'=>$id,'reason'=>'توقف'])->assertUnprocessable();
        $stop = ['id'=>$id,'vehicle'=>'سيارة 123','disabled'=>true,'reason'=>'تعطّل المحرك'];
        $this->command('vehicle',4,$stop)->assertForbidden();
        $this->login('manager');
        $this->command('vehicle',4,$stop)->assertConflict();
        $this->login('other');
        $this->command('finish',3,['id'=>$id,'reading'=>30,'flags'=>['maintenance']])->assertOk();
        $this->login('manager');
        $this->command('vehicle',4,$stop)->assertConflict();
        $this->command('vehicle',5,['reason'=>'']+$stop)->assertUnprocessable();
        $this->command('vehicle',5,$stop)->assertOk();
        $this->getJson(self::PATH.'?mode=settings')->assertJsonPath('data.vehicles.0.reading',30)
            ->assertJsonPath('data.vehicles.0.disabled',true)->assertJsonPath('data.vehicles.0.reason',$stop['reason']);
        $this->command('config',2,['vehicles'=>['سيارة 456']])->assertConflict();
        $this->postJson(self::REQUESTS.'/'.$id,['action'=>'done','version'=>5,'requestId'=>(string)Str::ulid()])->assertOk();
        $this->command('assign',0,$trip)->assertConflict();
        $this->travel(2)->hours();
        $this->command('vehicle',6,['vehicle'=>$trip['vehicle'],'disabled'=>false])->assertOk();
        $this->getJson(self::PATH.'/history?vehicle='.urlencode('سيارة 123'))
            ->assertJsonPath('data.entries.0.kind','downtime')->assertJsonPath('data.entries.0.seconds',7200)
            ->assertJsonPath('data.entries.0.reason',$stop['reason'])->assertJsonPath('data.entries.0.id',$id);
        $this->getJson(self::PATH.'?mode=settings')->assertJsonPath('data.vehicles.0.reading',30)
            ->assertJsonPath('data.vehicles.0.disabled',false)->assertJsonPath('data.vehicles.0.version',7);
        $this->command('assign',0,$trip)->assertOk();
        $this->login('other');
        $this->getJson(self::PATH.'/history')->assertJsonCount(1,'data.entries')->assertDontSee($stop['reason'],false);
    }

    public function test_relinking_a_field_account_does_not_transfer_the_assignment(): void
    {
        $id = $this->task();
        $this->assign($id,'first');
        Employee::create(['id'=>'replacement','department'=>'الخدمات الإدارية','data'=>['name'=>'new','active'=>true]]);
        User::whereKey('account-first')->update(['employee_id'=>'replacement']);
        $this->login('first');
        $this->getJson(self::PATH)->assertForbidden();
        $this->getJson(self::REQUESTS)->assertOk()->assertJsonCount(0,'data.items');
        $this->command('start',2,['id'=>$id,'vehicle'=>'سيارة 123','reading'=>20])->assertForbidden();
        $this->login('manager');
        $this->command('release',3,compact('id'))->assertOk();
        $this->login('first');
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('data.inside',false);
    }

    public function test_direct_maintenance_trip_is_driver_work_and_server_owns_the_clock(): void
    {
        $this->login('manager');
        $id=$this->postJson(self::REQUESTS,['requestId'=>(string) Str::ulid(),'type'=>'logistics','direct'=>true,
            'title'=>'صيانة السيارة','destination'=>'الورشة'])->assertCreated()->json('data.id');
        $this->login('first');
        $this->command('presence',0,['inside'=>true])->assertOk();
        $this->login('manager');
        $this->command('assign',1,['id'=>$id,'workerId'=>'account-first','specialty'=>'driver','destination'=>'الورشة'])->assertOk();
        $this->login('first');
        $input=['id'=>$id,'vehicle'=>'سيارة 456','reading'=>101];
        $this->command('start',2,$input+['startedAt'=>'2020-01-01'])->assertUnprocessable();
        $this->command('start',2,$input)->assertOk();
        $this->login('manager');
        $this->getJson(self::PATH.'?mode=settings')->assertJsonPath('data.vehicles.1.away',true)
            ->assertJsonPath('data.vehicles.1.driver','first')->assertJsonPath('data.vehicles.1.destination','الورشة');
        $this->login('first');
        $this->command('finish',3,['id'=>$id,'reading'=>110,'flags'=>['maintenance']])->assertOk();
        $this->login('manager');
        $this->getJson(self::PATH.'?mode=settings')->assertJsonPath('data.vehicles.1.away',false);
        $this->getJson(self::PATH.'/history')->assertJsonPath('data.entries.0.flags.0','maintenance')
            ->assertJsonPath('data.entries.0.distance',9);
    }
}
