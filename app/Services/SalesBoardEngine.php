<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Throwable;

final class SalesBoardEngine
{
    private const UNAVAILABLE = [503, '{"message":"خدمة اللوحات غير متاحة حالياً."}'];
    private const MISSING = [404, '{"message":"الرابط غير موجود."}'];

    /** @return array{0: int, 1: string} HTTP status and JSON or JPEG bytes. */
    public function call(string $action, string $body = '', string $token = '', int $index = 0): array
    {
        $valid = match ($action) {
            'ready', 'state', 'revision', 'save', 'upload' => $token === '',
            'image' => preg_match('/\A[a-f0-9]{48}\z/', $token),
            'offer', 'submit', 'offer-image' => preg_match('/\A[a-f0-9]{64}\z/', $token),
            default => false,
        };
        if (!$valid || $index < 0 || $index > 9999999 || ($index !== 0 && $action !== 'offer-image')) {
            return self::MISSING;
        }
        $limit = match ($action) {
            'save' => 40 * 1024 * 1024,
            'upload' => 10 * 1024 * 1024,
            'submit' => 256 * 1024,
            default => 0,
        };
        if (strlen($body) > $limit) {
            return [413, '{"message":"حجم الطلب كبير جداً."}'];
        }

        try {
            $disk = Storage::disk('local');
            $directory = $disk->path('sales-boards');
            if (is_link($directory)) {
                return self::UNAVAILABLE;
            }
            if ($action === 'ready') {
                // No production file is created by the public readiness probe.
                if (!is_dir($directory)) $directory = $disk->path('');
                if (!is_dir($directory)) $directory = storage_path('app');
                if (!is_dir($directory) || !is_writable($directory)) return self::UNAVAILABLE;
            }
            if (!is_dir($directory)) {
                if ($action !== 'state') {
                    return self::MISSING;
                }
                $disk->makeDirectory('sales-boards');
            }
            // No shell, user paths, database contents or offer tokens on the command line.
            $process = new Process(
                ['python3', '-I', '-B', resource_path('sales-boards/engine.py'), $action],
                $directory, null, $token.':'.$index."\n".$body, 25
            );
            $process->run();
            if (!$process->isSuccessful()) {
                return self::UNAVAILABLE;
            }
            $reply = $process->getOutput();
            if (strlen($reply) <= 4 || $reply[3] !== "\n"
                || !in_array(substr($reply, 0, 3), ['200', '400', '404', '409', '410', '413'], true)) {
                return self::UNAVAILABLE;
            }
            return [(int) substr($reply, 0, 3), substr($reply, 4)];
        } catch (Throwable) {
            // Process exceptions may include private diagnostics. Never expose them.
            return self::UNAVAILABLE;
        }
    }
}
