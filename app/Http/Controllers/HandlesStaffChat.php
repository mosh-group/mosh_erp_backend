<?php

namespace App\Http\Controllers;

use App\Models\{Setting, User};
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, DB};
use Illuminate\Support\Str;
use Throwable;

/** Chat-only queries start at the actor's participant rows. Oversight stays read-only. */
trait HandlesStaffChat
{
    private function directKey(User $actor, string $peer): string
    {
        $ids = [(string) $actor->id, $peer];
        sort($ids);
        return hash('sha256', implode('|', $ids));
    }

    private static function chatPreferencePrefix(User $actor): string
    {
        return 'staff:chat:'.hash('sha256', (string) $actor->id).':';
    }

    /** Keep the thread key in the indexed setting ID so joins use the same
     * text collation as messages, independent of MySQL's JSON collation. */
    private static function chatPreferences(User $actor): Builder
    {
        $prefix = self::chatPreferencePrefix($actor);
        // A group ULID starts with 0–7 and a direct thread with a hexadecimal digit.
        return DB::table('settings')->whereBetween('id', [$prefix.'0', $prefix.'g'])
            ->select(['value->pinned_at as pinned_at', 'value->archived_at as archived_at',
                'value->manual_unread as manual_unread', 'value->cleared_through as cleared_through'])
            ->selectRaw('substr(id, ?) AS thread_key', [strlen($prefix) + 1]);
    }

    /**
     * Derive the thread from a visible chat message, never a caller-supplied
     * thread key. Serialize preference changes on the account row so that two
     * different conversations cannot simultaneously claim the fifth pin.
     */
    public function updateChatThread(Request $request, string $id)
    {
        $actor = $request->user();
        self::guard($actor);
        $action = $request->validate([
            'action' => 'required|string|in:pin,unpin,archive,unarchive,unread,read,clearUnread,delete',
        ])['action'];

        DB::transaction(function () use ($actor, $id, $action) {
            $user = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            self::guard($user);
            $message = self::participantMessages($user)->where('m.kind', 'chat')->where('m.id', $id)
                ->first(['m.id', 'm.thread_key']) ?? abort(404);
            $key = self::chatPreferencePrefix($user).$message->thread_key;
            $row = Setting::whereKey($key)->lockForUpdate()->first() ?? new Setting(['id' => $key]);
            $state = $row->value ?? [];

            if ($action === 'pin') {
                if (isset($state['pinned_at'])) return;
                abort_if(self::chatPreferences($user)->whereNotNull('value->pinned_at')->count() >= 5, 422,
                    'يمكنك تثبيت ٥ محادثات فقط. ألغِ تثبيت إحداها أولاً.');
            }

            if ($action === 'delete' || $action === 'read') {
                $messages = DB::table('communication_messages')->where('kind', 'chat')
                    ->where('thread_key', $message->thread_key)->select('id');
                // A message arriving after the menu opened must survive, still unread.
                $messages->where('id', '<=', $message->id);
                $participants = DB::table('communication_participants')->where('user_id', $user->id)
                    ->where('box', '!=', 'trash')->whereIn('message_id', $messages);
                if ($action === 'delete') {
                    $participants->update(['box' => 'trash', 'starred' => false]);
                } else {
                    $participants->where('is_sender', false)->whereNull('read_at')->update(['read_at' => now()]);
                }
            }

            $changes = match ($action) {
                'pin' => ['pinned_at' => now()->format('Y-m-d H:i:s.u'), 'archived_at' => null],
                'unpin' => ['pinned_at' => null],
                'archive' => ['archived_at' => now()->toDateTimeString(), 'pinned_at' => null],
                'unarchive' => ['archived_at' => null],
                'unread' => ['manual_unread' => 1],
                'read', 'clearUnread' => ['manual_unread' => null],
                'delete' => ['cleared_through' => $message->id, 'pinned_at' => null,
                    'archived_at' => null, 'manual_unread' => null],
            };
            // Absent keys become SQL NULL on both MySQL and SQLite.
            $value = array_filter(array_replace($state, $changes), fn ($v) => $v !== null);
            if ($value === $state) return;
            if (!$value) {
                $row->delete();
                return;
            }
            $row->value = $value;
            $row->version = (int) $row->version + 1;
            $row->save();
        }, 3);

        return $this->ok(['saved' => true]);
    }

