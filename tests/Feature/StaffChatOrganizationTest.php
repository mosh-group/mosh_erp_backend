<?php

namespace Tests\Feature;

use App\Models\{Employee, Setting, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class StaffChatOrganizationTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/communication/';
    private const MESSAGES = self::BASE.'messages';
    private const CHAT = self::MESSAGES.'?kind=chat';
    private const COUNTS = self::BASE.'counts?background=1';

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
        foreach (['one', 'two', 'three', 'observer'] as $id) {
            Employee::create(['id' => $id, 'department' => 'التصميم', 'data' => ['name' => $id, 'active' => true]]);
            User::create([
                'id' => $id, 'name' => 'Test '.$id, 'username' => 'test_'.$id,
                'password' => 'Synthetic-only-Test123!', 'role_id' => 'role_employee', 'employee_id' => $id,
                'department' => 'التصميم', 'active' => true, 'is_root' => false, 'must_change' => false,
                'auth_version' => 1, 'version' => 1,
                'data' => $id === 'observer' ? ['globalOverrides' => ['communicationOversight' => true]] : [],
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
        if (!isset($input['groupId'])) $input += ['recipientIds' => ['two']];
        return $this->postJson(self::MESSAGES, $input)->assertCreated()->json('data.id');
    }

    private function group(string $name = 'Synthetic team'): string
    {
        return $this->postJson(self::BASE.'chat-groups', [
            'recipientIds' => ['two', 'three'], 'name' => $name, 'requestId' => (string) Str::ulid(),
        ])->assertCreated()->json('data.id');
    }

    private function change(string $id, string $action): TestResponse
    {
        return $this->patchJson(self::BASE.'chat-threads/'.$id, ['action' => $action]);
    }

    public function test_only_participants_can_organize_visible_chat_and_mail_is_separate(): void
    {
        $id = $this->send('Direct');
        $mail = $this->send('Separate mail', ['kind' => 'mail', 'subject' => 'Subject']);
        $this->change($id, 'unknown')->assertUnprocessable();
        $this->change((string) Str::ulid(), 'pin')->assertNotFound();
        $this->asUser('three');
        $this->change($id, 'unread')->assertNotFound();
        $this->asUser('observer');
        $this->getJson(self::MESSAGES.'/'.$id)->assertOk()->assertJsonPath('data.readOnly', true);
        $this->change($id, 'delete')->assertNotFound();

        $this->asUser('two');
        $this->change($mail, 'archive')->assertNotFound();
        $this->change($id, 'read')->assertOk();
        $this->change($id, 'delete')->assertOk();
        $this->change($id, 'pin')->assertNotFound();
        $this->getJson(self::MESSAGES.'?kind=mail')->assertOk()->assertJsonPath('data.items.0.id', $mail);
        $this->getJson(self::COUNTS)->assertOk()->assertJsonPath('data.chat', 0)
            ->assertJsonPath('data.mail', 1)->assertJsonPath('data.latestIncoming.mail.id', $mail);
    }

    public function test_private_preferences_are_isolated_from_other_accounts_and_unrelated_settings(): void
    {
        $group = $this->group();
        $own = 'staff:chat:'.hash('sha256', 'one').':'.$group;
        $other = 'staff:chat:'.hash('sha256', 'two').':'.$group;
        $unrelated = 'r34:chat-receipts:'.hash('sha256', $group);
        Setting::create(['id' => $unrelated, 'value' => ['manual_unread' => 1]]);

        $this->change($group, 'read')->assertOk();
        $this->assertNull(Setting::find($own));
        $this->getJson(self::COUNTS)->assertOk()->assertJsonPath('data.chat', 0);
        $this->change($group, 'archive')->assertOk();
        $this->change($group, 'unread')->assertOk();
        $this->assertSame(1, Setting::valueOf($own)['manual_unread']);
        $this->getJson('/api/settings/'.$own)->assertNotFound();

        $this->asUser('two');
        $this->getJson('/api/settings/'.$own)->assertNotFound();
        $this->putJson('/api/settings/'.$own, ['value' => []])->assertNotFound();
        $this->change($group, 'read')->assertOk();
        $this->change($group, 'pin')->assertOk();
        $this->getJson(self::CHAT)->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.pinned', true)->assertJsonPath('data.items.0.manualUnread', false)
            ->assertJsonPath('data.archivedCount', 0);
        $this->getJson(self::COUNTS)->assertOk()->assertJsonPath('data.chat', 0);
        $this->assertSame(['pinned_at'], array_keys(Setting::valueOf($other)));

        $this->asUser('one');
        $this->getJson(self::CHAT)->assertOk()->assertJsonPath('data.archivedUnreadCount', 1);
        $this->change($group, 'unarchive')->assertOk();
        $this->assertSame(['manual_unread' => 1], Setting::valueOf($own));
        $this->change($group, 'clearUnread')->assertOk();
        $this->assertNull(Setting::find($own));
        $this->assertNotNull(Setting::find($other));
        $this->assertSame(['manual_unread' => 1], Setting::valueOf($unrelated));
    }

    public function test_pins_are_private_limited_by_thread_and_sorted_before_pagination(): void
    {
        $first = $this->send('Old thread');
        $latest = $this->send('Second in that thread');
        for ($i = 0; $i < 40; $i++) $groups[] = $this->group("Team $i");
        $this->getJson(self::CHAT.'&page=2')->assertOk()->assertJsonPath('data.items.0.id', $latest);
        $this->change($first, 'pin')->assertOk();
        $this->change($latest, 'pin')->assertOk();
        $page = $this->getJson(self::CHAT)->assertOk()->assertJsonPath('data.total', 41)
            ->assertJsonPath('data.items.0.id', $latest)->assertJsonPath('data.items.0.pinned', true)
            ->assertJsonPath('data.items.1.id', $groups[39])->json('data.items');
        $last = $this->getJson(self::CHAT.'&page=2')->assertOk()->assertJsonCount(1, 'data.items')->json('data.items');
        $this->assertEqualsCanonicalizing([$latest, ...$groups], array_column([...$page, ...$last], 'id'));
        foreach (array_slice($groups, 0, 4) as $id) $this->change($id, 'pin')->assertOk();
        $this->change($groups[4], 'pin')->assertUnprocessable();
        $this->change($latest, 'unpin')->assertOk();
        $this->change($groups[4], 'pin')->assertOk();
        $this->getJson(self::CHAT.'&page=2')->assertOk()->assertJsonPath('data.items.0.pinned', false);
        $this->asUser('two');
        $this->getJson(self::CHAT)->assertOk()->assertJsonPath('data.items.0.id', $groups[39]);
        $this->change($groups[4], 'pin')->assertOk();
    }

    public function test_archive_counts_threads_keeps_incoming_archived_and_excludes_them_from_active_filters(): void
    {
        $group = $this->group();
        $initial = $this->send('Team update', ['groupId' => $group]);
        $direct = $this->send('Separate conversation');
        $this->asUser('two');
        $this->change($direct, 'read')->assertOk();
        $this->change($direct, 'archive')->assertOk();
        $this->change($initial, 'pin')->assertOk();
        $this->change($initial, 'archive')->assertOk();
        $this->asUser('one');
        $this->getJson(self::CHAT)->assertOk()->assertJsonPath('data.archivedCount', 0)->assertJsonCount(2, 'data.items');
        $new = $this->send('More news', ['groupId' => $group]);
        $this->asUser('two');
        foreach (['all', 'unread', 'groups'] as $filter) {
            $this->getJson(self::CHAT.'&filter='.$filter)->assertOk()->assertJsonCount(0, 'data.items')
                ->assertJsonPath('data.archivedCount', 2)->assertJsonPath('data.archivedUnreadCount', 1);
        }
        $this->getJson(self::CHAT.'&filter=archived')->assertOk()->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.id', $new)->assertJsonPath('data.items.0.archived', true)
            ->assertJsonPath('data.items.0.pinned', false)->assertJsonPath('data.items.0.unreadCount', 3);
        $this->change($direct, 'unread')->assertOk();
        $this->getJson(self::CHAT)->assertOk()->assertJsonPath('data.archivedUnreadCount', 2);
        $this->change($new, 'pin')->assertOk();
        $this->getJson(self::CHAT.'&filter=groups')->assertOk()->assertJsonPath('data.items.0.pinned', true)
            ->assertJsonPath('data.items.0.archived', false)->assertJsonPath('data.archivedCount', 1);
        $this->getJson(self::CHAT.'&groupId='.$group)->assertOk()->assertJsonPath('data.thread.pinned', true)
            ->assertJsonPath('data.thread.archived', false)->assertJsonPath('data.thread.latestMessageId', $new);
        $this->change($direct, 'unarchive')->assertOk();
        $this->getJson(self::CHAT.'&filter=archived')->assertOk()->assertJsonCount(0, 'data.items')
            ->assertJsonPath('data.archivedCount', 0)->assertJsonPath('data.archivedUnreadCount', 0);
    }

    public function test_explicit_read_does_not_acknowledge_new_messages_arriving_while_the_menu_is_open(): void
    {
        $cutoff = $this->send('Already in the list');
        $later = $this->send('Arrived after opening the menu');
        $this->asUser('two');
        $this->change($cutoff, 'read')->assertOk();
        $this->getJson(self::CHAT)->assertOk()->assertJsonPath('data.items.0.unreadCount', 1);
        $this->getJson(self::MESSAGES.'/'.$later)->assertOk()->assertJsonPath('data.read_at', null);
    }

    public function test_manual_unread_is_a_private_reminder_and_never_reverses_receipts_or_triggers_an_alert(): void
    {
        $first = $this->send('One');
        $second = $this->send('Two');
        $this->asUser('two');
        $this->change($second, 'unread')->assertOk();
        $this->getJson(self::COUNTS)->assertOk()->assertJsonPath('data.chat', 2)
            ->assertJsonPath('data.latestIncoming.chat.id', $second);
        $this->change($second, 'clearUnread')->assertOk();
        $this->getJson(self::CHAT.'&filter=unread')->assertOk()->assertJsonPath('data.items.0.manualUnread', false)
            ->assertJsonPath('data.items.0.unreadCount', 2);
        $this->change($second, 'unread')->assertOk();
        $this->change($second, 'read')->assertOk();
        $this->getJson(self::CHAT.'&filter=unread')->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson(self::COUNTS)->assertOk()->assertJsonPath('data.chat', 0);
        $receipt = $this->getJson(self::MESSAGES.'/'.$first)->assertOk()->json('data.readBy.two');
        $this->assertIsString($receipt);
        $sent = $this->send('My reply', ['recipientIds' => ['one']]);
        $this->change($sent, 'unread')->assertOk();
        $this->change($sent, 'unread')->assertOk();
        $this->getJson(self::CHAT.'&filter=unread')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $sent)->assertJsonPath('data.items.0.manualUnread', true);
        $this->getJson(self::COUNTS)->assertOk()->assertJsonPath('data.chat', 1)->assertJsonPath('data.latestIncoming.chat', null);
        $this->asUser('one');
        $this->getJson(self::CHAT)->assertOk()->assertJsonPath('data.items.0.manualUnread', false);
        $this->getJson(self::MESSAGES.'/'.$first)->assertOk()->assertJsonPath('data.readBy.two', $receipt);
        $this->getJson(self::MESSAGES.'/'.$second)->assertOk()->assertJsonPath('data.receipt', 'read');
        $this->asUser('two');
        $this->change($sent, 'clearUnread')->assertOk();
        $this->getJson(self::COUNTS)->assertOk()->assertJsonPath('data.chat', 0);
    }

    public function test_delete_uses_visible_cutoff_hides_quotes_search_and_stars_without_changing_another_inbox(): void
    {
        $old = $this->send('PrivateHistory');
        $cutoff = $this->send('Last visible at confirmation');
        $new = $this->send('Arrived during confirmation', ['replyTo' => $old]);
        $this->asUser('two');
        $this->patchJson(self::MESSAGES.'/'.$old, ['starred' => true])->assertOk();
        $this->change($cutoff, 'pin')->assertOk();
        $this->change($cutoff, 'unread')->assertOk();
        $this->change($cutoff, 'delete')->assertOk();
        $this->getJson(self::CHAT.'&peer=one')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $new)->assertJsonMissingPath('data.items.0.replyPreview.body')
            ->assertJsonPath('data.thread.pinned', false)->assertJsonPath('data.thread.manualUnread', false)
            ->assertJsonPath('data.thread.clearedThrough', $cutoff)->assertJsonPath('data.thread.latestMessageId', $new);
        $this->getJson(self::CHAT.'&peer=one&around='.$old)->assertNotFound();
        $this->getJson(self::CHAT.'&peer=one&q=PrivateHistory')->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson(self::CHAT.'&filter=starred')->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson(self::MESSAGES.'/'.$old)->assertNotFound();
        $this->patchJson(self::MESSAGES.'/'.$old, ['starred' => true])->assertNotFound();
        $this->postJson(self::MESSAGES, [
            'kind' => 'chat', 'recipientIds' => ['one'], 'replyTo' => $old,
            'body' => 'No hidden quote', 'requestId' => (string) Str::ulid(),
        ])->assertNotFound();
        $this->postJson(self::BASE.'read', ['ids' => [$old, $cutoff]])->assertOk();
        $this->getJson(self::MESSAGES.'/'.$new)->assertOk()->assertJsonMissingPath('data.replyPreview.body');
        $this->getJson(self::COUNTS)->assertOk()->assertJsonPath('data.chat', 1)->assertJsonPath('data.latestIncoming.chat.id', $new);
        $this->change($new, 'delete')->assertOk();
        $this->getJson(self::CHAT)->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson(self::COUNTS)->assertOk()->assertJsonPath('data.chat', 0)->assertJsonPath('data.latestIncoming.chat', null);
        $this->asUser('one');
        $this->getJson(self::CHAT.'&peer=two')->assertOk()->assertJsonCount(3, 'data.items')
            ->assertJsonPath('data.items.0.replyPreview.body', 'PrivateHistory')->assertJsonPath('data.items.1.receipt', 'sent');
    }

    public function test_deleted_chat_no_longer_grants_download_or_forwarding_but_an_independent_mail_link_does(): void
    {
        Storage::fake('local');
        $upload = fn (string $name) => $this->post('/api/files', [
            'file' => UploadedFile::fake()->createWithContent($name.'.txt', 'Synthetic '.$name),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.key');
        $onlyChat = $upload('chat-only');
        $shared = $upload('also-in-mail');
        $id = $this->send('Files', ['attachmentKeys' => [$onlyChat, $shared]]);
        $this->send('Independent copy', ['kind' => 'mail', 'subject' => 'Other link', 'attachmentKeys' => [$shared]]);

        $this->asUser('two');
        $this->get('/api/files/'.$onlyChat.'/content')->assertOk();
        $this->get('/api/files/'.$shared.'/content')->assertOk();
        $this->change($id, 'delete')->assertOk();
        $this->getJson('/api/files/'.$onlyChat)->assertNotFound();
        $this->getJson('/api/files/'.$onlyChat.'/content')->assertNotFound();
        $this->getJson('/api/files/'.$onlyChat.'/content?preview=1')->assertNotFound();
        $forward = fn (string $key) => $this->postJson(self::MESSAGES, [
            'kind' => 'chat', 'body' => 'Forward', 'recipientIds' => ['three'],
            'attachmentKeys' => [$key], 'requestId' => (string) Str::ulid(),
        ]);
        $forward($onlyChat)->assertForbidden();
        $this->get('/api/files/'.$shared.'/content')->assertOk();
        $forward($shared)->assertCreated();
        $this->asUser('three');
        $this->get('/api/files/'.$shared.'/content')->assertOk();
        $this->getJson('/api/files/'.$onlyChat.'/content')->assertNotFound();
    }

    public function test_delete_preserves_group_membership_and_new_messages_return_without_old_history(): void
    {
        $group = $this->group();
        $old = $this->send('Previous history', ['groupId' => $group]);
        $this->asUser('two');
        $this->change($old, 'archive')->assertOk();
        $this->change($old, 'delete')->assertOk();
        $this->getJson(self::CHAT)->assertOk()->assertJsonPath('data.archivedCount', 0)->assertJsonCount(0, 'data.items');
        $this->getJson(self::CHAT.'&groupId='.$group)->assertOk()->assertJsonCount(0, 'data.items')
            ->assertJsonCount(3, 'data.thread.members');
        $this->asUser('three');
        $this->getJson(self::CHAT.'&groupId='.$group)->assertOk()->assertJsonCount(2, 'data.items');
        $new = $this->send('New message', ['groupId' => $group, 'replyTo' => $old]);
        $this->asUser('two');
        $this->getJson(self::CHAT.'&filter=groups')->assertOk()->assertJsonPath('data.items.0.id', $new)
            ->assertJsonPath('data.items.0.unreadCount', 1)->assertJsonMissingPath('data.items.0.replyPreview.body');
        $this->getJson(self::CHAT.'&groupId='.$group)->assertOk()->assertJsonCount(1, 'data.items');
        $this->send('Still a member', ['groupId' => $group]);
        $this->asUser('one');
        $this->getJson(self::CHAT.'&groupId='.$group)->assertOk()->assertJsonCount(4, 'data.items');
    }
}
