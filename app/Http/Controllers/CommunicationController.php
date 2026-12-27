<?php
namespace App\Http\Controllers;
use App\Models\{User,StoredFile,FileLink,Task,Setting};
use App\Support\{Audit,DepartmentManagers,ManagerTaskDistribution,R19Store,RecordAccess,SocialSubtaskFlow,TaskReadQuery};
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Validator};
use Illuminate\Support\Str;

class CommunicationController extends Controller
{
 use HandlesStaffChat;

 private static function guard(User $u): void {abort_unless($u->active&&!$u->must_change,403);}
 // A chat participant in trash remains a member, but their removed messages
 // are not a source of history, search results, replies or attachment grants.
 private static function participantMessages(User $u) {
  return DB::table('communication_messages as m')->join('communication_participants as p','p.message_id','=','m.id')
   ->where('p.user_id',$u->id)->where(fn($q)=>$q->where('m.kind','!=','chat')->orWhere('p.box','!=','trash'));
 }
 public static function canRead(User $u,string $id): bool {
  return $u->active&&!$u->must_change&&(self::participantMessages($u)->where('m.id',$id)->exists()||$u->globalPermission('communicationOversight'));
 }
 public static function fileAllowed(User $u,string $id): bool {
  if(!self::canRead($u,$id))return false;
  if(!self::participantMessages($u)->where('m.id',$id)->exists())Audit::record($u,'security','communication',$id,'oversight-attachment');
  return true;
 }
 private function query(User $u,bool $oversight=false) {
  if($oversight){abort_unless($u->globalPermission('communicationOversight'),403);return DB::table('communication_messages as m')->select('m.*');}
  return self::participantMessages($u)
   ->select('m.*','p.box','p.folder_id','p.starred','p.read_at','p.is_sender');
 }
 private function document(object $m,?array $readBy=null): array {
  $d=(array)$m;$d['recipients']=json_decode($m->recipients,true);$d['attachments']=json_decode($m->attachments,true);
  if($m->kind==='chat'&&Str::isUlid($m->thread_key))$d['groupId']=$m->thread_key;
  $d['starred']=(bool)($d['starred']??false);$d['read_at']=$d['read_at']??null;
  $d['readBy']=$readBy??DB::table('communication_participants')->where('message_id',$m->id)->where('is_sender',false)->whereNotNull('read_at')->pluck('read_at','user_id')->all();
  return $d;
 }
 public function directory(Request $r) {
  self::guard($r->user());
  return $this->ok(['people'=>User::where('active',true)->where('id','!=',$r->user()->id)->orderBy('name')->get(['id','name','department'])->toArray(),
   'canOversee'=>$r->user()->globalPermission('communicationOversight')]);
 }
 public function counts(Request $r) {
  self::guard($r->user());$q=$this->query($r->user())->whereNull('p.read_at')->where('p.is_sender',false)->where('p.box','!=','trash');
  $user=$r->user();
  if(!$r->boolean('background'))$this->markOnline($user);
  // Restricted Marketing reads (including former presets) need the assignment to check access.
  $checkAssignment=SocialSubtaskFlow::canReceiveSocialTasks($user)
   && ($user->usesAssignedMarketingAccess() || !$user->allows('marketing','view') || !$user->allows('marketing','details'));
  $tasks=$user->employee_id ? Setting::readOnlySnapshot(function () use ($user,$checkAssignment) {
   $coverage=DepartmentManagers::workCoverage();
   $manager=in_array((string)$user->employee_id,$coverage['effective'],true);
   $delegated=in_array((string)$user->id,array_column($coverage['manual'],'managerUserId'),true);
   return TaskReadQuery::assignedInbox(Task::query(),$user)
   ->where('status','in_progress')->whereNull('data->deletedAt')
   ->select(['id','department','employee_id','version'])->when($manager||$delegated||$checkAssignment,fn($q)=>$q->addSelect('data'))->get()
   ->reject(fn($task)=>($manager && ManagerTaskDistribution::pending($user,$task->document()))
       || ($delegated && ManagerTaskDistribution::awaitingDelegate($task->document())))
   ->filter(fn($t)=>$checkAssignment && $t->department===SocialSubtaskFlow::MARKETING
       ? RecordAccess::readable($user,'tasks',$t->document(),'details')
       : $user->allowsWork(User::departmentApp((string)$t->department),'details'))
   ->map(fn($t)=>['id'=>(string)$t->id,'version'=>(int)$t->version])->values();
  }) : [];
  $latestIncoming = [];
  foreach (['chat', 'mail'] as $kind) {
   $latest = (clone $q)->where('m.kind', $kind)->select('m.id', 'm.created_at')
    ->orderByDesc('m.created_at')->orderByDesc('m.id')->first();
   $latestIncoming[$kind] = $latest ? [
    'id' => (string) $latest->id,
    'at' => \Illuminate\Support\Carbon::parse($latest->created_at, config('app.timezone'))->utc()->format('Y-m-d\TH:i:s.u\Z'),
   ] : null;
  }
  // A manual reminder counts once only if there is no unread incoming message.
  // Never manufacture a latestIncoming event or change a read receipt for it.
  $chats=(clone $q)->where('m.kind','chat');
  $reminders=DB::query()->fromSub(self::chatPreferences($user),'pref')->where('manual_unread',1)
   ->whereNotIn('thread_key',(clone $chats)->select('m.thread_key'))->count();
  return $this->ok(['assignedTasks'=>$tasks,'chat'=>$chats->count()+$reminders,'mail'=>(clone $q)->where('m.kind','mail')->count(),
   'notificationVersion'=>\App\Support\R19Notifications::version($user), 'latestIncoming'=>$latestIncoming])
   ->header('Cache-Control', 'private, no-store');
 }
 public function index(Request $r) {
  $u=$r->user();self::guard($u);$v=$r->validate(['kind'=>'required|in:chat,mail','folder'=>'nullable|string|max:80','peer'=>'nullable|string|max:190','groupId'=>'nullable|ulid','q'=>'nullable|string|max:200','page'=>'nullable|integer|min:1','oversight'=>'nullable|boolean']);
  $over=$r->boolean('oversight');$q=$this->query($u,$over)->where('m.kind',$v['kind']);
  $groupId=$v['groupId']??null;
  abort_if($groupId&&($v['kind']!=='chat'||$over||!empty($v['peer'])),422);
  if($v['kind']==='chat'&&!$over)return $this->chatPage($r,$u,$v,$q);
  if($v['kind']==='mail'&&!$over){
   $folder=$v['folder']??'inbox';
   if($folder==='starred')$q->where('p.starred',true)->where('p.box','!=','trash');
   elseif(in_array($folder,['inbox','sent','archive','trash'],true))$q->where('p.box',$folder)->whereNull('p.folder_id');
   else{$this->folder($u,$folder);$q->where('p.folder_id',$folder)->where('p.box','!=','trash');}
  }
  if($search=trim($v['q']??''))$q->where(fn($s)=>$s->where('m.subject','like','%'.$search.'%')->orWhere('m.body','like','%'.$search.'%')->orWhere('m.sender_name','like','%'.$search.'%'));
  $page=$q->orderByDesc('m.id')->paginate(40);
  $reads=[];foreach(DB::table('communication_participants')->whereIn('message_id',array_map(fn($m)=>$m->id,$page->items()))->where('is_sender',false)->whereNotNull('read_at')->get(['message_id','user_id','read_at'])as$read)$reads[$read->message_id][$read->user_id]=$read->read_at;
  if($over)Audit::record($u,'security','communication','search','oversight-list',null,['kind'=>$v['kind'],'page'=>$page->currentPage()]);
  return $this->ok(['items'=>array_map(fn($m)=>$this->document($m,$reads[$m->id]??[]),$page->items()),'page'=>$page->currentPage(),'lastPage'=>$page->lastPage(),'total'=>$page->total()]);
 }
 public function show(Request $r,string $id) {
  $u=$r->user();self::guard($u);abort_unless(self::canRead($u,$id),404);
  $own=DB::table('communication_participants')->where(['message_id'=>$id,'user_id'=>$u->id])->exists();
  $m=$this->query($u,!$own)->where('m.id',$id)->first();abort_unless($m,404);
  if(!$own)Audit::record($u,'security','communication',$id,'oversight-read');
  $document=$own&&$m->kind==='chat'?$this->chatDocuments($u,[$m])[0]:$this->document($m);
  return $this->ok($document+['readOnly'=>!$own]);
 }
 private function attachments(User $u,array $keys): array {
  $out=[];
  foreach(array_unique($keys) as $key){
   $f=StoredFile::where('logical_key',$key)->first();abort_unless($f,422,'المرفق غير موجود.');
   $allowed=(string)$f->owner_id===(string)$u->id;
   if(!$allowed)foreach(FileLink::where('file_id',$f->id)->where('resource','communication')->get() as $link) {
    // Forwarding requires participation, never the oversight permission alone.
    if(self::participantMessages($u)->where('m.id',$link->record_id)->exists())$allowed=true;
   }
   abort_unless($allowed,403,'المرفق ليس متاحاً للإرسال.');$out[]=$f;
  }
  return $out;
 }
 private function group(User $actor,string $id): object
 {
  // Membership is recorded on the opening message, even after clearing the
  // conversation. Only use the header fields here; never return its body.
  return DB::table('communication_messages as m')->join('communication_participants as p','p.message_id','=','m.id')
   ->where('p.user_id',$actor->id)->where('m.kind','chat')->whereColumn('m.id','m.thread_key')->where('m.id',$id)
   ->first(['m.id','m.sender_id','m.subject'])??abort(404);
 }

