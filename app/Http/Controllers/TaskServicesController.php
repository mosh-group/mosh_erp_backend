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

    /** Stale clients must refresh before submitting, so no draft lines are silently lost. */
    public function createTask(): never
    {
        abort(410, 'توقّف إنشاء المهام مع الخدمات. حدّث الصفحة وأنشئ المهمة من النموذج العادي.');
    }
}
