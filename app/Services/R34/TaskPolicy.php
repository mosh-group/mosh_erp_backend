<?php
namespace App\Services\R34;
use App\Models\User;
use App\Support\{KeyAccountTaskFlow, PersonalTask};
/** Guards run on ALL generic task writes, including root and bulk transactions. */
final class TaskPolicy
{
    public static function apply(User $actor, ?array $old, array &$new): void
    {
        $id=(string)($new['id']??'');
        PersonalTask::guard($actor, $old, $new);
        KeyAccountTaskFlow::guard($old, $new);
        abort_if(($new['taskServices'] ?? []) !== ($old['taskServices'] ?? [])
            && ($old !== null || !CommandContext::permits(TaskServices::CREATE_TASK_CONTEXT, $id)),
            403, 'أضف الخدمات من واجهة خدمات المهمة.');
        if ($old === null && !PersonalTask::matches($new) && ($allowed = $actor->taskCreationDepartments()) !== null) {
            self::guardCreation($new, $allowed);
        }
        if ($old && $actor->taskScope() === 'mine' && User::departmentApp((string)$actor->department) === 'marketing') {
            foreach (['title','description','notes','customer','customerId','dueDate','dueRule','taskNo','number','origin','salesOrderNo','salesOrderId','parentTaskId'] as $field) {
                abort_if(($new[$field] ?? null) !== ($old[$field] ?? null), 403, 'تفاصيل المهمة متاحة للمشاهدة فقط.');
            }
        }
        $cancellationCommand = CommandContext::permits('cancel-task',$id) || CommandContext::permits('restore-task',$id);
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
                foreach (['deletedAt','deletedBy','deletedById','deletionReason','editedAt','editedBy','editedById','revisions','revision'] as $k) unset($m[$k]);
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

    public static function guardCreatedDepartments(User $actor, array $changes): void
    {
        $allowed = $actor->taskCreationDepartments();
        if ($allowed === null) return;

        $created = [];
        foreach ($changes as $change) {
            if ($change['resource'] !== 'tasks') continue;
            $id = (string) $change['id'];
            if ($change['before'] === null || array_key_exists($id, $created)) {
                $created[$id] = $change['after'];
            }
        }
        $created = array_filter($created);
        foreach ($created as $id => $task) {
            self::guardCreation($task, $allowed);
            if (!self::sharedRoot($task)) continue;

            $rootId = (string) $id;
            $department = self::creationDepartment($task);
            $found = false;
            foreach ($created as $child) {
                if (($child['sharedDistributionChild'] ?? false) === true
                    && ($child['sharedNodeType'] ?? null) === 'department'
                    && self::hasReference($child['parentTaskId'] ?? null, $rootId)
                    && self::hasReference($child['sharedRootTaskId'] ?? null, $rootId)
                    && self::creationDepartment($child) === $department) {
                    $found = true;
                    break;
                }
            }
            abort_unless($found, 403, 'توزيع المهمة يحتاج جزء تنفيذ ضمن قسم مسموح.');
        }
    }

    private static function hasReference(mixed $value, string $id): bool
    {
        return (is_string($value) || is_int($value)) && (string) $value === $id;
    }

    private static function sharedRoot(array $task): bool
    {
        return ($task['department'] ?? '') === 'المهمات' && ($task['sharedDistributionRoot'] ?? false) === true
            && ($task['assignmentMode'] ?? '') === 'shared' && empty($task['parentTaskId'])
            && ($task['sharedDistributionMode'] ?? '') === 'departments';
    }

    private static function creationDepartment(array $task): string
    {
        // A shared root lives in follow-up, and its lead is a real destination department.
        $department = self::sharedRoot($task) ? ($task['sharedLeadDepartment'] ?? null) : ($task['department'] ?? null);
        return is_string($department) ? $department : '';
    }

    private static function guardCreation(array $task, array $allowed): void
    {
        $expectedMode = self::sharedRoot($task) ? 'shared' : 'manager';
        $nodeType = $task['sharedNodeType'] ?? '';
        abort_if(($task['assignee'] ?? '') !== '' || ($task['assigneeId'] ?? '') !== ''
            || ($task['assignmentMode'] ?? 'manager') !== $expectedMode
            || ($task['sharedDistributionMode'] ?? '') === 'team'
            || $nodeType === 'member' || !empty($task['sharedTeamContainer']) || !empty($task['sharedTeamLead'])
            || !empty($task['sharedLead']) || ($task['status'] ?? '') === 'shared_container',
            403, 'اختر قسم التنفيذ فقط. مدير القسم يعيّن الموظف بعد إنشاء المهمة.');

        $department = self::creationDepartment($task);
        abort_unless(in_array($department, $allowed, true), 403, 'إنشاء المهام لهذا الحساب متاح في التصميم والمشتريات والتسويق فقط.');
        if (!empty($task['sharedDistributionChild'])) {
            abort_unless($nodeType === 'department' && ($task['sharedDepartment'] ?? '') === $department,
                403, 'قسم التوزيع يجب أن يطابق قسم التنفيذ المسموح.');
        }
    }
}
