<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Support\OperationsRequests as Ops;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

final class OperationsRequestController extends Controller
{
    private function payload(Request $request, array $rules, int $limit): array
    {
        abort_unless($request->isJson(),415);
        abort_if(strlen($request->getContent()) > $limit,413);
        $input = $request->json()->all();
        $rules['requestId']='required|string|min:8|max:128';
        abort_if(array_diff_key($input,$rules),422,'حقل غير متاح في الطلب.');
        return Validator::make($input,$rules)->validate();
    }

    public function index(Request $request)
    {
        $v = $request->validate(['taskId'=>'nullable|string|max:190']);
        return $this->ok(Setting::readOnlySnapshot(fn()=>Ops::listing($request->user(),$v['taskId']??'')))
            ->header('Cache-Control','private, no-store');
    }

    public function people(Request $request)
    {
        return $this->ok(['items'=>Ops::people($request->user())])->header('Cache-Control','private, no-store');
    }

    public function create(Request $request)
    {
        $v = $this->payload($request,[
            'type'=>'required|in:logistics,purchase,employee','title'=>'nullable|string|max:200',
            'details'=>'nullable|string|max:4000','taskId'=>'nullable|string|max:190',
            'recipientId'=>'nullable|string|max:190','destination'=>'nullable|string|max:250',
            'due'=>'nullable|date_format:Y-m-d','neededDate'=>'nullable|date_format:Y-m-d',
            'neededTime'=>'nullable|date_format:H:i','direct'=>'nullable|boolean:strict','ownerId'=>'nullable|string|max:190',
            'files'=>'nullable|array|list|max:3','files.*'=>'array:name,content','files.*.name'=>'required|string|max:180',
            'files.*.content'=>'required|string|max:2796300',
            'voice'=>'sometimes|required|array:name,content','voice.name'=>'required_with:voice|string|in:voice.webm,voice.m4a,voice.ogg',
            'voice.content'=>'required_with:voice|string|max:2796300',
        ], 12*1024*1024); // Up to three 2 MiB files and one 2 MiB recording, base64 encoded.
        return $this->ok(Ops::create($request->user(),$v),201);
    }

    public function update(Request $request, string $id)
    {
        $v = $this->payload($request,[
            'version'=>'required|integer:strict|min:1', 'action'=>'required|in:take,update,read,transfer,done,fail',
            'note'=>'nullable|string|max:2000','reason'=>'nullable|string|max:500',
            'due'=>'nullable|date_format:Y-m-d','ownerId'=>'nullable|string|max:190',
        ], 32768);
        return $this->ok(Ops::change($request->user(),$id,$v));
    }

    public function file(Request $request, string $id, string $key)
    {
        return Ops::file($request->user(),$id,$key);
    }
}
