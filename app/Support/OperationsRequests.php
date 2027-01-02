<?php

namespace App\Support;

use App\Models\{Setting, Task, User};
use Illuminate\Support\Str;

/**
 * A service request is not a task or a legacy purchasing order. Only the
 * operational envelope is shared. Financial and trip documents stay private.
 * Mutations, version checks and receipts run under R19Store's business lock.
 */
final class OperationsRequests
{
    // Three 2 MiB files and one 2 MiB recording with base64 overhead.
    public const MEDIA_LIMIT = 12*1024*1024;
    public const MEDIA_RULES = [
        'files'=>'nullable|array|list|max:3','files.*'=>'array:name,content','files.*.name'=>'required|string|max:180',
        'files.*.content'=>'required|string|max:2796300',
        'voice'=>'sometimes|required|array:name,content','voice.name'=>'required_with:voice|string|in:voice.webm,voice.m4a,voice.ogg',
        'voice.content'=>'required_with:voice|string|max:2796300',
    ];
    private const PREFIX = '_ops_request:';
    private const FILE = '_ops_public_file:';
    private const DEPARTMENTS = [
        'purchase' => ['المشتريات'],
        'logistics' => ['الخدمات الإدارية', 'اللوجستيات'],
    ];

    public static function today(): string
    {
        return now('Asia/Damascus')->toDateString();
    }

    public static function manager(User $actor, string $type): bool
    {
        foreach (self::DEPARTMENTS[$type] ?? [] as $department) {
            if ($actor->manages($department)) return true;
        }
        return false;
    }

    private static function enabled(User $user): bool
    {
        return $user->active && !$user->must_change && ($user->root() || ($user->employee
            && R19HrAccess::activeEmployee($user->employee) && empty($user->employee->data['archivedAt'])
            && empty($user->employee->data['deletedAt'])));
    }

    public static function member(User $u, string $type): bool
    {
        if (!isset(self::DEPARTMENTS[$type]) || !self::enabled($u)) return false;
        if (self::manager($u, $type)) return true;
        if (!in_array(AccountAccess::department($u), self::DEPARTMENTS[$type], true)) return false;
        // A driver/technician gets only assignments, never the coordinator's queue.
        if ($type === 'logistics' && OperationsDispatch::workerOnly($u)) return false;
        return $u->allows($type === 'purchase' ? 'purchases' : 'logistics', 'view');
    }

    private static function person(User $u): array
    {
        return ['id'=>(string)$u->id, 'name'=>(string)$u->name, 'department'=>AccountAccess::department($u)];
    }

    private static function directory()
    {
        return User::where('active',true)->where('must_change',false)->whereNotNull('employee_id')
            ->with(['employee','role'])->orderBy('name')->get()
            ->filter(fn ($u) => self::enabled($u) && trim(AccountAccess::department($u)) !== '');
    }

    public static function people(User $u): array
    {
        return self::directory()->reject(fn ($other) => $other->is($u))
            ->map(self::person(...))->values()->all();
    }

    private static function recipient(string $id): User
    {
        $u = User::find($id);
        abort_unless($u && self::enabled($u), 422, 'اختر حساباً فعالاً.');
        return $u;
    }

    private static function task(User $actor, string $id): array
    {
        $doc = Task::findOrFail($id)->document();
        abort_unless(RecordAccess::readable($actor, 'tasks', $doc, 'details'), 404);
        return ['id'=>$id, 'taskNo'=>($doc['taskNo'] ?? '') ?: ($doc['number'] ?? $id),
            'title'=>$doc['title'] ?? $doc['service'] ?? '', 'customer'=>$doc['customer'] ?? ''];
    }

    public static function get(string $id): array
    {
        $r = R19Store::get(self::PREFIX.$id);
        abort_unless($r && $r['id'] === $id, 404);
        return $r;
    }

    private static function canTake(User $u, array $r): bool
    {
        return $r['status']==='new' && self::member($u,$r['type']);
    }

