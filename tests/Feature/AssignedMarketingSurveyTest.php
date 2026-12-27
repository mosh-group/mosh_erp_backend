<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Task, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

final class AssignedMarketingSurveyTest extends TestCase
{
    use RefreshDatabase;

    private const SURVEYS = '/api/marketing/surveys';
    private const PUBLIC_FORM = '/api/public/marketing-survey';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    private function login(): User
    {
        $this->seed();
        foreach (['staff', 'other'] as $key) {
            Employee::create(['id'=>$key, 'department'=>'التسويق',
                'data'=>['name'=>$key, 'department'=>'التسويق', 'active'=>true]]);
        }
        $user = User::create([
            'id'=>'survey-employee', 'employee_id'=>'staff', 'department'=>'التسويق',
            'name'=>'staff', 'username'=>'survey-employee', 'password'=>'Fixture-only-employee!',
            'active'=>true, 'must_change'=>false, 'auth_version'=>1, 'role_id'=>'role_employee',
            'data'=>['taskScope'=>'mine', 'moduleOverrides'=>['marketing'=>[
                'view'=>true, 'details'=>true, 'status'=>true,
            ]]],
        ]);
        $this->actingAs($user)->withSession(['auth_version'=>1, 'last_activity'=>time()]);
        return $user;
    }

    private function asGuest(): void
    {
        $this->flushSession();
        Auth::forgetGuards();
        $this->assertGuest();
    }

    private function assign(string $id, array $task = [], array $extra = []): Task
    {
        // Distinct customers can have the same name and must remain independently addressable.
        Customer::create(['id'=>$id, 'version'=>1, 'data'=>$extra + [
            'name'=>'شركة ورد', 'industry'=>'الغذاء', 'phone'=>'private-contact', 'pricing'=>'private-price',
            'marketingProfile'=>[
                'plans'=>[['title'=>'private-plan']], 'notes'=>[['text'=>'private-note']],
                'guide'=>['tone'=>'رسمية', 'private'=>'hidden-guide-field'],
            ],
        ]]);
        $data = $task + ['title'=>'Test', 'customerId'=>$id, 'department'=>'التسويق',
            'status'=>'in_progress', 'assigneeId'=>'staff', 'employeeState'=>'received'];
        return Task::create(['id'=>'assignment-'.$id, 'version'=>1, 'customer_id'=>$id,
            'department'=>$data['department'], 'status'=>$data['status'],
            'employee_id'=>$data['assigneeId'], 'data'=>$data]);
    }

    private function draft(string $customer = 'client'): array
    {
        return [
            'customerId'=>$customer, '_version'=>1, 'requestId'=>'draft-request-'.$customer,
            'surveyName'=>'مصنع ورد', 'surveyBranches'=>['معمل شيبس'],
            'discoveryQuestions'=>[
                ['id'=>'q1', 'question'=>'ما المنتج؟', 'answer'=>'شيبس', 'group'=>'النشاط'],
                ['id'=>'q2', 'question'=>'أين توزعون منتجات {اسم العميل}؟', 'group'=>'التوزيع',
                    'required'=>true, 'internalNote'=>'لا تُعرض للعميل'],
            ],
        ];
    }

    private function issue(): string
    {
        $this->postJson(self::SURVEYS.'/draft', $this->draft())->assertOk()->assertJsonPath('data._version', 2);
        return $this->postJson(self::SURVEYS, ['customerId'=>'client', '_version'=>2])
            ->assertOk()->assertJsonPath('data.questionCount', 1)->assertJsonPath('data.status', 'active')
            ->json('data.token');
    }

