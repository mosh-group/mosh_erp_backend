<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Support\{OperationsDispatch, R19Store};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class OperationsDispatchController extends Controller
{
    public function show(Request $request)
    {
        $input = $request->validate(['mode'=>'sometimes|in:worker,settings,assignment',
            'id'=>'required_if:mode,assignment|string|max:190']);
        $state = Setting::readOnlySnapshot(fn () => OperationsDispatch::state(
            $request->user(), $input['mode'] ?? 'worker', $input['id'] ?? ''
        ));
        return $this->ok($state)->header('Cache-Control', 'private, no-store');
    }

    public function history(Request $request)
    {
        $filter = $request->validate(['before'=>'sometimes|ulid', 'vehicle'=>'sometimes|string|max:100']);
        return $this->ok(OperationsDispatch::history($request->user(), $filter))
            ->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request)
    {
        abort_unless($request->isJson(), 415);
        abort_if(strlen($request->getContent()) > 256 * 1024, 413);
        $body = $request->json()->all();
        $base = Validator::make($body, [
            'requestId'=>'required|string|min:8|max:128',
            'action'=>'required|in:config,presence,assign,release,start,finish',
            'version'=>'required|integer:strict|min:0',
        ])->validate();
        $id = ['id'=>'required|string|max:190'];
        $counter = 'nullable|integer|between:0,99999999';
        $specialty = ['required', Rule::in(OperationsDispatch::SERVICES)];
        $rules = match ($base['action']) {
            'config' => [
                'workers'=>'present|array|list|max:500',
                'workers.*'=>'array:id,specialty',
                'workers.*.id'=>'required|distinct|string|max:190',
                'workers.*.specialty'=>$specialty,
                'vehicles'=>'present|array|list|max:250',
                'vehicles.*'=>'required|distinct:ignore_case|string|max:100',
            ],
            'presence' => ['inside'=>'required|boolean:strict'],
            'assign' => $id + [
                'workerId'=>'required|string|max:190', 'specialty'=>$specialty,
                'destination'=>'required_if:specialty,driver|nullable|string|max:350',
                'time'=>'nullable|date_format:H:i',
            ],
            'release' => $id,
            'start' => $id + ['vehicle'=>'nullable|string|max:100', 'reading'=>$counter],
            'finish' => $id + [
                'reading'=>$counter, 'notes'=>'nullable|string|max:1500',
                'flags'=>'sometimes|array|list|max:4', 'flags.*'=>'distinct|in:fuel,maintenance,accident,extra',
                'extraRoute'=>'nullable|string|max:1000', 'extraBy'=>'nullable|string|max:250',
            ],
        };
        abort_if(array_diff_key($body, $base, $rules), 422, 'حقل غير متاح في هذا الإجراء.');
        $input = $base + Validator::make($body, $rules)->validate();
        $actor = $request->user();
        $result = R19Store::commit($actor, 'operations.dispatch', $input,
            fn (string $tx) => OperationsDispatch::execute($actor, $input, $tx));
        return $this->ok($result)->header('Cache-Control', 'private, no-store');
    }
}
