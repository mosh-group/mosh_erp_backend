<?php

namespace App\Http\Controllers;

use App\Support\SalesCustomerAssignments;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\Validator;

final class SalesCustomerAssignmentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return $this->ok(SalesCustomerAssignments::listing($request->user()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request): JsonResponse
    {
        abort_unless(SalesCustomerAssignments::canManage($request->user()), 403);
        abort_unless($request->isJson(), 415);
        abort_if(strlen($request->getContent()) > 262144, 413);
        // Decoding an empty JSON object as a PHP array would silently clear all assignments.
        abort_unless(is_array(json_decode($request->getContent())->employeeIds ?? null), 422);
        $input = $request->json()->all();
        $rules = [
            'customerId' => 'required|string|max:190',
            'employeeIds' => 'present|array|list',
            'version' => 'required|integer:strict|min:0',
        ];
        abort_if($request->query->count() || array_diff_key($input, $rules), 422, 'الحقل غير متاح في هذا الطلب.');
        Validator::make($input, $rules)->validate();
        $seen = [];
        foreach ($input['employeeIds'] as $id) {
            abort_unless(is_string($id) && trim($id) !== '' && mb_strlen($id) <= 190 && !isset($seen[$id]),
                422, 'قائمة موظفي المبيعات غير صالحة.');
            $seen[$id] = true;
        }
        return $this->ok(SalesCustomerAssignments::save($request->user(), $input))
            ->header('Cache-Control', 'private, no-store');
    }
}
