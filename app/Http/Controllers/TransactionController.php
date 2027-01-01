<?php
namespace App\Http\Controllers;
use App\Models\{Customer,User,Setting};
use App\Support\{CustomerContacts,Records,BusinessRules,RecordAccess,WorkBreak};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Validator};
use Illuminate\Support\Str;

class TransactionController extends Controller
{
    public function store(Request $r) {
        foreach (is_array($r->input('operations'))?$r->input('operations'):[] as $op) if (is_array($op)&&isset($op['action'])) abort_unless(in_array($op['action'],['create','update','delete'],true),400,'عملية غير مدعومة.');
        $v=$r->validate(['operations'=>'required|array|min:1|max:500','operations.*.resource'=>'required|string|max:100',
            'operations.*.id'=>'sometimes', 'operations.*.action'=>'required|in:create,update,delete','operations.*.data'=>'sometimes|array','operations.*.version'=>'nullable|integer|min:1']);
        foreach ($v['operations'] as $i=>$op) if (in_array($op['action'],['create','update'],true)) Validator::make($op,['data'=>'present|array'])->validate();
        return $this->ok(self::commit($r,$v['operations'],true));
    }
    public static function commit(Request $r,array $ops,bool $requireKey=true,?string $undoOf=null): array {
        $key=$r->header('Idempotency-Key');
        if ($requireKey) abort_unless(is_string($key)&&strlen($key)>=8&&strlen($key)<=190,422,'أرسل Idempotency-Key صالحاً.');
        $key=$key?:Str::uuid()->toString(); $hash=hash('sha256',json_encode([$ops,$undoOf]));
        return DB::transaction(function ()use($r,$ops,$key,$hash,$undoOf) {
            DB::table('app_locks')->where('id','business')->increment('revision');
            $old=DB::table('transactions')->where('actor_id',$r->user()->id)->where('idempotency_key',$key)->first();
            if ($old) {
                abort_unless($old->request_hash===$hash,409,'مفتاح الطلب مستخدم لعملية مختلفة.');
                $response=json_decode($old->response,true);
                // An idempotency receipt can predate a sales manager hiding this account.
                // Never replay its old contact fields to an ordinary employee.
                foreach ($response['changes'] as $i => $item) {
                    if (!empty($item['data']) && !\App\Support\SalesCustomerScope::permits(
                        $r->user(), $item['resource'], $item['data'])) {
                        $response['changes'][$i]['data'] = null;
                        continue;
                    }
                    if ($item['resource'] !== 'customers' || empty($item['data'])) continue;
                    $current = Customer::find($item['id']);
                    if (!$current || !RecordAccess::readable($r->user(), 'customers', $current->document())) {
                        $response['changes'][$i]['data'] = null;
                    } elseif (CustomerContacts::isPrivate($current) && !CustomerContacts::canViewPrivate($r->user())) {
                        $response['changes'][$i]['data'] = RecordAccess::document($r->user(), 'customers', $current->document());
                    }
                }
                foreach (json_decode($old->changes,true) as $change) {
                    $receipt=self::followUpReceipt($r->user(),$change);
                    if ($receipt && !collect($response['changes'])->contains(fn ($item)=>$item['resource']==='tasks' && (string)$item['id']===(string)$receipt['id'])) {
                        $response['changes'][]=$receipt;
                    }
                }
                return $response;
            }
            if ($undoOf) abort_if(DB::table('transactions')->where('undo_of',$undoOf)->exists(),409,'تم التراجع عن هذه العملية.');
            $tx=(string)Str::ulid(); $changes=[];
            foreach ($ops as $op) {
                if ($op['resource'] === 'work-presence' && isset($op['data']['breakCommand'])) {
                    abort_unless(count($ops) === 1, 422, 'يجب تنفيذ تغيير الاستراحة بمفرده.');
                    $changes = WorkBreak::change($r->user(), $op, $tx);
                } else {
                    $changes[] = Records::change($r->user(), $op, $tx);
                }
            }
            BusinessRules::afterTransaction($r->user(),$changes,$tx);
            // Reload after derived totals, journals and workflow effects are committed.
            $public=[];
            foreach ($changes as $c) {
                $data=!empty($c['deleted'])?null:$c['after'];
                if ($data && !str_starts_with($c['resource'],'settings/')) {
                    if (!RecordAccess::readable($r->user(),$c['resource'],$data)
                        && !self::canReturnExecutionUpdate($r->user(), $c)) {
                        if ($c['resource'] === 'tasks' && $c['before'] === null && !empty($data['socialFlow'])) {
                            $public[] = ['resource' => 'tasks', 'id' => $c['id'], 'data' => null, 'outcome' => 'task_created'];
                        } elseif ($receipt=self::followUpReceipt($r->user(),$c)) $public[]=$receipt;
                        continue;
                    }
                    $data=RecordAccess::document($r->user(),$c['resource'],$data);
                }
                $public[]=['resource'=>$c['resource'],'id'=>$c['id'],'data'=>$data];
            }
            $response=['transactionId'=>$tx,'revision'=>DB::table('app_locks')->where('id','business')->value('revision'),'changes'=>$public];
            DB::table('transactions')->insert(['id'=>$tx,'actor_id'=>$r->user()->id,'idempotency_key'=>$key,'request_hash'=>$hash,
                'changes'=>json_encode($changes,JSON_UNESCAPED_UNICODE),'response'=>json_encode($response,JSON_UNESCAPED_UNICODE),'undo_of'=>$undoOf,'created_at'=>now(),'updated_at'=>now()]);
            return $response;
        },3);
    }

