<?php

namespace App\Http\Controllers;

use App\Support\CompanyFollowup;
use Illuminate\Http\Request;

final class CompanyFollowupController extends Controller
{
    public function periods(Request $request)
    {
        return $this->ok(CompanyFollowup::periods($request->user()))->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, int $year, int $month)
    {
        return $this->ok(CompanyFollowup::show($request->user(), $year, $month))->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request, int $year, int $month)
    {
        return $this->ok(CompanyFollowup::save($request->user(), $year, $month, $request->all()))->header('Cache-Control', 'private, no-store');
    }

    public function delete(Request $request, int $year, int $month)
    {
        return $this->ok(CompanyFollowup::delete($request->user(), $year, $month, $request->all()))->header('Cache-Control', 'private, no-store');
    }
}
