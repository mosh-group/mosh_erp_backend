<?php

namespace App\Services\R34;

use App\Models\{Setting, Task, User};
use App\Support\RecordAccess;
use Illuminate\Support\Facades\DB;

/** Private per-task ledger. Acknowledging messages must never change a task's version. */
final class TaskChatReceipts
{
    private static function key(string $taskId): string
    {
        return 'r34:chat-receipts:'.hash('sha256', $taskId);
    }

    // Called inside the chat command transaction. Fix the audience at send time.
    public static function track(Task $task, User $sender, array &$messages, int $first): void
    {
        $ids = TaskChatParticipants::ids($task, $sender);
        if (!$ids) return;

        $recipients = array_fill_keys($ids, ['deliveredAt' => null, 'readAt' => null]);
        $key = self::key($task->id);
        $row = Setting::whereKey($key)->lockForUpdate()->first() ?? new Setting(['id' => $key]);
        $entries = $row->value ?? [];
        foreach (array_slice($messages, $first, null, true) as $i => $message) {
            $messages[$i]['receiptTracked'] = true;
            $entries[$message['id']] = [
                'sender' => (string) $sender->id, 'revision' => 0, 'recipients' => $recipients,
            ];
        }
        self::save($row, $entries);
    }

    public static function revise(string $taskId, array $message): void
    {
        if (empty($message['receiptTracked'])) return;
        $row = Setting::whereKey(self::key($taskId))->lockForUpdate()->first();
        $entries = $row?->value ?? [];
        $id = $message['id'];
        if (!isset($entries[$id])) return;
        if (!empty($message['deletedAt'])) {
            unset($entries[$id]);
        } else {
            $entries[$id]['revision'] = $message['revision'];
            $entries[$id]['recipients'] = array_fill_keys(array_keys($entries[$id]['recipients']),
                ['deliveredAt' => null, 'readAt' => null]);
        }
        self::save($row, $entries);
    }

    private static function save(Setting $row, array $entries): void
    {
        $row->value = $entries;
        $row->version = (int) $row->version + 1;
        $row->save();
    }

    // Keep the unread boundary from just before this visit's first visible messages are marked read.
    private static function acknowledge(Setting $row, User $actor, array $delivered, array $read): array
    {
        $before = $row->value;
        $entries = $before;
        $userId = (string) $actor->id;
        $at = now()->toIso8601String();
        foreach (['deliveredAt' => $delivered, 'readAt' => $read] as $field => $refs) {
            foreach ($refs as $ref) {
                $id = $ref['id'];
                if (!isset($entries[$id]['recipients'][$userId])
                    || $entries[$id]['revision'] !== (int) $ref['revision']) continue;
                $entries[$id]['recipients'][$userId]['deliveredAt'] ??= $at;
                $entries[$id]['recipients'][$userId][$field] ??= $at;
            }
        }
        if ($entries !== $before) self::save($row, $entries);
        return $before;
    }

    // The application can receive multiple tasks together before opening a conversation.
    public static function deliver(User $actor, array $refs): void
    {
        $byTask = collect($refs)->groupBy('taskId');
        $allowed = Setting::readOnlySnapshot(function () use ($byTask, $actor) {
            $allowed = [];
            foreach (Task::whereKey($byTask->keys()->all())->get() as $task) {
                if (isset($byTask[$task->id]) && RecordAccess::readable($actor, 'tasks', $task->document(), 'details')) {
                    $allowed[self::key($task->id)] = $byTask[$task->id]->all();
                }
            }
            return $allowed;
        });
        if (!$allowed) return;
        DB::transaction(function () use ($allowed, $actor) {
            $rows = Setting::whereKey(array_keys($allowed))->orderBy('id')->lockForUpdate()->get();
            foreach ($rows as $row) self::acknowledge($row, $actor, $allowed[$row->id], []);
        }, 3);
    }

    public static function sync(User $actor, string $taskId, array $delivered, array $read): array
    {
        $task = TaskConversation::task($actor, $taskId, false);
        $key = self::key($task->id);
        $entries = !$delivered && !$read ? Setting::valueOf($key) : DB::transaction(
            function () use ($actor, $key, $delivered, $read) {
                $row = Setting::whereKey($key)->lockForUpdate()->first();
                return $row ? self::acknowledge($row, $actor, $delivered, $read) : [];
            }, 3
        );

        // Only senders can inspect recipient details. Recipients get their own unread references.
        $userId = (string) $actor->id;
        $mine = $unread = [];
        foreach ($entries as $id => $entry) {
            if ($entry['sender'] === $userId) {
                $mine[$id] = $entry;
            } elseif (isset($entry['recipients'][$userId]) && $entry['recipients'][$userId]['readAt'] === null) {
                $unread[] = ['id' => $id, 'revision' => $entry['revision']];
            }
        }
        if (!$mine) return ['receipts' => [], 'unreadMessages' => $unread];
        $audience = [];
        foreach ($mine as $entry) $audience += $entry['recipients'];
        $names = User::whereKey(array_keys($audience))->pluck('name', 'id');
        $result = [];
        foreach ($mine as $id => $entry) {
            $recipients = [];
            foreach ($entry['recipients'] as $userId => $times) {
                $recipients[] = ['name' => $names[$userId] ?? 'حساب سابق'] + $times;
            }
            $result[] = ['id' => $id, 'revision' => $entry['revision'], 'recipients' => $recipients];
        }
        return ['receipts' => $result, 'unreadMessages' => $unread];
    }
}
