<?php

namespace Tests\Feature;

use App\Models\{Employee, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class StaffChatTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/communication/';
    private const MESSAGES = self::BASE.'messages';
    private const CHAT = self::MESSAGES.'?kind=chat';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame('array', config('cache.default'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('T', 32))]);
        $this->seed();
        foreach (['one', 'two', 'three', 'four'] as $id) {
            Employee::create(['id' => $id, 'department' => 'التصميم', 'data' => ['name' => $id, 'active' => true]]);
            User::create([
                'id' => $id, 'name' => 'Test '.$id, 'username' => 'test_'.$id,
                'password' => 'Synthetic-only-Test123!', 'role_id' => 'role_employee', 'employee_id' => $id,
                'department' => 'التصميم', 'active' => true, 'is_root' => false, 'must_change' => false,
                'auth_version' => 1, 'version' => 1, 'data' => [],
            ]);
        }
        $this->asUser('one');
    }

    private function asUser(string $id): void
    {
        $user = User::findOrFail($id);
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'last_activity' => now()->timestamp]);
    }

    private function send(string $body, array $extras = []): string
    {
        $input = $extras + ['kind' => 'chat', 'body' => $body, 'requestId' => (string) Str::ulid()];
        if (!isset($extras['groupId'])) $input += ['recipientIds' => ['two']];
        return $this->postJson(self::MESSAGES, $input)->assertCreated()->json('data.id');
    }

    public function test_conversation_search_unread_and_stars_are_private_to_participants(): void
    {
        $first = $this->send('first message');
        $last = $this->send('another', ['replyTo' => $first]);
        $this->getJson(self::MESSAGES.'/'.$last)->assertOk()->assertJsonPath('data.replyPreview.body', 'first message');
        $this->getJson(self::CHAT.'&q=two')->assertOk()->assertJsonPath('data.items.0.id', $last);
        $this->getJson(self::CHAT.'&peer=two&q=first')->assertOk()->assertJsonPath('data.items.0.id', $first);
        $this->asUser('two');
        $this->getJson(self::CHAT.'&filter=unread')->assertOk()->assertJsonPath('data.items.0.unreadCount', 2);
        $this->postJson(self::BASE.'read', ['ids' => [$last]])->assertOk();
        $this->getJson(self::CHAT)->assertOk()->assertJsonPath('data.items.0.unreadCount', 1);
        $this->patchJson(self::MESSAGES.'/'.$first, ['starred' => true])->assertOk();
        $this->getJson(self::CHAT.'&filter=starred')->assertOk()->assertJsonPath('data.items.0.id', $first);
        $this->asUser('one');
        $this->getJson(self::CHAT.'&filter=starred')->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson(self::CHAT.'&peer=two')->assertOk()->assertJsonPath('data.items.0.readBy.two', fn ($at) => is_string($at));
        $this->asUser('three');
        $this->getJson(self::CHAT.'&q=first')->assertOk()->assertJsonCount(0, 'data.items');
        $this->patchJson(self::MESSAGES.'/'.$first, ['starred' => true])->assertNotFound();
        $this->getJson(self::CHAT.'&peer=two&around='.$first)->assertNotFound();
    }

    public function test_group_receipts_and_typing_respect_membership(): void
    {
        $group = $this->postJson(self::BASE.'chat-groups', [
            'recipientIds' => ['two', 'three'], 'name' => 'Synthetic team', 'requestId' => (string) Str::ulid(),
        ])->assertCreated()->json('data.id');
        $message = $this->send('team', ['groupId' => $group]);
        $url = self::CHAT.'&groupId='.$group;
        $this->getJson($url)->assertOk()->assertJsonPath('data.items.0.receipt', 'sent')
            ->assertJsonPath('data.items.0.recipientCount', 2)->assertJsonCount(3, 'data.thread.members');
        $this->getJson(self::CHAT.'&filter=groups')->assertOk()->assertJsonPath('data.items.0.groupId', $group);
        $this->asUser('four');
        $this->getJson($url)->assertNotFound();
        $this->postJson(self::BASE.'typing', ['groupId' => $group, 'typing' => true])->assertNotFound();
        $this->postJson(self::BASE.'read', ['ids' => [$message]])->assertOk();
        $this->asUser('two');
        $this->postJson(self::BASE.'typing', ['groupId' => $group, 'typing' => true])->assertOk();
        $this->postJson(self::BASE.'read', ['ids' => [$message]])->assertOk();
        $this->asUser('one');
        $this->getJson($url)->assertOk()->assertJsonPath('data.items.0.receipt', 'partial')
            ->assertJsonPath('data.items.0.readCount', 1)->assertJsonPath('data.thread.typingNames.0', 'Test two');
        $this->asUser('three');
        $this->postJson(self::BASE.'read', ['ids' => [$message]])->assertOk();
        $this->asUser('one');
        $this->getJson($url)->assertOk()->assertJsonPath('data.items.0.receipt', 'read');
    }

    public function test_older_and_newer_cursors_are_stable_when_new_messages_arrive(): void
    {
        for ($i = 0; $i < 45; $i++) $ids[] = $this->send("Test $i");
        $latest = $this->getJson(self::CHAT.'&peer=two')->assertOk()->assertJsonCount(40, 'data.items')->json('data.items');
        $new = $this->send('incoming');
        $older = $this->getJson(self::CHAT.'&peer=two&before='.$latest[39]['id'])->assertOk()
            ->assertJsonPath('data.hasOlder', false)->json('data.items');
        $this->assertSame(array_reverse(array_slice($ids, 0, 5)), array_column($older, 'id'));
        $this->getJson(self::CHAT.'&peer=two&after='.$latest[0]['id'])->assertOk()
            ->assertJsonPath('data.items.0.id', $new)->assertJsonPath('data.hasNewer', false);
        $this->getJson(self::CHAT.'&peer=two&around='.$ids[22])->assertOk()->assertJsonPath('data.items.20.id', $ids[22])
            ->assertJsonPath('data.hasNewer', true)->assertJsonPath('data.hasOlder', true);
        $this->getJson(self::CHAT.'&peer=two&before='.$ids[6].'&after='.$ids[2])->assertUnprocessable();
    }

    public function test_typing_expires_and_is_only_shown_in_target_thread(): void
    {
        $this->send('test');
        $this->postJson(self::BASE.'typing', ['peer' => 'two', 'typing' => true])->assertOk()->assertJsonPath('data.saved', true);
        $this->asUser('three');
        $this->getJson(self::CHAT.'&peer=one')->assertOk()->assertJsonPath('data.thread.typing', false);
        $this->asUser('two');
        $this->getJson(self::CHAT.'&peer=one')->assertOk()->assertJsonPath('data.thread.typing', true);
        $this->travel(8)->seconds();
        $this->getJson(self::CHAT.'&peer=one')->assertOk()->assertJsonPath('data.thread.typing', false);
    }
}
