<?php

namespace App\Http\Controllers;

use App\Support\ClientWaiting;
use Illuminate\Http\{JsonResponse, Request};

final class ClientWaitingController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return $this->ok(['taskIds' => ClientWaiting::taskIds($request->user())])
            ->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request): JsonResponse
    {
        $input = $request->validate([
            'taskId' => 'required|string|max:190',
            'version' => 'required|integer:strict|min:1',
            'waiting' => 'required|boolean:strict',
        ]);
        abort_if(array_diff_key($request->all(), $input), 422, 'الحقل غير متاح في هذا الطلب.');
        ClientWaiting::set($request->user(), $input['taskId'], $input['version'], $input['waiting']);

        return $this->ok(['taskId' => $input['taskId'], 'waiting' => $input['waiting']])
            ->header('Cache-Control', 'private, no-store');
    }
}
