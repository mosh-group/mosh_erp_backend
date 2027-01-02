<?php

namespace Tests\Feature;

use App\Models\{Employee, Setting, SupportRequest, Task, User};
use App\Support\{OperationsRequests, R19Notifications};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OperationsRequestsTest extends TestCase
{
    use RefreshDatabase;
    private const URL = '/api/operations/requests';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite',config('database.default'));
        $this->assertSame(':memory:',config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        foreach (['creator'=>'التسويق','other'=>'التصميم','worker'=>'المونتاج','boss'=>'الخدمات الإدارية',
            'driver'=>'الخدمات الإدارية','operator'=>'الخدمات الإدارية','buyer'=>'المشتريات','lead'=>'المشتريات'] as $name=>$department) {
            Employee::create(['id'=>$name,'department'=>$department,'data'=>['name'=>$name,'active'=>true,'department'=>$department]]);
            $module=User::departmentApp($department);
            User::create(['id'=>'user-'.$name,'employee_id'=>$name,'name'=>$name,'active'=>true,'username'=>$name,
                'password'=>'Fixture-only-operations!', 'auth_version'=>1,'department'=>$department,
                'must_change'=>false,'role_id'=>'role_employee','data'=>['moduleOverrides'=>[
                    $module=>['details'=>true,'view'=>true,'list'=>true],
                ]]]);
        }
        Setting::updateOrCreate(['id'=>'department-managers'],['value'=>['المشتريات'=>'lead','الخدمات الإدارية'=>'boss'],'version'=>1]);
        Task::create(['id'=>'source','employee_id'=>'creator','department'=>'التسويق','status'=>'in_progress',
            'data'=>['department'=>'التسويق','assigneeId'=>'creator','title'=>'معرض','taskNo'=>'TASK/302',
                'status'=>'in_progress','customer'=>'NEXT','assignmentMode'=>'direct']]);
        $this->login('creator');
    }

    private function login(string $user): User
    {
        $u=User::findOrFail('user-'.$user);
        $this->actingAs($u)->withSession(['auth_version'=>1,'last_activity'=>now()->getTimestamp()]);
        return $u;
    }

    private function send(array $payload, string $id='')
    {
        return $this->postJson(self::URL.($id?'/'.$id:''),$payload+['requestId'=>(string)Str::ulid()]);
    }

    private function items(string $query=''): array
    {
        return $this->getJson(self::URL.$query)->assertOk()->json('data.items');
    }

    // A single silent Opus packet recorded by Chromium MediaRecorder.
    private const WEBM = 'GkXfo59ChoEBQveBAULygQRC84EIQoKEd2VibUKHgQRChYECGFOAZwH/////////FUmpZpkq17GDD0JATYCGQ2hyb21lV0GGQ2hyb21lFlSua7+uvdeBAXPFhy5b9IsWQvqDgQKGhkFfT1BVU2Oik09wdXNIZWFkAQIAAIC7AAAAAADhjbWERzuAAJ+BAmJkgSAfQ7Z1Af/////////ngQCjjIEAAID/A//+//7//g==';

    public function test_recording_alone_is_enough_for_all_three_routes_and_is_private(): void
    {
        $voice=['name'=>'voice.webm','content'=>'data:audio/webm;base64,'.self::WEBM];
        $files=array_fill(0,3,['name'=>'طلب.pdf','content'=>'data:application/pdf;base64,'.base64_encode("%PDF-1.4\n%%EOF")]);
        foreach (['logistics'=>'boss','purchase'=>'buyer','employee'=>'worker'] as $type=>$recipient) {
            $this->login('creator');
            $payload=compact('type','voice','files')+['taskId'=>'source','neededDate'=>'2028-01-03','neededTime'=>'10:30',
                'requestId'=>'voice-retry-'.$type];
            if ($type==='employee') $payload['recipientId']='user-worker';
            $id=$this->send($payload)->assertCreated()->json('data.id');
            $this->send($payload)->assertCreated()->assertJsonPath('data.id',$id);
            $this->assertSame(1,collect($this->items())->where('id',$id)->count());
            $this->login($recipient);
            $r=collect($this->items())->firstWhere('id',$id);
            $this->assertSame('2028-01-03',$r['neededDate']);
            $this->assertSame('10:30',$r['neededTime']);
            $this->assertStringContainsString('تسجيل صوتي',$r['title']);
            $this->assertCount(4,$r['files']);
            $file=collect($r['files'])->firstWhere('voice',true);
            $this->assertSame('audio/webm',$file['mime']);
            $this->assertArrayNotHasKey('content',$file);
            $url=self::URL.'/'.$id.'/files/'.$file['key'];
            $this->assertSame(base64_decode(self::WEBM),$this->get($url)->assertOk()->assertHeader('Content-Type','audio/webm')->getContent());
            $this->login('other');
            $this->get($url)->assertNotFound();
        }
    }

    public function test_free_text_with_or_without_voice_is_preserved_and_hidden_from_task_only_viewers(): void
    {
        $details=str_repeat("تفاصيل خاصة بالطلب\n",55);
        $payload=['type'=>'employee','recipientId'=>'user-worker','taskId'=>'source','details'=>$details];
        $this->send($payload)->assertCreated();
        $voice=['name'=>'voice.ogg','content'=>'data:audio/ogg;base64,T2dnUwACAAAAAAAAAAABAAAAAAAAAByf9dkBE09wdXNIZWFkAQE4AYC7AAAAAABPZ2dTAAAAAAAAAAAAAAEAAAABAAAAh1hgGgEQT3B1c1RhZ3MAAAAAAAAAAE9nZ1MABMADAAAAAAAAAQAAAAIAAAApk7DdAQP4//4='];
        $id=$this->send($payload+compact('voice'))->assertCreated()->json('data.id');
        $this->login('worker');
        $rows=collect($this->items());
        $this->assertCount(2,$rows);
        foreach ($rows as $r) {
            $this->assertSame(trim($details),$r['details']);
            $this->assertStringStartsWith('تفاصيل خاصة',$r['title']);
            $this->assertLessThanOrEqual(81,mb_strlen($r['title']));
        }
        $file=$rows->firstWhere('id',$id)['files'][0];
        $url=self::URL.'/'.$id.'/files/'.$file['key'];
        $this->get($url)->assertOk()->assertHeader('Content-Type','audio/ogg');
        $task=Task::findOrFail('source');
        $task->update(['employee_id'=>'other','department'=>'التصميم',
            'data'=>['assigneeId'=>'other','department'=>'التصميم']+$task->data]);
        $this->login('other');
        $linked=$this->items('?taskId=source');
        $this->assertCount(2,$linked);
        foreach ($linked as $r) {
            $this->assertTrue($r['linkedOnly']);
            $this->assertSame([],$r['files']);
            $this->assertStringNotContainsString('تفاصيل خاصة',json_encode($r,JSON_UNESCAPED_UNICODE));
        }
        $this->get($url)->assertNotFound();
    }

    public function test_empty_or_invalid_voice_requests_are_rejected_without_persisting_files(): void
    {
        $v=['type'=>'logistics','taskId'=>'source','details'=>' '];
        $this->send($v)->assertUnprocessable();
        $webm=base64_decode(self::WEBM);
        $voice=['name'=>'voice.webm','content'=>'data:audio/webm;base64,'.self::WEBM];
        $this->send($v+['files'=>[$voice]])->assertUnprocessable();
        foreach ([[],['name'=>'voice.webm'],['content'=>$voice['content']],$voice+['key'=>'client-key'],
            ['name'=>'voice.ogg','content'=>$voice['content']],['name'=>'voice.webm','content'=>'data:audio/webm;base64,AAAA'],
            ['name'=>'voice.webm','content'=>'data:audio/webm;base64,'.base64_encode(str_replace("\x83\x81\x02","\x83\x81\x01",$webm))],
            ['name'=>'voice.webm','content'=>'data:audio/webm;base64,'.base64_encode(str_pad($webm,2097153,'x'))]] as $bad) {
            $this->send($v+['voice'=>$bad])->assertUnprocessable();
        }
        $this->send($v+['voice'=>$voice,'files'=>[['name'=>'fake.png','content'=>'data:image/png;base64,AA==']]])->assertUnprocessable();
        $this->assertSame([],$this->items());
        $this->assertSame(0,Setting::where('id','like','_ops_public_file:%')->count());
    }

    public function test_transferred_voice_follows_the_request_and_no_longer_plays_for_logistics(): void
    {
        $voice=['name'=>'voice.webm','content'=>'data:audio/webm;base64,'.self::WEBM];
        $id=$this->send(['type'=>'logistics','voice'=>$voice])->assertCreated()->json('data.id');
        $this->login('operator');
        $url=self::URL.'/'.$id.'/files/'.$this->items()[0]['files'][0]['key'];
        $this->get($url)->assertOk();
        $this->send(['action'=>'transfer','version'=>1],$id)->assertOk();
        $this->assertSame([],$this->items()[0]['files']);
        $this->get($url)->assertNotFound();
        $this->login('buyer');
        $this->assertSame('طلب شراء · تسجيل صوتي',$this->items()[0]['title']);
        $this->get($url)->assertOk();
        $this->login('creator');
        $this->get($url)->assertOk();
    }

    public function test_task_link_employee_reply_and_receipts_never_create_extra_work_or_require_opening_task(): void
    {
        $task=Task::find('source')->getAttributes();
        $payload=['type'=>'employee','recipientId'=>'user-worker','title'=>'وين الصور؟'];
        $this->send($payload)->assertUnprocessable();
        $payload['taskId']='source';
        $this->login('other');
        $this->send($payload)->assertNotFound();
        $this->getJson(self::URL.'?taskId=source')->assertNotFound();
        $creator=$this->login('creator');
        $this->send($payload+['creatorId'=>'user-boss'])->assertUnprocessable();
        $payload['requestId']='ops-employee-once';
        $id=$this->send($payload)->assertCreated()->json('data.id');
        $this->send($payload)->assertCreated()->assertJsonPath('data.id',$id);
        $this->assertCount(1,$this->items());
        $this->assertSame('TASK/302',$this->items('?taskId=source')[0]['taskNo']);
        $this->assertSame([],R19Notifications::operationUnread($creator));
        $this->login('other');
        $this->assertSame([],$this->items());
        $this->send(['action'=>'done','version'=>1],$id)->assertNotFound();
        $worker=$this->login('worker');
        $this->assertTrue($this->items()[0]['unread']);
        $this->send(['action'=>'read','version'=>1],$id)->assertOk();
        $this->assertSame([],R19Notifications::operationUnread($worker));
        $this->send(['action'=>'update','version'=>1,'note'=>'عم بجهزهم'],$id)->assertOk();
        $this->send(['action'=>'done','version'=>2,'note'=>'مجلد المعرض على الشير'],$id)->assertOk();
        $this->send(['action'=>'done','version'=>2],$id)->assertConflict();
        $this->send(['action'=>'update','version'=>3,'note'=>'إعادة فتح'],$id)->assertForbidden();
        $creator=$this->login('creator');
        $this->assertTrue($this->items()[0]['unread']);
        $inbox=collect(R19Notifications::inbox($creator)['items'])->where('sourceId',$id);
        $this->assertCount(1,$inbox);
        $this->assertStringContainsString('على الشير',$inbox->first()['body']);
        R19Notifications::acknowledge($creator,$inbox->first()['id'],['requestId'=>'ops-read-once']);
        $this->assertFalse($this->items()[0]['unread']);
        $this->assertSame($task,Task::find('source')->getAttributes());
        $this->assertSame(0,SupportRequest::count());
    }

    public function test_transfer_preserves_the_original_sender_files_and_task_but_not_logistics_authority(): void
    {
        $content='data:application/pdf;base64,'.base64_encode("%PDF-1.4\n%%EOF");
        $id=$this->send(['type'=>'logistics','taskId'=>'source','title'=>'تأمين معدات','destination'=>'القاعة',
            'files'=>[['name'=>'طلب.pdf','content'=>$content]]])->assertCreated()->json('data.id');
        $this->login('boss');
        $this->send(['action'=>'take','version'=>1,'ownerId'=>'user-operator'],$id)->assertOk();
        $this->login('operator');
        $r=$this->items()[0];
        $file=self::URL.'/'.$id.'/files/'.$r['files'][0]['key'];
        $this->get($file)->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->send(['action'=>'transfer','version'=>2,'reason'=>'بحاجة شراء'],$id)->assertOk();
        $this->assertSame('transferred',$this->items()[0]['status']);
        $this->get($file)->assertNotFound();
        $this->send(['action'=>'done','version'=>3],$id)->assertNotFound();
        $this->login('buyer');
        $r=$this->items()[0];
        $this->assertSame(['purchase','new','user-creator','source',''],array_map(fn($k)=>$r[$k],['type','status','creatorId','taskId','ownerId']));
        $this->get($file)->assertOk();
        $this->send(['action'=>'take','version'=>3],$id)->assertOk();
        $this->assertTrue($this->items()[0]['canFinance']);
        $this->send(['action'=>'done','version'=>4],$id)->assertUnprocessable();
        $this->send(['action'=>'transfer','version'=>4],$id)->assertForbidden();
        $this->login('creator');
        $this->assertCount(1,$this->items());
        $this->assertFalse($this->items()[0]['canFinance']);
        $this->assertArrayNotHasKey('financeStatus',$this->items()[0]);
        $this->assertSame($id,$this->items()[0]['id']);
    }

    public function test_direct_intake_and_calendar_day_boundaries_require_a_reason_to_reschedule(): void
    {
        $this->travelTo(now('Asia/Damascus')->setDate(2027,1,2)->setTime(23,58));
        $this->login('creator');
        $v=['type'=>'logistics','title'=>'توصيل مفاتيح','direct'=>true];
        $this->send($v)->assertForbidden();
        $this->login('operator');
        $this->send($v+['ownerId'=>'user-boss'])->assertForbidden();
        $id=$this->send($v)->assertCreated()->json('data.id');
        $this->assertSame('active',$this->items()[0]['status']);
        $this->assertTrue($this->items()[0]['updatedToday']);
        $this->travel(3)->minutes();
        $this->assertFalse($this->items()[0]['updatedToday']);
        $this->send(['action'=>'update','version'=>1,'due'=>'2027-01-03'],$id)->assertOk();
        $this->send(['action'=>'update','version'=>2,'due'=>'2027-01-04'],$id)->assertUnprocessable();
        $this->send(['action'=>'update','version'=>2,'due'=>'2027-01-04','reason'=>'تأخر التسليم'],$id)->assertOk();
        $this->assertStringContainsString('2027-01-03',$this->items()[0]['lastUpdate']);
        $this->login('driver');
        $this->assertSame([],$this->items());
        $this->login('boss');
        $this->assertCount(1,$this->items());
        $this->assertSame('2027-01-04',$this->items()[0]['due']);
        $this->send(['action'=>'fail','version'=>3],$id)->assertUnprocessable();
        $this->send(['action'=>'fail','version'=>3,'note'=>'أُلغي المشوار'],$id)->assertOk();
        $this->assertSame('failed',OperationsRequests::get($id)['status']);
        $this->travelBack();
    }

    public function test_task_purchase_is_separate_from_general_permissions_and_directory_is_minimal(): void
    {
        $this->login('creator');
        $people=$this->getJson('/api/operations/people')->assertOk()->json('data.items');
        $this->assertSame(['id','name','department'],array_keys($people[0]));
        $this->assertNotContains('user-creator',array_column($people,'id'));
        $v=['type'=>'purchase','title'=>'طباعة كتالوج'];
        $this->send($v)->assertForbidden();
        $this->send($v+['taskId'=>'source','direct'=>true])->assertForbidden();
        $this->send($v+['taskId'=>'source','files'=>[['name'=>'image.png','content'=>'data:image/png;base64,dGVzdA==']]])->assertUnprocessable();
        $this->send($v+['taskId'=>'source'])->assertCreated();
        $this->assertCount(1,$this->items('?taskId=source'));
    }
}