    private function chatSummary(User $actor): Builder
    {
        return self::participantMessages($actor)->where('m.kind', 'chat')
            ->groupBy('m.thread_key')
            ->selectRaw('m.thread_key, MAX(m.id) AS latest_id,
                SUM(CASE WHEN p.read_at IS NULL AND p.is_sender = ? THEN 1 ELSE 0 END) AS unread_count', [false]);
    }

    private function threadFlags(?object $state, ?object $summary): array
    {
        return [
            'pinned' => isset($state->pinned_at),
            'archived' => isset($state->archived_at),
            'manualUnread' => (bool) ($state->manual_unread ?? false),
            'clearedThrough' => $state->cleared_through ?? null,
            'latestMessageId' => $summary->latest_id ?? null,
            'unreadCount' => (int) ($summary->unread_count ?? 0),
        ];
    }

    private function markOnline(User $actor): void
    {
        try {
            Cache::put('staff-online:'.$actor->id, true, 22);
        } catch (Throwable) {
            // Do not make chat or dashboard notifications depend on optional presence.
        }
    }

    private function presence(array $keys): array
    {
        if (!$keys) return [];
        try {
            return Cache::many(array_values(array_unique($keys)));
        } catch (Throwable) {
            return [];
        }
    }

    public function typing(Request $request)
    {
        $actor = $request->user();
        self::guard($actor);
        $input = $request->validate([
            'peer' => 'required_without:groupId|prohibits:groupId|string|max:190',
            'groupId' => 'required_without:peer|ulid',
            'typing' => 'required|boolean',
        ]);
        if (isset($input['groupId'])) {
            $thread = $this->group($actor, $input['groupId'])->id;
        } else {
            $peer = $input['peer'];
            abort_unless((string) $actor->id !== $peer && User::whereKey($peer)->where('active', true)->exists(), 404);
            $thread = $this->directKey($actor, $peer);
        }
        $key = 'staff-typing:'.$thread.':'.$actor->id;
        try {
            if ($input['typing']) Cache::put($key, true, 7);
            else Cache::forget($key);
        } catch (Throwable) {
            return $this->ok(['saved' => false]);
        }
        return $this->ok(['saved' => true]);
    }

    private function chatPage(Request $request, User $actor, array $input, Builder $query)
    {
        $input += $request->validate([
            'before' => 'sometimes|ulid|prohibits:after,around',
            'after' => 'sometimes|ulid|prohibits:around',
            'around' => 'sometimes|ulid',
            'filter' => 'nullable|in:all,groups,unread,starred,archived',
        ]);
        $this->markOnline($actor);
        $thread = null;
        $group = null;
        $peer = $input['peer'] ?? '';
        $filter = $input['filter'] ?? 'all';
        $cursor = isset($input['before']) || isset($input['after']) || isset($input['around']);
        $term = trim($input['q'] ?? '');
        if (!empty($input['groupId'])) {
            $group = $this->group($actor, $input['groupId']);
            $thread = $group->id;
        } elseif ($peer !== '') {
            $thread = $this->directKey($actor, $peer);
        }
        abort_if($cursor && (!$thread || ($input['page'] ?? 1) > 1 || ($term !== '' && isset($input['around']))), 422);

        if ($thread) {
            $query->where('m.thread_key', $thread);
        } else {
            $summary = $this->chatSummary($actor);
            $preferences = self::chatPreferences($actor);
            $archive = DB::query()->fromSub($preferences, 'pref')->whereNotNull('pref.archived_at')
                ->joinSub($summary, 'summary', 'summary.thread_key', '=', 'pref.thread_key')
                ->selectRaw('COUNT(*) AS total,
                    SUM(CASE WHEN summary.unread_count > 0 OR pref.manual_unread = ? THEN 1 ELSE 0 END) AS unread', [true])
                ->first();
            $query->joinSub($summary, 'summary', 'summary.thread_key', '=', 'm.thread_key')
                ->leftJoinSub($preferences, 'pref', 'pref.thread_key', '=', 'm.thread_key')
                ->addSelect('summary.latest_id', 'summary.unread_count', 'pref.pinned_at',
                    'pref.archived_at', 'pref.manual_unread', 'pref.cleared_through');
            if ($filter === 'starred') {
                $query->where('p.starred', true);
            } else {
                $query->whereColumn('m.id', 'summary.latest_id')
                    ->orderByRaw('CASE WHEN pref.pinned_at IS NULL THEN 1 ELSE 0 END')
                    ->orderByDesc('pref.pinned_at');
                if ($filter === 'archived') $query->whereNotNull('pref.archived_at');
                else $query->whereNull('pref.archived_at');
                if ($filter === 'groups') $query->whereRaw('length(m.thread_key) = 26');
                if ($filter === 'unread') $query->where(fn (Builder $q) => $q
                    ->where('summary.unread_count', '>', 0)->orWhere('pref.manual_unread', true));
            }
        }
        if ($term !== '') {
            $pattern = '%'.$term.'%';
            $query->where(function (Builder $search) use ($pattern, $thread, $actor) {
                $search->where('m.body', 'like', $pattern)->orWhere('m.sender_name', 'like', $pattern);
                if (!$thread) {
                    // Include the recipient's current name even when the most recent message is mine.
                    $search->orWhere('m.subject', 'like', $pattern)->orWhereExists(function (Builder $names) use ($pattern, $actor) {
                        $names->selectRaw('1')->from('communication_participants as n')
                            ->join('users as person', 'n.user_id', '=', 'person.id')
                            ->whereColumn('n.message_id', 'm.id')->where('n.user_id', '!=', $actor->id)
                            ->where('person.name', 'like', $pattern);
                    });
                }
            });
        }

        $page = $this->chatWindow($query, $input);
        $page['items'] = $this->chatDocuments($actor, $page['items']);
        if ($thread) {
            $page['thread'] = $this->threadDetails($actor, $thread, $group, $peer);
        } else {
            $page['archivedCount'] = (int) $archive->total;
            $page['archivedUnreadCount'] = (int) $archive->unread;
        }
        return $this->ok($page)->header('Cache-Control', 'private, no-store');
    }

    /** ULIDs give a stable cursor if new messages arrive while browsing older pages. */
    private function chatWindow(Builder $query, array $input): array
    {
        $before = $input['before'] ?? null;
        $after = $input['after'] ?? null;
        $around = $input['around'] ?? null;
        if ($around) {
            $pivot = (clone $query)->where('m.id', $around)->first();
            abort_unless($pivot, 404);
            $newer = (clone $query)->where('m.id', '>', $around)->orderBy('m.id')->limit(21)->get();
            $older = (clone $query)->where('m.id', '<', $around)->orderByDesc('m.id')->limit(20)->get();
            $items = [...$newer->take(20)->reverse()->values(), $pivot, ...$older->take(19)];
            return [
                'items' => $items, 'total' => (clone $query)->count(), 'page' => 1,
                'lastPage' => $older->count() > 19 ? 2 : 1,
                'hasNewer' => $newer->count() > 20, 'hasOlder' => $older->count() > 19,
            ];
        }
        if ($before) $query->where('m.id', '<', $before);
        if ($after) $query->where('m.id', '>', $after);
        $page = $query->orderBy('m.id', $after ? 'asc' : 'desc')->paginate(40);
        return [
            'items' => $after ? array_reverse($page->items()) : $page->items(),
            'page' => $page->currentPage(), 'lastPage' => $page->lastPage(), 'total' => $page->total(),
            'hasOlder' => $after !== null || $page->hasMorePages(),
            'hasNewer' => $after ? $page->hasMorePages() : ($before !== null || $page->currentPage() > 1),
        ];
    }

    private function chatDocuments(User $actor, array $rows): array
    {
        if (!$rows) return [];
        $ids = array_column($rows, 'id');
        $reads = [];
        $query = DB::table('communication_participants')->whereIn('message_id', $ids)
            ->where('is_sender', false)->whereNotNull('read_at');
        foreach ($query->get(['message_id', 'user_id', 'read_at']) as $read) {
            $reads[$read->message_id][$read->user_id] = $read->read_at;
        }
        // A reply can reference older history outside this page. A new group
        // participant never gains access to the quoted message by joining.
        $parents = array_values(array_unique(array_filter(array_column($rows, 'reply_to'))));
        $quotes = $parents ? $this->query($actor)->where('m.kind', 'chat')->whereIn('m.id', $parents)
            ->select('m.id', 'm.thread_key', 'm.sender_name', 'm.body', 'm.attachments')->get()->keyBy('id') : [];
        $documents = [];
        $keys = [];
        foreach ($rows as $row) {
            $doc = $this->document($row, $reads[$row->id] ?? []);
            $doc['readCount'] = count($doc['readBy']);
            $doc['recipientCount'] = count($doc['recipients']);
            // The server can confirm persistence and read timestamps, not device delivery.
            $doc['receipt'] = $row->sender_id !== $actor->id ? null : match (true) {
                !$doc['readCount'] => 'sent',
                $doc['readCount'] < $doc['recipientCount'] => 'partial',
                default => 'read',
            };
            $quote = $quotes[$row->reply_to] ?? null;
            if ($quote && $quote->thread_key === $row->thread_key) {
                $doc['replyPreview'] = [
                    'id' => $quote->id, 'sender_name' => $quote->sender_name,
                    'body' => Str::limit($quote->body, 240),
                    'attachments' => json_decode($quote->attachments, true),
                ];
            } else {
                $doc['reply_to'] = null;
            }
            if (property_exists($row, 'unread_count')) {
                $doc += $this->threadFlags($row, $row);
                unset($doc['latest_id'], $doc['unread_count'], $doc['pinned_at'],
                    $doc['archived_at'], $doc['manual_unread'], $doc['cleared_through']);
                if (!isset($doc['groupId'])) {
                    $peer = $row->sender_id === $actor->id ? ($doc['recipients'][0]['id'] ?? null) : $row->sender_id;
                    $doc['peer'] = $peer;
                    $keys[] = 'staff-online:'.$peer;
                    $keys[] = 'staff-typing:'.$row->thread_key.':'.$peer;
                }
            }
            $documents[] = $doc;
        }
        $active = $this->presence($keys);
        foreach ($documents as &$doc) {
            if (!isset($doc['peer'])) continue;
            $doc['online'] = (bool) ($active['staff-online:'.$doc['peer']] ?? false);
            $doc['typing'] = (bool) ($active['staff-typing:'.$doc['thread_key'].':'.$doc['peer']] ?? false);
        }
        return $documents;
    }

    private function threadDetails(User $actor, string $thread, ?object $group, string $peer): array
    {
        $members = [];
        if ($group) {
            $ids = DB::table('communication_participants')->where('message_id', $thread)->select('user_id');
            $members = User::whereIn('id', $ids)->where('active', true)->get(['id', 'name'])->toArray();
        } else {
            $members = User::whereIn('id', [$actor->id, $peer])->where('active', true)->get(['id', 'name'])->toArray();
        }
        $keys = [];
        foreach ($members as $member) {
            if ($member['id'] !== $actor->id) $keys[] = 'staff-typing:'.$thread.':'.$member['id'];
        }
        if (!$group) $keys[] = 'staff-online:'.$peer;
        $active = $this->presence($keys);
        $typing = [];
        foreach ($members as $member) {
            if ($member['id'] !== $actor->id && !empty($active['staff-typing:'.$thread.':'.$member['id']])) {
                $typing[] = $member['name'];
            }
        }
        $state = (object) Setting::valueOf(self::chatPreferencePrefix($actor).$thread);
        $summary = $this->chatSummary($actor)->where('m.thread_key', $thread)->first();
        return $this->threadFlags($state, $summary) + [
            'title' => $group?->subject ?? collect($members)->firstWhere('id', $peer)['name'] ?? '',
            'adminId' => $group?->sender_id, 'members' => $members,
            'online' => !$group && !empty($active['staff-online:'.$peer]),
            'typing' => (bool) $typing, 'typingNames' => $typing,
        ];
    }

    private function chatState(Request $request, User $actor, object $message, object $participant)
    {
        abort_if($participant->box === 'trash', 404);
        $input = $request->validate(['starred' => 'required|boolean']);
        DB::table('communication_participants')->where('id', $participant->id)->where('box', '!=', 'trash')
            ->update(['starred' => $input['starred']]);
        return $this->ok(['saved' => true]);
    }
}
