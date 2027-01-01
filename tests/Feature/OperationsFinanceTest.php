<?php

namespace Tests\Feature;

use App\Models\{AuditEvent, Employee, User};
use App\Support\{OperationsFinance, OperationsRequests, R19Notifications};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, File, Storage};
use Illuminate\Support\Str;
use Tests\TestCase;

final class OperationsFinanceTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/operations/finance/';
    private const REQUESTS = '/api/operations/requests';
    private string $id;
    private string $url;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        foreach (['requester'=>'التصميم','buyer'=>'المشتريات','other'=>'المشتريات','admin'=>'الإدارة',
            'low'=>'الإدارة','middle'=>'الإدارة','high'=>'الإدارة','alternate'=>'الإدارة','books'=>'المحاسبة'] as $id=>$dept) {
            Employee::create(['id'=>$id, 'department'=>$dept, 'status'=>'active',
                'data'=>['name'=>$id,'department'=>$dept,'active'=>true,'employmentStatus'=>'active']]);
            $modules = [User::departmentApp($dept)=>['view'=>true,'details'=>true]];
            if ($id === 'requester') $modules['purchases'] = ['create'=>true];
            User::create(['id'=>'ops-'.$id,'username'=>'ops-'.$id,'name'=>$id,'department'=>$dept,'employee_id'=>$id,
                'password'=>'Fixture-only-2026-finance','role_id'=>$id === 'admin' ? 'app_programmer' : 'role_employee',
                'is_root'=>$id === 'admin','active'=>true,'must_change'=>false,'auth_version'=>1,
                'data'=>['moduleOverrides'=>$modules]]);
        }
        $this->asAccount('requester');
        $this->id = $this->postJson(self::REQUESTS, ['requestId'=>'request-100','type'=>'purchase',
            'title'=>'تأمين كاميرا','details'=>'تصوير المعرض'])->assertCreated()->json('data.id');
        $this->url = self::PATH.$this->id;
        $this->asAccount('buyer');
        $this->postJson(self::REQUESTS.'/'.$this->id, ['requestId'=>'take-100','action'=>'take','version'=>1])->assertOk();
    }

    private function asAccount(string $id): void
    {
        $this->actingAs(User::findOrFail('ops-'.$id))->withSession(['auth_version'=>1,'last_activity'=>time()]);
    }

    private function policy(int $version = 0): array
    {
        return ['requestId'=>(string) Str::ulid(),'version'=>$version,'currency'=>'SYP','levels'=>[
            ['limit'=>'2000000','inclusive'=>false,'accounts'=>['ops-low']],
            ['limit'=>'5000000','inclusive'=>true,'accounts'=>['ops-middle','ops-alternate']],
            ['limit'=>null,'inclusive'=>true,'accounts'=>['ops-high']],
        ]];
    }

    private function prepare(): void
    {
        $this->asAccount('admin');
        $this->postJson(self::PATH.'settings', $this->policy())->assertOk();
        $this->asAccount('buyer');
    }

    private function offers(int $version = 2): array
    {
        return ['requestId'=>(string) Str::ulid(),'version'=>$version,'currency'=>'SYP','policyVersion'=>1,
            'direct'=>false,'recommendation'=>1,'reason'=>'private-proposal','approverId'=>'ops-low',
            'quotes'=>[['supplier'=>'private-A','amount'=>'1500000'],['supplier'=>'private-B','amount'=>'7100000']]];
    }

    private function decision(int $version, string $action = 'approve'): array
    {
        return ['requestId'=>(string) Str::ulid(),'version'=>$version,'action'=>$action,'chosen'=>1];
    }

    private function notification(string $account): ?array
    {
        $notices = R19Notifications::inbox(User::findOrFail('ops-'.$account));
        return collect($notices['items'])->firstWhere('sourceId', $this->id);
    }

    public function test_least_price_routes_then_a_higher_choice_escalates_without_exposing_prices(): void
    {
        $this->prepare();
        $offers = $this->offers();
        $offers['quotes'][0]['quotedAmount'] = '2100000';
        $this->postJson($this->url.'/submit', ['approverId'=>'ops-high']+$offers)->assertUnprocessable();
        $this->postJson($this->url.'/submit', $offers)->assertOk();
        $this->postJson($this->url.'/submit', $offers)->assertOk();
        $this->postJson($this->url.'/decision', $this->decision(3))->assertForbidden();
        $this->postJson(self::REQUESTS.'/'.$this->id, ['requestId'=>'too-soon','action'=>'done','version'=>3])->assertUnprocessable();
        $this->asAccount('low');
        $this->getJson(self::PATH.'inbox')->assertJsonPath('data.pending.0.id',$this->id);
        $this->getJson($this->url)->assertJsonPath('data.record.recommendation',1)->assertJsonPath('data.canDecide',true);
        $this->assertArrayHasKey($this->id, R19Notifications::operationUnread(User::findOrFail('ops-low')));
        $notice = $this->notification('low');
        $this->assertTrue($notice['details']['approval']);
        $this->assertStringNotContainsString('private-', json_encode($notice));
        $this->assertStringNotContainsString('7100000', json_encode($notice));
        $this->postJson($this->url.'/decision', ['amount'=>'1']+$this->decision(3))->assertUnprocessable();
        $this->postJson($this->url.'/decision', $this->decision(3))->assertJsonPath('data.status','pending');
        $this->assertNull($this->notification('low'));
        $this->assertTrue($this->notification('high')['details']['approval']);
        foreach (['requester','admin','other','low','middle','books'] as $account) {
            $this->asAccount($account);
            $this->getJson($this->url)->assertForbidden();
            $this->getJson(self::PATH.'inbox')->assertJsonCount(0,'data.pending');
        }
        $this->asAccount('high');
        $this->getJson('/api/r34/approvals')->assertOk()->assertJsonPath('data.pendingCount',1);
        $this->getJson($this->url)->assertJsonPath('data.record.chosen',1);
        $this->postJson($this->url.'/decision', $this->decision(3))->assertConflict();
        $this->postJson($this->url.'/decision', $this->decision(4))->assertJsonPath('data.status','approved');
        $this->assertNull($this->notification('high'));
        $this->getJson('/api/r34/approvals')->assertOk()->assertJsonPath('data.pendingCount',0);
        $this->assertFalse($this->notification('buyer')['details']['approval']);
        $this->asAccount('books');
        $this->getJson(self::PATH.'inbox')->assertJsonPath('data.accounting.0.id',$this->id);
        $this->getJson($this->url)->assertJsonCount(1,'data.record.quotes')->assertJsonPath('data.record.quotes.0.supplier','private-B')
            ->assertJsonMissingPath('data.record.history')->assertJsonMissingPath('data.record.reason');
        $this->asAccount('buyer');
        $this->getJson($this->url)->assertJsonPath('data.record.approvedById','ops-high');
        $this->postJson(self::REQUESTS.'/'.$this->id, ['requestId'=>'approved-only','action'=>'done','version'=>5])
            ->assertUnprocessable();
        $this->postJson($this->url.'/decision', $this->decision(5, 'purchased'))->assertJsonPath('data.status','purchased');
        $this->assertSame('تم الشراء وبانتظار التسليم', $this->notification('requester')['body']);
        $this->postJson(self::REQUESTS.'/'.$this->id, ['requestId'=>'request-completed','action'=>'done','version'=>6])->assertOk();
        $this->asAccount('requester');
        $this->getJson($this->url)->assertForbidden();
        $this->getJson(self::REQUESTS)->assertOk()->assertJsonPath('data.items.0.status','done')
            ->assertJsonMissingPath('data.items.0.financeStatus')->assertDontSee('private-');
        $this->assertStringNotContainsString('private-',json_encode(OperationsRequests::get($this->id)));
        $this->assertStringNotContainsString('private-',AuditEvent::where('record_id',$this->id)->get()->toJson());
    }

    public function test_thresholds_named_reviewer_direct_reason_and_price_changes_require_new_approval(): void
    {
        $this->getJson(self::PATH.'settings')->assertForbidden();
        $this->postJson(self::PATH.'settings',$this->policy())->assertForbidden();
        $this->postJson($this->url.'/submit',$this->offers())->assertUnprocessable();
        $this->prepare();
        $direct = ['quotes'=>[['supplier'=>'direct','amount'=>'5000000']],'direct'=>true,'recommendation'=>0,'approverId'=>'ops-middle'];
        $this->postJson($this->url.'/submit', ['reason'=>'']+$direct+$this->offers())->assertUnprocessable();
        $this->postJson($this->url.'/submit', ['approverId'=>'ops-high']+$direct+$this->offers())->assertUnprocessable();
        $this->postJson($this->url.'/submit',$direct+$this->offers())->assertOk();
        $this->asAccount('alternate');
        $this->getJson($this->url)->assertForbidden();
        $this->asAccount('middle');
        $this->postJson($this->url.'/decision',['chosen'=>0]+$this->decision(3))->assertJsonPath('data.status','approved');
        $this->asAccount('buyer');
        $direct['quotes'][0]['amount']='5000000.01';
        $this->postJson($this->url.'/submit',$direct+$this->offers(4))->assertUnprocessable();
        $direct['approverId']='ops-high';
        $this->postJson($this->url.'/submit',$direct+$this->offers(4))->assertJsonPath('data.status','pending');
        $this->postJson($this->url.'/decision', $this->decision(5,'purchased'))->assertConflict();
        $this->asAccount('high');
        $this->postJson($this->url.'/decision', $this->decision(5,'revision'))->assertUnprocessable();
        $this->postJson($this->url.'/decision', ['note'=>'مفاوضة']+$this->decision(5,'revision'))->assertJsonPath('data.status','revision');
        $this->asAccount('buyer');
        $direct['quotes'][0]['amount']='2000000';
        $direct['approverId']='ops-alternate';
        $this->postJson($this->url.'/submit',$direct+$this->offers(6))->assertOk();
        $this->asAccount('alternate');
        $this->postJson($this->url.'/decision', ['note'=>'غير مناسب']+$this->decision(7,'reject'))->assertJsonPath('data.status','rejected');
    }

    public function test_private_files_recheck_assignment_and_revocation(): void
    {
        $temporary = sys_get_temp_dir().'/mosh-ops-finance-'.Str::ulid();
        Storage::set('local', Storage::build(['driver'=>'local','root'=>$temporary,'throw'=>true]));
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($temporary));
        $this->prepare();
        $pdf = UploadedFile::fake()->createWithContent('offer.pdf',"%PDF-1.4\nprivate quote\n%%EOF");
        $this->post($this->url.'/submit', ['attachments'=>[1=>$pdf]]+$this->offers(), ['Accept'=>'application/json'])->assertOk();
        $key = $this->getJson($this->url)->json('data.record.quotes.1.file.key');
        $download = $this->url.'/file/'.$key;
        $this->asAccount('requester');
        $this->getJson($download)->assertForbidden();
        $this->asAccount('low');
        $this->get($download)->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->asAccount('admin');
        $same = $this->policy(1);
        $same['levels'][1]['accounts'] = array_reverse($same['levels'][1]['accounts']);
        $this->postJson(self::PATH.'settings', $same)->assertJsonPath('data.version',1);
        $this->assertSame('pending',OperationsRequests::get($this->id)['financeStatus']);
        $policy = $this->policy(1);
        $policy['levels'][0]['accounts'] = ['ops-alternate'];
        $this->postJson(self::PATH.'settings', $policy)->assertOk();
        $this->asAccount('low');
        $this->getJson($download)->assertForbidden();
        $this->postJson($this->url.'/decision', $this->decision(4))->assertForbidden();
        $this->assertNull($this->notification('low'));
        $this->asAccount('buyer');
        $this->postJson($this->url.'/submit',$this->offers(3))->assertConflict();
        $this->getJson($this->url)->assertJsonPath('data.record.status','revision');
        $this->assertNotNull($this->notification('buyer'));
        $this->postJson($this->url.'/submit', ['policyVersion'=>2,'approverId'=>'ops-alternate']+$this->offers(4))->assertOk();
        $this->assertTrue($this->notification('alternate')['details']['approval']);
    }

    public function test_uninvolved_account_does_not_scan_financial_documents_and_a_requester_cannot_be_a_reviewer(): void
    {
        $this->asAccount('admin');
        $settings=$this->policy();
        $settings['levels'][0]['accounts']=['ops-requester','ops-buyer','ops-low'];
        $this->postJson(self::PATH.'settings', $settings)->assertOk();
        $this->asAccount('buyer');
        $this->getJson($this->url)->assertJsonCount(1,'data.policy.levels.0.accounts')
            ->assertJsonPath('data.policy.levels.0.accounts.0.id','ops-low');
        $this->postJson($this->url.'/submit', ['approverId'=>'ops-requester']+$this->offers())->assertUnprocessable();
        $this->postJson($this->url.'/submit', ['approverId'=>'ops-buyer']+$this->offers())->assertUnprocessable();
        $this->postJson($this->url.'/submit', $this->offers())->assertOk();
        $other=User::findOrFail('ops-other');
        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $this->assertSame([],OperationsFinance::inbox($other));
            $this->assertCount(1,DB::getQueryLog());
            $this->assertStringNotContainsString('_ops_finance:',json_encode(DB::getQueryLog()));
        } finally {
            DB::disableQueryLog();
        }
    }
}