    private static function canAct(User $u, array $r): bool
    {
        if ($r['status'] !== 'active') return false;
        if (self::manager($u, $r['type'])) return true;
        return $r['ownerId'] === (string)$u->id
            && ($r['type'] === 'employee' || self::member($u,$r['type']));
    }

    public static function readable(User $u, array $r): bool
    {
        $uid = (string)$u->id;
        return $u->active && ($uid === $r['creatorId'] || self::canTake($u, $r)
            || self::manager($u,$r['type']) || ($uid === ($r['workerId'] ?? '')
                && OperationsDispatch::worker($u) && (!isset($r['dispatch']['workerEmployeeId'])
                    || (string)$u->employee_id === $r['dispatch']['workerEmployeeId']))
            || ($uid === $r['ownerId'] && ($r['type']==='employee' || self::member($u,$r['type']))));
    }

    public static function getMany(array $ids): array
    {
        $records = [];
        foreach (array_chunk(array_unique($ids),300) as $part) {
            $keys = array_map(fn ($id)=>self::PREFIX.$id,$part);
            foreach (Setting::whereIn('id',$keys)->get(['id','value','version']) as $row) {
                $records[$row->value['id']] = $row->value + ['_version'=>$row->version];
            }
        }
        return $records;
    }

    private static function supervises(User $u, array $r): bool
    {
        return $r['type']==='logistics' && (self::manager($u,'logistics') ||
            ($r['ownerId']===(string)$u->id && self::member($u,'logistics')));
    }

    // Disclosure follows the assignment, including direct file downloads.
    private static function visibleFiles(User $u, array $r): array
    {
        if ($r['type']==='logistics' && ($r['workerId'] ?? '')===(string)$u->id
            && $r['creatorId']!==(string)$u->id && !self::supervises($u,$r)) {
            return OperationsDispatch::sharedFiles($r);
        }
        return $r['files'];
    }

    private static function project(User $u, array $r, array $unread, bool $linked): ?array
    {
        $full = self::readable($u,$r);
        if (!$full && !$linked) return null;
        $operator = $full && (self::manager($u,$r['type']) || self::canTake($u,$r)
            || $r['ownerId'] === (string)$u->id || ($r['workerId'] ?? '') === (string)$u->id);
        unset($r['transferSnapshot']);
        $r['files'] = $full ? self::visibleFiles($u,$r) : [];
        if ($r['type']==='logistics' && ($r['workerId']??'')===(string)$u->id &&
            !self::supervises($u,$r) && isset($r['dispatch']['details'])) {
            $r['details']=$r['dispatch']['details'];
        }
        if ($full && isset($r['dispatch']['time'])) $r['executionTime']=$r['dispatch']['time'];
        if (!$full || $linked || !self::supervises($u,$r)) {
            unset($r['dispatch'], $r['followups']);
        }
        if (!$full) unset($r['sourceRequestId'],$r['sourceRequestNo'],$r['sourceFlag']);
        // Only expand the explanation into a title for people allowed to see the full request.
        if ($full && !empty($r['autoTitle']) && $r['details'] !== '') {
            $r['title'] = Str::limit(Str::squish($r['details']), 80, '…');
        }
        unset($r['autoTitle']);
        $r['unread'] = isset($unread[$r['id']]);
        $r['canTake'] = $full && self::canTake($u,$r);
        $r['canAct'] = $full && self::canAct($u,$r);
        $r['canFinance'] = $operator && $r['type']==='purchase' && OperationsFinance::officer($u,$r);
        $r['updatedToday'] = substr($r['updatedAt'],0,10) === self::today();
        if (!$operator) {
            unset($r['financeStatus']);
            if ($r['type']==='purchase' && $r['status']==='active') $r['stage']='قيد التنفيذ';
            $r['history'] = array_values(array_filter($r['history'], fn ($event)=>empty($event['internal'])));
        }
        if (!$full) {
            // Task access alone allows following progress, not reading another person's correspondence.
            $r['history'] = $r['files'] = [];
            $r['lastUpdate'] = $r['details'] = $r['result'] = $r['destination'] = '';
            $r['linkedOnly'] = true;
        }
        return $r;
    }

