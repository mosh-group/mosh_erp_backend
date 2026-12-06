<?php

namespace App\Http\Controllers;

use App\Services\R34\SalesTaskBilling;
use Illuminate\Http\Request;

final class SalesTaskBillingController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'page' => 'sometimes|integer|min:1',
            'perPage' => 'sometimes|integer|between:1,50',
        ]);

        return $this->ok(SalesTaskBilling::listing(
            $request->user(), (int) ($filters['page'] ?? 1), (int) ($filters['perPage'] ?? 25),
        ))->header('Cache-Control', 'private, no-store');
    }

    public function draft(Request $request, string $task)
    {
        $input = $request->validate(['confirmSale' => 'required|accepted', 'reviewKey' => ['sometimes', 'regex:/^[a-f0-9]{64}$/D']]);
        $result = SalesTaskBilling::draft($request->user(), $task, $input['reviewKey'] ?? null);

        return $this->ok($result, $result['created'] ? 201 : 200)
            ->header('Cache-Control', 'private, no-store');
    }
}
