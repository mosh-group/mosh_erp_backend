<?php

namespace App\Http\Controllers;

use App\Support\ReceivedTaskOrder;
use Illuminate\Http\{JsonResponse, Request};

final class ReceivedTaskOrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return $this->ok(ReceivedTaskOrder::read($request->user()))->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request): JsonResponse
    {
        abort_unless($request->isJson(), 415);
        abort_if(strlen($request->getContent()) > 1048576, 422);
        $input = $request->validate([
            'taskIds' => 'present|array|list',
            'version' => 'required|integer:strict|min:0',
        ]);
        abort_if(array_diff_key($request->all(), $input), 422, 'الحقل غير متاح في هذا الطلب.');
        // Validate large queues in one pass, including numeric-looking string IDs.
        $seen = [];
        foreach ($input['taskIds'] as $id) {
            abort_unless(is_string($id) && $id !== '' && mb_strlen($id) <= 190 && !isset($seen[$id]),
                422, 'قائمة المهام غير صالحة.');
            $seen[$id] = true;
        }

        return $this->ok(ReceivedTaskOrder::save($request->user(), $input['taskIds'], $input['version']))
            ->header('Cache-Control', 'private, no-store');
    }
}