 private function recipients(User $actor,array $ids): Collection
 {
  abort_if(in_array((string)$actor->id,$ids,true),422,'اختر موظفاً آخر.');
  $people=User::whereIn('id',$ids)->where('active',true)->get(['id','name']);
  abort_unless($people->count()===count($ids),422,'أحد المستلمين غير متاح.');
  return $people;
 }

 private function storeMessage(User $actor,array $message,Collection $recipients,array $files=[]): void
 {
  $id=$message['id'];$now=now();
  DB::table('communication_messages')->insert($message+[
   'sender_id'=>$actor->id,'sender_name'=>$actor->name,'created_at'=>$now,'updated_at'=>$now,
   'recipients'=>json_encode($recipients->map(fn($p)=>['id'=>$p->id,'name'=>$p->name])->all(),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
   'attachments'=>json_encode(array_map(fn($f)=>$f->document(),$files),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
  ]);
  $participants=[['message_id'=>$id,'user_id'=>$actor->id,'is_sender'=>true,'box'=>'sent','read_at'=>$now]];
  foreach($recipients as $person)$participants[]=['message_id'=>$id,'user_id'=>$person->id,'is_sender'=>false,'box'=>'inbox','read_at'=>null];
  DB::table('communication_participants')->insert($participants);
  foreach($files as $file)FileLink::firstOrCreate(['file_id'=>$file->id,'resource'=>'communication','record_id'=>$id]);
 }

 public function createGroup(Request $r)
 {
  $actor=$r->user();self::guard($actor);
  $data=$r->validate([
   'name'=>'required|string|max:150','recipientIds'=>'required|array|min:2|max:50',
   'recipientIds.*'=>'required|string|distinct|max:190','requestId'=>'required|string|min:8|max:128',
  ]);
  $result=R19Store::commit($actor,'communication-create-group',$data,function($tx)use($actor,$data){
   $recipients=$this->recipients($actor,$data['recipientIds']);
   $id=(string)Str::ulid();
   // The opening message records the title and initial membership.
   $this->storeMessage($actor,[
    'id'=>$id,'kind'=>'chat','thread_key'=>$id,'subject'=>$data['name'],'body'=>'أنشأ '.$actor->name.' المجموعة.',
   ],$recipients);
   Audit::record($actor,'communication','communication',$id,'create-group',null,['memberCount'=>$recipients->count()+1],$tx);
   return ['id'=>$id];
  });
  $opening=$this->query($actor)->where('m.id',$result['id'])->first()??abort(404);
  return $this->ok($this->chatDocuments($actor,[$opening])[0],201);
 }

 public function send(Request $r)
 {
  $u=$r->user();self::guard($u);
  $v=$r->validate([
   'kind'=>'required|in:chat,mail','groupId'=>'nullable|ulid',
   'recipientIds'=>'required_without:groupId|array|min:1|max:50','recipientIds.*'=>'required|string|distinct|max:190',
   'subject'=>'required_if:kind,mail|nullable|string|max:250','body'=>'nullable|string|max:20000',
   'attachmentKeys'=>'sometimes|array|max:20','attachmentKeys.*'=>'string|max:190',
   'replyTo'=>'nullable|string|max:40','draftId'=>'nullable|string|max:40','requestId'=>'required|string|min:8|max:128',
  ]);
  if(trim((string)($v['body']??''))===''&&empty($v['attachmentKeys']))
   throw \Illuminate\Validation\ValidationException::withMessages(['body'=>'اكتب رسالة أو أرفق ملفاً.']);
  $groupId=$v['groupId']??null;
  abort_if($groupId&&($v['kind']!=='chat'||!empty($v['draftId'])||array_key_exists('recipientIds',$v)),422);
  $result=R19Store::commit($u,'communication-send',$v,function($tx)use($u,$v,$groupId){
   $id=(string)Str::ulid();$thread=$id;$subject=$v['subject']??'';
   if($groupId){
    $group=$this->group($u,$groupId);
    $memberIds=DB::table('communication_participants')->where('message_id',$group->id)->select('user_id');
    $recipients=User::whereIn('id',$memberIds)->where('id','!=',$u->id)->where('active',true)->get(['id','name']);
    abort_if($recipients->isEmpty(),422,'لا يوجد أعضاء متاحون في المجموعة.');
    $thread=$groupId;$subject=$group->subject;
   } else {
    abort_if($v['kind']==='chat'&&count($v['recipientIds'])!==1,422,'اختر موظفاً واحداً للدردشة.');
    $recipients=$this->recipients($u,$v['recipientIds']);
    if($v['kind']==='chat'){
     $thread=$this->directKey($u,(string)$recipients->first()->id);
    }
   }
   if($parent=$v['replyTo']??''){
    $old=self::participantMessages($u)->where('m.id',$parent)->first(['m.kind','m.thread_key'])??abort(404);
    abort_unless($old->kind===$v['kind'],422);
    if($v['kind']==='chat')abort_unless($old->thread_key===$thread,422);else $thread=$old->thread_key;
   }
   $this->storeMessage($u,[
    'id'=>$id,'kind'=>$v['kind'],'thread_key'=>$thread,'subject'=>$subject,
    'body'=>$v['body']??'','reply_to'=>$v['replyTo']??null,
   ],$recipients,$this->attachments($u,$v['attachmentKeys']??[]));
   if($draft=$v['draftId']??'')DB::table('communication_drafts')->where(['id'=>$draft,'user_id'=>$u->id])->delete();
   Audit::record($u,'communication','communication',$id,'send',null,['kind'=>$v['kind'],'recipientCount'=>$recipients->count()],$tx);
   return ['id'=>$id];
  });
  $message=$this->query($u)->where('m.id',$result['id'])->first()??abort(404);
  return $this->ok($message->kind==='chat'?$this->chatDocuments($u,[$message])[0]:$this->document($message),201);
 }
 public function read(Request $r) {
  self::guard($r->user());$v=$r->validate(['ids'=>'required|array|max:100','ids.*'=>'string|max:40']);
  DB::table('communication_participants')->where('user_id',$r->user()->id)->whereIn('message_id',$v['ids'])->whereNull('read_at')
   ->where(fn($q)=>$q->where('box','!=','trash')->orWhereIn('message_id',DB::table('communication_messages')->where('kind','mail')->select('id')))
   ->update(['read_at'=>now()]);
  return $this->ok(['saved'=>true]);
 }
 private function folder(User $u,string $id) {return DB::table('communication_folders')->where(['id'=>$id,'user_id'=>$u->id])->first()??abort(404);}
 public function state(Request $r,string $id) {
  $u=$r->user();self::guard($u);$v=$r->validate(['folderId'=>'sometimes|nullable|string|max:40','box'=>'sometimes|in:inbox,sent,archive,trash','starred'=>'sometimes|boolean','unread'=>'sometimes|boolean']);
  $p=DB::table('communication_participants')->where(['message_id'=>$id,'user_id'=>$u->id])->first();abort_unless($p,404);
  $message=DB::table('communication_messages')->where('id',$id)->first();
  abort_unless($message,404);
  if($message->kind==='chat')return $this->chatState($r,$u,$message,$p);
  abort_unless($message->kind==='mail',422);
  $data=[];if(array_key_exists('folderId',$v)){$folder=$v['folderId']?:null;if($folder)$this->folder($u,$folder);$data['folder_id']=$folder;$data['box']=$p->is_sender?'sent':'inbox';}
  if(isset($v['box'])){$data['box']=in_array($v['box'],['inbox','sent'])?($p->is_sender?'sent':'inbox'):$v['box'];$data['folder_id']=null;}
  if(isset($v['starred']))$data['starred']=$v['starred'];if(isset($v['unread']))$data['read_at']=$v['unread']?null:now();
  if($data)DB::table('communication_participants')->where('id',$p->id)->update($data);
  return $this->ok(['saved'=>true]);
 }
 public function folders(Request $r) {self::guard($r->user());return $this->ok(DB::table('communication_folders')->where('user_id',$r->user()->id)->orderBy('name')->get());}
 public function saveFolder(Request $r,string $id='') {
  $u=$r->user();self::guard($u);$v=$r->validate(['name'=>'required|string|max:80']);$name=trim($v['name']);abort_if($name==='',422,'اكتب اسم المجلد.');
  if($id)$this->folder($u,$id);abort_if(DB::table('communication_folders')->where(['user_id'=>$u->id,'name'=>$name])->when($id,fn($q)=>$q->where('id','!=',$id))->exists(),422,'اسم المجلد موجود.');
  $id=$id?:(string)Str::ulid();DB::table('communication_folders')->updateOrInsert(['id'=>$id,'user_id'=>$u->id],['name'=>$name,'updated_at'=>now(),'created_at'=>now()]);return $this->ok(['id'=>$id,'name'=>$name]);
 }
 public function deleteFolder(Request $r,string $id) {
  $u=$r->user();self::guard($u);$this->folder($u,$id);
  DB::transaction(function()use($u,$id){DB::table('communication_participants')->where(['user_id'=>$u->id,'folder_id'=>$id])->update(['folder_id'=>null]);DB::table('communication_folders')->where(['user_id'=>$u->id,'id'=>$id])->delete();});
  return $this->ok(['saved'=>true]);
 }
 public function drafts(Request $r) {self::guard($r->user());return $this->ok(DB::table('communication_drafts')->where('user_id',$r->user()->id)->orderByDesc('updated_at')->get()->map(fn($d)=>['id'=>$d->id,'data'=>json_decode($d->data,true),'updated_at'=>$d->updated_at]));}
 public function saveDraft(Request $r) {
  $u=$r->user();self::guard($u);$v=$r->validate(['id'=>'nullable|string|max:40','subject'=>'nullable|string|max:250','body'=>'nullable|string|max:20000','recipientIds'=>'sometimes|array|max:50','recipientIds.*'=>'string|max:190','attachmentKeys'=>'sometimes|array|max:20','attachmentKeys.*'=>'string|max:190','replyTo'=>'nullable|string|max:40']);
  if($id=$v['id']??'')abort_unless(DB::table('communication_drafts')->where(['id'=>$id,'user_id'=>$u->id])->exists(),404);
  $this->attachments($u,$v['attachmentKeys']??[]);$id=$id?:(string)Str::ulid();unset($v['id']);
  DB::table('communication_drafts')->updateOrInsert(['id'=>$id,'user_id'=>$u->id],['data'=>json_encode($v,JSON_UNESCAPED_UNICODE),'created_at'=>now(),'updated_at'=>now()]);return $this->ok(['id'=>$id]);
 }
 public function deleteDraft(Request $r,string $id) {self::guard($r->user());DB::table('communication_drafts')->where(['id'=>$id,'user_id'=>$r->user()->id])->delete();return $this->ok(['saved'=>true]);}
}
