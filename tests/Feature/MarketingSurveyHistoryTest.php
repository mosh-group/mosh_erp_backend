<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Setting, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Auth, DB};
use Tests\TestCase;

final class MarketingSurveyHistoryTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/marketing/surveys';
    private const HISTORY = self::API.'/history?customerId=client';
    private const RESTORE = self::API.'/restore';
    private const PROFILE = [
        'surveyName' => 'دار الألوان', 'surveyBranches' => ['paint'],
        'discoveryQuestions' => [
            ['id' => 'q1', 'question' => 'ما الذي تفضّلونه؟', 'group' => 'تفضيلات',
                'answer' => 'Original reply', 'internalNote' => 'Confidential note', 'custom' => true, 'required' => true],
        ],
        'guide' => ['colors' => 'Red'], 'notes' => [['text' => 'Unrelated note']],
    ];

    private User $manager;
    private User $editor;
    private Customer $customer;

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
        $this->manager = $this->account('manager');
        Setting::findOrFail('department-managers')->update(['value' => ['التسويق' => 'manager']]);
        $this->customer = Customer::create(['id' => 'client', 'version' => 1, 'data' => [
            'name' => 'Customer', 'phone' => 'Private phone', 'marketingProfile' => self::PROFILE,
        ]]);
        $this->login($this->editor);
    }

    private function account(string $id): User
    {
        Employee::create(['id' => $id, 'department' => 'التسويق', 'data' => [
            'name' => $id, 'department' => 'التسويق', 'active' => true,
        ]]);
        return User::create([
            'id' => $id, 'employee_id' => $id, 'username' => $id, 'name' => 'Test '.$id, 'password' => 'Fixture-123!',
            'role_id' => 'role_manager', 'department' => 'التسويق', 'active' => true,
            'must_change' => false, 'auth_version' => 1, 'version' => 1, 'data' => [],
        ]);
    }

    private function login(User $user): void
    {
        $this->actingAs($user)->withSession(['auth_version' => 1, 'last_activity' => now()->timestamp]);
    }

    private function change(): array
    {
        $new = self::PROFILE;
        $new['surveyName'] = 'Revised display';
        $new['surveyBranches'] = ['design'];
        $new['discoveryQuestions'][0]['answer'] = 'New reply';
        $new['discoveryQuestions'][0]['internalNote'] = 'Updated note';
        $new['guide']['colors'] = 'New green';
        $this->patchJson('/api/customers/client', ['_version' => 1, 'marketingProfile' => $new])->assertOk();
        $this->login($this->manager);
        return $this->getJson(self::HISTORY)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonCount(1, 'data.versions')->json('data.versions.0');
    }

    private function payload(string $id, int $version = 2): array
    {
        return ['customerId' => 'client', '_version' => $version, 'versionId' => $id];
    }

    public function test_encrypted_snapshots_have_a_metadata_only_index_and_are_bound_to_one_customer_and_manager(): void
    {
        $row = $this->change();
        $this->assertSame('Test editor', $row['actor']);
        $this->assertSame('editor', $row['source']);
        $this->assertSame(1, $row['answeredCount']);
        $this->assertSame(1, $row['questionCount']);
        $this->assertArrayNotHasKey('questions', $row);
        $id = $row['id'];
        $path = self::HISTORY.'&versionId='.$id;
        $this->getJson($path)->assertOk()->assertJsonPath('data.version.surveyName', 'دار الألوان')
            ->assertJsonPath('data.version.surveyBranches', ['paint'])
            ->assertJsonPath('data.version.questions.0.internalNote', 'Confidential note')
            ->assertJsonMissingPath('data.version.phone')->assertJsonMissingPath('data.version.guide')
            ->assertJsonMissingPath('data.version.notes');
        $stored = json_encode(Setting::where('id', 'like', 'marketing-survey-history:%')->get(), JSON_UNESCAPED_UNICODE);
        foreach (['Confidential note', 'Original reply', 'دار الألوان', 'Test editor'] as $value) {
            $this->assertStringNotContainsString($value, $stored);
        }
        Customer::create(['id' => 'second', 'version' => 2, 'data' => ['name' => 'Unrelated']]);
        $this->getJson(self::API.'/history?customerId=second&versionId='.$id)->assertNotFound();
        $this->postJson(self::RESTORE, ['customerId' => 'second'] + $this->payload($id))->assertNotFound();
        $this->login($this->editor);
        $this->getJson(self::HISTORY)->assertForbidden();
        $this->getJson($path)->assertForbidden();
        $this->postJson(self::RESTORE, $this->payload($id))->assertForbidden();
        $this->editor->update(['role_id' => 'app_programmer', 'is_root' => true]);
        $this->login($this->editor->fresh());
        $this->getJson($path)->assertOk();
        $this->customer->fresh()->delete();
        $this->assertFalse(Setting::where('id', 'like', 'marketing-survey-history:%')->exists());
    }

    public function test_restore_is_version_checked_reversible_and_preserves_lock_and_non_survey_changes(): void
    {
        $id = $this->change()['id'];
        $this->postJson(self::API.'/lock', [
            'customerId' => 'client', '_version' => 2, 'action' => 'complete',
        ])->assertOk()->assertJsonPath('data.locked', true)->assertJsonPath('data._version', 3);
        $revision = DB::table('app_locks')->where('id', 'business')->value('revision');
        $this->postJson(self::RESTORE, $this->payload($id))->assertConflict();
        $this->postJson(self::RESTORE, $this->payload($id, 3) + ['questions' => []])->assertUnprocessable();
        $this->getJson(self::HISTORY)->assertJsonCount(1, 'data.versions');
        $this->postJson(self::RESTORE, $this->payload($id, 3))->assertOk()->assertJsonPath('data._version', 4);
        $this->assertDatabaseHas('app_locks', ['id' => 'business', 'revision' => $revision + 1]);
        $profile = $this->customer->fresh()->data['marketingProfile'];
        foreach (['surveyName', 'surveyBranches', 'discoveryQuestions'] as $field) {
            $this->assertSame(self::PROFILE[$field], $profile[$field]);
        }
        $this->assertSame('New green', $profile['guide']['colors']);
        $this->assertSame('Private phone', $this->customer->fresh()->data['phone']);
        $this->getJson(self::API.'/lock?customerId=client')->assertOk()->assertJsonPath('data.locked', true);
        $this->postJson(self::RESTORE, $this->payload($id, 4))->assertConflict();
        $back = $this->getJson(self::HISTORY)->assertJsonCount(2, 'data.versions')
            ->assertJsonPath('data.versions.0.source', 'restore')->assertJsonPath('data.versions.0.actor', 'Test manager')
            ->json('data.versions.0.id');
        $this->postJson(self::RESTORE, $this->payload($back, 4))->assertOk()->assertJsonPath('data._version', 5);
        $this->assertSame('New reply', $this->customer->fresh()->data['marketingProfile']['discoveryQuestions'][0]['answer']);
        $this->getJson(self::API.'/lock?customerId=client')->assertOk()->assertJsonPath('data.locked', true);
    }

    public function test_public_submission_has_an_external_source_and_restoring_it_does_not_reissue_the_link(): void
    {
        $doc = $this->customer->data;
        $doc['marketingProfile']['discoveryQuestions'][0]['answer'] = '';
        $this->customer->update(['data' => $doc, 'version' => 2]);
        $token = $this->postJson(self::API, ['customerId' => 'client'])->assertOk()->json('data.token');
        $this->flushSession();
        Auth::forgetGuards();
        $this->postJson('/api/public/marketing-survey/submit', [
            'token' => $token, 'answers' => [['id' => 'q1', 'answer' => 'Received reply']],
        ])->assertOk();
        $this->login($this->manager);
        $id = $this->getJson(self::HISTORY)->assertOk()->assertJsonCount(2, 'data.versions')
            ->assertJsonPath('data.versions.0.actor', 'العميل عبر الاستبيان')
            ->assertJsonPath('data.versions.0.source', 'customer')
            ->assertJsonPath('data.versions.0.answeredCount', 0)->json('data.versions.0.id');
        $this->postJson(self::RESTORE, $this->payload($id, 3))->assertOk();
        $this->postJson('/api/public/marketing-survey', compact('token'))->assertGone();
        $backup = $this->getJson(self::HISTORY)->assertJsonCount(3, 'data.versions')->json('data.versions.0.id');
        $this->getJson(self::HISTORY.'&versionId='.$backup)->assertJsonPath('data.version.questions.0.answer', 'Received reply');
    }

    public function test_no_history_for_default_initialization_profile_metadata_or_an_unrelated_change(): void
    {
        $fresh = Customer::create(['id' => 'blank', 'version' => 1, 'data' => ['name' => 'Blank']]);
        $data = $fresh->data + ['marketingProfile' => self::PROFILE];
        $fresh->update(['data' => $data, 'version' => 2]);
        $data['marketingProfile']['updatedAt'] = now()->toIso8601String();
        $data['marketingProfile']['guide']['colors'] = 'Blue';
        $data['phone'] = 'Different';
        $fresh->update(['data' => $data, 'version' => 3]);
        $this->login($this->manager);
        $this->getJson(self::API.'/history?customerId=blank')->assertOk()->assertJsonCount(0, 'data.versions');
        $data['marketingProfile']['discoveryQuestions'][0]['internalNote'] = 'Changed note';
        $fresh->update(['data' => $data, 'version' => 4]);
        $this->getJson(self::API.'/history?customerId=blank')->assertOk()->assertJsonCount(1, 'data.versions');
    }
}
