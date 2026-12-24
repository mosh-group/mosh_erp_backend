<?php
namespace App\Http\Controllers;

use App\Support\{DirectWork, DirectWorkBilling, R19Notifications, WorkDelegations};
use Illuminate\Http\Request;

final class R19NotificationController extends Controller
{
    public function index(Request $request)
    {
        return \App\Models\Setting::readOnlySnapshot(fn () => $this->ok(R19Notifications::inbox($request->user())
            + ['workDelegationStamp'=>WorkDelegations::stamp($request->user()),
                'directWorkEnabled'=>DirectWork::enabled($request->user()),
                'directWorkReviewCount'=>DirectWorkBilling::count($request->user())]))
            ->header('Cache-Control', 'private, no-store');
    }

    public function publishCircular(Request $request)
    {
        return $this->ok(R19Notifications::publishCircular($request->user(), $request->all()), 201);
    }

    public function acknowledge(Request $request, string $id)
    {
        return $this->ok(R19Notifications::acknowledge($request->user(), $id, $request->all()));
    }

    public function acknowledgeAll(Request $request)
    {
        return $this->ok(R19Notifications::acknowledgeAll($request->user(), $request->all()));
    }
}