    public function test_marketing_employee_can_edit_the_survey_of_every_active_customer_even_without_a_task(): void
    {
        $user = $this->login();
        $this->assertFalse($user->allows('marketing', 'edit'));
        $this->assign('client');
        $this->assign('transferred', ['assigneeId'=>'other']);
        $this->assign('closed', ['status'=>'completed']);
        $this->assign('archived', ['archivedAt'=>now()->toIso8601String()]);
        $this->assign('deleted', ['deletedAt'=>now()->toIso8601String()]);
        $this->assign('design', ['department'=>'التصميم']);
        $this->assign('inactive', [], ['active'=>false]);
        $this->assign('removed', [], ['deletedAt'=>now()->toIso8601String()]);

        Customer::create(['id'=>'unassigned', 'version'=>1, 'data'=>['name'=>'شركة ورد', 'phone'=>'private']]);
        $rows = $this->getJson(self::SURVEYS.'/assigned')->assertOk()->json('data.customers');
        $this->assertEqualsCanonicalizing(array_map(fn ($id) => ['id'=>$id, 'name'=>'شركة ورد'],
            ['client','transferred','closed','archived','deleted','design','unassigned']), $rows);
        $project = $this->getJson(self::SURVEYS.'/assigned?customerId=client')->assertOk()->json('data');
        $this->assertEquals(['id'=>'client', 'name'=>'شركة ورد', '_version'=>1, 'industry'=>'الغذاء',
            'marketingProfile'=>['guide'=>['tone'=>'رسمية']]], $project);
        foreach (['transferred','closed','archived','deleted','design','unassigned'] as $id) {
            $this->getJson(self::SURVEYS.'/assigned?customerId='.$id)->assertOk()->assertJsonPath('data.id', $id);
        }
        foreach (['inactive','removed','missing'] as $id) {
            $this->getJson(self::SURVEYS.'/assigned?customerId='.$id)->assertNotFound();
            $this->postJson(self::SURVEYS.'/draft', $this->draft($id))->assertNotFound();
            $this->postJson(self::SURVEYS, ['customerId'=>$id])->assertNotFound();
        }
        $this->postJson(self::SURVEYS.'/draft', $this->draft('unassigned'))->assertOk()->assertJsonPath('data._version', 2);
        $this->postJson(self::SURVEYS, ['customerId'=>'unassigned', '_version'=>2])->assertOk();
        $this->assertSame('private', Customer::findOrFail('unassigned')->data['phone']);
        $this->assertSame(1, Customer::findOrFail('transferred')->version);
    }

    public function test_employee_drafts_and_guest_submits_only_unanswered_questions(): void
    {
        $user = $this->login();
        $this->assign('client');
        $token = $this->issue();
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        $this->postJson(self::SURVEYS.'/draft', $this->draft())->assertOk()->assertJsonPath('data._version', 2);
        $this->postJson(self::SURVEYS.'/draft', ['requestId'=>'stale-request'] + $this->draft())->assertConflict();

        $this->asGuest();
        $this->getJson(self::SURVEYS.'/assigned')->assertUnauthorized();
        $this->postJson(self::PUBLIC_FORM, ['token'=>$token])->assertOk()->assertExactJson([
            'success'=>true, 'data'=>['customerName'=>'مصنع ورد', 'questions'=>[[
                'id'=>'q2', 'question'=>'أين توزعون منتجات مصنع ورد؟', 'group'=>'التوزيع', 'required'=>true,
            ]]],
        ]);
        $answers = ['token'=>$token, 'answers'=>[['id'=>'q2','answer'=>'دمشق']]];
        $this->postJson(self::PUBLIC_FORM.'/submit', $answers)->assertOk()->assertJsonPath('data.submitted', true);
        $this->postJson(self::PUBLIC_FORM.'/submit', $answers)->assertStatus(410);

        $customer = Customer::findOrFail('client');
        $this->assertSame(3, $customer->version);
        $this->assertSame('private-price', $customer->data['pricing']);
        $this->assertSame('private-plan', data_get($customer->data,'marketingProfile.plans.0.title'));
        $this->actingAs($user->fresh())->withSession(['auth_version'=>1, 'last_activity'=>time()]);
        $result = $this->getJson(self::SURVEYS.'/assigned?customerId=client')->assertOk()
            ->assertJsonPath('data.marketingProfile.discoveryQuestions.0.answer', 'شيبس')
            ->assertJsonPath('data.marketingProfile.discoveryQuestions.1.answer', 'دمشق')
            ->assertJsonPath('data.marketingProfile.discoveryQuestions.1.internalNote', 'لا تُعرض للعميل');
        $this->assertStringNotContainsString('private-', $result->getContent());
        $this->getJson(self::SURVEYS.'/status?customerId=client')->assertOk()->assertJsonPath('data.status','submitted');
        $this->getJson(self::SURVEYS.'/lock?customerId=client')->assertOk()->assertJsonPath('data.locked', true)
            ->assertJsonPath('data._version', 3)->assertJsonPath('data.completedBy', 'العميل عبر الاستبيان');
        $this->postJson(self::SURVEYS.'/draft', ['requestId'=>'new-save', '_version'=>3] + $this->draft())->assertConflict();
        $this->postJson(self::SURVEYS, ['customerId'=>'client', '_version'=>3])->assertConflict();
    }

