<?php

namespace App\Http\Controllers;

use App\Support\{Audit, R19HrAccess, R19Store};
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\Validator;

final class HandbookController extends Controller
{
    private const KEY = '_mosh_private_handbook';

    public function show(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->allows('instructions', 'view'), 403);
        $stored = R19Store::get(self::KEY);

        // Only a missing row uses the original guide. An intentionally empty guide is valid.
        return $this->ok([
            'canManage' => R19HrAccess::canManageHandbook($actor),
            'version' => $stored['_version'] ?? 0,
            'handbook' => $stored === null
                ? json_decode(file_get_contents(resource_path('handbook.json')), true, 512, JSON_THROW_ON_ERROR)
                : $stored['handbook'],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless(R19HrAccess::canManageHandbook($actor), 403);
        abort_unless($request->isJson(), 415);
        abort_if(strlen($request->getContent()) > 1_048_576, 422, 'حجم دليل العمل يتجاوز الحد المسموح.');
        $data = $this->validated($request->json()->all());

        R19Store::commit($actor, 'handbook:update', $data, function (string $tx) use ($actor, $data) {
            abort_unless(R19HrAccess::canManageHandbook($actor), 403);
            $saved = R19Store::put(self::KEY, ['handbook' => $data['handbook']], $data['version']);
            $receipt = ['version' => $saved['_version']];
            Audit::record($actor, 'hr', 'handbook', 'instructions', 'update', after: $receipt, transaction: $tx);

            return $receipt;
        });

        // A retry can arrive after a newer edition or a permission change.
        return $this->show($request);
    }

    private function validated(array $input): array
    {
        $data = Validator::make($input, [
            'requestId' => 'required|string',
            'version' => 'required|integer:strict|min:0',
            'handbook' => 'required|array:topics,notes',
            'handbook.topics' => 'present|array|list|max:150',
            'handbook.notes' => 'present|array|list|max:150',
        ])->validate();

        $topics = $data['handbook']['topics'];
        $notes = $data['handbook']['notes'];
        Validator::make(compact('topics', 'notes'), [
            'topics.*' => 'required|array:id,code,title,summary,category,pages,keywords,warning,blocks',
            'topics.*.id' => ['bail', 'required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9-]*$/D',
                'not_in:overview,search,notes', 'distinct:strict'],
            'topics.*.code' => 'required|string|max:40',
            'topics.*.title' => 'required|string|max:200',
            'topics.*.summary' => 'string|max:2000',
            'topics.*.category' => 'string|max:200',
            'topics.*.pages' => 'string|max:200',
            'topics.*.keywords' => 'string|max:1000',
            'topics.*.warning' => 'string|max:2000',
            'topics.*.blocks' => 'required|array|list|min:1|max:100',
            'notes.*' => 'required|array:title,body,pages,topicId',
            'notes.*.title' => 'required|string|max:200',
            'notes.*.body' => 'required|string|max:20000',
            'notes.*.pages' => 'string|max:200',
            'notes.*.topicId' => 'string|max:64',
        ], [
            'topics.*.blocks.required' => 'أضف بنداً واحداً على الأقل لكل موضوع.',
        ])->validate();

        $codes = array_map('mb_strtolower', array_column($topics, 'code'));
        abort_if(count(array_unique($codes)) !== count($codes), 422, 'رقم السياسة مكرّر. اختر رقماً مختلفاً لكل موضوع.');

        // Validate each bounded set separately to avoid expanding wildcards across the entire guide.
        foreach ($topics as $i => $topic) {
            Validator::make($topic, [
                'blocks.*' => 'required|array:title,body',
                'blocks.*.title' => 'required|string|max:200',
                'blocks.*.body' => 'required|string|max:20000',
            ])->validate();
            $data['handbook']['topics'][$i] += [
                'summary' => '', 'category' => '', 'pages' => '', 'keywords' => '', 'warning' => '',
            ];
        }
        $ids = array_column($topics, 'id');
        foreach ($notes as $i => $note) {
            $data['handbook']['notes'][$i] += ['topicId' => '', 'pages' => ''];
            abort_if(($note['topicId'] ?? '') !== '' && !in_array($note['topicId'], $ids, true),
                422, 'اختر موضوعاً موجوداً لربط التوضيح به.');
        }

        return $data;
    }
}
