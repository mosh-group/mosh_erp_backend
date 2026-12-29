<?php

namespace App\Http\Controllers;

use App\Services\R31\ChunkStorage;
use App\Support\PrivateHrFiles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class R31UploadController extends Controller
{
    private function store(): ChunkStorage
    {
        return new ChunkStorage(Storage::disk('local')->path('r31-uploads'));
    }

    private function run(callable $fn)
    {
        try {
            return $this->ok($fn());
        } catch (\DomainException $e) {
            abort(422,$e->getMessage());
        } catch (\RuntimeException $e) {
            if ($e instanceof HttpExceptionInterface && $e->getStatusCode() < 500) throw $e;
            // SQL exception messages can contain bound values, including private filenames.
            $details = $e instanceof \PDOException
                ? ['sql_state' => $e->errorInfo[0] ?? $e->getCode(), 'driver_code' => $e->errorInfo[1] ?? null]
                : ['reason' => $e->getMessage()];
            Log::error('Attachment upload failed', [
                'operation' => request()->route()?->getActionMethod(),
                'upload_id' => request()->route('id'),
                'exception_type' => $e::class,
            ] + $details);
            if ($e instanceof HttpExceptionInterface) throw $e;
            abort(503,'تعذر حفظ الملف.');
        }
    }

    public function limits()
    {
        return $this->ok([
            'maxBytes'=>null,'storageBound'=>true,'chunkBytes'=>ChunkStorage::PART_BYTES,
            'streamChunkBytes'=>ChunkStorage::STREAM_BYTES,'resumable'=>true,
            'phpUploadMax'=>ini_get('upload_max_filesize'),'phpPostMax'=>ini_get('post_max_size'),
        ]);
    }

    public function begin(Request $r)
    {
        $v = $r->validate([
            'key'=>'required|string|max:190','name'=>'required|string|max:250',
            'size'=>'required|integer|min:1','sha256'=>'required|regex:/^[a-f0-9]{64}$/D',
            'kind'=>'nullable|string|max:80','stream'=>'sometimes|boolean',
        ]);
        PrivateHrFiles::authorizeUpload($r->user(),$v['kind'] ?? null,(int) $v['size']);

        return $this->run(fn() => $this->store()->begin((string) $r->user()->id,$v));
    }

    public function part(Request $r,string $id,string $part)
    {
        $v = $r->validate(['base64'=>'required|string|max:349528']);
        return $this->run(fn() => $this->store()->part((string) $r->user()->id,$id,(int) $part,$v['base64']));
    }

    public function append(Request $r,string $id,string $offset)
    {
        abort_unless($r->headers->get('Content-Type') === 'application/octet-stream',415);
        abort_if((int) $r->headers->get('Content-Length') > ChunkStorage::STREAM_BYTES,413);
        $body = $r->getContent(true);
        try {
            $bytes = stream_get_contents($body,ChunkStorage::STREAM_BYTES + 1);
        } finally {
            fclose($body);
        }
        abort_if($bytes === false,400,'تعذر قراءة جزء المرفق.');
        abort_if(strlen($bytes) > ChunkStorage::STREAM_BYTES,413);

        return $this->run(fn() => $this->store()->append((string) $r->user()->id,$id,(int) $offset,$bytes));
    }

    public function complete(Request $r,string $id)
    {
        $user = $r->user();
        return $this->run(fn() => $this->store()->complete(
            (string) $user->id,$id,
            fn($path,$upload) => app(FileController::class)->saveVerifiedUpload($user,$path,$upload),
            fn(array $upload) => PrivateHrFiles::authorizeUpload($user,$upload['kind'] ?? null,(int) ($upload['size'] ?? 0)),
        ));
    }

    public function cancel(Request $r,string $id)
    {
        return $this->run(function () use ($r,$id) {
            $this->store()->cancel((string) $r->user()->id,$id);
            return null;
        });
    }
}
