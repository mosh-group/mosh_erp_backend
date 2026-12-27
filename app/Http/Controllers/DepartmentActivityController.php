<?php

namespace App\Http\Controllers;

use App\Support\{DepartmentActivity, WorkDelegations};
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Validation\Rule;

final class DepartmentActivityController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $department = $request->validate([
            'department' => ['required', 'string', Rule::in(WorkDelegations::departments())],
        ])['department'];
        return $this->ok([
            'department' => $department,
            'rows' => DepartmentActivity::rows($request->user(), $department),
        ])->header('Cache-Control', 'private, no-store');
    }
}