    public static function listing(User $u, string $taskId): array
    {
        $task = $taskId !== '' ? self::task($u,$taskId) : null;
        $userId = (string)$u->id;
        $owners = $manager = $member = $items = [];
        $directory = null;
        foreach (array_keys(self::DEPARTMENTS) as $type) {
            $manager[$type] = self::manager($u,$type);
            $member[$type] = self::member($u,$type);
            $owners[$type] = [];
            if ($manager[$type] && !$task) {
                $directory ??= self::directory();
                $owners[$type] = $directory->filter(fn ($other)=>self::member($other,$type))
                    ->map(self::person(...))->values()->all();
            }
        }
        $unread = R19Notifications::operationUnread($u);
        $query = Setting::whereBetween('id',[self::PREFIX.'0', self::PREFIX.'Z']);
        if ($task) $query->where('value->taskId', $taskId);
        else $query->where(function ($q) use ($userId, $manager, $member) {
            $q->where('value->creatorId',$userId)->orWhere('value->ownerId',$userId)
                ->orWhere('value->workerId',$userId)->orWhere('value->transferSnapshot->ownerId',$userId);
            if ($manager['logistics']) $q->orWhereNotNull('value->transferSnapshot->ownerId');
            foreach ($manager as $type=>$all) {
                if ($all) $q->orWhere('value->type',$type);
                elseif ($member[$type]) $q->orWhere(fn ($new)=>$new->where('value->type',$type)->where('value->status','new'));
            }
        });
        foreach ($query->orderByDesc('updated_at')->orderByDesc('id')->get() as $doc) {
            $r = $doc->value;
            $r['_version'] = $doc->version;
            $public = self::project($u,$r,$unread,(bool)$task);
            if ($public) $items[] = $public;
            if (!$task && isset($r['transferSnapshot']) && $member['logistics']
                && ($manager['logistics'] || $r['transferSnapshot']['ownerId'] === $userId)) {
                $snapshot = $r['transferSnapshot'];
                $snapshot['id'] = 'transferred-'.$r['id'];
                $snapshot['files'] = [];
                unset($snapshot['autoTitle']);
                $items[] = $snapshot + ['canTake'=>false,'canAct'=>false,'canFinance'=>false,'unread'=>false];
            }
        }
        // Only managers and the request coordinator have a dispatch projection.
        // Bulk load its return notes, never the raw fleet log for a task viewer.
        if (!$task && $member['logistics']) {
            $keys=[];
            foreach ($items as $i=>$item) {
                if (!empty($item['dispatch']['historyId'])) {
                    $keys[$i]=OperationsDispatch::HISTORY.$item['dispatch']['historyId'];
                }
            }
            foreach (array_chunk($keys, 300, true) as $chunk) {
                $reports=Setting::whereIn('id',array_values($chunk))->get()->keyBy('id');
                foreach ($chunk as $i=>$key) {
                    $report=$reports->get($key)?->value;
                    if ($report && $report['id']===$items[$i]['id']) {
                        $items[$i]['dispatch'] += self::returnReport($report);
                    }
                }
            }
        }
        return compact('task','items','userId','manager','member','owners') + [
            'logisticsOverview'=>!$task && $manager['logistics'] ? OperationsDispatch::overview($u) : null,
            'today'=>self::today(), 'canPurchase'=>!!$task || $u->allows('purchases','create') || $member['purchase'],
            'canConfigure'=>OperationsFinance::configure($u), 'worker'=>OperationsDispatch::worker($u),
            'approvals'=>$task ? [] : OperationsFinance::inbox($u), 'accounting'=>OperationsFinance::accountant($u),
        ];
    }

    private const REPORT_FIELDS = ['flags'=>true, 'notes'=>true, 'extraBy'=>true, 'extraRoute'=>true];

