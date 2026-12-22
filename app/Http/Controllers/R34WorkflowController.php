<?php
namespace App\Http\Controllers;
use Illuminate\Http\Request;
use App\Services\R34\{Hierarchy,Approvals,TaskChatReceipts,TaskConversation,Cancellation,CancellationScope,Deadline};
use App\Support\RecordAccess;
final class R34WorkflowController extends Controller
{
    public function hierarchy(Request $r){return $this->ok(Hierarchy::read($r->user()));}
    public function saveHierarchy(Request $r){return $this->ok(Hierarchy::save($r->user(),$r->all()));}
    public function inbox(Request $r){return $this->ok(Approvals::overview($r->user()));}
    public function hrDecision(Request $r){$v=$r->validate(['resource'=>'required|in:hr-requests,hr-approvals','id'=>'required|string|max:190']);return $this->ok(Approvals::decideHr($r->user(),$v['resource'],$v['id'],$r->all()));}
    public function damage(Request $r){return $this->ok(Approvals::requestDamage($r->user(),$r->all()),201);}
    public function damageDecision(Request $r,string $id){return $this->ok(Approvals::decideDamage($r->user(),$id,$r->all()));}
    public function damageExecute(Request $r,string $id){return $this->ok(Approvals::executeDamage($r->user(),$id,$r->all()));}
    public function send(Request $r){$v=$r->validate(['taskId'=>'required|string|max:190']);return $this->ok(TaskConversation::send($r->user(),$v['taskId'],$r->all()));}
    public function change(Request $r){$v=$r->validate(['taskId'=>'required|string|max:190']);return $this->ok(TaskConversation::change($r->user(),$v['taskId'],$r->all()));}
    public function receipts(Request $request)
    {
        $rules = ['taskId' => 'required|string|max:190'];
        if ($request->isMethod('POST')) {
            foreach (['delivered', 'read'] as $field) {
                $rules[$field] = 'sometimes|array|max:200';
                $rules[$field.'.*.id'] = 'required|string|max:250';
                $rules[$field.'.*.revision'] = 'required|integer|min:0';
            }
        }
        $data = $request->validate($rules);
        $result = TaskChatReceipts::sync($request->user(), $data['taskId'], $data['delivered'] ?? [], $data['read'] ?? []);
        return $this->ok($result)->header('Cache-Control', 'private, no-store');
    }

    public function deliveries(Request $request)
    {
        $data = $request->validate([
            'messages' => 'required|array|max:200',
            'messages.*.taskId' => 'required|string|max:190',
            'messages.*.id' => 'required|string|max:250',
            'messages.*.revision' => 'required|integer|min:0',
        ]);
        TaskChatReceipts::deliver($request->user(), $data['messages']);
        return $this->ok([]);
    }

    public function chat(Request $request)
    {
        $validated = $request->validate(['taskId' => 'required|string|max:190']);
        $actor = $request->user();
        $row = TaskConversation::task($actor, $validated['taskId'], false);
        $task = $row->document();
        $permissions = [];
        foreach ($task['workChat'] ?? [] as $message) {
            $permissions[] = ['id' => $message['id'] ?? '', 'canModify' => TaskConversation::canModerate($actor, $task, $message)];
        }
        $canPost = TaskConversation::canPost($actor, $task);
        $canCancelDirectly = Cancellation::canCancelDirectly($actor, $task);
        $response = [
            'task' => RecordAccess::document($actor, 'tasks', $task),
            'messagePermissions' => $permissions,
            'canPost' => $canPost,
            'canAttach' => $canPost && TaskConversation::canAttach($actor, $task),
            'canCancel' => $canCancelDirectly || (Cancellation::manager($actor, $task) && Cancellation::cancellable($task)),
            'canCancelDirectly' => $canCancelDirectly,
        ];
        if ($response['canCancel'] && $request->boolean('cancellationPreview')) {
            $response['cancellationPreview'] = CancellationScope::inspect($actor, $row, $canCancelDirectly)->preview($actor, $row);
            return $this->ok($response)->header('Cache-Control', 'no-store, private');
        }
        return $this->ok($response);
    }
    public function cancelRequest(Request $r){$v=$r->validate(['taskId'=>'required|string|max:190']);return $this->ok(Cancellation::request($r->user(),$v['taskId'],$r->all()),201);}
    public function cancellations(Request $r){return $this->ok(Cancellation::overview($r->user()));}
    public function code(Request $r,string $id){return $this->ok(Cancellation::code($r->user(),$id))->header('Cache-Control','no-store, private')->header('Pragma','no-cache');}
    public function confirm(Request $r,string $id){return $this->ok(Cancellation::confirm($r->user(),$id,$r->all()));}
    public function approveCancellation(Request $r,string $id){return $this->ok(Cancellation::approve($r->user(),$id,$r->all()));}
    public function reject(Request $r,string $id){return $this->ok(Cancellation::reject($r->user(),$id,$r->all()));}
    public function cancelled(Request $r){return $this->ok(Cancellation::archive($r->user()));}
    public function cancelDirectly(Request $r){return $this->ok(Cancellation::cancelDirectly($r->user(),$r->all()));}
    public function restoreCancelled(Request $r){return $this->ok(Cancellation::restore($r->user(),$r->all()));}
    public function deadline(Request $r){$v=$r->validate(['mode'=>'required|in:workdays,calendar_month','days'=>'nullable|integer|min:1|max:3660']);return $this->ok(Deadline::preview($v['mode'],(int)($v['days']??0)));}
}
