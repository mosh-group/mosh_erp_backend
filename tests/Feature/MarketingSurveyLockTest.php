<?php

namespace Tests\Feature;

use App\Models\{AuditEvent, Customer, Employee, Setting, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class MarketingSurveyLockTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/marketing/surveys';
    private const LOCK = self::API.'/lock';
    private const QUEUE = self::API.'/requests';
    private const PUBLIC_FORM = '/api/public/marketing-survey';
    private const PROFILE = [
        'surveyName'=>'متجر ورد', 'surveyBranches'=>['أزهار'],
        'discoveryQuestions'=>[
            ['id'=>'q1', 'question'=>'ما المنتج؟', 'answer'=>'ورد', 'required'=>true],
            ['id'=>'q2', 'question'=>'كيف توصلون الطلبات؟', 'answer'=>''],
        ],
        'guide'=>['tone'=>'رسمية'], 'plans'=>[],
    ];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        foreach (['staff','editor','lead','root'] as $id) {
            Employee::create(['id'=>$id, 'department'=>'التسويق', 'data'=>[
                'name'=>$id, 'department'=>'التسويق', 'active'=>true,
            ]]);
            User::create([
                'id'=>'survey-'.$id, 'employee_id'=>$id, 'username'=>'survey-'.$id, 'name'=>$id,
                'password'=>'Example-only-password1!', 'department'=>'التسويق', 'active'=>true,
                'must_change'=>false, 'auth_version'=>1, 'is_root'=>$id === 'root',
                'role_id'=>match ($id) {
                    'staff'=>'role_employee', 'root'=>'app_programmer', default=>'role_manager',
                },
                'data'=>$id === 'staff' ? ['taskScope'=>'mine', 'moduleOverrides'=>[
                    'marketing'=>['view'=>true, 'details'=>true, 'status'=>true],
                ]] : [],
            ]);
        }
        Setting::findOrFail('department-managers')->update(['value'=>['التسويق'=>'lead']]);
        Customer::create(['id'=>'client', 'version'=>1, 'data'=>[
            'name'=>'شركة ورد', 'marketingProfile'=>self::PROFILE,
        ]]);
        $this->login('staff');
    }

    private function login(string $id): void
    {
        $this->actingAs(User::findOrFail('survey-'.$id))
            ->withSession(['auth_version'=>1, 'last_activity'=>time()]);
    }

    private function change(string $action, int $version, string $reason = ''): TestResponse
    {
        return $this->postJson(self::LOCK, [
            'customerId'=>'client', '_version'=>$version, 'action'=>$action, 'reason'=>$reason,
        ]);
    }

    public function test_completion_requires_at_least_one_answer_and_all_required_questions(): void
    {
        $this->getJson(self::LOCK.'?customerId=client')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.locked', false)->assertJsonPath('data.pending', false)
            ->assertJsonPath('data.canManage', false)->assertJsonPath('data._version', 1);
        $this->change('request', 1)->assertConflict();
        $this->postJson(self::LOCK, ['action'=>'complete', 'customerId'=>'client', '_version'=>1,
            'requestedBy'=>'lead'])->assertUnprocessable();
        $this->change('complete', 1, str_repeat('a', 1001))->assertUnprocessable();
        $customer = Customer::findOrFail('client');
        $blank = ['id'=>'q1', 'question'=>'ما المنتج؟', 'answer'=>' '];
        foreach ([[], [$blank], [['required'=>true] + $blank, ['id'=>'q2','question'=>'الاسم؟','answer'=>'فاعل']]] as $rows) {
            $data = $customer->data;
            $data['marketingProfile']['discoveryQuestions'] = $rows;
            $customer->update(['data'=>$data]);
            $this->change('complete', 1)->assertUnprocessable();
        }
        $this->getJson(self::LOCK.'?customerId=client')->assertJsonPath('data.locked', false)
            ->assertJsonPath('data._version', 1);
    }

    public function test_staff_completion_blocks_old_and_new_links_and_unrelated_customer_updates_keep_the_lock(): void
    {
        $token = $this->postJson(self::API, ['customerId'=>'client', '_version'=>1])->assertOk()->json('data.token');
        $this->change('complete', 1)->assertOk()->assertJsonPath('data.locked', true)
            ->assertJsonPath('data.completedBy', 'staff')->assertJsonPath('data._version', 2);
        $this->change('complete', 2)->assertConflict();
        $this->postJson(self::PUBLIC_FORM, ['token'=>$token])->assertStatus(410);
        $this->postJson(self::PUBLIC_FORM.'/submit', [
            'token'=>$token, 'answers'=>[['id'=>'q2', 'answer'=>'شحن']],
        ])->assertStatus(410);
        $this->postJson(self::API, ['customerId'=>'client', '_version'=>2])->assertConflict();
        $this->login('lead');
        $this->postJson(self::API, ['customerId'=>'client', '_version'=>2])->assertConflict();
        foreach ([['surveyName'=>'تعديل'], ['surveyBranches'=>['غذاء']], ['discoveryQuestions'=>[]]] as $changes) {
            $this->patchJson('/api/customers/client', ['_version'=>2,
                'marketingProfile'=>$changes + self::PROFILE])->assertConflict();
        }
        $this->login('root');
        $this->patchJson('/api/customers/client', ['_version'=>2, 'marketingProfile'=>[]])->assertConflict();
        $guide = ['guide'=>['tone'=>'ودودة']] + self::PROFILE;
        $this->patchJson('/api/customers/client', ['_version'=>2, 'marketingProfile'=>$guide])->assertOk();
        $this->getJson(self::LOCK.'?customerId=client')->assertOk()->assertJsonPath('data.locked', true)
            ->assertJsonPath('data._version', 3);
        $this->assertEquals($guide, Customer::findOrFail('client')->data['marketingProfile']);
        $this->login('staff');
        $this->change('request', 3)->assertOk();
        $this->login('lead');
        $this->change('approve', 4)->assertOk()->assertJsonPath('data.locked', false);
        $this->postJson(self::PUBLIC_FORM, ['token'=>$token])->assertStatus(410);
        $this->postJson(self::API, ['customerId'=>'client', '_version'=>5])->assertOk();
    }

    public function test_only_the_marketing_lead_or_root_can_decide_and_decisions_bind_to_the_current_request(): void
    {
        $this->change('complete', 1)->assertOk();
        $this->change('request', 2, 'تغيير مواعيد التوصيل')->assertOk()->assertJsonPath('data.pending', true)
            ->assertJsonPath('data.locked', true)->assertJsonPath('data.requestedBy', 'staff')
            ->assertJsonPath('data.canDecide', false);
        $this->change('request', 3)->assertConflict();
        foreach (['staff', 'editor'] as $id) {
            $this->login($id);
            $this->getJson(self::QUEUE)->assertForbidden();
            $this->change('approve', 3)->assertForbidden();
            $this->change('reject', 3)->assertForbidden();
        }
        $this->login('lead');
        $pending = $this->getJson(self::QUEUE)->assertOk()->assertJsonCount(1, 'data.requests')
            ->assertJsonPath('data.requests.0.customerId', 'client')
            ->assertJsonPath('data.requests.0.customerName', 'شركة ورد')
            ->assertJsonPath('data.requests.0.requestedBy', 'staff')
            ->assertJsonPath('data.requests.0.reason', 'تغيير مواعيد التوصيل')
            ->assertJsonPath('data.requests.0._version', 3)->assertJsonPath('data.requests.0.canDecide', true);
        $this->assertNotEmpty($pending->json('data.requests.0.requestedAt'));
        $this->change('reject', 3, 'أرفق التفاصيل')->assertOk()->assertJsonPath('data.locked', true)
            ->assertJsonPath('data.pending', false)->assertJsonPath('data.decision', 'reject')
            ->assertJsonPath('data.decisionReason', 'أرفق التفاصيل');
        $this->getJson(self::QUEUE)->assertJsonCount(0, 'data.requests');
        $this->change('approve', 4)->assertConflict();
        $this->login('staff');
        $this->change('request', 4, 'التوصيل حتى الثامنة')->assertOk()->assertJsonPath('data.decision', null);
        $this->login('lead');
        $this->change('approve', 3)->assertConflict();
        $this->change('approve', 5)->assertOk()->assertJsonPath('data.locked', false)
            ->assertJsonPath('data.pending', false)->assertJsonPath('data.decision', 'approve')
            ->assertJsonPath('data.decidedBy', 'lead')->assertJsonPath('data._version', 6);
        $this->getJson(self::QUEUE)->assertJsonCount(0, 'data.requests');
        $this->login('staff');
        $updated = self::PROFILE['discoveryQuestions'];
        $updated[1]['answer'] = 'حتى الثامنة';
        $this->postJson(self::API.'/draft', ['customerId'=>'client', '_version'=>6, 'requestId'=>'edited-form',
            'discoveryQuestions'=>$updated, 'surveyBranches'=>['أزهار'], 'surveyName'=>'متجر ورد',
        ])->assertOk()->assertJsonPath('data._version', 7);
        $this->change('complete', 7)->assertOk()->assertJsonPath('data.locked', true)
            ->assertJsonPath('data.decision', null)->assertJsonPath('data.requestedBy', null);
        $this->assertSame('حتى الثامنة', Customer::findOrFail('client')->data['marketingProfile']['discoveryQuestions'][1]['answer']);
        $event = AuditEvent::where('resource', 'marketing-survey-locks')->where('action', 'approve')->sole();
        $this->assertSame('survey-lead', $event->actor_id);
        $this->assertSame('survey-staff', $event->after_data['requesterId']);
        $this->assertSame('التوصيل حتى الثامنة', $event->after_data['reason']);
        $this->assertNotEmpty($event->after_data['requestedAt']);
        $this->assertNotEmpty($event->after_data['decidedAt']);
    }

    public function test_the_manager_cannot_approve_a_personal_request_but_an_independent_root_account_can(): void
    {
        $this->login('lead');
        $this->change('complete', 1)->assertOk();
        $this->change('request', 2)->assertOk()->assertJsonPath('data.canManage', true)
            ->assertJsonPath('data.canDecide', false);
        $this->getJson(self::QUEUE)->assertOk()->assertJsonPath('data.requests.0.canDecide', false);
        $this->change('approve', 3)->assertForbidden();
        $this->change('reject', 3)->assertForbidden();
        $this->login('root');
        $this->getJson(self::QUEUE)->assertOk()->assertJsonPath('data.requests.0.canDecide', true);
        $this->change('approve', 3)->assertOk()->assertJsonPath('data.locked', false);
    }

    public function test_customer_transactions_and_undo_cannot_revert_a_locked_questionnaire(): void
    {
        $this->login('editor');
        $profile = ['surveyName'=>'عرض جديد'] + self::PROFILE;
        $operation = ['resource'=>'customers', 'id'=>'client', 'action'=>'update', 'version'=>1,
            'data'=>['marketingProfile'=>$profile]];
        $tx = $this->postJson('/api/transactions', ['operations'=>[$operation]], ['Idempotency-Key'=>'before-lock'])
            ->assertOk()->json('data.transactionId');
        $this->change('complete', 2)->assertOk();
        $this->postJson('/api/transactions/'.$tx.'/undo', [], ['Idempotency-Key'=>'undo-locked'])->assertConflict();
        $operation['version'] = 3;
        $operation['data']['marketingProfile']['discoveryQuestions'][0]['answer'] = 'تعديل';
        $this->postJson('/api/transactions', ['operations'=>[$operation]], ['Idempotency-Key'=>'after-lock'])
            ->assertConflict();
        $customer = Customer::findOrFail('client');
        $this->assertSame(3, $customer->version);
        $this->assertEquals($profile, $customer->data['marketingProfile']);
    }
}