    private static function returnReport(array $job): array
    {
        return array_intersect_key($job, self::REPORT_FIELDS);
    }

    public static function store(User $actor, array $r, string $historyText, array $notifyAccountIds = []): array
    {
        if (isset($r['dispatch'])) {
            $r['dispatch']=array_diff_key($r['dispatch'],self::REPORT_FIELDS);
        }
        $r['updatedAt'] = now('Asia/Damascus')->toIso8601String();
        $r['history'][] = ['at'=>$r['updatedAt'], 'text'=>$historyText, 'by'=>$actor->name,
            'internal'=>($r['type']==='purchase' && !empty($r['financeStatus'])
                && !in_array($r['creatorId'], $notifyAccountIds, true))];
        $r = R19Store::put(self::PREFIX.$r['id'], $r, (int)$r['_version']);
        foreach (array_unique($notifyAccountIds) as $recipient) {
            $recipient = (string)$recipient;
            if ($recipient === '' || $recipient === (string)$actor->id) continue;
            R19Notifications::operation($actor,$recipient,$r,$historyText);
        }
        return $r;
    }

    private static function routeToDepartment(string $type): array
    {
        $ids = [];
        foreach (self::DEPARTMENTS[$type] as $department) {
            $id = DepartmentManagers::effective()[$department] ?? null;
            if ($id) $ids[] = $id;
        }
        return User::where('active',true)->whereIn('employee_id',$ids)->pluck('id')->all();
    }

    /**
     * Fileinfo reports video/webm and video/mp4 even for audio-only MediaRecorder output.
     * Check the audio track and media payload as well as the container, rejecting video.
     */
    private static function isRecording(string $bytes, string $mime): bool
    {
        $detected = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if ($mime === 'audio/webm') {
            $tracks = strpos($bytes, "\x16\x54\xae\x6b");
            $cluster = strpos($bytes, "\x1f\x43\xb6\x75");
            if (!in_array($detected, ['audio/webm','video/webm'], true) || $tracks === false
                || $cluster === false || $cluster <= $tracks || strlen($bytes) < $cluster + 16) return false;
            $header = substr($bytes, $tracks, $cluster - $tracks);
            return str_contains($header, 'A_OPUS') && str_contains($header, 'OpusHead')
                && str_contains($header, "\x83\x81\x02") && !str_contains($header, "\x83\x81\x01")
                && !preg_match('/\x86[\x80-\xff]V_/', $header);
        }
        if ($mime === 'audio/mp4') {
            $media = strpos($bytes, 'mdat');
            return in_array($detected, ['audio/mp4','audio/x-m4a','video/mp4','application/mp4'], true)
                && $media !== false && strlen($bytes) > $media + 4
                && preg_match('/hdlr.{8}soun/s', $bytes) && !preg_match('/hdlr.{8}vide/s', $bytes)
                && (str_contains($bytes, 'mp4a') || str_contains($bytes, 'Opus'));
        }
        // MediaRecorder Ogg/Opus uses one stream with identification, metadata and audio pages.
        return $mime === 'audio/ogg' && in_array($detected, ['application/ogg','audio/ogg'], true)
            && str_starts_with($bytes, "OggS\x00\x02") && substr($bytes, 28, 8) === 'OpusHead'
            && str_contains($bytes, 'OpusTags') && substr_count($bytes, "OggS\x00\x02") === 1
            && substr_count($bytes, "OggS\x00") >= 3;
    }

