<?php

namespace App\Http\Controllers;

use App\Models\{Setting, Task};
use App\Support\{DelegatedTaskLog, RecordAccess, WorkDelegations};
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class WorkDelegationController extends Controller
{
    private function response(Request $request, ?string $dept, int $page = 1)
    {
        $data = Setting::readOnlySnapshot(fn () => WorkDelegations::listing($request->user(), $dept, $page));
        return $this->ok($data)->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request)
    {
        $input = $request->validate([
            'department'=>['sometimes', 'string', Rule::in(WorkDelegations::departments())],
            'page'=>'sometimes|integer|min:1',
        ]);
        return $this->response($request, $input['department'] ?? null, $input['page'] ?? 1);
    }

    public function change(Request $request)
    {
        $input = $request->validate([
            'requestId'=>'required|string|min:8|max:128',
            'department'=>['required', 'string', Rule::in(WorkDelegations::departments())],
            'action'=>'required|string|in:configure,start,revoke',
            'enabled'=>'exclude_unless:action,configure|required|boolean',
            'delegateId'=>'exclude_unless:action,start|required|string|max:190',
            'hours'=>'exclude_unless:action,start|required|integer|in:2,4,8',
            'reason'=>['exclude_unless:action,start','required','string',Rule::in(WorkDelegations::REASONS)],
            'details'=>'exclude_unless:action,start|required_if:reason,other|nullable|string|max:500',
            'id'=>'exclude_unless:action,revoke|required|string|max:64',
        ]);
        WorkDelegations::change($request->user(), $input);
        return $this->response($request, $input['department']);
    }

    public function taskActions(Request $request)
    {
        $id = $request->validate(['taskId'=>'required|string|max:190'])['taskId'];
        $task = Task::findOrFail($id);
        abort_unless(RecordAccess::readable($request->user(), 'tasks', $task->document(), 'details'), 403);
        return $this->ok(['actions'=>DelegatedTaskLog::forTask($id)])->header('Cache-Control', 'private, no-store');
    }
}
