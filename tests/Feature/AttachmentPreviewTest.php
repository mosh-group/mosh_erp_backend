<?php
namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AttachmentPreviewTest extends TestCase
{
 use RefreshDatabase;

 private function loginAs(string $name): void {
  $user = User::create(['id'=>$name,'username'=>$name,'name'=>$name,'password'=>'Test-password123!',
    'role_id'=>'role_employee','active'=>true,'must_change'=>false,'auth_version'=>1,'version'=>1,'data'=>[]]);
  $this->actingAs($user)->withSession(['auth_version'=>1,'last_activity'=>time()]);
 }

 public function test_attachment_media_preview_keeps_access_checks_and_original_download(): void {
  $this->seed();
  $this->loginAs('one');
  \Illuminate\Support\Facades\Storage::fake('local');
  $data='0123456789abcdef';
  $key=$this->post('/api/files',['file'=>\Illuminate\Http\UploadedFile::fake()->createWithContent('clip.mp4',$data)],['Accept'=>'application/json'])->assertCreated()->json('data.key');
  \App\Models\StoredFile::where('logical_key',$key)->update(['mime'=>'video/mp4']);
  $path='/api/files/'.$key.'/content';
  $this->get($path.'?preview=1',['Range'=>'bytes=2-5'])->assertStatus(206)
    ->assertHeader('Content-Range','bytes 2-5/16')->assertHeader('Content-Length','4')
    ->assertHeader('Content-Disposition','inline')->assertHeader('Cache-Control', 'max-age=0, no-store, private');
  $this->get($path.'?preview=1&download=1')->assertOk()->assertDownload('clip.mp4')->assertStreamedContent($data);
  $this->loginAs('three');
  $this->getJson($path.'?preview=1',['Range'=>'bytes=2-5'])->assertNotFound();
 }
}