    private static function attach(array $files, ?array $voice): array
    {
        $result = [];
        // The controller accepts only a numeric list for ordinary attachments.
        if ($voice !== null) $files['voice'] = $voice;
        foreach ($files as $slot=>$f) {
            $name = trim($f['name']);
            abort_if(preg_match('~[\\x00-\\x1f/\\\\]~u',$name),422,'اسم الملف غير صالح.');
            $parts = explode(',', $f['content'], 2);
            $bytes = isset($parts[1]) ? base64_decode($parts[1],true) : false;
            $recording = $slot === 'voice';
            $types = $recording ? ['webm'=>'audio/webm','m4a'=>'audio/mp4','ogg'=>'audio/ogg']
                : ['pdf'=>'application/pdf','png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg'];
            $mime = $types[strtolower(pathinfo($name,PATHINFO_EXTENSION))] ?? '';
            abort_unless($bytes && strlen($bytes) <= 2097152 && $mime !== '' && $parts[0] === 'data:'.$mime.';base64'
                && ($recording ? self::isRecording($bytes,$mime) : (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) === $mime),
                422,$recording ? 'التسجيل الصوتي غير صالح أو أكبر من 2 ميغابايت. سجّل من جديد.'
                    : 'أرفق صورة JPG أو PNG أو ملف PDF بحد أقصى 2 ميغابايت.');
            $key = (string) Str::ulid();
            R19Store::put(self::FILE.$key,['data'=>base64_encode($bytes),'mime'=>$mime],0);
            $result[] = compact('key','name') + ($recording ? ['mime'=>$mime,'voice'=>true] : []);
        }
        return $result;
    }

    public static function file(User $u, string $id, string $key)
    {
        $r = self::get($id);
        abort_unless(self::readable($u,$r),404);
        $meta = collect(self::visibleFiles($u,$r))->firstWhere('key',$key);
        abort_unless($meta && ($file = R19Store::get(self::FILE.$key)),404);
        $disposition = \Symfony\Component\HttpFoundation\HeaderUtils::makeDisposition('attachment',$meta['name'],'request-file');
        return response(base64_decode($file['data'],true),200,['Content-Type'=>$file['mime'],
            'Content-Disposition'=>$disposition,'X-Content-Type-Options'=>'nosniff','Cache-Control'=>'private, no-store']);
    }

    private static function assign(User $actor, array &$r, string $ownerId, string $due): void
    {
        $type = $r['type'];
        $isSelf = $ownerId === '' || $ownerId === (string)$actor->id;
        abort_unless(self::member($actor,$type) && ($isSelf || self::manager($actor,$type)),403);
        $owner = $isSelf ? $actor : self::recipient($ownerId);
        abort_unless(self::member($owner,$type),422,'اختر مسؤولاً من القسم نفسه.');
        abort_if($due !== '' && $due < self::today(),422,'تاريخ التسليم لا يمكن أن يكون بالماضي.');
        $r['status']='active';
        $r['stage']=$type==='purchase'?'بانتظار عروض الأسعار':'قيد التنفيذ';
        $r['ownerId']=(string)$owner->id;
        $r['ownerName']=$owner->name;
        $r['due']=$due;
        if ($type==='purchase') $r['orderNo']=self::number('PR');
    }

    private static function number(string $prefix): string
    {
        $key = '_ops_seq:'.$prefix;
        $seq = R19Store::get($key) ?? ['n'=>0,'_version'=>0];
        $seq['n']++;
        R19Store::put($key,$seq,$seq['_version']);
        return $prefix.'-'.str_pad((string)$seq['n'],5,'0',STR_PAD_LEFT);
    }

    private static function defaultTitle(string $type, string $details): string
    {
        $title = match ($type) {
            'logistics'=>'طلب لوجستي', 'purchase'=>'طلب شراء', 'employee'=>'طلب من موظف',
        };
        return $details === '' ? $title.' · تسجيل صوتي' : $title;
    }

