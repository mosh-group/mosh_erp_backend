<?php

namespace App\Http\Controllers;

use App\Support\{MarketingSurveyHistory, MarketingSurveys, MarketingTemplates};
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\Validator;

final class MarketingSurveyController extends Controller
{
    private function result(array $data): JsonResponse
    {
        return $this->ok($data)->header('Cache-Control', 'private, no-store')
            ->header('Referrer-Policy', 'no-referrer')->header('X-Content-Type-Options', 'nosniff');
    }

    private function body(Request $request, array $allowed): array
    {
        abort_unless($request->isJson(), 415, 'أرسل الطلب بصيغة JSON.');
        abort_if(strlen($request->getContent()) > 1048576, 413, 'حجم الطلب أكبر من المسموح.');
        $data = $request->json()->all();
        abort_if($request->query->count() || array_diff_key($data, array_flip($allowed)), 422, 'حقول الطلب غير صالحة.');
        return $data;
    }

    private function customer(array $data): array
    {
        return Validator::make($data, [
            'customerId' => 'required|string|max:190',
            '_version' => 'sometimes|integer|min:1',
        ])->validate();
    }

    public function issue(Request $request): JsonResponse
    {
        $data = $this->customer($this->body($request, ['customerId', '_version']));
        return $this->result(MarketingSurveys::issue($request->user(), $data['customerId'], $data['_version'] ?? null));
    }

    public function status(Request $request): JsonResponse
    {
        $data = $this->customer($request->query());
        return $this->result(MarketingSurveys::status($request->user(), $data['customerId']));
    }

    public function revoke(Request $request): JsonResponse
    {
        $data = $this->customer($this->body($request, ['customerId']));
        return $this->result(MarketingSurveys::revoke($request->user(), $data['customerId']));
    }

    public function history(Request $request): JsonResponse
    {
        $data = Validator::make($request->query(), [
            'customerId' => 'required|string|max:190', 'versionId' => 'sometimes|required|string|ulid',
        ])->validate();
        return $this->result(MarketingSurveyHistory::history($request->user(), $data['customerId'], $data['versionId'] ?? null));
    }

    public function restore(Request $request): JsonResponse
    {
        $data = Validator::make($this->body($request, ['customerId', 'versionId', '_version']), [
            'customerId' => 'required|string|max:190', 'versionId' => 'required|string|ulid', '_version' => 'required|integer|min:1',
        ])->validate();
        return $this->result(MarketingSurveyHistory::restore($request->user(), $data['customerId'], $data['versionId'], $data['_version']));
    }

    public function templates(Request $request): JsonResponse
    {
        return $this->result(MarketingTemplates::index($request->user()));
    }

    public function saveTemplate(Request $request): JsonResponse
    {
        $data = $this->body($request, ['name', 'questions']);
        Validator::make($data, ['name' => 'required|string|max:120'])->validate();
        return $this->result(MarketingTemplates::save($request->user(), $data['name'], $data['questions'] ?? null));
    }

    public function deleteTemplate(Request $request, string $id): JsonResponse
    {
        return $this->result(MarketingTemplates::delete($request->user(), $id));
    }

    public function preview(Request $request): JsonResponse
    {
        $data = $this->body($request, ['token']);
        return $this->result(MarketingSurveys::preview($data['token'] ?? null));
    }

    public function submit(Request $request): JsonResponse
    {
        $data = $this->body($request, ['token', 'answers']);
        MarketingSurveys::submit($data['token'] ?? null, $data['answers'] ?? null);
        return $this->result(['submitted' => true]);
    }
}
