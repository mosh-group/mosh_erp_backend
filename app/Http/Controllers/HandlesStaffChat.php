<?php

namespace App\Http\Controllers;

use App\Models\User;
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
            'filter' => 'nullable|in:all,groups,unread,starred',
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

        $unread = DB::table('communication_messages as u')
            ->join('communication_participants as up', 'up.message_id', '=', 'u.id')
            ->where('up.user_id', $actor->id)->where('u.kind', 'chat')
            ->whereNull('up.read_at')->where('up.is_sender', false)
            ->groupBy('u.thread_key')->selectRaw('u.thread_key, count(*) as n');
        if ($thread) {
            $query->where('m.thread_key', $thread);
        } else {
            $query->leftJoinSub($unread, 'unread', 'unread.thread_key', '=', 'm.thread_key')
                ->addSelect('unread.n as unreadCount');
            if ($filter === 'starred') {
                $query->where('p.starred', true);
            } else {
                $latest = DB::table('communication_messages as c')
                    ->join('communication_participants as cp', 'cp.message_id', '=', 'c.id')
                    ->where('cp.user_id', $actor->id)->where('c.kind', 'chat')
                    ->groupBy('c.thread_key')->selectRaw('max(c.id)');
                $query->whereIn('m.id', $latest);
                if ($filter === 'groups') $query->whereRaw('length(m.thread_key) = 26');
                if ($filter === 'unread') $query->whereNotNull('unread.n');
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
        if ($thread) $page['thread'] = $this->threadDetails($actor, $thread, $group, $peer);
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
            }
            if (property_exists($row, 'unreadCount')) {
                $doc['unreadCount'] = (int) $row->unreadCount;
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
        return [
            'title' => $group?->subject ?? collect($members)->firstWhere('id', $peer)['name'] ?? '',
            'adminId' => $group?->sender_id, 'members' => $members,
            'online' => !$group && !empty($active['staff-online:'.$peer]),
            'typing' => (bool) $typing, 'typingNames' => $typing,
        ];
    }

    private function chatState(Request $request, User $actor, object $message, object $participant)
    {
        $input = $request->validate(['starred' => 'required|boolean']);
        DB::table('communication_participants')->where('id', $participant->id)->update(['starred' => $input['starred']]);
        return $this->ok(['saved' => true]);
    }
}