    private static function newRecord(User $actor, array $v, ?array $task=null): array
    {
        $type=$v['type'];
        $title = Str::trim($v['title'] ?? '');
        $details = Str::trim($v['details'] ?? '');
        abort_if($title === '' && $details === '' && !isset($v['voice']),422,'اكتب المطلوب أو أضف تسجيلاً صوتياً.');
        $id=(string)Str::ulid();
        $r=['id'=>$id,'_version'=>0,'type'=>$type,'requestNo'=>self::number('REQ'),
            'title'=>$title !== '' ? $title : self::defaultTitle($type,$details),
            'details'=>$details, 'destination'=>trim($v['destination']??''),
            'creatorId'=>(string)$actor->id,'creatorName'=>$actor->name,'department'=>AccountAccess::department($actor),
            'taskId'=>$task['id']??'', 'taskNo'=>$task['taskNo']??'', 'taskTitle'=>$task['title']??'',
            'neededDate'=>$v['neededDate']??'', 'neededTime'=>$v['neededTime']??'',
            'ownerId'=>'','ownerName'=>'','workerId'=>'','workerName'=>'','status'=>'new','stage'=>'طلب جديد',
            'due'=>'','createdAt'=>now('Asia/Damascus')->toIso8601String(),'lastUpdate'=>'','result'=>'',
            'financeStatus'=>'','transferred'=>false,'history'=>[],'files'=>self::attach($v['files']??[], $v['voice']??null)];
        if ($title === '') $r['autoTitle'] = true;
        return $r;
    }

    public static function create(User $actor, array $v): array
    {
        return R19Store::commit($actor,'operations.create',$v,function () use ($actor,$v) {
            $type = $v['type'];
            $task = ($v['taskId'] ?? '') !== '' ? self::task($actor,$v['taskId']) : null;
            $direct = !empty($v['direct']);
            $employee = $type==='employee';
            abort_if($employee && (!$task || $direct),422,'يجب ربط طلب الموظف بمهمة.');
            abort_if($type==='purchase' && !$task && !$actor->allows('purchases','create')
                && !self::member($actor,'purchase'),403,'صلاحية طلب الشراء غير مفعّلة.');
            abort_if(!$direct && (!empty($v['ownerId']) || !empty($v['due'])),422);
            $r=self::newRecord($actor,$v,$task);
            $id=$r['id'];
            if ($employee) {
                $to=self::recipient($v['recipientId']??'');
                abort_if($to->is($actor) || !$to->employee_id,422,'اختر موظفاً آخر.');
                $r['ownerId']=(string)$to->id;
                $r['ownerName']=$to->name;
                $r['status']='active';
                $r['stage']='بانتظار التنفيذ';
                $notify=[$r['ownerId']];
            } elseif ($direct) {
                self::assign($actor,$r,$v['ownerId']??'',$v['due']??'');
                $notify=[$r['ownerId']];
            } else {
                $notify=self::routeToDepartment($type);
            }
            self::store($actor,$r,$direct?'إنشاء طلب مباشر وإسناده إلى '.$r['ownerName']:'طلب جديد · '.$r['title'],$notify);
            return ['id'=>$id];
        });
    }

    /** Part of the dispatch transaction. A failed reservation must not accept
     * the incoming request or leave an orphaned direct request behind. */
    public static function prepareDispatch(User $actor, array $input): array
    {
        $id=$input['id']??'';
        if ($id==='') {
            abort_unless(self::member($actor,'logistics'),403);
            abort_unless($input['version']===0,409);
            abort_if((!empty($input['files']) && empty($input['shareFiles'])) ||
                (isset($input['voice']) && empty($input['shareVoice'])),422,'حدّد ما تريد إرساله مع التكليف.');
            $description=Str::trim($input['details']??'');
            $r=self::newRecord($actor, [
                'files'=>$input['files']??[], 'voice'=>$input['voice']??null,
                'type'=>'logistics', 'details'=>$description, 'title'=>Str::limit(Str::squish($description),80,'…'),
                'destination'=>$input['destination']??'', 'neededDate'=>$input['due']??'', 'neededTime'=>$input['time']??'',
            ]);
        } else {
            $r=self::get($id);
            abort_unless($r['type']==='logistics' && (self::canTake($actor,$r) || self::canAct($actor,$r)),403);
            abort_unless($input['version']===$r['_version'],409,'تغيّر الطلب. حدّث القائمة وجرّب مجدداً.');
            abort_if(!empty($r['workerId']) || !empty($r['pendingConfirmation']),409,'الطلب مسند مسبقاً.');
        }
        $due=array_key_exists('due',$input) ? ($input['due']??'') : ($r['due'] ?: $r['neededDate']);
        // Preserve an overdue requested date when the coordinator accepts a late request.
        if ($due!=='' && $due!==$r['due'] && ($id==='' || $due!==$r['neededDate'])) {
            abort_if($due<self::today(),422,'اختر موعداً من اليوم أو لاحقاً.');
        }
        if ($r['status']==='new') self::assign($actor,$r,'','');
        $r['due']=$due;
        return $r;
    }

