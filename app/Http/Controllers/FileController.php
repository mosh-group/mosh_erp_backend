<?php
namespace App\Http\Controllers;
use App\Models\{StoredFile,FileLink,User};
use App\Support\{RecordAccess,Records,Audit,ExternalContactDirectory,PrivateHrFiles,ProfilePhotoChange};
use Illuminate\Http\{Request,UploadedFile};
use Illuminate\Support\Facades\{DB,Storage};
use Illuminate\Support\Str;
class FileController extends Controller
{
    private function find(Request $r,string $key): StoredFile {
        $f = StoredFile::includingPrivateHrAttachments()->where('logical_key', $key)->firstOrFail();
        if (PrivateHrFiles::isPrivate($f->kind)) {
            abort_unless(PrivateHrFiles::canRead($r->user(), $f), 404);

            return $f;
        }
        $links=FileLink::where('file_id',$f->id)->get();
        if($links->contains(fn($l)=>in_array($l->resource,['employment-contracts','r29-contract-scan'],true))) abort_unless(\App\Services\R29\HrWorkflow::hr($r->user()),404);
        $allowed=$r->user()->root()||($links->isEmpty()&&$f->owner_id===$r->user()->id);
        foreach ($links as $link) {
            if($link->resource==='communication') { if(CommunicationController::fileAllowed($r->user(),(string)$link->record_id))$allowed=true; continue; }
            if(str_starts_with($link->resource,'r31-it-')) { if(\App\Services\R31\ItArchive::canReadFile($r->user(),$link->resource,(string)$link->record_id)) $allowed=true; continue; }
            if(str_starts_with($link->resource,'r29-')) { if(\App\Services\R29\HrWorkflow::canReadLinked($r->user(),$link->resource,(string)$link->record_id)) $allowed=true; continue; }
            if($link->resource==='tasks') { $task=\App\Models\Task::find($link->record_id);if($task&&\App\Services\R29\CustomerWork::canReadTaskFile($r->user(),$task))$allowed=true; }
            if ($link->resource==='r34-facebook-post') { if(\App\Services\Social\FacebookHub::canReadPost($r->user(),(string)$link->record_id)) $allowed=true; continue; }
            if ($link->resource===ManualSocialPostController::ATTACHMENT_RESOURCE) {
                if (ManualSocialPostController::canReadAttachment($r->user(), (string) $link->record_id)) $allowed=true;
                continue;
            }
            if ($link->resource==='r28-social-post') {
                if (\App\Services\Instagram\SocialAccess::canReadPost($r->user(),(string)$link->record_id)) $allowed=true;
                continue;
            }
            if ($link->resource==='r19-disciplinary') {
                if (\App\Support\R19HrWorkflow::canReadDisciplinary($r->user(),(string)$link->record_id)) $allowed=true;
                continue;
            }
            $class=Records::model($link->resource);$row=$class::find($link->record_id);
            if ($row&&empty($row->data['deletedAt'])&&RecordAccess::readable($r->user(),$link->resource,$row->document(),'details')) {
                if ($link->resource==='employees'&&(string)$r->user()->employee_id!==$row->id&&!$r->user()->allows('hr','details')) continue;
                $allowed=true;
            }
        }
        abort_unless($allowed,404);return $f;
    }
    private function metadata(StoredFile $f): array { return ['key'=>$f->logical_key,'name'=>$f->name,'type'=>$f->mime,'mime'=>$f->mime,'size'=>$f->size,'kind'=>$f->kind,'createdAt'=>$f->created_at->toIso8601String()]; }
    public function store(Request $r) {
        $incoming=$r->file('file');
        if ($incoming && !$incoming->isValid()) {
            $code=$incoming->getError();
            $message=match($code){
                UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE=>'حد رفع PHP أصغر من المرفق. حدّث الواجهة لاستخدام الرفع المجزأ الآمن.',
                UPLOAD_ERR_PARTIAL=>'وصل جزء فقط من الملف؛ أعد المحاولة.',
                UPLOAD_ERR_NO_TMP_DIR=>'مجلد رفع PHP المؤقت غير متاح. استخدم واجهة R31 للرفع المجزأ أو راجع مسؤول الخادم.',
                UPLOAD_ERR_CANT_WRITE=>'تعذر كتابة الملف المؤقت على الخادم. تحقق من المساحة والصلاحيات.',
                UPLOAD_ERR_EXTENSION=>'إعداد على الخادم أوقف رفع الملف؛ راجع مسؤول الخادم.',
                default=>'لم يصل ملف صالح للرفع.'
            };
            abort(in_array($code,[UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE],true)?413:422,$message);
        }
        // R34: no application per-file cap; PHP multipart limits still apply to the legacy path.
        // The standard uploader uses bounded chunks. Disk space is checked before storing.
        if ($r->hasFile('file')) {
            $this->assertRoomForCopy((int) $r->file('file')->getSize(),Storage::disk('local')->path(''));
        }
        $v=$r->validate(['file'=>'required|file','key'=>'nullable|string|max:190','kind'=>'nullable|string|max:80']);
        PrivateHrFiles::authorizeUpload($r->user(), $v['kind'] ?? null, (int) $v['file']->getSize());
        $file=$v['file'];$key=$v['key']??('FILE-'.Str::ulid());
        abort_if(StoredFile::includingPrivateHrAttachments()->where('logical_key',$key)->exists(),409,'مفتاح الملف مستخدم.');
        $kind = $v['kind'] ?? 'attachment';
        [$name,$mime] = $this->describeAttachment($file,$kind);
        $id = (string) Str::ulid();
        $path = $file->storeAs('attachments/'.$r->user()->id,$id,'local');
        abort_unless($path,503,'تعذر حفظ الملف.');
        try {
            $saved = $this->recordAttachment($id,$r->user(),$key,$name,$mime,$kind,$file->getSize(),$path);
        } catch (\Throwable $error) {
            Storage::disk('local')->delete($path);
            throw $error;
        }
        return $this->ok($this->metadata($saved),201);
    }

