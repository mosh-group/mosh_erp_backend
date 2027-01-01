<?php

namespace App\Http\Controllers;

use App\Support\{OperationsFinance, R19Store};
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\Storage;

final class OperationsFinanceController extends Controller
{
    private function privateResponse(array $data): JsonResponse
    {
        return $this->ok($data)->header('Cache-Control', 'private, no-store');
    }

    public function settings(Request $request): JsonResponse
    {
        return $this->privateResponse(OperationsFinance::settings($request->user()));
    }

    public function configure(Request $request): JsonResponse
    {
        $u = $request->user();
        $input = $request->only(['requestId', 'version', 'currency', 'levels']);
        return $this->privateResponse(R19Store::commit($u, 'operations-finance:settings', $input,
            fn (string $tx) => OperationsFinance::setLevels($u, $input, $tx)));
    }

    public function inbox(Request $request): JsonResponse
    {
        return $this->privateResponse(OperationsFinance::queues($request->user()));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->privateResponse(OperationsFinance::show($request->user(), $id));
    }

    public function submit(Request $request, string $id): JsonResponse
    {
        $u = $request->user();
        $v = $request->validate([
            'requestId' => 'required|string|min:8|max:128',
            'version' => 'required|integer|min:1',
            'policyVersion' => 'required|integer|min:0',
            'currency' => 'required|string|size:3',
            'direct' => 'required|boolean',
            'quotes' => 'required|array|list|min:1|max:20',
            'quotes.*' => 'required|array:supplier,amount,quotedAmount,existing',
            'quotes.*.supplier' => 'required|string|max:160',
            'quotes.*.amount' => 'required|string|max:20',
            'quotes.*.quotedAmount' => 'nullable|string|max:20',
            'quotes.*.existing' => 'nullable|string|size:32',
            'reason' => 'required|string|max:1500',
            'recommendation' => 'required|integer|min:0|max:19',
            'approverId' => 'nullable|string|max:190',
            'attachments' => 'sometimes|array|max:20',
            'attachments.*' => 'required|file|max:8192|mimetypes:application/pdf,image/png,image/jpeg,image/webp',
        ]);
        $files = $v['attachments'] ?? [];
        unset($v['attachments']);
        // Hash the uploaded contents, not PHP's per-request temporary path.
        $v['fileHashes'] = array_map(fn ($file) => hash_file('sha256', $file->getRealPath()), $files);
        $writes = [];
        try {
            $result = R19Store::commit($u, 'operations-finance:submit:'.$id, $v,
                function (string $tx) use ($u, $id, $v, $files, &$writes) {
                    if ($writes) {
                        Storage::disk('local')->delete($writes);
                        $writes = [];
                    }
                    return OperationsFinance::submit($u, $id, $v, $files, $writes, $tx);
                });
        } catch (\Throwable $e) {
            if ($writes) Storage::disk('local')->delete($writes);
            throw $e;
        }
        return $this->privateResponse($result);
    }

    public function decide(Request $request, string $id): JsonResponse
    {
        $u = $request->user();
        abort_if(array_diff(array_keys($request->all()), ['requestId', 'version', 'action', 'chosen', 'approverId', 'note']),
            422, 'لا يمكن تعديل الأسعار أثناء الاعتماد. أعد العرض إلى المشتريات.');
        $v = $request->validate([
            'requestId' => 'required|string|min:8|max:128',
            'version' => 'required|integer|min:1',
            'action' => 'required|string|in:approve,revision,reject,purchased',
            'chosen' => 'required_if:action,approve|nullable|integer|min:0|max:19',
            'approverId' => 'nullable|string|max:190',
            'note' => 'required_if:action,revision,reject|nullable|string|max:1500',
        ]);
        return $this->privateResponse(R19Store::commit($u, 'operations-finance:decision:'.$id, $v,
            fn (string $tx) => OperationsFinance::decide($u, $id, $v, $tx)));
    }

    public function file(Request $request, string $id, string $key)
    {
        $file = OperationsFinance::attachment($request->user(), $id, $key);
        $path = OperationsFinance::path($id, $key);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 404);
        return $disk->response($path, $file['name'], [
            'Content-Type' => $file['mime'],
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ], $request->boolean('download') ? 'attachment' : 'inline');
    }
}
