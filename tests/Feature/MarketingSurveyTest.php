<?php

namespace Tests\Feature;

use App\Models\{AuditEvent, Customer, Employee, Setting, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Auth, DB};
use Tests\TestCase;

final class MarketingSurveyTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/marketing/surveys';
    private const STATUS = self::API.'/status?customerId=client';
    private const FORM = '/api/public/marketing-survey';
    private const SUBMIT = self::FORM.'/submit';
    private const TEMPLATES = '/api/marketing/templates';

    private Customer $customer;
    private User $editor;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->editor = $this->account('editor');
        $this->customer = Customer::create(['id' => 'client', 'version' => 1, 'data' => [
            'name' => 'Internal legal name', 'phone' => 'private phone', 'active' => true,
            'marketingProfile' => [
                'surveyName' => 'مقهى ورد',
                'discoveryQuestions' => [
                    ['id' => 'mq-03', 'question' => 'من زبائن {اسم العميل}؟', 'answer' => '', 'required' => true,
                        'custom' => false, 'group' => 'الجمهور', 'internalNote' => 'Private comment'],
                    ['id' => 'Q2', 'question' => 'Already answered', 'answer' => 'Private answer', 'required' => true],
                    ['id' => 'Q3', 'question' => 'مشروب مميّز؟', 'custom' => true],
                ],
                'guide' => ['tone' => 'Private tone'],
                'plans' => [['id' => 'P1', 'title' => 'Nonpublic draft', 'status' => 'draft']],
            ],
        ]]);
    }

    private function account(string $id, string $department = 'التسويق', array $data = []): User
    {
        return User::create([
            'id' => $id, 'username' => $id, 'password' => 'Test-only-password1!', 'role_id' => 'role_manager',
            'department' => $department, 'name' => $id, 'active' => true, 'auth_version' => 1,
            'must_change' => false, 'version' => 1, 'data' => $data,
        ]);
    }

    private function login(?User $actor = null): void
    {
        $this->actingAs($actor ?? $this->editor)->withSession(['auth_version' => 1, 'last_activity' => now()->timestamp]);
    }

    private function issue(): string
    {
        $this->login();
        $token = $this->postJson(self::API, ['customerId' => 'client', '_version' => $this->customer->fresh()->version])
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('data.status', 'active')
            ->json('data.token');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        Auth::forgetGuards();
        return $token;
    }

    private function responseFor(string $token, string $answer = 'قهوة'): array
    {
        return ['token' => $token, 'answers' => [['id' => 'mq-03', 'answer' => $answer]]];
    }

    public function test_only_unanswered_public_fields_are_visible_and_one_submission_updates_the_latest_customer(): void
    {
        $this->login();
        $this->getJson(self::STATUS)->assertJsonPath('data.status', 'none');
        $token = $this->issue();
        $this->assertGuest();
        $this->postJson(self::FORM, compact('token'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['success' => true, 'data' => [
                'customerName' => 'مقهى ورد', 'questions' => [
                    ['id' => 'mq-03', 'question' => 'من زبائن مقهى ورد؟', 'group' => 'الجمهور', 'required' => true],
                    ['id' => 'Q3', 'question' => 'مشروب مميّز؟', 'group' => '', 'required' => false],
                ],
            ]]);
        $doc = $this->customer->data;
        $doc['marketingProfile']['discoveryQuestions'][0]['internalNote'] = 'Recent note';
        $doc['phone'] = 'Changed in sales';
        $this->customer->update(['data' => $doc, 'version' => 2]);
        $revision = DB::table('app_locks')->where('id', 'business')->value('revision');
        $this->postJson(self::SUBMIT, $this->responseFor($token, 'الطلاب'))
            ->assertOk()->assertExactJson(['success' => true, 'data' => ['submitted' => true]]);
        $this->assertDatabaseHas('app_locks', ['id' => 'business', 'revision' => $revision + 1]);
        $fresh = $this->customer->fresh();
        $this->assertSame(3, $fresh->version);
        $this->assertSame('Changed in sales', $fresh->data['phone']);
        $profile = $fresh->data['marketingProfile'];
        $this->assertSame('الطلاب', $profile['discoveryQuestions'][0]['answer']);
        $this->assertSame('الطلاب', $profile['guide']['audience']);
        $this->assertSame('Recent note', $profile['discoveryQuestions'][0]['internalNote']);
        $this->assertSame('Private answer', $profile['discoveryQuestions'][1]['answer']);
        $this->assertSame('Nonpublic draft', $profile['plans'][0]['title']);
        $this->postJson(self::FORM, compact('token'))->assertGone();
        $this->postJson(self::SUBMIT, $this->responseFor($token, 'overwrite'))->assertGone();
        $this->login();
        $this->getJson(self::API.'/lock?customerId=client')->assertOk()->assertJsonPath('data.locked', true);
        $this->postJson(self::API, ['customerId' => 'client'])->assertConflict();
        $this->getJson(self::STATUS)->assertOk()->assertJsonPath('data.status', 'submitted')
            ->assertJsonMissingPath('data.token')->assertJsonMissingPath('data.digest');
        $this->patchJson('/api/customers/client', ['_version' => 2, 'marketingProfile' => $doc['marketingProfile']])
            ->assertConflict();
        $this->assertSame(3, $this->customer->fresh()->version);
        $this->assertStringNotContainsString($token, json_encode($fresh->data));
        $this->assertDatabaseCount('transactions', 0);
        $serialized = json_encode([AuditEvent::all(), Setting::all()], JSON_UNESCAPED_UNICODE);
        foreach ([$token, 'الطلاب', 'Recent note', 'Private answer'] as $secret) {
            $this->assertStringNotContainsString($secret, $serialized);
        }
    }

    public function test_only_canonical_questions_fill_empty_guide_fields_never_custom_existing_or_private_values(): void
    {
        $map = ['mq-03' => 'audience', 'mq-05' => 'competitors', 'mq-12' => 'brandEssence',
            'mq-13' => 'keyMessages', 'mq-14' => 'tone', 'mq-15' => 'likes',
            'mq-16' => 'dislikes', 'mq-17' => 'colors', 'mq-18' => 'references'];
        $doc = $this->customer->data;
        $profile = &$doc['marketingProfile'];
        $profile['surveyName'] = '  ';
        $profile['guide']['audience'] = '   ';
        $profile['guide']['likes'] = ['Original'];
        $profile['discoveryQuestions'] = $answers = [];
        foreach ($map as $id => $field) {
            $profile['discoveryQuestions'][] = ['id' => $id, 'question' => 'Question '.$id, 'custom' => $id === 'mq-05'];
            $answers[] = ['id' => $id, 'answer' => 'Reply '.$id];
        }
        $this->customer->update(['data' => $doc]);
        $token = $this->issue();
        $this->postJson(self::FORM, compact('token'))->assertJsonPath('data.customerName', 'Internal legal name');
        $this->postJson(self::SUBMIT, compact('token', 'answers'))->assertOk();
        $saved = $this->customer->fresh()->data['marketingProfile'];
        $this->assertArrayNotHasKey('competitors', $saved['guide']);
        $this->assertSame('Private tone', $saved['guide']['tone']);
        $this->assertSame(['Original'], $saved['guide']['likes']);
        foreach ($map as $id => $field) {
            if (!in_array($id, ['mq-05', 'mq-14', 'mq-15'], true)) $this->assertSame('Reply '.$id, $saved['guide'][$field]);
        }
        $this->assertSame(array_column($answers, 'answer'), array_column($saved['discoveryQuestions'], 'answer'));
        $this->login();
        $this->postJson(self::API, ['customerId' => 'client'])->assertConflict();
    }

    public function test_anonymous_answer_validation_cannot_alter_metadata_replace_answers_or_consume_the_link_on_failure(): void
    {
        $token = $this->issue();
        $valid = ['id' => 'mq-03', 'answer' => 'جواب'];
        foreach ([
            [], [['id' => 'Q3', 'answer' => 'Missing required']],
            [$valid, ['id' => 'Q2', 'answer' => 'Overwrite']],
            [$valid, ['id' => 'foreign', 'answer' => 'Injected']],
            [$valid, $valid], [$valid + ['internalNote' => 'Injected']],
            [['id' => 'mq-03', 'answer' => str_repeat('س', 3001)]],
            [['id' => 'mq-03', 'answer' => ['wrong type']]],
            [['id' => 'mq-03', 'answer' => " \u{200b}\n"]],
        ] as $answers) {
            $this->postJson(self::SUBMIT, compact('token', 'answers'))->assertUnprocessable();
        }
        $this->postJson(self::SUBMIT, $this->responseFor($token) + ['customerId' => 'other'])->assertUnprocessable();
        $this->assertSame(1, $this->customer->fresh()->version);
        $this->assertDatabaseHas('app_locks', ['id' => 'business', 'revision' => 0]);
        $this->postJson(self::SUBMIT, [
            'token' => $token, 'answers' => [$valid, ['id' => 'Q3', 'answer' => '']],
        ])->assertOk();
    }

    public function test_rotation_revoke_and_expiry_apply_to_view_and_submit_without_leaking_tokens(): void
    {
        $this->freezeTime();
        $old = $this->issue();
        $token = $this->issue();
        $this->assertNotSame($token, $old);
        $this->postJson(self::FORM, ['token' => $old])->assertGone();
        $this->postJson(self::SUBMIT, $this->responseFor($old))->assertGone();
        $this->postJson(self::FORM.'?token='.$token, [])->assertUnprocessable();
        $this->postJson(self::FORM, ['token' => ['invalid']])->assertGone();
        $this->assertStringNotContainsString($token, json_encode(Setting::all()));
        $this->login();
        $this->getJson(self::STATUS)->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.questionCount', 2)->assertJsonMissingPath('data.token')
            ->assertJsonMissingPath('data.digest')->assertJsonPath('data.expiresAt', now()->addDays(14)->toIso8601String());
        $this->postJson(self::API.'/revoke', ['customerId' => 'client'])->assertJsonPath('data.status', 'revoked');
        $this->postJson(self::FORM, compact('token'))->assertGone();
        $this->postJson(self::SUBMIT, $this->responseFor($token))->assertGone();
        $token = $this->issue();
        $this->travel(14)->days();
        $this->postJson(self::FORM, compact('token'))->assertGone();
        $this->postJson(self::SUBMIT, $this->responseFor($token))->assertGone();
        $this->login();
        $this->getJson(self::STATUS)->assertJsonPath('data.status', 'expired');
    }

    public function test_edited_questions_manual_answers_and_archiving_permanently_invalidate_links(): void
    {
        $original = $this->customer->data;
        foreach (['question', 'answer', 'required', 'group', 'custom', 'surveyName', 'active'] as $field) {
            $token = $this->issue();
            $doc = $original;
            if ($field === 'active') $doc['active'] = false;
            elseif ($field === 'surveyName') $doc['marketingProfile'][$field] = 'Changed';
            else $doc['marketingProfile']['discoveryQuestions'][0][$field] = match ($field) {
                'required' => false, 'custom' => true, default => 'Changed',
            };
            $this->customer->update(['data' => $doc]);
            $this->customer->update(['data' => $original]);
            $this->postJson(self::SUBMIT, $this->responseFor($token))->assertGone();
            $this->login();
            $this->getJson(self::STATUS)->assertJsonPath('data.status', 'stale');
        }
        $token = $this->issue();
        $this->customer->delete();
        $this->postJson(self::FORM, compact('token'))->assertGone();
    }

    public function test_private_templates_keep_only_question_fields_and_are_scoped_to_one_user(): void
    {
        $this->login();
        $name = 'Template A';
        $questions = $this->customer->data['marketingProfile']['discoveryQuestions'];
        $id = $this->postJson(self::TEMPLATES, compact('name', 'questions'))->assertOk()
            ->assertJsonPath('data.templates.0.questions.0.question', 'من زبائن {اسم العميل}؟')
            ->assertJsonPath('data.templates.0.questions.0.required', true)
            ->assertJsonMissingPath('data.templates.0.questions.0.internalNote')
            ->assertJsonMissingPath('data.templates.0.questions.1.answer')->json('data.id');
        $this->getJson(self::TEMPLATES)->assertJsonPath('data.templates.0.name', $name);
        $this->assertStringNotContainsString($name, json_encode(Setting::all()));
        $this->login($this->account('other'));
        $this->getJson(self::TEMPLATES)->assertJsonCount(0, 'data.templates');
        $this->deleteJson(self::TEMPLATES.'/'.$id)->assertNotFound();
        $this->login();
        $this->deleteJson(self::TEMPLATES.'/'.$id)->assertOk()->assertJsonCount(0, 'data.templates');
        $this->getJson(self::TEMPLATES)->assertJsonCount(0, 'data.templates');
        $this->postJson(self::TEMPLATES, ['name' => $name, 'questions' => [$questions[0], $questions[0]]])->assertUnprocessable();
    }

    public function test_moving_a_login_to_another_employee_does_not_transfer_templates_or_links(): void
    {
        $token = $this->issue();
        $this->login();
        $settings = Setting::count();
        $template = ['name' => 'Template A', 'questions' => [['question' => 'Example']]];
        $this->postJson(self::TEMPLATES, $template)->assertOk();
        $this->assertSame($settings + 1, Setting::count());
        Employee::create(['id' => 'new-editor', 'department' => 'التسويق',
            'data' => ['name' => 'New editor', 'department' => 'التسويق', 'active' => true]]);
        $root = $this->account('root');
        $root->update(['role_id' => 'app_programmer', 'is_root' => true]);
        $this->login($root);
        $this->patchJson('/api/users/editor', ['_version' => 1, 'employeeId' => 'new-editor'])->assertOk();
        $this->assertSame($settings, Setting::count());
        $this->postJson(self::FORM, compact('token'))->assertGone();
        $this->login($this->editor->fresh());
        $this->getJson(self::TEMPLATES)->assertOk()->assertJsonCount(0, 'data.templates');
        $this->postJson(self::TEMPLATES, $template)->assertOk();
        $this->login($root);
        $this->deleteJson('/api/users/editor', ['_version' => 2])->assertOk();
        $this->assertSame($settings, Setting::count());
    }

    public function test_bad_customer_profiles_or_stale_versions_cannot_issue(): void
    {
        $this->login();
        $this->postJson(self::API, ['customerId' => 'client', '_version' => 2])->assertConflict();
        foreach ([[], [['id' => 'x', 'question' => []]], [['id' => 'x', 'question' => '   ']],
            [['id' => 'x', 'question' => 'Q'], ['id' => 'x', 'question' => 'Other']],
            [['id' => 'x', 'question' => 'Q', 'required' => 'false']], array_fill(0, 101, ['id' => 'x', 'question' => 'Q'])] as $rows) {
            $this->customer->update(['data' => ['name' => 'Customer', 'marketingProfile' => ['discoveryQuestions' => $rows]]]);
            $this->postJson(self::API, ['customerId' => 'client'])->assertUnprocessable();
        }
    }

    public function test_user_must_have_marketing_edit_and_customer_access_and_link_owner_must_remain_eligible(): void
    {
        $this->postJson(self::API, ['customerId' => 'client'])->assertUnauthorized();
        $token = $this->issue();
        $this->login($this->account('sales', 'المبيعات', ['globalOverrides' => ['editCustomers' => true]]));
        $this->getJson(self::TEMPLATES)->assertForbidden();
        $this->getJson(self::STATUS)->assertForbidden();
        $this->postJson(self::API.'/revoke', ['customerId' => 'client'])->assertForbidden();
        $this->postJson(self::API, ['customerId' => 'client'])->assertForbidden();
        $this->editor->update(['active' => false]);
        $this->postJson(self::FORM, compact('token'))->assertGone();
        $this->postJson(self::SUBMIT, $this->responseFor($token))->assertGone();
    }

    public function test_public_routes_are_rate_limited_and_do_not_accept_form_or_query_authentication(): void
    {
        $this->post(self::FORM, ['token' => 'test'])->assertStatus(415);
        $this->postJson(self::FORM, ['token' => str_repeat('x', 1048577)])->assertStatus(413);
        for ($attempt = 0; $attempt < 12; ++$attempt) {
            $this->postJson(self::SUBMIT, ['token' => str_repeat('0', 64)])->assertGone();
        }
        $this->postJson(self::SUBMIT, ['token' => str_repeat('0', 64)])->assertTooManyRequests();
    }
}
