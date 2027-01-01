<?php

namespace App\Http\Controllers;

use App\Services\R34\SalesTaskBilling;
use App\Support\TaskPricing;
use Illuminate\Http\Request;

final class SalesTaskBillingController extends Controller
{
    public function pricing(Request $request)
    {
        $input = $request->validate(['page' => 'sometimes|integer|min:1', 'perPage' => 'sometimes|integer|between:1,50']);
        return $this->ok(TaskPricing::listing($request->user(), (int) ($input['page'] ?? 1), (int) ($input['perPage'] ?? 25)))
            ->header('Cache-Control', 'private, no-store');
    }

    public function approvePricing(Request $request, string $task)
    {
        $input = $request->validate([
            'version' => 'required|integer|min:1', 'requestId' => 'required|string|min:8|max:128',
            'amount' => 'required', 'currency' => 'required|string|size:3', 'reason' => 'nullable|string|max:1000',
            'purchaseRevision' => 'sometimes|string|size:64',
        ]);
        return $this->ok(TaskPricing::approve($request->user(), $task, $input));
    }

    public function index(Request $request)
    {
        $filters = $request->validate([
            'page' => 'sometimes|integer|min:1',
            'perPage' => 'sometimes|integer|between:1,50',
        ]);

        return $this->ok(SalesTaskBilling::listing(
            $request->user(), (int) ($filters['page'] ?? 1), (int) ($filters['perPage'] ?? 25), $request->boolean('approved'),
        ))->header('Cache-Control', 'private, no-store');
    }

    public function draft(Request $request, string $task)
    {
        $input = $request->validate(['confirmSale' => 'required|accepted', 'reviewKey' => ['sometimes', 'regex:/^[a-f0-9]{64}$/D']]);
        $result = SalesTaskBilling::draft($request->user(), $task, $input['reviewKey'] ?? null, $request->boolean('approved'));

        return $this->ok($result, $result['created'] ? 201 : 200)
            ->header('Cache-Control', 'private, no-store');
    }
}
