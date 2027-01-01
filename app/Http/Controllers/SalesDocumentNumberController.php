<?php

namespace App\Http\Controllers;

use App\Support\SalesDocumentNumbers;
use Illuminate\Http\{JsonResponse, Request};

final class SalesDocumentNumberController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->isJson(), 415);
        $data = $request->validate(['kind' => 'required|string|in:quotation,contract']);
        abort_if($request->query->count() || array_diff_key($request->all(), $data), 422);
        return $this->ok(SalesDocumentNumbers::reserve($request->user(), $data['kind']))
            ->header('Cache-Control', 'private, no-store');
    }
}