    private static function confirm(User $actor, array &$r): void
    {
        abort_unless(self::supervises($actor,$r),403);
        abort_unless(!empty($r['pendingConfirmation']) && !empty($r['dispatch']['endedAt']),
            409,'بانتظار إنهاء العمل من المنفّذ.');
        $r['pendingConfirmation']=false;
        $r['dispatch']['confirmedAt']=now()->toIso8601String();
        $r['dispatch']['confirmedByName']=$actor->name;
        $r['dispatch']['confirmedBy']=(string)$actor->id;
        $r['dispatch']['confirmationWaitSeconds']=max(0,now()->timestamp-strtotime($r['dispatch']['endedAt']));
        OperationsDispatch::recordConfirmation($r['dispatch']);
    }

    /** One separate request per reported item, without copying the original
     * conversation, files, or unrelated driver notes to the next team. */
    private static function followup(User $actor, array $r, array $v): array
    {
        abort_unless(self::supervises($actor,$r),403);
        $job=$r['dispatch']??[];
        abort_unless(!empty($job['historyId']) && !empty($job['endedAt']),409);
        $report=R19Store::get(OperationsDispatch::HISTORY.$job['historyId']);
        abort_unless($report && $report['id']===$r['id'],409);
        $flag=$v['flag'];
        abort_if(isset($r['followups'][$flag]),409,'تم إنشاء طلب لهذه الملاحظة مسبقاً.');
        abort_unless($flag==='notes' ? trim($report['notes']??'')!=='' : in_array($flag,$report['flags']??[],true),422);
        $label=match ($flag) {
            'fuel'=>'تعبئة بنزين', 'maintenance'=>'صيانة السيارة', 'accident'=>'متابعة حادث',
            'extra'=>'متابعة مشاوير إضافية', 'notes'=>'متابعة ملاحظة المنفّذ',
        };
        $title=$label.' · '.($report['vehicle']??$r['requestNo']);
        $facts=[
            'الطلب الأصلي '.$r['requestNo'],
            'المنفّذ '.$report['workerName'],
            isset($report['endReading'])?'العدّاد '.$report['endReading'].' كم':'',
            $flag==='extra'?($report['extraRoute']??'').' · '.($report['extraBy']??''):'',
            $flag==='notes'?$report['notes']:'',
        ];
        $child=self::newRecord($actor, ['type'=>$v['target'],'title'=>$title,
            'details'=>implode("\n",array_filter($facts))]);
        $child['sourceRequestNo']=$r['requestNo'];
        $child['sourceRequestId']=$r['id'];
        $child['sourceFlag']=$flag;
        $child['sourceVehicle']=$report['vehicle']??'';
        self::store($actor,$child,'طلب جديد · '.$title,self::routeToDepartment($child['type']));
        $r['followups'][$flag]=array_intersect_key($child,array_flip(['id','requestNo','type']));
        // No requester-facing update for private fleet work. Keep the original
        // execution status, last update and notification independent.
        R19Store::put(self::PREFIX.$r['id'],$r,$r['_version']);
        return ['id'=>$r['id'],'followupId'=>$child['id'],'requestNo'=>$child['requestNo']];
    }