    private static function canReturnExecutionUpdate(User $actor, array $change): bool
    {
        $before = $change['before'] ?? null;
        $after = $change['after'] ?? null;
        return $change['resource'] === 'tasks' && $before && $after
            && ($before['department'] ?? '') === ($after['department'] ?? '')
            && ((RecordAccess::canExecuteTaskFromDetails($actor, $before)
                && RecordAccess::canExecuteTaskFromDetails($actor, $after))
                || (\App\Support\PurchaseExecutiveReview::canReview($actor, $before)
                    && (\App\Support\PurchaseExecutiveReview::isReturn($after)
                        || \App\Support\PurchaseExecutiveReview::isApproval($before, $after))));
    }

    private static function followUpReceipt(User $actor,array $change): ?array {
        $before=$change['before']??[];
        $after=$change['after']??[];
        if (($change['resource']??'')!=='tasks'||($after['department']??'')!=='المهمات'
            ||($after['employeeState']??'')!=='finished'||empty($after['followUpFromDepartment'])
            ||($before['department']??'')!==$after['followUpFromDepartment']
            ||(!RecordAccess::readable($actor,'tasks',$before)
                && !RecordAccess::canExecuteTaskFromDetails($actor, $before))) return null;
        $receipt = ['resource'=>'tasks','id'=>$change['id'],'data'=>null,'outcome'=>'follow_up'];
        if (($after['pricingStatus'] ?? '') === 'pending') $receipt['pricingStatus'] = 'pending';
        return $receipt;
    }
    public function undo(Request $r,string $id) {
        $tx=DB::table('transactions')->where('id',$id)->first(); abort_unless($tx,404);
        abort_unless($tx->actor_id===$r->user()->id,403);
        $safe=['customers','services','salespeople','sales-teams','quotation-templates','wisdom','print-layouts','admin-decisions','admin-meetings'];
        $ops=[];
        foreach (array_reverse(json_decode($tx->changes,true)) as $c) {
            abort_unless(in_array($c['resource'],$safe,true),409,'هذه العملية معتمدة أو مرتبطة بسير عمل؛ استخدم الإلغاء أو العكس المخصص.');
            if ($c['after']===null) $ops[]=['resource'=>$c['resource'],'id'=>$c['id'],'action'=>'create','data'=>$c['before']];
            elseif ($c['before']===null) $ops[]=['resource'=>$c['resource'],'id'=>$c['id'],'action'=>'delete','version'=>$c['after']['_version']];
            else $ops[]=['resource'=>$c['resource'],'id'=>$c['id'],'action'=>'update','version'=>$c['after']['_version'],'data'=>$c['before']];
        }
        return $this->ok(self::commit($r,$ops,true,$id));
    }
}