    public function test_task_transfer_keeps_survey_access_but_revoked_marketing_permissions_invalidate_the_link_and_retries(): void
    {
        $user = $this->login();
        $task = $this->assign('client');
        $token = $this->issue();
        $task->update(['employee_id'=>'other', 'data'=>['assigneeId'=>'other'] + $task->data]);
        $this->getJson(self::SURVEYS.'/assigned')->assertOk()->assertJsonCount(1, 'data.customers');
        $this->getJson(self::SURVEYS.'/assigned?customerId=client')->assertOk();
        $this->postJson(self::SURVEYS.'/draft', $this->draft())->assertOk();
        $this->getJson(self::SURVEYS.'/status?customerId=client')->assertOk()->assertJsonPath('data.status', 'active');
        $data = $user->data;
        $data['moduleOverrides']['marketing']['status'] = false;
        $user->update(['data'=>$data]);
        $this->actingAs($user->fresh());
        $this->getJson(self::SURVEYS.'/assigned')->assertForbidden();
        $this->getJson(self::SURVEYS.'/assigned?customerId=client')->assertForbidden();
        $this->postJson(self::SURVEYS.'/draft', $this->draft())->assertForbidden();
        $this->getJson(self::SURVEYS.'/status?customerId=client')->assertForbidden();
        $this->postJson(self::SURVEYS, ['customerId'=>'client'])->assertForbidden();
        $this->asGuest();
        $this->postJson(self::PUBLIC_FORM, ['token'=>$token])->assertStatus(410);
        $this->postJson(self::PUBLIC_FORM.'/submit', ['token'=>$token,
            'answers'=>[['id'=>'q2','answer'=>'دمشق']]])->assertStatus(410);
        $this->assertSame(2, Customer::findOrFail('client')->version);
    }

    public function test_disabled_actions_and_explicit_edit_denial_cannot_open_or_edit_surveys(): void
    {
        $user = $this->login();
        $this->assign('client');
        $base = $user->data;
        foreach (['view','details','status','edit'] as $action) {
            $data = $base;
            $data['moduleOverrides']['marketing'][$action] = false;
            $user->update(['data'=>$data]);
            $this->actingAs($user->fresh());
            $this->getJson(self::SURVEYS.'/assigned')->assertForbidden();
            $this->getJson(self::SURVEYS.'/assigned?customerId=client')->assertForbidden();
            $this->postJson(self::SURVEYS.'/draft', $this->draft())->assertForbidden();
            $this->postJson(self::SURVEYS, ['customerId'=>'client'])->assertForbidden();
        }
        $this->assertSame(1, Customer::findOrFail('client')->version);
    }

    public function test_draft_rejects_unrelated_customer_and_question_fields(): void
    {
        $this->login();
        $this->assign('client');
        $draft = $this->draft();
        $this->postJson(self::SURVEYS.'/draft', $draft + ['name'=>'اختبار'])->assertUnprocessable();
        $this->postJson(self::SURVEYS.'/draft', $draft + ['marketingProfile'=>['plans'=>[]]])->assertUnprocessable();
        $draft['discoveryQuestions'][0]['privateField'] = 'hidden';
        $this->postJson(self::SURVEYS.'/draft', $draft)->assertUnprocessable();
        $this->assertSame(1, Customer::findOrFail('client')->version);
    }

    public function test_only_unchanged_shared_questions_can_fill_the_guide_for_an_assigned_employee(): void
    {
        $this->login();
        $this->assign('client');
        $draft = $this->draft();
        $draft['discoveryQuestions'] = [
            ['id'=>'mq-03', 'question'=>'ما أوقات العمل؟', 'custom'=>false],
            ['id'=>'mq-15', 'question'=>'ما الذي تحبّونه في الصور والفيديوهات والنصوص، وهل لديكم مثال يعجبكم؟', 'custom'=>false],
        ];
        $this->postJson(self::SURVEYS.'/draft', $draft)->assertOk()
            ->assertJsonPath('data.marketingProfile.discoveryQuestions.0.custom', true)
            ->assertJsonPath('data.marketingProfile.discoveryQuestions.1.custom', false);
        $token = $this->postJson(self::SURVEYS, ['customerId'=>'client', '_version'=>2])->assertOk()->json('data.token');
        $this->asGuest();
        $this->postJson(self::PUBLIC_FORM.'/submit', ['token'=>$token, 'answers'=>[
            ['id'=>'mq-03', 'answer'=>'من التاسعة حتى الثالثة'],
            ['id'=>'mq-15', 'answer'=>'صور المنتجات الطبيعية'],
        ]])->assertOk();
        $profile = Customer::findOrFail('client')->data['marketingProfile'];
        $this->assertSame('من التاسعة حتى الثالثة', $profile['discoveryQuestions'][0]['answer']);
        $this->assertArrayNotHasKey('audience', $profile['guide']);
        $this->assertSame('صور المنتجات الطبيعية', $profile['guide']['likes']);
    }
}
