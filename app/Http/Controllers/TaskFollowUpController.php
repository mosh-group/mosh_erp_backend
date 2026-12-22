<?php

namespace App\Http\Controllers;

use App\Support\TaskFollowUp;
use Illuminate\Http\Request;

final class TaskFollowUpController extends Controller
{
    public function perform(Request $request, string $task)
    {
        $input = $request->validate([
            'command' => 'required|in:return_sender,request_review,request_changes,approve_review,deliver,reroute',
            'department' => 'required_if:command,reroute|prohibited_unless:command,reroute|string|max:100',
            'note' => 'nullable|string|max:2000',
            'version' => 'required|integer|min:1',
            'requestId' => 'required|string|min:8|max:128',
        ]);
        return $this->ok(TaskFollowUp::perform($request->user(), $task, $input));
    }
}