    private function describeAttachment(UploadedFile $file,string $kind): array
    {
        $name=$file->getClientOriginalName();
        $original=method_exists($file,'getClientOriginalPath')?$file->getClientOriginalPath():$name;
        abort_if($original!==$name||preg_match('/[\\\\\/\x00-\x1F\x7F]/u',$name)||in_array($name,['','.','..'],true)||mb_strlen($name)>250,422,'اسم ملف غير آمن.');
        abort_if(preg_match('/\.(php[0-9]*|phtml|phar|cgi|pl|py|rb|sh|bash|zsh|fish|ps1|vbs|vbe|wsf|wsh|hta|asp|aspx|jsp|exe|com|bat|cmd|msi|msp|scr|dll|jar|js|mjs|cjs|html?|svg)(\.|$)/i',$name),422,'امتداد الملف غير مسموح.');
        $extension=strtolower(pathinfo($name,PATHINFO_EXTENSION));
        $allowedExtensions=['jpg','jpeg','png','webp','gif','heic','heif','bmp','tif','tiff',
            'mp4','mov','m4v','webm','avi','mkv','mpeg','mpg','3gp',
            'mp3','wav','m4a','aac','ogg','flac',
            'pdf','txt','csv','rtf','doc','docx','xls','xlsx','ppt','pptx',
            'zip','rar','7z','psd','ai','eps','indd','dwg','dxf'];
        abort_unless(in_array($extension,$allowedExtensions,true),422,'نوع الملف غير مسموح كمرفق.');
        $mime=$file->getMimeType() ?: 'application/octet-stream';
        if ($kind === ExternalContactDirectory::FILE_KIND) {
            $image = @getimagesize($file->getPathname());
            abort_unless(in_array($mime, ExternalContactDirectory::PHOTO_TYPES, true)
                && ($image['mime'] ?? null) === $mime, 422, 'ارفع صورة صالحة بصيغة JPEG أو PNG أو WebP أو GIF.');
        }
        if ($kind === ProfilePhotoChange::FILE_KIND) {
            $image = @getimagesize($file->getPathname());
            $expectedMime = match ($extension) {
                'jpg', 'jpeg' => 'image/jpeg',
                'png' => 'image/png',
                'webp' => 'image/webp',
                default => null,
            };
            abort_unless($expectedMime === $mime && ($image['mime'] ?? null) === $mime,
                422, 'ارفع صورة صالحة بصيغة JPG أو PNG أو WebP.');
        }
        if ($kind === PrivateHrFiles::MEDICAL_REPORT) {
            abort_unless(in_array($mime, PrivateHrFiles::MEDICAL_REPORT_TYPES, true), 422, 'ارفع تقريراً طبياً بصيغة PDF أو صورة JPG أو PNG أو WebP.');
        }
        return [$name,$mime];
    }

