<?php

namespace App\Http\Controllers;

use App\Services\R34\TaskServices;
use Illuminate\Http\Request;

final class TaskServicesController extends Controller
{
    public function show(Request $request)
    {
        $filters = $request->validate(['taskId' => 'required|string|max:190']);
        return $this->ok(TaskServices::show($request->user(), $filters['taskId']))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request)
    {
        return $this->ok(TaskServices::append($request->user(), $request->all()), 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function createTask(Request $request)
    {
        $input = $request->all();
        $input['requestId'] ??= $request->header('Idempotency-Key');

        return $this->ok(TaskServices::createTask($request->user(), $input), 201)
            ->header('Cache-Control', 'private, no-store');
    }
}
