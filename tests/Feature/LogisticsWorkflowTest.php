<?php

namespace Tests\Feature;

use App\Models\{Employee, Setting, Task, User};
use App\Support\R19Notifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class LogisticsWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const REQUESTS = '/api/operations/requests';
    private const DISPATCH = '/api/operations/dispatch';
    private const CAR = 'كيا ريو 45821';
    private const PDF = "%PDF-1.4\n%%EOF";
    // Single silent MediaRecorder sample, as used by OperationsRequestsTest.
    private const OGG = 'T2dnUwACAAAAAAAAAAABAAAAAAAAAByf9dkBE09wdXNIZWFkAQE4AYC7AAAAAABPZ2dTAAAAAAAAAAAAAAEAAAABAAAAh1hgGgEQT3B1c1RhZ3MAAAAAAAAAAE9nZ1MABMADAAAAAAAAAQAAAAIAAAApk7DdAQP4//4=';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        foreach (['creator'=>'التسويق', 'manager'=>'الخدمات الإدارية', 'field'=>'الخدمات الإدارية',
            'buyer'=>'المشتريات'] as $name=>$department) {
            Employee::create(['id'=>$name, 'department'=>$department,
                'data'=>['name'=>$name, 'active'=>true, 'department'=>$department]]);
            $module = User::departmentApp($department);
            User::create(['id'=>'u-'.$name, 'name'=>$name, 'username'=>'u-'.$name, 'employee_id'=>$name,
                'department'=>$department, 'active'=>true, 'must_change'=>false, 'role_id'=>'role_employee',
                'auth_version'=>1, 'password'=>'Logistics-fixture-only!',
                'data'=>['moduleOverrides'=>[$module=>['view'=>$name!=='field', 'details'=>true, 'list'=>true]]]]);
        }
        Setting::updateOrCreate(['id'=>'department-managers'],
            ['value'=>['الخدمات الإدارية'=>'manager','المشتريات'=>'buyer'], 'version'=>1]);
        Task::create(['id'=>'source','employee_id'=>'creator','department'=>'التسويق','status'=>'in_progress',
            'data'=>['department'=>'التسويق','assigneeId'=>'creator','taskNo'=>'TASK/00374','title'=>'تصوير',
                'status'=>'in_progress','assignmentMode'=>'direct']]);

        // No preconfigured specialty. The same person can receive a service or a trip.
        $this->login('field');
        $this->submit(self::DISPATCH, ['action'=>'presence','version'=>0,'inside'=>true])->assertOk();
    }

    private function login(string $name): User
    {
        $actor = User::findOrFail('u-'.$name);
        $this->actingAs($actor)->withSession(['auth_version'=>1,'last_activity'=>now()->getTimestamp()]);
        return $actor;
    }

    private function submit(string $path, array $body): TestResponse
    {
        return $this->postJson($path, $body + ['requestId'=>(string) Str::ulid()]);
    }

    private function item(string $id): array
    {
        $row = collect($this->getJson(self::REQUESTS)->assertOk()->json('data.items'))->firstWhere('id', $id);
        $this->assertNotNull($row);
        return $row;
    }

    private function incoming(array $extra=[]): string
    {
        $this->login('creator');
        $id = $this->submit(self::REQUESTS, $extra + ['type'=>'logistics','taskId'=>'source','details'=>'مساعدة في التصوير'])
            ->assertCreated()->json('data.id');
        $this->login('manager');
        return $id;
    }

    public static function sharing(): array
    {
        return [
            'nothing implicitly forwarded'=>[[], []],
            'only voice'=>[['shareVoice'=>true], ['voice.ogg']],
            'only documents'=>[['shareFiles'=>true], ['map.pdf']],
            'both selected'=>[['shareVoice'=>true,'shareFiles'=>true], ['map.pdf','voice.ogg']],
        ];
    }

    public function test_a_voice_only_request_can_be_dispatched_as_text_without_forwarding_the_recording(): void
    {
        $id = $this->incoming(['details'=>'',
            'voice'=>['name'=>'voice.ogg','content'=>'data:audio/ogg;base64,'.self::OGG]]);
        $assign = ['action'=>'assign','id'=>$id,'version'=>1,'specialty'=>'services','workerId'=>'u-field'];
        $this->submit(self::DISPATCH, $assign)->assertUnprocessable();
        $this->assertSame('new', $this->item($id)['status']);
        $this->submit(self::DISPATCH, $assign + ['details'=>'ترتيب القاعة'])->assertOk();
        $this->login('field');
        $this->getJson(self::DISPATCH)->assertOk()->assertJsonPath('data.job.details','ترتيب القاعة')
            ->assertJsonCount(0,'data.job.files');
        $this->assertSame('ترتيب القاعة', $this->item($id)['details']);
    }

    #[DataProvider('sharing')]
    public function test_worker_media_choices_apply_to_all_views_and_file_bytes(array $options, array $expected): void
    {
        $id = $this->incoming([
            'voice'=>['name'=>'voice.ogg','content'=>'data:audio/ogg;base64,'.self::OGG],
            'files'=>[['name'=>'map.pdf','content'=>'data:application/pdf;base64,'.base64_encode(self::PDF)]],
        ]);
        $prepare = self::DISPATCH.'?mode=assignment&id='.$id;
        $draft = $this->getJson($prepare)->assertOk()->assertJsonCount(2,'data.files')->json('data');
        $this->submit(self::DISPATCH, $options + ['action'=>'assign','version'=>$draft['version'],'id'=>$id,
            'specialty'=>'services','workerId'=>'u-field'])->assertOk();

        $this->login('field');
        $this->getJson($prepare)->assertForbidden();
        $job = $this->getJson(self::DISPATCH)->assertOk()->assertJsonPath('data.job.id', $id)->json('data.job');
        $row = $this->item($id);
        $this->assertFalse($row['canAct']);
        $this->assertEqualsCanonicalizing($expected, array_column($job['files'], 'name'));
        $this->assertEqualsCanonicalizing($expected, array_column($row['files'], 'name'));
        foreach ($draft['files'] as $file) {
            $url = self::REQUESTS.'/'.$id.'/files/'.$file['key'];
            if (in_array($file['name'], $expected, true)) {
                $bytes = $file['name'] === 'map.pdf' ? self::PDF : base64_decode(self::OGG);
                $this->assertSame($bytes, $this->get($url)->assertOk()->getContent());
            } else {
                $this->assertStringNotContainsString($file['key'], json_encode([$row,$job], JSON_THROW_ON_ERROR));
                $this->get($url)->assertNotFound();
            }
        }
        foreach (['creator','manager'] as $name) {
            $this->login($name);
            $this->assertCount(2, $this->item($id)['files']);
        }
        $this->submit(self::DISPATCH, ['action'=>'release','id'=>$id,'version'=>$row['_version']])->assertOk();
        $this->login('field');
        $this->getJson(self::DISPATCH)->assertOk()->assertJsonPath('data.job', null);
        foreach ($draft['files'] as $file) {
            $this->get(self::REQUESTS.'/'.$id.'/files/'.$file['key'])->assertNotFound();
        }
    }

    public function test_requested_schedule_is_distinct_from_the_actual_assignment(): void
    {
        $day = now('Asia/Damascus')->addDay()->toDateString();
        $id = $this->incoming(['neededDate'=>$day, 'neededTime'=>'10:30']);
        $this->submit(self::DISPATCH, ['action'=>'assign','id'=>$id,'version'=>1,'workerId'=>'u-field',
            'specialty'=>'maintenance','due'=>null,'time'=>null])->assertOk();
        $this->login('field');
        $this->getJson(self::DISPATCH)->assertOk()->assertJsonPath('data.job.due','')->assertJsonPath('data.job.time','');
        $this->login('creator');
        $result = $this->item($id);
        $this->assertSame($day, $result['neededDate']);
        $this->assertSame('10:30', $result['neededTime']);
        $this->assertSame('', $result['executionTime']);
        $this->assertArrayNotHasKey('dispatch', $result);
    }

    public function test_direct_voice_and_files_are_opt_in_and_only_accepted_at_creation(): void
    {
        $this->login('manager');
        $body = ['action'=>'assign', 'version'=>0, 'workerId'=>'u-field', 'specialty'=>'services',
            'voice'=>['name'=>'voice.ogg','content'=>'data:audio/ogg;base64,'.self::OGG],
            'files'=>[['name'=>'map.pdf','content'=>'data:application/pdf;base64,'.base64_encode(self::PDF)]]];
        $this->submit(self::DISPATCH, $body)->assertUnprocessable();
        $this->submit(self::DISPATCH, ['shareFiles'=>true] + $body)->assertUnprocessable();
        $this->submit(self::DISPATCH, ['shareVoice'=>true] + $body)->assertUnprocessable();
        $body += ['shareVoice'=>true, 'shareFiles'=>true];
        $this->submit(self::DISPATCH, ['id'=>'existing-request'] + $body)->assertUnprocessable();
        $id = $this->submit(self::DISPATCH, $body)->assertOk()->json('data.id');
        $this->assertNotEmpty($this->item($id)['title']);
        $this->login('field');
        $job = $this->getJson(self::DISPATCH)->assertOk()->json('data.job');
        $this->assertEqualsCanonicalizing(['map.pdf','voice.ogg'], array_column($job['files'], 'name'));
    }

    public function test_direct_assignment_is_atomic_and_a_pending_worker_can_take_another_request_before_signoff(): void
    {
        $this->freezeTime();
        $this->login('manager');
        $draft = $this->getJson(self::DISPATCH.'?mode=assignment')->assertOk()->json('data');
        $direct = ['requestId'=>'direct-once','action'=>'assign','version'=>$draft['version'],
            'workerId'=>'u-field','specialty'=>'maintenance','details'=>'إصلاح الإنارة'];
        $id = $this->submit(self::DISPATCH, $direct)->assertOk()->json('data.id');
        $this->submit(self::DISPATCH, $direct)->assertOk()->assertJsonPath('data.id', $id);
        $this->submit(self::DISPATCH, ['requestId'=>'new-job-while-busy'] + $direct)->assertConflict();
        $this->getJson(self::REQUESTS)->assertOk()->assertJsonCount(1, 'data.items');
        $this->assertSame('u-manager', $this->item($id)['ownerId']);
        $this->login('field');
        $this->travel(2)->minutes();
        $this->submit(self::DISPATCH, ['action'=>'start','id'=>$id,'version'=>2])->assertOk();
        $this->travel(4)->minutes();
        $this->submit(self::DISPATCH, ['action'=>'finish','id'=>$id,'version'=>3])->assertOk();
        $this->getJson(self::DISPATCH)->assertOk()->assertJsonPath('data.job',null)->assertJsonPath('data.inside',true);
        $this->login('manager');
        $pending = $this->item($id);
        $this->assertTrue($pending['pendingConfirmation']);
        $this->assertSame('active', $pending['status']);
        $this->assertSame(120, $pending['dispatch']['waitSeconds']);
        $this->assertSame(240, $pending['dispatch']['seconds']);
        $next = $this->submit(self::DISPATCH, ['requestId'=>'different-job','specialty'=>'services',
            'details'=>'تجهيز القاعة'] + $direct)->assertOk()->json('data.id');
        $this->assertNotSame($next, $id);
        $this->travel(3)->minutes();
        $this->submit(self::REQUESTS.'/'.$id, ['action'=>'done','version'=>$pending['_version']])->assertOk();
        $confirmed = $this->item($id);
        $this->assertSame('done', $confirmed['status']);
        $this->assertSame(180, $confirmed['dispatch']['confirmationWaitSeconds']);
        $this->login('field');
        $this->getJson(self::DISPATCH)->assertOk()->assertJsonPath('data.job.id', $next);
    }

    public function test_only_coordinator_can_sign_off_and_link_each_report_item_once_without_disclosing_it(): void
    {
        $id = $this->incoming();
        $path = self::REQUESTS.'/'.$id;
        $this->submit(self::DISPATCH, ['action'=>'config','version'=>0,'vehicles'=>[self::CAR],'workers'=>[]])->assertOk();
        $this->submit(self::DISPATCH, ['action'=>'assign','id'=>$id,'version'=>1,'workerId'=>'u-field',
            'specialty'=>'driver','vehicle'=>self::CAR,'destination'=>'كتاكيت'])->assertOk();
        $row = $this->item($id);
        $this->assertSame('u-manager', $row['ownerId']);
        $this->assertSame('TASK/00374', $row['taskNo']);
        $this->submit($path, ['action'=>'done','version'=>$row['_version']])->assertConflict();
        $this->login('field');
        $this->submit(self::DISPATCH, ['action'=>'start','version'=>2,'id'=>$id,'vehicle'=>self::CAR,'reading'=>3021])->assertOk();
        $this->submit(self::DISPATCH, ['action'=>'finish','version'=>3,'id'=>$id,'reading'=>3046,
            'flags'=>['maintenance','fuel'],'notes'=>'private-service-note'])->assertOk();

        $pending = $this->item($id);
        $done = ['action'=>'done','version'=>$pending['_version']];
        $buy = ['action'=>'followup','flag'=>'fuel','target'=>'purchase','version'=>$pending['_version']];
        foreach (['field','creator'] as $name) {
            $this->login($name);
            $this->submit($path, $done)->assertForbidden();
            $this->submit($path, $buy)->assertForbidden();
        }
        $creator = auth()->user();
        $initialNotice = collect(R19Notifications::inbox($creator)['items'])->firstWhere('sourceId', $id);
        $this->assertNotNull($initialNotice);
        $this->assertStringNotContainsString('تم التنفيذ', $initialNotice['body']);
        $this->assertStringNotContainsString('private-service-note', $initialNotice['body']);
        $this->assertArrayNotHasKey('dispatch', $this->item($id));
        $this->login('manager');
        $row = $this->item($id);
        $this->assertTrue($row['pendingConfirmation']);
        $this->assertSame('private-service-note', $row['dispatch']['notes']);
        $this->submit($path, ['flag'=>'accident'] + $buy)->assertUnprocessable();
        $create = ['requestId'=>'create-fuel-once'] + $buy;
        $fuel = $this->submit($path, $create)->assertOk()->json('data');
        $this->submit($path, $create)->assertOk()->assertJsonPath('data.followupId', $fuel['followupId']);
        $row = $this->item($id);
        $this->assertSame($fuel['followupId'], $row['followups']['fuel']['id']);
        $this->submit($path, ['version'=>$row['_version']] + $buy)->assertConflict();
        $this->submit($path, $done)->assertConflict();
        $repair = $this->submit($path, ['action'=>'followup','flag'=>'maintenance','target'=>'logistics',
            'version'=>$row['_version']])->assertOk()->json('data');
        $this->assertNotSame($fuel['followupId'], $repair['followupId']);
        $this->assertSame('logistics', $this->item($repair['followupId'])['type']);
        $this->getJson(self::REQUESTS)->assertOk()->assertJsonCount(3, 'data.items');
        $this->assertSame($initialNotice['id'],
            collect(R19Notifications::inbox($creator)['items'])->firstWhere('sourceId', $id)['id']);
        $this->submit($path, ['action'=>'done','version'=>$this->item($id)['_version']])->assertOk();
        $this->assertSame('new', $this->item($repair['followupId'])['status']);

        $this->login('buyer');
        $received = $this->item($fuel['followupId']);
        $this->assertSame('new', $received['status']);
        $this->assertSame('purchase', $received['type']);
        $this->assertSame($id, $received['sourceRequestId']);
        $this->assertSame($row['requestNo'], $received['sourceRequestNo']);
        $this->assertSame(self::CAR, $received['sourceVehicle']);
        $this->assertStringContainsString(self::CAR, $received['title']);
        $this->assertStringContainsString('3046', $received['details']);
        $this->assertStringNotContainsString('private-service-note', $received['details']);
        $this->submit($path, ['action'=>'done','version'=>1])->assertNotFound();

        $creator = $this->login('creator');
        $this->assertSame('done', $this->item($id)['status']);
        $inbox = R19Notifications::inbox($creator)['items'];
        $notice = collect($inbox)->firstWhere('sourceId', $id);
        $this->assertNotNull($notice);
        $this->assertNotSame($initialNotice['id'], $notice['id']);
        $this->assertStringContainsString('تم التنفيذ', $notice['body']);
        foreach (['','?taskId=source'] as $query) {
            $visible = $this->getJson(self::REQUESTS.$query)->assertOk()->assertJsonCount(1, 'data.items')
                ->assertJsonMissingPath('data.items.0.dispatch')->assertJsonMissingPath('data.items.0.followups')->json('data');
            $json = json_encode([$visible,$inbox], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            foreach (['private-service-note', $fuel['requestNo'], $repair['requestNo']] as $private) {
                $this->assertStringNotContainsString($private, $json);
            }
        }
    }
}
