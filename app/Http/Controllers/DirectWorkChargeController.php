<?php

namespace App\Http\Controllers;

use App\Support\DirectWorkCharges;
use Illuminate\Http\Request;

final class DirectWorkChargeController extends Controller
{
    private const COMMAND = [
        'id'=>['required', 'string', 'regex:/^[0-9a-f]{64}$/D'],
        'requestId'=>'required|string|min:8|max:128',
    ];

    public function index(Request $request)
    {
        $input = $request->validate([
            'stage'=>'required|string|in:pricing,accounting,received',
            'page'=>'sometimes|integer|min:1',
        ]);
        $data = DirectWorkCharges::listing($request->user(), $input['stage'], $input['page'] ?? 1);
        return $this->ok($data)->header('Cache-Control', 'private, no-store');
    }

    public function price(Request $request)
    {
        $input = $request->validate(self::COMMAND + [
            'amount'=>'required|string|max:32',
            'currency'=>'required|string|size:3',
            'reason'=>'sometimes|nullable|string|max:500',
        ]);
        return $this->ok(DirectWorkCharges::price($request->user(), $input))
            ->header('Cache-Control', 'private, no-store');
    }

    public function receive(Request $request)
    {
        return $this->ok(DirectWorkCharges::receive($request->user(), $request->validate(self::COMMAND)))
            ->header('Cache-Control', 'private, no-store');
    }
}