    public static function change(User $actor, string $id, array $v): array
    {
        return R19Store::commit($actor,'operations.'.$id,$v,function () use ($actor,$id,$v) {
            $r=self::get($id);
            $action=$v['action'];
            abort_unless(self::readable($actor,$r),404);
            abort_unless($r['_version']===$v['version'],409,'تغيّر الطلب. حدّث القائمة وجرّب مجدداً.');
            if ($action==='read') {
                R19Notifications::readOperation($actor,$id);
                return ['id'=>$id];
            }
            if ($action==='followup') return self::followup($actor,$r,$v);
            $note=trim($v['note']??'');
            $reason=trim($v['reason']??'');
            $due=array_key_exists('due',$v) ? ($v['due']??'') : $r['due'];
            $notify=[$r['creatorId']];
            $canAct=self::canAct($actor,$r);
            if ($action==='take') {
                abort_unless(self::canTake($actor,$r),403);
                self::assign($actor,$r,$v['ownerId']??'',$due);
                $message=($r['type']==='purchase'?'إنشاء طلب الشراء '.$r['orderNo']:'استلام الطلب').' · '.$r['ownerName'];
                $notify[]=$r['ownerId'];
            } elseif ($action==='transfer') {
                abort_unless($r['type']==='logistics' && ($canAct || self::canTake($actor,$r)) && !$r['workerId'],403);
                $message='تحويل إلى المشتريات'.($reason?' · '.$reason:'');
                $r['transferSnapshot']=array_replace($r, ['status'=>'transferred','stage'=>'محوّل للمشتريات',
                    'ownerId'=>$r['ownerId'] ?: (string)$actor->id, 'ownerName'=>$r['ownerName'] ?: $actor->name,
                    'transferred'=>true,'updatedAt'=>now('Asia/Damascus')->toIso8601String(),'result'=>$message]);
                $r['transferSnapshot']['history'][]=['at'=>$r['transferSnapshot']['updatedAt'],'by'=>$actor->name,'text'=>$message];
                $r['type']='purchase';
                if (!empty($r['autoTitle'])) $r['title'] = self::defaultTitle('purchase',$r['details']);
                $r['status']='new';
                $r['stage']='بانتظار المشتريات';
                $r['transferred']=true;
                $r['ownerId']=$r['ownerName']=$r['due']='';
                $notify=array_merge($notify,self::routeToDepartment('purchase'));
            } else {
                abort_unless($canAct,403);
                if ($action==='update') {
                    abort_if(!empty($r['pendingConfirmation']),409,'هذا الطلب بانتظار تأكيد التنفيذ.');
                    abort_if($due===$r['due'] && $note==='',422,'اكتب تحديثاً أو حدّد موعداً.');
                    abort_if($due!==$r['due'] && $due!=='' && $due < self::today(),422,'اختر موعداً من اليوم أو لاحقاً.');
                    $message=$note;
                    if ($due!==$r['due']) {
                        abort_if($r['due']!=='' && $reason==='',422,'اكتب سبب تعديل الموعد.');
                        $message=trim($message.' '.($r['due']?'تغيير الموعد من '.$r['due'].' إلى ':'موعد التسليم ').($due?:'بدون موعد').($reason?' · '.$reason:''));
                        $r['due']=$due;
                    }
                } else {
                    if (!empty($r['workerId'])) {
                        abort_unless($action==='done',409,'يوجد منفّذ مكلّف بهذا الطلب.');
                        self::confirm($actor,$r);
                    }
                    abort_if($action==='done' && $r['type']==='purchase' && $r['financeStatus']!=='purchased',
                        422,'سجّل الشراء بعد الموافقة المالية قبل تأكيد التسليم.');
                    abort_if($action==='fail' && !$note,422,'اكتب سبب التعذّر.');
                    $r['status']=$action==='done'?'done':'failed';
                    $r['stage']=$action==='done'?'تم التنفيذ':'تعذّر التنفيذ';
                    $r['result']=$note ?: $r['stage'];
                    $message=$r['stage'].($note?' · '.$note:'');
                }
            }
            if ($note && $action==='take') $message.=' · '.$note;
            $r['lastUpdate']=$message;
            self::store($actor,$r,$message,$notify);
            return ['id'=>$id];
        });
    }
}
