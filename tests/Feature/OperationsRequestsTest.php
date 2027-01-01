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
