<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Support\{DirectWork, WorkDelegations};
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class DirectWorkSettingsController extends Controller
{
    public function index(Request $request)
    {
        $policy = Setting::readOnlySnapshot(fn () => DirectWork::listing($request->user()));
        return $this->ok($policy)->header('Cache-Control', 'private, no-store');
    }

    public function change(Request $request)
    {
        $actor = $request->user();
        abort_unless(DirectWork::canConfigure($actor), 403);
        $input = $request->validate([
            'requestId'=>'required|string|min:8|max:128',
            'department'=>['required', 'string', Rule::in(WorkDelegations::departments())],
            'enabled'=>'required|boolean:strict',
            'expectedEnabled'=>'required|boolean:strict',
        ]);
        DirectWork::configure($actor, $input);
        // A delayed retry must see the current policy, even after a later change.
        return $this->index($request);
    }
}
