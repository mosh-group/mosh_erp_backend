<?php

namespace App\Services;

use App\Models\{User, WebPushSubscription};
use App\Support\{LongPrimaryReminder, R19Notifications};
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

final class WebPushWorker
{
    private const MAX_ATTEMPTS = 6;
    private const MAX_SENDS_PER_CYCLE = 40;

    public function __construct(private readonly WebPushTransport $transport) {}

    public function tick(): int
    {
        WebPushSubscription::where('expires_at', '<=', now())->delete();
        DB::table('web_push_deliveries')->where('next_attempt_at', '<', now()->subDays(2))->delete();
        $oldest = now()->subDay();
        $sent = 0;
        $attempted = 0;

        $users = User::query()->where('active', true)->where('must_change', false)
            ->whereIn('id', WebPushSubscription::query()->select('user_id')->where('expires_at', '>', now()));

        foreach ($users->lazyById(50) as $user) {
            $devices = WebPushSubscription::where('user_id', $user->id)
                ->where('auth_version', $user->auth_version)->where('expires_at', '>', now())->get();
            if ($devices->isEmpty()) continue;

            $events = $this->events($user, $oldest);
            if (!$events) continue;

            foreach ($devices as $device) {
                $receipts = [];
                foreach (array_chunk(array_keys($events), 400) as $hashes) {
                    foreach (DB::table('web_push_deliveries')->where('subscription_id', $device->id)->whereIn('event_hash', $hashes)->get() as $row) {
                        $receipts[$row->event_hash] = $row;
                    }
                }

                foreach ($events as $hash => $event) {
                    if ($event['at']->lt($device->bound_at)) continue;
                    $receipt = $receipts[$hash] ?? null;
                    if ($receipt && ($receipt->delivered_at || $receipt->attempts >= self::MAX_ATTEMPTS
                        || Carbon::parse($receipt->next_attempt_at)->isFuture())) continue;
                    if (!$this->stillSubscribed($device)) break;

                    $attempt = $this->claim($device->id, $hash, $receipt);
                    if (!$attempt) continue;
                    $attempted++;

                    $outcome = $this->deliver($device, $event, $hash, $attempt);
                    if ($outcome === 'sent') $sent++;
                    if ($attempted >= self::MAX_SENDS_PER_CYCLE) return $sent;
                    // A failed provider may be offline. Other accounts still get a turn this cycle.
                    if ($outcome !== 'sent') break;
                }
            }
        }

        return $sent;
    }

    private function events(User $user, Carbon $oldest): array
    {
        $events = [];
        foreach (R19Notifications::inbox($user)['items'] as $notice) {
            if (!empty($notice['readAt']) || empty($notice['id']) || empty($notice['createdAt'])) continue;
            try { $at = Carbon::parse($notice['createdAt']); } catch (Throwable) { continue; }
            if ($at->lt($oldest)) continue;
            $kind = ($notice['taskEvent'] ?? null) === 'deadline' ? 'deadline' : (($notice['type'] ?? '') === 'task' ? 'task' : 'notice');
            $id = 'inbox:'.$notice['id'];
            $event = compact('id', 'kind', 'at');
            if (($notice['type'] ?? '') === R19Notifications::CLIENT_APPROVAL_REMINDER) {
                $event['pendingClientApprovals'] = (int) $notice['details']['pendingCount'];
            }
            if (($notice['type'] ?? '') === LongPrimaryReminder::TYPE) $event['longPrimary'] = true;
            $events[hash('sha256', $id)] = $event;
        }

        $messages = DB::table('communication_participants as p')->join('communication_messages as m', 'm.id', '=', 'p.message_id')
            ->where('p.user_id', $user->id)->where('p.is_sender', false)->whereNull('p.read_at')->where('p.box', '!=', 'trash')
            ->whereIn('m.kind', ['mail', 'chat'])->where('m.created_at', '>=', $oldest)
            ->get(['m.id', 'm.kind', 'm.created_at']);

        foreach ($messages as $message) {
            $kind = $message->kind;
            $id = 'communication:'.$kind.':'.$message->id;
            $at = Carbon::parse($message->created_at);
            $events[hash('sha256', $id)] = compact('id', 'kind', 'at');
        }

        uasort($events, fn (array $a, array $b) => $b['at'] <=> $a['at']);
        return $events;
    }

    private function stillSubscribed(WebPushSubscription $device): bool
    {
        return DB::table('web_push_subscriptions as s')->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.id', $device->id)->where('s.user_id', $device->user_id)
            ->where('s.session_hash', $device->session_hash)->where('s.expires_at', '>', now())
            ->whereColumn('s.auth_version', 'u.auth_version')->where('u.active', true)->where('u.must_change', false)->exists();
    }

    private function claim(string $device, string $hash, ?object $receipt): int
    {
        $key = ['subscription_id' => $device, 'event_hash' => $hash];
        $lease = now()->addSeconds(30);

        if (!$receipt) {
            return DB::table('web_push_deliveries')->insertOrIgnore($key + ['attempts' => 1, 'next_attempt_at' => $lease]);
        }

        $claimed = DB::table('web_push_deliveries')->where($key)->whereNull('delivered_at')
            ->where('attempts', $receipt->attempts)->where('next_attempt_at', '<=', now())
            ->increment('attempts', 1, ['next_attempt_at' => $lease]);

        return $claimed ? $receipt->attempts + 1 : 0;
    }

    private function deliver(WebPushSubscription $device, array $event, string $hash, int $attempt): string
    {
        $title = match ($event['kind']) {
            'task' => ['إشعار مهمة', 'Task notification'],
            'deadline' => ['تذكير بموعد تسليم المهمة', 'Task deadline reminder'],
            'mail' => ['بريد جديد', 'New email'],
            'chat' => ['رسالة دردشة جديدة', 'New chat message'],
            default => ['إشعار جديد', 'New notification'],
        };
        $english = $device->language === 'en';
        $body = $english ? 'Open MOSH to view the details.' : 'افتح MOSH لعرض التفاصيل.';
        if (!empty($event['longPrimary'])) {
            $title = ['تجاوزت مهمة أساسية ٨ ساعات متواصلة', 'A primary task exceeded 8 continuous hours'];
        }
        if (isset($event['pendingClientApprovals'])) {
            $count = $event['pendingClientApprovals'];
            $title = ['مهام بانتظار موافقة العميل', 'Tasks awaiting client approval'];
            $body = $english ? 'Tasks awaiting client approval: '.$count : 'عدد المهام بانتظار موافقة العميل '.$count.'.';
        }
        try {
            $outcome = $this->transport->send($device, [
                'bindingId' => $device->id, 'id' => $event['id'], 'kind' => $event['kind'],
                'title' => $title[(int) $english], 'body' => $body,
                'silent' => !$device->sound,
            ]);
        } catch (Throwable) {
            $outcome = 'retry';
        }

        $receipt = DB::table('web_push_deliveries')->where('subscription_id', $device->id)
            ->where('event_hash', $hash)->where('attempts', $attempt);
        if ($outcome === 'expired') WebPushSubscription::whereKey($device->id)->where('session_hash', $device->session_hash)->delete();
        elseif ($outcome === 'sent') $receipt->update(['delivered_at' => now()]);
        else $receipt->update(['next_attempt_at' => now()->addSeconds(min(300, 5 * $attempt * $attempt))]);

        return $outcome;
    }
}
