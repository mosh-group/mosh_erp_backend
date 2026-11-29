<?php
namespace App\Http\Controllers;
use App\Services\R29\{HrWorkflow,CustomerWork,Certificates};
use Illuminate\Http\Request;
final class R29Controller extends Controller
{
    private function run(callable $fn){try{return $this->ok($fn());}catch(\DomainException $e){abort(422,$e->getMessage());}}
    public function index(Request $r){return $this->run(fn()=>HrWorkflow::index($r->user()));}
    public function read(Request $r,string $id){$v=$r->validate(['year'=>'sometimes|integer|between:1900,2199']);return $this->run(fn()=>HrWorkflow::read($r->user(),$id,(int)($v['year']??0)));}
    public function create(Request $r){return $this->run(fn()=>HrWorkflow::create($r->user(),$r->all()));}
    public function mutate(Request $r,string $id){return $this->run(fn()=>HrWorkflow::mutate($r->user(),$id,$r->all()));}
    public function customers(Request $r){$v=$r->validate(['q'=>'nullable|string|max:200','status'=>'sometimes|in:active,archived','page'=>'sometimes|integer|min:1']);return $this->run(fn()=>CustomerWork::list($r->user(),$v));}
    public function tasks(Request $r,string $id){return $this->run(fn()=>CustomerWork::tasks($r->user(),$id));}
    public function archive(Request $r,string $id){return $this->run(fn()=>CustomerWork::archive($r->user(),$id,$r->all()));}
    public function adminTasks(Request $r){return $this->run(fn()=>CustomerWork::adminTasks($r->user()));}
    public function certificate(Request $r,string $id){return response(Certificates::html($r->user(),$id))->header('Content-Type','text/html; charset=UTF-8')->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer')->header('Content-Security-Policy',"default-src 'none'; img-src data:; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'self'");}
    public function settlement(Request $r,string $id){return response(\App\Services\R29\PayrollAdjustments::html($r->user(),$id,$r->query('lang')==='en'))->header('Content-Type','text/html; charset=UTF-8')->header('Cache-Control','private, no-store')->header('Content-Security-Policy',"default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'self'");}
    public function verify(Request $r,string $token)
    {
        $d = Certificates::verify($token);
        $en = $r->query('lang') === 'en';
        $t = static fn($arabic,$english) => $en ? $english : $arabic;
        $e = static fn($value) => htmlspecialchars((string) $value,ENT_QUOTES,'UTF-8');
        $title = $t('التحقق من شهادة موش','Verify a MOSH Certificate');
        $status = $d['status'] === 'issued'
            ? $t('شهادة مسجلة وصالحة','Valid registered certificate')
            : $t('شهادة ملغاة','Revoked certificate');
        $switch = $en ? '<a href="?lang=ar" lang="en">Arabic</a>' : '<a href="?lang=en" lang="en">English</a>';
        $html = '<!doctype html><html lang="'.$t('ar','en').'" dir="'.$t('rtl','ltr').'"><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width"><title>'.$title.'</title><body>'.$switch
            .'<h1>'.$status.'</h1><p>'.$e($d['number']).'</p><p>'.$t('تاريخ الإصدار: ','Issue date: ').$e(substr($d['issuedAt'],0,10)).'</p><p>'
            .$t('التحقق من رقم الشهادة وحالتها لا يعرض بيانات الموظف الخاصة. طابق الرقم مع النسخة المقدمة.',
                'Match the certificate number with the physical or digital copy. This page shows the certificate status and number.').'</p></body></html>';
        return response($html)->header('Content-Type','text/html; charset=UTF-8')->header('Cache-Control','no-store')
            ->header('Referrer-Policy','no-referrer')->header('Content-Security-Policy',"default-src 'none'; frame-ancestors 'none'; base-uri 'none'");
    }
}
