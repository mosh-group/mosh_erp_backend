<?php

namespace App\Http\Controllers;

use App\Support\MarketingSurveyLock;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\Validator;

final class MarketingSurveyLockController extends Controller
{
    private function result(array $state): JsonResponse
    {
        return $this->ok($state)->header('Cache-Control', 'private, no-store');
    }

    public function status(Request $request): JsonResponse
    {
        $id = $request->validate(['customerId'=>'required|string|max:190'])['customerId'];
        return $this->result(MarketingSurveyLock::status($request->user(), $id));
    }

    public function requests(Request $request): JsonResponse
    {
        return $this->result(MarketingSurveyLock::requests($request->user()));
    }

    public function change(Request $request): JsonResponse
    {
        abort_unless($request->isJson(), 415);
        $rules = [
            'customerId'=>'required|string|max:190', '_version'=>'required|integer|min:1',
            'action'=>'required|string|in:complete,request,approve,reject', 'reason'=>'nullable|string|max:1000',
        ];
        $body = $request->json()->all();
        abort_if($request->query->count() || array_diff_key($body, $rules), 422);
        $data = Validator::make($body, $rules)->validate();
        return $this->result(MarketingSurveyLock::change($request->user(), $data));
    }
}
