<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class SystemChangesTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/system-changes';
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Storage::fake('local');
    }

    private function login(string $role = 'app_programmer'): void
    {
        $actor = User::firstOrCreate(['id' => 'user-'.$role], [
            'username' => 'test-'.$role, 'name' => 'Private Name', 'role_id' => $role,
            'password' => 'Fixture-password-123!', 'is_root' => $role === 'app_programmer',
            'auth_version' => 1, 'active' => true, 'must_change' => false, 'data' => [],
        ]);
        $this->actingAs($actor)->withSession(['auth_version' => 1, 'last_activity' => time()]);
    }

    private function screenshot(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('private-filename.png', base64_decode(self::PNG));
    }

    public function test_root_can_track_changes_reply_and_view_screenshots_privately(): void
    {
        $this->login();
        $this->getJson(self::API)->assertOk()->assertJsonCount(0, 'data.items');
        $item = $this->postJson(self::API, [
            'images' => [$this->screenshot(), $this->screenshot()], 'status' => 'done', 'author' => 'forged',
        ])->assertCreated()->assertJsonPath('data.item.status', 'pending')->assertJsonPath('data.item.author', 'الأدمن')
            ->assertJsonCount(2, 'data.item.images')->assertDontSee('Private Name')->assertDontSee('private-filename')
            ->json('data.item');
        $url = self::API.'/'.$item['id'];
        $this->get($item['images'][0]['url'])->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Cache-Control', 'no-store, private')
            ->assertStreamedContent(base64_decode(self::PNG));
        $this->patchJson($url, ['status' => 'in_progress'])->assertOk()->assertJsonPath('data.item.status', 'in_progress');
        $reply = $this->postJson($url.'/replies', ['text' => 'توضيح', 'images' => [$this->screenshot()]])
            ->assertCreated()->assertJsonPath('data.item.replies.0.author', 'الأدمن')->json('data.item.replies.0');
        $secondId = $this->postJson(self::API, ['text' => 'اقتراح'])->assertCreated()->json('data.item.id');
        $this->get($reply['images'][0]['url'])->assertOk()->assertStreamedContent(base64_decode(self::PNG));
        $this->getJson(self::API.'/'.$secondId.'/images/'.$reply['images'][0]['id'])->assertNotFound();
        $this->patchJson($url, ['status' => 'done'])->assertOk()->assertJsonPath('data.item.replies.0.text', 'توضيح');
        $this->getJson(self::API)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.items.0.id', $secondId)->assertJsonPath('data.items.1.status', 'done');
        $this->getJson('/api/settings/_mosh_private_system_change_'.$item['id'])->assertNotFound();
        $this->getJson('/api/bootstrap')->assertOk()->assertDontSee($item['id']);
    }

    public function test_non_privileged_accounts_cannot_read_or_change_anything_even_with_a_shared_url(): void
    {
        $this->getJson(self::API)->assertUnauthorized();
        $this->login();
        $item = $this->postJson(self::API, ['images' => [$this->screenshot()]])->assertCreated()->json('data.item');
        $url = self::API.'/'.$item['id'];
        foreach (['role_employee', 'role_manager', 'role_admin'] as $role) {
            $this->login($role);
            $this->getJson(self::API)->assertForbidden();
            $this->get($item['images'][0]['url'])->assertForbidden();
            $this->postJson(self::API, ['text' => 'x'])->assertForbidden();
            $this->postJson($url.'/replies', ['text' => 'x'])->assertForbidden();
            $this->patchJson($url, ['status' => 'done'])->assertForbidden();
        }
        $this->login();
        $this->getJson(self::API)->assertJsonCount(1, 'data.items')->assertJsonCount(0, 'data.items.0.replies')
            ->assertJsonPath('data.items.0.status', 'pending');
    }

    public function test_invalid_messages_and_unknown_threads_leave_no_uploaded_images(): void
    {
        $this->login();
        foreach ([
            [], ['text' => '  '], ['text' => str_repeat('x', 5001)],
            ['images' => array_fill(0, 6, $this->screenshot())],
            ['images' => [$this->screenshot(), UploadedFile::fake()->createWithContent('not.png', 'invalid')]],
            ['images' => [UploadedFile::fake()->createWithContent('bad.svg', '<svg></svg>')]],
            ['images' => [$this->screenshot()->size(5121)]],
        ] as $invalid) {
            $this->postJson(self::API, $invalid)->assertUnprocessable();
        }
        $url = self::API.'/'.Str::ulid();
        $this->patchJson($url, ['status' => 'unknown'])->assertUnprocessable();
        $this->patchJson($url, ['status' => 'done'])->assertNotFound();
        $this->postJson($url.'/replies', ['images' => [$this->screenshot()]])->assertNotFound();
        $this->getJson(self::API)->assertJsonCount(0, 'data.items');
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_retries_do_not_duplicate_requests_replies_or_files(): void
    {
        $this->login();
        $create = ['requestId' => 'fixture-create-01', 'text' => 'message'];
        $reply = ['requestId' => 'fixture-reply-01'];
        for ($i = 0; $i < 2; ++$i) {
            $id = $this->postJson(self::API, $create + ['images' => [$this->screenshot()]])->assertCreated()->json('data.item.id');
            $this->postJson(self::API.'/'.$id.'/replies', $reply + ['images' => [$this->screenshot()]])->assertCreated();
        }
        $this->postJson(self::API, $create)->assertConflict();
        $this->getJson(self::API)->assertJsonCount(1, 'data.items')->assertJsonCount(1, 'data.items.0.replies');
        $this->assertCount(2, Storage::disk('local')->allFiles());
    }
}
