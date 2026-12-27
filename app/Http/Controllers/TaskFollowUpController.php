<?php

namespace App\Http\Controllers;

use App\Models\Task;
use App\Support\{CustomerPackages, ManagerTaskRouting, TaskHandoff, TaskQueueTransfer, TaskFollowUp};
use Illuminate\Http\Request;

final class TaskFollowUpController extends Controller
{
    public function managerRoutingOptions(Request $request, string $task)
    {
        return $this->ok(ManagerTaskRouting::options($request->user(), Task::findOrFail($task)))
            ->header('Cache-Control', 'private, no-store');
    }

    public function managerRouting(Request $request, string $task)
    {
        $input = $request->validate([
            'department' => 'required_without:employeeId|prohibits:employeeId|string|max:100',
            'employeeId' => 'required_without:department|string|max:190',
            'version' => 'required|integer|min:1',
            'requestId' => 'required|string|min:8|max:128',
        ]);
        return $this->ok(TaskHandoff::routeAsManager($request->user(), $task, $input));
    }

    public function handoffOptions(Request $request, string $task)
    {
        $row = Task::findOrFail($task);
        return $this->ok(TaskHandoff::options($request->user(), $row->document(), $row->version))
            ->header('Cache-Control', 'private, no-store');
    }

    public function handoff(Request $request, string $task)
    {
        $input = $request->validate([
            'department' => 'required|string|max:100',
            'employeeId' => 'nullable|string|max:190',
            'note' => 'nullable|string|max:2000',
            'version' => 'required|integer|min:1',
            'requestId' => 'required|string|min:8|max:128',
        ]);
        return $this->ok(TaskHandoff::perform($request->user(), $task, $input));
    }

    public function packageReopenOptions(Request $request, string $task)
    {
        return $this->ok(TaskHandoff::packageReopenOptions($request->user(), $task))
            ->header('Cache-Control', 'private, no-store');
    }

    public function packageReopen(Request $request, string $task)
    {
        $input = $request->validate([
            'department' => 'required|string|max:100',
            'employeeId' => 'required|string|max:190',
            'marketingEmployeeId' => 'nullable|string|max:190',
            'reason' => ['required','string','max:1000','regex:/[^\s\p{C}]/u'],
            'version' => 'required|integer|min:1',
            'requestId' => 'required|string|min:8|max:128',
        ]);
        return $this->ok(TaskHandoff::reopenPackage($request->user(), $task, $input));
    }

    public function packageRevision(Request $request, string $task)
    {
        $input = $request->validate([
            'department' => 'missing',
            'employeeId' => 'missing',
            'marketingEmployeeId' => 'missing',
            'assigneeId' => 'missing',
            'reason' => ['required','string','max:1000','regex:/[^\s\p{C}]/u'],
            'version' => 'required|integer|min:1',
            'requestId' => 'required|string|min:8|max:128',
        ]);
        return $this->ok(TaskHandoff::requestPackageRevision($request->user(), $task, $input));
    }

    public function adminTransfer(Request $request, string $task)
    {
        $input = $request->validate([
            'department' => 'required|string|max:100',
            'reason' => ['required', 'string', 'max:1000', 'regex:/[^\s\p{C}]/u'],
            'version' => 'required|integer|min:1',
            'requestId' => 'required|string|min:8|max:128',
        ]);
        return $this->ok(TaskQueueTransfer::perform($request->user(), $task, TaskQueueTransfer::FROM_STORE, $input));
    }

    public function approvePublishing(Request $request, string $task)
    {
        $input = $request->validate([
            'version' => 'required|integer|min:1',
            'requestId' => 'required|string|min:8|max:128',
        ]);
        return $this->ok(TaskQueueTransfer::perform($request->user(), $task, TaskQueueTransfer::APPROVE_PUBLISHING, $input));
    }

    public function publishReturnOptions(Request $request, string $task)
    {
        $options = TaskFollowUp::publishReturnOptions($request->user(), Task::findOrFail($task)->document());
        return $this->ok($options)->header('Cache-Control', 'private, no-store');
    }

    public function perform(Request $request, string $task)
    {
        $input = $request->validate([
            'command' => 'required|in:return_sender,publish_return,publish,confirm_published,request_info,request_review,request_changes,approve_review,deliver,reroute,supplement,manager_finish',
            'department' => 'required_if:command,reroute,supplement|prohibited_unless:command,reroute,supplement|string|max:100',
            'employeeId' => 'prohibited_if:command,publish,confirm_published|exclude_unless:command,publish_return,reroute,supplement|string|min:1|max:190',
            'employeeIds' => 'prohibited',
            'spentAmount' => ['required_if:command,publish', 'prohibited_unless:command,publish', 'string', CustomerPackages::AMOUNT_FORMAT],
            'currency' => 'required_if:command,publish|prohibited_unless:command,publish|string|in:'.CustomerPackages::CURRENCIES,
            'paymentCardId' => 'prohibited_unless:command,publish|required_with:paymentFeeBps|string|ulid',
            'paymentFeeBps' => 'prohibited_unless:command,publish|required_with:paymentCardId|integer:strict|between:0,10000',
            'paymentUsdRateMicros' => 'prohibited_unless:command,publish|integer:strict|between:1,9999999',
            'paymentCardVersion' => 'prohibited_unless:command,publish|integer:strict|min:1',
            'paymentConfirmReserved' => 'prohibited_unless:command,publish|boolean:strict',
            'note' => in_array($request->input('command'), ['publish_return', 'request_info', 'supplement'], true)
                ? ['required', 'string', 'max:1000', 'regex:/[^\s\p{C}]/u'] : 'nullable|string|max:2000',
            'version' => 'required|integer|min:1',
            'requestId' => 'required|string|min:8|max:128',
        ]);
        return $this->ok(TaskFollowUp::perform($request->user(), $task, $input));
    }
}
