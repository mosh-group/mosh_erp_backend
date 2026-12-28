<?php
namespace App\Services\R34;
use App\Models\User;
use App\Support\{CustomerPackages, KeyAccountTaskFlow, PersonalTask, SocialSubtaskFlow, TaskFollowUp, TaskHandoff};
/** Guards run on ALL generic task writes, including root and bulk transactions. */
final class TaskPolicy
{
    public static function apply(User $actor, ?array $old, array &$new): void
    {
        $id=(string)($new['id']??'');
        PersonalTask::guard($actor, $old, $new);
        CustomerPackages::guardTask($actor, $old, $new);
        // A generic save must never move one member of a task family to a different customer.
        if ($old) {
            foreach (['customerId', 'customer'] as $field) {
                abort_if((string) ($new[$field] ?? '') !== (string) ($old[$field] ?? ''), 403,
                    'استخدم تغيير العميل من قسم المهمات لتصحيح الارتباط.');
            }
        }
        KeyAccountTaskFlow::guard($old, $new);
        SocialSubtaskFlow::guard($actor, $old, $new);
        abort_if(($new['taskServices'] ?? []) !== ($old['taskServices'] ?? []),
            403, 'لا يمكن تغيير الخدمات من نموذج المهمة.');
        if ($old && $actor->taskScope() === 'mine' && User::departmentApp((string)$actor->department) === 'marketing') {
            foreach (['title','description','notes','customer','customerId','dueDate','dueRule','taskNo','number','origin','salesOrderNo','salesOrderId','parentTaskId'] as $field) {
                abort_if(($new[$field] ?? null) !== ($old[$field] ?? null), 403, 'تفاصيل المهمة متاحة للمشاهدة فقط.');
            }
        }
        $cancellationCommand = CommandContext::permits('cancel-task',$id) || CommandContext::permits('restore-task',$id);
        if (!$cancellationCommand && $old && TaskHandoff::isOpinion($old)
            && !CommandContext::permits(TaskFollowUp::COMMAND, $id) && !CommandContext::permits(SocialSubtaskFlow::COMMAND, $id)) {
            foreach (['department','assigneeId','assignee','assignmentMode','status','employeeState','returnedForRevision',
                'parentTaskId','sharedDistributionRoot','sharedTeamContainer','managerFinalPending','marketingApprovalIntent'] as $field) {
                abort_if(($new[$field] ?? null) !== ($old[$field] ?? null), 409, 'اختر المستلم من إجراء إبداء الرأي أولاً.');
            }
        }
        if (!$cancellationCommand) {
            abort_if(($new['cancellation']??null)!==($old['cancellation']??null),403,'مصادقة إلغاء المهمة لا تُعدّل من الحفظ العام.');
            abort_if(Cancellation::cancelled($new) && !Cancellation::cancelled($old ?? []),403,'استخدم إجراء إلغاء المهمة المخصص.');
            if (Cancellation::cancelled($old ?? [])) {
                $a=$old;$b=$new;unset($a['_version'],$b['_version']);
                foreach (['updatedAt','updatedBy'] as $k) {unset($a[$k],$b[$k]);}
                abort_if($a!=$b,409,'المهمة ملغاة ومحفوظة للقراءة فقط.');
            }
        }
        if (!CommandContext::permits('chat',$id)) {
            $known=[];$anonymous=[];foreach($old['workChat']??[]as$m)if(is_array($m)&&empty($m['id']))$anonymous[]=$m;$anonymousUsed=[];
            foreach ($old['workChat']??[] as $m) if (is_array($m)&&!empty($m['id'])) $known[(string)$m['id']]=$m;
            $seen=[];$out=[];
            foreach ($new['workChat']??[] as $m) {
                if(is_array($m)&&empty($m['id'])){$found=false;foreach($anonymous as $ai=>$am)if(!isset($anonymousUsed[$ai])&&$am===$m){$anonymousUsed[$ai]=true;$out[]=$am;$found=true;break;}abort_unless($found,422,'معرّف الرسالة مفقود.');continue;}
                abort_unless(is_array($m)&&is_string($m['id']??null)&&trim($m['id'])!=='',422,'معرّف الرسالة مفقود.');
                $mid=$m['id'];abort_if(isset($seen[$mid]),422,'رسالة مكررة.');$seen[$mid]=true;
                if (isset($known[$mid])) {$out[]=$known[$mid];continue;}
                foreach (['deletedAt','deletedBy','deletedById','deletionReason','editedAt','editedBy','editedById','revisions','revision','receiptTracked'] as $k) unset($m[$k]);
                $m['byId']=(string)$actor->id;$m['by']=$actor->name;$m['time']=now()->toIso8601String();$m['createdAt']=$m['time'];
                $out[]=$m;
            }
            abort_unless(count($anonymousUsed)===count($anonymous),409,'لا يمكن إزالة رسالة قديمة من السجل.');
            // Sent messages can only become tombstones; no physical removal via a stale/full-document save.
            foreach ($known as $mid=>$m) abort_unless(isset($seen[$mid]),409,'لا يمكن إخفاء رسالة مرسلة. استخدم حذف الرسالة مع حفظ أثرها.');
            if (array_key_exists('workChat',$new)) $new['workChat']=$out;
            $attachments=array_column($new['attachments']??[],null,'key');
            foreach ($old['attachments']??[] as $a) {
                $key=$a['key']??'';if ($key==='') continue;
                $sent=false;foreach ($old['workChat']??[] as $m) if (($m['attachmentKey']??'')===$key) {$sent=true;break;}
                if ($sent) {abort_unless(isset($attachments[$key]),409,'المرفق مرسل بالمحادثة؛ استخدم حذفاً موثقاً بدلاً من إزالته.');
                    foreach (['deletedAt','deletedBy','deletedById','deletionReason'] as $k) abort_if(($attachments[$key][$k]??null)!==($a[$k]??null),403);}
            }
        }
        Deadline::apply($actor,$old,$new);
    }
}
