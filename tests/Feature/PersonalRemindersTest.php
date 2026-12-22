<?php

namespace Tests\Feature;

use App\Models\{AuditEvent, Setting, User};
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PersonalRemindersTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/personal-reminders';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function login(string $role = 'role_employee'): User
    {
        $actor = User::create([
            'id' => (string) Str::ulid(), 'username' => strtolower((string) Str::ulid()), 'name' => 'Reminders test',
            'role_id' => $role, 'department' => 'الإدارة', 'is_root' => $role === 'app_programmer',
            'auth_version' => 1, 'active' => true, 'must_change' => false, 'password' => 'Fixture-password-123!',
            'data' => [], 'version' => 1,
        ]);
        $this->actingAs($actor)->withSession(['auth_version' => 1, 'last_activity' => now()->getTimestamp()]);
        return $actor;
    }

    private function create(int $version, string $title, ?string $dueAt = null, string $repeat = 'none'): array
    {
        return $this->postJson(self::API, compact('version', 'title', 'dueAt', 'repeat') + ['action' => 'create'])
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.version', $version + 1)->json('data.items');
    }

    private function action(int $version, string $action, array $params): array
    {
        return $this->postJson(self::API, compact('version', 'action') + $params)->assertOk()
            ->assertJsonPath('data.version', $version + 1)->json('data.items');
    }

    public function test_private_even_from_administrators_and_not_part_of_work_or_shared_history(): void
    {
        $this->getJson(self::API)->assertUnauthorized();
        $owner = $this->login();
        $settings = Setting::count();
        $this->getJson(self::API)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data', ['version' => 0, 'items' => []]);
        $this->assertSame($settings, Setting::count());
        $title = 'My private reminder 96243';
        $id = $this->create(0, $title)[0]['id'];
        $this->assertDatabaseCount('tasks', 0);
        $this->assertDatabaseCount('transactions', 0);
        $this->assertSame(0, AuditEvent::count());
        $this->assertSame($settings + 1, Setting::count());
        $row = Setting::where('id', 'like', '%private_reminders:%')->sole();
        $this->assertSame(['sealed'], array_keys($row->value));
        $this->assertStringNotContainsString($title, $row->getRawOriginal('value'));
        $this->assertStringNotContainsString($id, $row->getRawOriginal('value'));

        foreach (['role_manager', 'app_programmer'] as $role) {
            $this->login($role);
            $this->getJson(self::API.'?userId='.$owner->id)->assertOk()->assertJsonPath('data.items', []);
            $this->create(0, 'Another list');
            $this->postJson(self::API, ['action' => 'delete', 'version' => 1, 'id' => $id])->assertNotFound();
            $this->postJson(self::API, ['action' => 'reorder', 'version' => 1, 'ids' => [$id]])->assertUnprocessable();
            $this->postJson(self::API, ['action' => 'delete', 'version' => 1, 'id' => $id, 'owner' => $owner->id])
                ->assertUnprocessable();
            $this->getJson('/api/settings/'.$row->id)->assertNotFound();
            $this->putJson('/api/settings/'.$row->id, ['_version' => 1, 'value' => []])->assertNotFound();
            $this->getJson('/api/bootstrap')->assertOk()->assertDontSee($title)->assertDontSee($row->id);
        }
        foreach (['/api/users', '/api/users/'.$owner->id, '/api/auth/audit', '/api/r19/notifications',
            '/api/tasks', '/api/reports/design-work', '/api/reports/hr'] as $api) {
            $this->getJson($api)->assertOk()->assertDontSee($title)->assertDontSee($id);
        }
        $this->actingAs($owner);
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.items.0.title', $title);
    }

    public function test_background_reads_account_switch_and_revocation(): void
    {
        $actor = $this->login();
        $idle = time() - 70;
        $this->withSession(['last_activity' => $idle]);
        $this->getJson(self::API.'?background=1')->assertOk()->assertSessionHas('last_activity', $idle);
        $this->getJson(self::API, ['X-Mosh-Account' => 'other'])->assertConflict();
        $this->postJson(self::API, [], ['X-Mosh-Account' => 'other'])->assertConflict();
        User::whereKey($actor->id)->increment('auth_version');
        $this->postJson(self::API, ['action' => 'create', 'title' => 'Private', 'repeat' => 'none',
            'dueAt' => null, 'version' => 0])->assertUnauthorized();
        $this->assertFalse(Setting::where('id', 'like', '%private_reminders:%')->exists());
    }

    public function test_a_copied_document_cannot_be_opened_in_another_account_and_deletion_clears_the_document(): void
    {
        $owner = $this->login();
        $this->create(0, 'A secret');
        $row = Setting::where('id', 'like', '%private_reminders:%')->sole();
        $this->login('app_programmer');
        $this->create(0, 'A different secret');
        $other = Setting::where('id', 'like', '%private_reminders:%')->where('id', '!=', $row->id)->sole();
        $other->update(['value' => $row->value]);
        $this->getJson(self::API)->assertConflict()->assertDontSee('A secret');
        $this->deleteJson('/api/users/'.$owner->id, ['_version' => 1])->assertOk();
        $this->assertNull(Setting::find($row->id));
        $this->assertNotNull(Setting::find($other->id));
    }

    public function test_priority_order_persists_across_edits_snooze_completion_and_reopening(): void
    {
        $this->login();
        $this->travelTo(CarbonImmutable::parse('2026-12-18T12:00:00Z'));
        $this->create(0, 'المهمة الأولى');
        $this->create(1, 'المهمة الثانية');
        [$a, $b, $c] = array_column($this->create(2, 'المهمة الثالثة'), 'id');
        $order = [$c, $a, $b];
        $this->assertSame($order, array_column($this->action(3, 'reorder', ['ids' => $order]), 'id'));
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.items.0.id', $c);
        $edited = $this->action(4, 'edit', ['id' => $a, 'title' => 'جديد', 'dueAt' => null, 'repeat' => 'none']);
        $this->assertSame('جديد', $edited[1]['title']);
        $due = '2026-12-18T13:00:00.000Z';
        $this->assertSame($due, $this->action(5, 'snooze', ['id' => $c, 'dueAt' => $due])[0]['dueAt']);
        $done = $this->action(6, 'complete', ['id' => $a]);
        $this->assertSame([$c, $b, $a], array_column($done, 'id'));
        $this->assertNotNull($done[2]['completedAt']);
        $this->postJson(self::API, ['action' => 'complete', 'id' => $a, 'version' => 6])->assertConflict();
        $this->postJson(self::API, ['action' => 'complete', 'id' => $a, 'version' => 7])->assertUnprocessable();
        $this->action(7, 'reorder', ['ids' => [$b, $c]]);
        $this->assertNull($this->action(8, 'reopen', ['id' => $a])[2]['completedAt']);
        $this->assertSame([$b, $a], array_column($this->action(9, 'delete', ['id' => $c]), 'id'));
    }

    public function test_malformed_commands_and_incomplete_reorders_never_overwrite_another_save(): void
    {
        $this->login();
        $this->create(0, 'A');
        $items = $this->create(1, 'B');
        [$a, $b] = array_column($items, 'id');
        $this->postJson(self::API, ['action' => 'reorder', 'version' => 1, 'ids' => [$b, $a]])->assertConflict();
        foreach ([[$a], [$a, $a], [$a, $b, $b], [], [[], $a], [$a, 11], [$a, null]] as $ids) {
            $this->postJson(self::API, ['action' => 'reorder', 'version' => 2, 'ids' => $ids])->assertUnprocessable();
        }
        $create = ['action' => 'create', 'version' => 2, 'title' => 'Valid', 'dueAt' => null, 'repeat' => 'none'];
        foreach ([['version' => '2'], ['version' => false], ['title' => '  '], ['title' => str_repeat('أ', 301)],
            ['repeat' => 'daily'], ['repeat' => 'yearly'], ['completedAt' => 'yesterday'], ['id' => $a],
            ['dueAt' => '2026-02-31T12:00:00.000Z'], ['dueAt' => 'tomorrow']] as $fields) {
            $this->postJson(self::API, $fields + $create)->assertUnprocessable();
        }
        $this->postJson(self::API, ['action' => 'snooze', 'version' => 2, 'id' => $a,
            'dueAt' => '2000-01-01T12:00:00.000Z'])->assertUnprocessable();
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.items', $items);
    }

    public function test_recurring_completion_stays_in_place_and_reopening_does_not_duplicate_the_series(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-31T12:00:00Z'));
        $actor = $this->login();
        $id = $this->create(0, 'Monthly', '2027-01-30T22:00:00.000Z', 'monthly')[0]['id']; // Jan 31, 01:00 Damascus
        $this->create(1, 'Normal');
        $first = $this->action(2, 'complete', ['id' => $id]);
        $this->assertSame($id, $first[0]['id']);
        $this->assertSame('2027-02-27T22:00:00.000Z', $first[0]['dueAt']);
        $this->assertSame('none', $first[2]['repeat']);
        $this->assertNotNull($first[2]['completedAt']);
        $this->assertArrayNotHasKey('monthDay', $first[0]);
        $this->action(3, 'edit', ['id' => $id, 'title' => 'Renamed', 'repeat' => 'monthly', 'dueAt' => $first[0]['dueAt']]);
        $this->action(4, 'snooze', ['id' => $id, 'dueAt' => '2027-03-01T12:00:00.000Z']);
        $this->travelTo(CarbonImmutable::parse('2027-03-01T12:01:00Z'));
        $this->postJson('/api/auth/login', ['username' => $actor->username, 'password' => 'Fixture-password-123!'])->assertOk();
        $second = $this->action(5, 'complete', ['id' => $id]);
        $this->assertSame('2027-03-30T22:00:00.000Z', $second[0]['dueAt']);
        $all = $this->action(6, 'reopen', ['id' => $first[2]['id']]);
        $this->assertSame(['monthly', 'none', 'none', 'none'], array_column($all, 'repeat'));
        $this->assertNull($all[2]['completedAt']);
    }

    public function test_old_weekly_and_daily_dates_skip_missed_slots_without_a_flood(): void
    {
        $this->login();
        $this->travelTo(CarbonImmutable::parse('2026-12-18T12:00:00Z'));
        $daily = $this->create(0, 'Daily', '2020-03-01T11:00:00.000Z', 'daily')[0]['id'];
        $weekly = $this->create(1, 'Weekly', '2026-11-27T13:00:00Z', 'weekly')[1]['id'];
        $items = $this->action(2, 'complete', ['id' => $daily]);
        $this->assertSame('2026-12-19T10:00:00.000Z', $items[0]['dueAt']); // UTC+2 to UTC+3
        $items = $this->action(3, 'complete', ['id' => $weekly]);
        $this->assertSame('2026-12-18T13:00:00.000Z', $items[1]['dueAt']);
        $this->assertCount(4, $items);
    }
}
