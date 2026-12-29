<?php

namespace App\Http\Controllers;

use App\Services\SalesBoardEngine;
use Illuminate\Http\{JsonResponse, Request, Response};
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** The driver is explicit. An outage must never select a different inventory. */
final class SalesBoardController extends Controller
{
    private const HEADERS = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
    private const HOST = 'http://127.0.0.1:8765';
    private const UNAVAILABLE = 'تعذّر الاتصال بخدمة اللوحات الطرقية. راجع مسؤول النظام.';

    public function __construct(private readonly SalesBoardEngine $engine) {}

    public function ready(): JsonResponse
    {
        abort_unless(config('services.sales_boards.driver') === 'embedded', 404);
        [$status, $reply] = $this->engine->call('ready');
        $ok = $status === 200 && (json_decode($reply)->ready ?? false) === true;
        return response()->json(['ready' => $ok], $ok ? 200 : 503, self::HEADERS);
    }

    /** Only the bearer of the unguessable offer link can see its selected public fields. */
    public function customer(Request $request, string $operation): Response
    {
        abort_unless(config('services.sales_boards.driver') === 'embedded', 404);
        abort_unless($request->isJson(), 415);
        $body = $request->getContent();
        abort_if(strlen($body) > 256 * 1024, 413);
        $data = json_decode($body);
        $token = $data->token ?? null;
        abort_unless(is_string($token) && preg_match('/\A[a-f0-9]{64}\z/', $token), 404);
        $action = match ($operation) {
            'offer' => 'offer', 'submit' => 'submit', 'image' => 'offer-image', default => abort(404),
        };
        $index = $operation === 'image' ? ($data->index ?? null) : 0;
        abort_unless(is_int($index), 404);
        [$status, $raw] = $this->engine->call($action, $operation === 'submit' ? $body : '', $token, $index);
        if ($status !== 200) {
            return response('{}', $status, ['Content-Type' => 'application/json'] + self::HEADERS);
        }
        $type = $operation === 'image' ? 'image/jpeg' : 'application/json';
        return response($raw, 200, ['Content-Type' => $type] + self::HEADERS);
    }

    public function state(Request $request): JsonResponse
    {
        return $this->relay($request, 'GET', '/api/state');
    }

    public function save(Request $request): JsonResponse
    {
        return $this->relay($request, 'PUT', '/api/state');
    }

    public function revision(Request $request): JsonResponse
    {
        return $this->relay($request, 'GET', '/api/revision');
    }

    public function upload(Request $request): JsonResponse
    {
        return $this->relay($request, 'POST', '/api/media');
    }

    public function image(Request $request, string $id): Response
    {
        return $this->relay($request, 'GET', '/media/'.$id, true);
    }

    private function relay(Request $request, string $method, string $path, bool $image = false): Response|JsonResponse
    {
        abort_unless($request->user()->canManageSalesBoards(), 403);
        $body = '';
        if ($method !== 'GET') {
            $photo = $method === 'POST';
            $type = strtolower(trim(explode(';', (string) $request->header('Content-Type'))[0]));
            abort_unless($photo ? in_array($type, ['image/jpeg', 'application/octet-stream'], true)
                : $type === 'application/json', 415);
            // Preserve empty objects, arrays, and user-entered whitespace in the versioned state.
            $body = $request->getContent();
            abort_if($body === '', 400);
            abort_if(strlen($body) > ($photo ? 10 : 40) * 1024 * 1024, 413);
        }
        if (config('services.sales_boards.driver') === 'embedded') {
            $action = match ($method.' '.$path) {
                'GET /api/state' => 'state', 'PUT /api/state' => 'save',
                'GET /api/revision' => 'revision', 'POST /api/media' => 'upload',
                default => $image ? 'image' : abort(404),
            };
            [$status, $raw] = $this->engine->call($action, $body, $image ? substr($path, 7) : '');
            if ($status !== 200) abort($status, $status === 503 ? self::UNAVAILABLE :
                (json_decode($raw)->message ?? 'تعذّر إتمام الطلب.'));
            if ($image) return response($raw, 200, ['Content-Type' => 'image/jpeg'] + self::HEADERS);
            $data = json_decode($raw);
            abort_unless(is_object($data), 503, self::UNAVAILABLE);
            if ($action === 'state') $data->publicBase = 'erp';
            return $this->ok($data)->withHeaders(self::HEADERS);
        }
        abort_unless(config('services.sales_boards.driver') === 'proxy', 503, self::UNAVAILABLE);
        $client = Http::withoutRedirecting()->withOptions(['proxy' => '', 'expect' => false])
            ->connectTimeout(3)->timeout(25);
        $password = (string) config('services.sales_boards.password');
        if ($password !== '') $client->withBasicAuth('mosh', $password);
        if ($method !== 'GET') {
            $client->withHeaders(['Origin' => self::HOST])->withBody($body, $photo ? 'image/jpeg' : 'application/json');
        }

        try {
            $upstream = $client->send($method, self::HOST.$path);
        } catch (ConnectionException) {
            abort(503, self::UNAVAILABLE);
        }

        $status = $upstream->status();
        if ($status !== 200) {
            // Upstream auth failure is a service configuration error, never expire the ERP session.
            $messages = [
                400 => 'تعذّر حفظ البيانات. راجع تفاصيل اللوحات والفترات.',
                404 => 'الصورة غير موجودة.',
                409 => 'تغيّرت بيانات اللوحات أو توفّرها. حدّث القائمة وراجع اختيارك.',
                413 => 'حجم البيانات أكبر من الحد المسموح.',
                415 => 'صيغة البيانات غير مدعومة.',
            ];
            abort(isset($messages[$status]) ? $status : 502, $messages[$status] ?? self::UNAVAILABLE);
        }

        $headers = self::HEADERS;
        $type = strtolower(trim(explode(';', (string) $upstream->header('Content-Type'))[0]));
        if ($image) {
            abort_unless($type === 'image/jpeg', 502, self::UNAVAILABLE);
            return response($upstream->body(), 200, ['Content-Type' => 'image/jpeg'] + $headers);
        }
        $data = $upstream->object();
        abort_unless($type === 'application/json' && is_object($data), 502, self::UNAVAILABLE);
        return $this->ok($data)->withHeaders($headers);
    }
}