    // The upload service verifies the payload before calling this method.
    public function saveVerifiedUpload(User $user,string $source,array $upload): array
    {
        $disk = Storage::disk('local');
        $key = $upload['key'];
        $kind = $upload['kind'];
        $existing = StoredFile::includingPrivateHrAttachments()->where('logical_key',$key)->first();
        if ($existing) {
            $this->assertMatchingUpload($existing,$user,$upload);
            $hash = @hash_file('sha256',$disk->path($existing->path));
            abort_unless($hash !== false && hash_equals($upload['sha256'],$hash),409,'مفتاح المرفق مستخدم لملف آخر.');

            return $this->commitUpload(function () use ($existing,$disk) {
                $saved = StoredFile::includingPrivateHrAttachments()->find($existing->id);
                abort_unless($saved && $saved->path === $existing->path && $disk->exists($saved->path),409,'تعذر تأكيد المرفق المحفوظ؛ أعد المحاولة.');
                return $saved->document();
            });
        }

        $file = new UploadedFile($source,$upload['name'],null,UPLOAD_ERR_OK,true);
        [$name,$mime] = $this->describeAttachment($file,$kind);
        $id = (string) Str::ulid();
        $directory = 'attachments/'.$user->id;
        $path = $directory.'/'.$id;
        $directoryPath = $disk->path($directory);
        // A provisioned directory may be writable by PHP without being owned by PHP.
        if (!is_dir($directoryPath) && !@mkdir($directoryPath, 0700, true)) {
            $failure = error_get_last();
            clearstatcache(true, $directoryPath);
            if (!is_dir($directoryPath)) {
                throw new \RuntimeException($failure['message'] ?? 'Unable to create the attachment directory.');
            }
        }
        // The upload and published path usually share a volume. Publishing a
        // second name for the same file keeps the source available for retry.
        try {
            if (!function_exists('link') || !@link($source,$disk->path($path))) {
                $this->assertRoomForCopy($upload['size'],$directoryPath);
                abort_unless($file->storeAs($directory,$id,'local'),503,'تعذر حفظ الملف.');
            }

            return $this->commitUpload(function () use ($id,$user,$key,$name,$mime,$kind,$upload,$path) {
                abort_if(StoredFile::includingPrivateHrAttachments()->where('logical_key',$key)->exists(),409,'مفتاح المرفق مستخدم لملف آخر.');
                return $this->recordAttachment($id,$user,$key,$name,$mime,$kind,$upload['size'],$path)->document();
            });
        } catch (\Throwable $error) {
            // If the commit response is lost, leave a file referenced by that transaction intact.
            if (!StoredFile::includingPrivateHrAttachments()->whereKey($id)->exists()) $disk->delete($path);
            throw $error;
        }
    }

    private function assertMatchingUpload(StoredFile $file,User $user,array $upload): void
    {
        abort_unless($file->owner_id === $user->id && $file->name === $upload['name']
            && $file->kind === $upload['kind'] && (int) $file->size === $upload['size'],409,'مفتاح المرفق مستخدم لملف آخر.');
    }

    private function commitUpload(callable $write): array
    {
        return DB::transaction(function () use ($write) {
            abort_unless(DB::table('app_locks')->where('id','business')->increment('revision') === 1,503);
            return $write();
        },3);
    }

    private function assertRoomForCopy(int $size,string $directory): void
    {
        $free = @disk_free_space($directory);
        abort_if($size < 1,422,'الملف فارغ.');
        abort_if($free !== false && ($size > $free || $free - $size < 32 * 1024 * 1024),507,'مساحة الخادم لا تكفي لحفظ الملف.');
    }

    private function recordAttachment(string $id,User $owner,string $key,string $name,string $mime,string $kind,int $size,string $path): StoredFile
    {
        return StoredFile::create(['id'=>$id,'owner_id'=>$owner->id,'logical_key'=>$key,
            'name'=>$name,'mime'=>$mime,'kind'=>$kind,'size'=>$size,'path'=>$path]);
    }

    public function show(Request $r, string $key)
    {
        $file = $this->find($r, $key);
        $response = $this->ok($this->metadata($file));

        return PrivateHrFiles::isPrivate($file->kind) ? $response->header('Cache-Control', 'private, no-store') : $response;
    }
    public function content(Request $r,string $key) {
        $f=$this->find($r,$key);abort_unless(Storage::disk('local')->exists($f->path),404);
        // Native media players request partial content for seeking. Keep the same
        // access check on every request and never change the original download.
        if ($r->boolean('preview') && !$r->boolean('download')
            && preg_match('~^(?:video|audio)/[a-z0-9.+-]+$~iD', $f->mime)) {
            return response()->file(Storage::disk('local')->path($f->path), [
                'Content-Type' => $f->mime,
                'X-Content-Type-Options' => 'nosniff',
                'Content-Disposition' => 'inline',
                'Cache-Control' => 'private, no-store',
                'Content-Security-Policy' => "default-src 'none'; media-src 'self'; sandbox",
            ])->setPrivate()->setMaxAge(0);
        }
        return Storage::disk('local')->response($f->path,$f->name,['Content-Type'=>$f->mime,'X-Content-Type-Options'=>'nosniff','Cache-Control'=>'private, no-store'],!$r->boolean('download')&&in_array($f->mime,['image/png','image/jpeg','image/webp','image/gif','application/pdf'],true)?'inline':'attachment');
    }
    public function destroy(Request $r,string $key) {
        $path=\Illuminate\Support\Facades\DB::transaction(function()use($r,$key){
            // Share the record-write lock so canceling an upload cannot delete
            // a file while a task or HR request is committing its file link.
            \Illuminate\Support\Facades\DB::table('app_locks')->where('id','business')->increment('revision');
            $visible = $this->find($r, $key);
            PrivateHrFiles::authorizeUpload($r->user(), $visible->kind);
            $f = StoredFile::includingPrivateHrAttachments()->whereKey($visible->id)->lockForUpdate()->firstOrFail();
            abort_unless($f->owner_id===$r->user()->id||$r->user()->root(),403);
            abort_if(FileLink::where('file_id',$f->id)->exists(),409,'أزل المرفق من السجل أولاً.');
            $path=$f->path;$f->delete();return $path;
        },3);
        Storage::disk('local')->delete($path);return $this->ok(null);
    }
}
