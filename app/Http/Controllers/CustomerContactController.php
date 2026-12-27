<?php

namespace App\Http\Controllers;

use App\Support\CustomerContacts;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\Validator;

final class CustomerContactController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $query = Validator::make($request->query(), ['customerId' => 'sometimes|required|string|max:190'])->validate();
        return $this->ok(CustomerContacts::read($request->user(), $query['customerId'] ?? null))
            ->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request): JsonResponse
    {
        abort_unless(CustomerContacts::allowed($request->user()), 403);
        abort_unless($request->isJson(), 415);
        abort_if(strlen($request->getContent()) > 262144, 413);
        $input = $request->json()->all();
        $rules = [
            'customerId' => 'required|string|max:190', '_version' => 'required|integer|min:1',
            'contact' => 'string|max:200', 'jobTitle' => 'string|max:200',
            'phone' => 'string|max:60', 'alternatePhone' => 'string|max:60', 'whatsapp' => 'string|max:60',
            'email' => 'string|max:254|email:rfc', 'preferredContact' => 'string|max:100',
            'salesOpinion' => 'string|max:5000', 'customerPrivate' => 'sometimes|required|boolean:strict',
            'secondaryContacts' => 'array|list|max:50',
        ];
        abort_if($request->query->count() || array_diff_key($input, $rules) || count($input) < 3, 422,
            'أرسل بيانات التواصل أو رأي المبيعات فقط.');
        abort_if(array_key_exists('secondaryContacts', $input) && !is_array($input['secondaryContacts']), 422,
            'أرسل جهات التواصل الإضافية في قائمة.');
        Validator::make($input, $rules)->validate();
        if (isset($input['secondaryContacts'])) {
            Validator::make($input, [
                'secondaryContacts.*' => 'array:name,jobTitle,phone,whatsapp,email',
                'secondaryContacts.*.name' => 'required|string|max:200',
                'secondaryContacts.*.jobTitle' => $rules['jobTitle'],
                'secondaryContacts.*.phone' => $rules['phone'],
                'secondaryContacts.*.whatsapp' => $rules['whatsapp'],
                'secondaryContacts.*.email' => $rules['email'],
            ])->validate();
        }
        return $this->ok(CustomerContacts::save($request->user(), $input))->header('Cache-Control', 'private, no-store');
    }
}
