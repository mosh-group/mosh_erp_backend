<?php

namespace App\Http\Controllers;

use App\Models\Task;
use App\Support\CustomerPackages;
use App\Support\SocialSubtaskFlow;
use Illuminate\Http\Request;

final class SocialSubtaskController extends Controller
{
    public function options(Request $request)
    {
        abort_unless(SocialSubtaskFlow::canCreate($request->user()), 403);
        return $this->ok(SocialSubtaskFlow::marketingDirectory())->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, string $task)
    {
        $row = Task::findOrFail($task);
        return $this->ok(SocialSubtaskFlow::options($request->user(), $row->document()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function perform(Request $request, string $task)
    {
        $input = $request->validate([
            'command' => 'required|in:distribute,claim,route,assign,start_share,pause_share,resume_share,request_info,return_for_info,reroute,send_manager,send_requester,accept,revise,finalize,deliver,return,review,approve,publish,publish_transfer,publish_return,complete',
            'slot' => 'sometimes|prohibited_unless:command,start_share,resume_share|string|in:focus,back',
            'workOrder' => 'sometimes|prohibited_unless:command,start_share,resume_share|array|list|min:1|max:3',
            'presenceVersion' => 'sometimes|prohibited_unless:command,start_share,resume_share|integer|min:1',
            'employeeIds' => 'required_if:command,distribute|prohibited_unless:command,distribute,return,assign,revise|prohibits:employeeId|array|list|min:1',
            'employeeIds.*' => 'required|string|max:190|distinct:strict',
            'department' => 'required_if:command,route,reroute|prohibited_unless:command,route,reroute|string|max:100',
            'employeeId' => 'required_if:command,approve,publish_transfer|prohibited_unless:command,assign,return,approve,publish_transfer,publish_return,route|nullable|string|max:190',
            'note' => ['required_if:command,revise,publish_return,return_for_info,request_info', 'nullable', 'string', 'max:1000',
                ...(in_array($request->input('command'), ['publish_return', 'return_for_info', 'request_info', 'revise'], true)
                    ? ['regex:/[^\s\p{C}]/u'] : [])],
            'spentAmount' => ['required_if:command,publish', 'prohibited_unless:command,publish', 'string', CustomerPackages::AMOUNT_FORMAT],
            'currency' => 'prohibited_unless:command,publish|in:'.CustomerPackages::CURRENCIES,
            'paymentCardId' => 'prohibited_unless:command,publish|required_with:paymentFeeBps|string|ulid',
            'paymentFeeBps' => 'prohibited_unless:command,publish|required_with:paymentCardId|integer:strict|between:0,10000',
            'paymentUsdRateMicros' => 'prohibited_unless:command,publish|integer:strict|between:1,9999999',
            'paymentCardVersion' => 'prohibited_unless:command,publish|integer:strict|min:1',
            'paymentConfirmReserved' => 'prohibited_unless:command,publish|boolean:strict',
            'version' => 'required|integer|min:1',
            'requestId' => 'required|string|min:8|max:128',
        ], [
            'employeeIds.prohibited_unless' => 'يختار مدير القسم الموظفين المنفّذين. حدّث الصفحة ثم اختر القسم فقط للتحويل.',
        ]);
        return $this->ok(SocialSubtaskFlow::perform($request->user(), $task, $input));
    }
}
