<?php

namespace Tests\Feature;

use App\Models\{StoredFile, User};
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Log, Storage};
use League\Flysystem\{Config, Filesystem, UnableToSetVisibility};
use League\Flysystem\Local\LocalFilesystemAdapter;
use Tests\TestCase;

class TaskAttachmentCompletionTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a9ZkAAAAASUVORK5CYII=';

    protected function beforeRefreshingDatabase(): void
    {
        if (!$this->app->environment('testing') || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:') {
            throw new \RuntimeException('Attachment tests require in-memory SQLite.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $user = User::create([
            'id' => 'upload-user', 'name' => 'Tester', 'username' => 'upload-user',
            'password' => 'test-only-password', 'role_id' => 'role_employee',
            'active' => true, 'is_root' => false, 'must_change' => false,
            'auth_version' => 1, 'version' => 1, 'data' => [],
        ]);
        $this->actingAs($user)->withSession(['auth_version' => 1, 'last_activity' => time()]);
    }

    public function test_completion_can_publish_in_a_writable_directory_owned_by_another_user(): void
    {
        $disk = Storage::fake('task-attachment-test');
        $directory = 'attachments/upload-user';
        $this->assertTrue($disk->makeDirectory($directory));
        $root = $disk->path('');
        // Model a shared directory: the PHP worker may create files but cannot chmod the directory.
        $adapter = new class($root) extends LocalFilesystemAdapter {
            public function createDirectory(string $path, Config $config): void
            {
                if ($this->directoryExists($path)) {
                    throw UnableToSetVisibility::atLocation($path, 'Operation not permitted');
                }
                parent::createDirectory($path, $config);
            }
        };
        Storage::set('local', new FilesystemAdapter(new Filesystem($adapter), $adapter, [
            'root' => $root, 'throw' => true,
        ]));

        $key = 'test-chat-image';
        $complete = $this->uploadParts($key).'/complete';
        $this->postJson($complete)->assertOk()->assertJsonPath('data.key', $key);
        $this->postJson($complete)->assertOk()->assertJsonPath('data.key', $key);
        $this->assertDatabaseCount('stored_files', 1);
        $attachment = StoredFile::where('logical_key', $key)->sole();
        $this->assertSame([$attachment->path], $disk->files($directory));
        $this->assertSame(base64_decode(self::PNG, true), $disk->get($attachment->path));
    }

    public function test_database_failure_is_traceable_and_the_same_upload_can_be_retried(): void
    {
        $disk = Storage::fake('local');
        $key = 'private-chat-key';
        $upload = $this->uploadParts($key);
        $id = basename($upload);
        DB::statement("CREATE TRIGGER reject_attachment BEFORE INSERT ON stored_files BEGIN SELECT RAISE(FAIL, 'test write failure'); END");
        Log::spy();

        $this->postJson($upload.'/complete')->assertServiceUnavailable()->assertDontSee($key);
        Log::shouldHaveReceived('error')->once()->with('Attachment upload failed', \Mockery::on(
            fn (array $context) => $context['upload_id'] === $id && $context['operation'] === 'complete'
                && !empty($context['sql_state']) && !str_contains(json_encode($context), $key)
        ));
        $this->assertSame([], $disk->files('attachments/upload-user'));
        DB::statement('DROP TRIGGER reject_attachment');
        $this->postJson($upload.'/complete')->assertOk()->assertJsonPath('data.key', $key);
        $this->assertDatabaseCount('stored_files', 1);
    }

    private function uploadParts(string $key): string
    {
        $png = base64_decode(self::PNG, true);
        $id = $this->postJson('/api/files-upload/start', [
            'key' => $key, 'name' => 'image.png', 'kind' => 'attachment',
            'size' => strlen($png), 'sha256' => hash('sha256', $png),
        ])->assertOk()->json('data.id');
        $this->putJson('/api/files-upload/'.$id.'/parts/0', ['base64' => base64_encode($png)])->assertOk();

        return '/api/files-upload/'.$id;
    }
}
