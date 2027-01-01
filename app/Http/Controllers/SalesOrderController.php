<?php

namespace App\Http\Controllers;

use App\Models\{Quotation, Setting};
use App\Support\{CustomerPackages, RecordAccess, SalesOrderWork, SalesOrderBilling, SalesOrderLink, TaskPricing};
use Illuminate\Http\{JsonResponse, Request};

final class SalesOrderController extends Controller
{
    public function work(Request $request): JsonResponse
    {
        $id = $request->validate(['id' => 'required|string|max:190'])['id'];
        return Setting::readOnlySnapshot(function () use ($request, $id) {
            $actor = $request->user();
            $order = Quotation::findOrFail($id);
            abort_unless(RecordAccess::readable($actor, 'quotations', $order->document(), 'details'), 403);
            abort_unless(($order->data['status'] ?? '') === 'order', 409, 'ثبّت موافقة العميل أولاً.');
            return $this->ok(SalesOrderWork::summary($actor, $order))->header('Cache-Control', 'private, no-store');
        });
    }

    public function choose(Request $request): JsonResponse
    {
        abort_unless($request->isJson(), 415);
        $input = $request->validate(['id'=>'required|string|max:190','version'=>'required|integer:strict|min:0',
            'withoutTasks'=>'required|boolean:strict']);
        abort_if($request->query->count() || array_diff_key($request->json()->all(), $input), 422);
        return $this->ok(SalesOrderWork::choose($request->user(), $input))->header('Cache-Control', 'private, no-store');
    }

    public function candidates(Request $request): JsonResponse
    {
        $id = $request->validate(['id'=>'required|string|max:190'])['id'];
        $items = Setting::readOnlySnapshot(fn () => SalesOrderLink::candidates($request->user(), $id));
        return $this->ok(compact('id', 'items'))->header('Cache-Control', 'private, no-store');
    }

    public function link(Request $request): JsonResponse
    {
        abort_unless($request->isJson(), 415);
        $input = $request->validate(['id'=>'required|string|max:190', 'taskId'=>'required|string|max:190',
            'reviewKey'=>'required|string|size:64']);
        abort_if($request->query->count() || array_diff_key($request->json()->all(), $input), 422);
        return $this->ok(SalesOrderLink::attach($request->user(), $input))->header('Cache-Control', 'private, no-store');
    }

    public function outlook(Request $request): JsonResponse
    {
        return Setting::readOnlySnapshot(function () use ($request) {
            $actor = $request->user();
            abort_unless(TaskPricing::canBill($actor), 403);
            $items = array_merge(SalesOrderBilling::outlook($actor), CustomerPackages::salesOutlook($actor));
            return $this->ok(compact('items'))->header('Cache-Control', 'private, no-store');
        });
    }

    public function draft(Request $request): JsonResponse
    {
        abort_unless($request->isJson(), 415);
        $input = $request->validate(['id' => 'required|string|max:190', 'reviewKey' => 'required|string|max:100']);
        abort_if($request->query->count() || array_diff_key($request->json()->all(), $input), 422);
        $result = SalesOrderBilling::draft($request->user(), $input['id'], $input['reviewKey']);
        return $this->ok($result, $result['created'] ? 201 : 200)->header('Cache-Control', 'private, no-store');
    }
}
