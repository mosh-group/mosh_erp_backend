<?php

namespace App\Http\Controllers;

use App\Support\DirectWorkArchive;
use Illuminate\Http\Request;

final class DirectWorkArchiveController extends Controller
{
    public function __invoke(Request $request)
    {
        $actor = $request->user();
        abort_unless(!$actor->must_change && $actor->globalPermission('viewArchive'), 403);
        $filters = $request->validate([
            'from'=>'nullable|date_format:Y-m-d',
            'to'=>'nullable|date_format:Y-m-d'.($request->filled('from') ? '|after_or_equal:from' : ''),
            'employeeId'=>'nullable|string|max:190',
            'billable'=>'nullable|in:0,1',
            'q'=>'nullable|string|max:200',
            'page'=>'sometimes|integer|min:1|max:2147483647',
            'perPage'=>'sometimes|integer|min:1|max:100',
        ]);
        $filters = array_filter($filters, static fn ($value) => $value !== null && $value !== '');
        return $this->ok(DirectWorkArchive::listing($actor, $filters))
            ->header('Cache-Control', 'private, no-store');
    }
}
