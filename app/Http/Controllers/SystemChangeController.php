<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\{Audit, R19Store};
use Illuminate\Http\{JsonResponse, Request, UploadedFile};
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class SystemChangeController extends Controller
{
    private const PREFIX = '_mosh_private_system_change_';

    private function authorizeActor(User $actor): void
    {
        abort_unless($actor->root(), 403);
    }

    private function thread(string $id): array
    {
        $item = R19Store::get(self::PREFIX.$id);
        abort_unless($item && $item['id'] === $id, 404, 'طلب التعديل غير موجود.');

        return $item;
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorizeActor($request->user());
        $items = array_reverse(R19Store::prefixed(self::PREFIX));

        return $this->ok(['items' => $items])->header('Cache-Control', 'private, no-store');
    }

    private function itemResponse(User $actor, string $id, int $status): JsonResponse
    {
        // The business lock refreshes the actor even on idempotent retries.
        $this->authorizeActor($actor);

        return $this->ok(['item' => $this->thread($id)], $status)->header('Cache-Control', 'private, no-store');
    }

    public function post(Request $request, ?string $id = null): JsonResponse
    {
        $actor = $request->user();
        $this->authorizeActor($actor);
        $values = $request->validate([
            'text' => 'required_without:images|nullable|string|max:5000',
            'images' => 'required_without:text|array|list|max:5',
            'images.*' => 'bail|required|file|max:5120|mimetypes:image/png,image/jpeg,image/webp|dimensions:max_width=10000,max_height=10000',
        ], [
            'text.required_without' => 'اكتب رسالة أو أرفق لقطة شاشة.',
            'images.*.mimetypes' => 'اختر صورة بصيغة PNG أو JPEG أو WebP.',
            'images.*.max' => 'الحد الأقصى لحجم كل صورة 5 ميغابايت.',
        ]);
        $files = $values['images'] ?? [];
        $input = [
            'requestId' => $request->input('requestId', (string) Str::ulid()),
            'text' => trim($values['text'] ?? ''),
            'images' => array_map(fn (UploadedFile $file) => hash_file('sha256', $file->path()), $files),
        ];
        $messageId = (string) Str::ulid();
        $threadId = $id ?? $messageId;
        $images = $paths = [];
        try {
            // Write privately before taking the shared DB lock. Only committed
            // image IDs in this specific thread can be retrieved.
            foreach ($files as $file) {
                $imageId = (string) Str::ulid();
                $paths[] = 'system-changes/'.$imageId;
                abort_unless(Storage::disk('local')->putFileAs('system-changes', $file, $imageId), 503);
                $images[] = ['id' => $imageId, 'url' => "/api/system-changes/{$threadId}/images/{$imageId}"];
            }
            $scope = $id ? 'system-changes:reply:'.$id : 'system-changes:create';
            $receipt = R19Store::commit($actor, $scope, $input, function (string $tx) use ($actor, $threadId, $messageId, $input, $images) {
                $this->authorizeActor($actor);
                $message = [
                    'id' => $messageId, 'text' => $input['text'], 'images' => $images,
                    'author' => 'الأدمن',
                    'createdAt' => now()->toIso8601String(),
                ];
                $reply = $threadId !== $messageId;
                if ($reply) {
                    $item = $this->thread($threadId);
                    $item['replies'][] = $message;
                } else {
                    $item = $message + ['status' => 'pending', 'replies' => []];
                }
                R19Store::put(self::PREFIX.$threadId, $item, $item['_version'] ?? 0);
                Audit::record($actor, 'admin', 'system-changes', $threadId, $reply ? 'reply' : 'create', transaction: $tx);

                return ['id' => $threadId, 'messageId' => $messageId];
            });
        } finally {
            // A retry receives the original message ID and needs no new files.
            if ($paths && ($receipt['messageId'] ?? null) !== $messageId) {
                Storage::disk('local')->delete($paths);
            }
        }

        return $this->itemResponse($actor, $receipt['id'], 201);
    }

    public function status(Request $request, string $id): JsonResponse
    {
        $actor = $request->user();
        $this->authorizeActor($actor);
        $input = $request->validate(['status' => 'required|string|in:pending,in_progress,done']);
        $input['requestId'] = $request->input('requestId', (string) Str::ulid());
        R19Store::commit($actor, 'system-changes:status:'.$id, $input, function (string $tx) use ($actor, $id, $input) {
            $this->authorizeActor($actor);
            $item = $this->thread($id);
            $item['status'] = $input['status'];
            R19Store::put(self::PREFIX.$id, $item, $item['_version']);
            Audit::record($actor, 'admin', 'system-changes', $id, 'status', transaction: $tx);

            return ['id' => $id];
        });

        return $this->itemResponse($actor, $id, 200);
    }

    public function image(Request $request, string $id, string $imageId): StreamedResponse
    {
        $this->authorizeActor($request->user());
        $item = $this->thread($id);
        foreach ([$item, ...$item['replies']] as $message) {
            if (in_array($imageId, array_column($message['images'], 'id'), true)) {
                $disk = Storage::disk('local');
                $path = 'system-changes/'.$imageId;
                abort_unless($disk->exists($path), 404);

                return $disk->response($path, headers: [
                    'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
                ]);
            }
        }
        abort(404);
    }
}
