<?php
namespace App\Http\Controllers;

use App\Support\SalesQuotationReview;
use Illuminate\Http\{Request, JsonResponse};

final class SalesQuotationReviewController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->isJson(), 415);
        $data = $request->validate([
            'id' => 'required|string|max:190', 'version' => 'required|integer:strict|min:1',
            'action' => 'required|in:submit,approve,return,authorize-output',
            'note' => 'nullable|string|max:2000',
        ]);
        abort_if($request->query->count() || array_diff_key($request->json()->all(), $data), 422);
        return $this->ok(SalesQuotationReview::apply($request->user(), $data))
            ->header('Cache-Control', 'private, no-store');
    }
}
