<?php

namespace App\Http\Controllers;

use App\Support\PersonalReminders;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\Validator;

final class PersonalReminderController extends Controller
{
    private const DATE = 'date_format:Y-m-d\TH:i:s.v\Z,Y-m-d\TH:i:s\Z';

    public function show(Request $request): JsonResponse
    {
        return $this->ok(PersonalReminders::read($request->user()))->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request): JsonResponse
    {
        abort_unless($request->isJson(), 415);
        abort_if(strlen($request->getContent()) > 65536, 422, 'حجم الطلب أكبر من المسموح.');
        $input = $request->json()->all();
        $rules = [
            'version' => 'required|integer:strict|min:0',
            'action' => 'required|string|in:create,edit,delete,complete,reopen,snooze,reorder',
        ];
        $action = $input['action'] ?? null;
        if ($action === 'reorder') {
            $rules['ids'] = 'present|array|list|max:'.PersonalReminders::MAX_OPEN;
        } elseif ($action !== 'create') {
            $rules['id'] = 'required|string|ulid';
        }
        if ($action === 'create' || $action === 'edit') {
            $rules['title'] = 'required|string|max:300';
            $rules['repeat'] = 'required|string|in:none,daily,weekly,monthly';
            $rules['dueAt'] = ['present', 'nullable', 'required_unless:repeat,none', 'string', self::DATE];
        } elseif ($action === 'snooze') {
            $rules['dueAt'] = ['required', 'string', self::DATE];
        }
        abort_if(array_diff_key($input, $rules), 422, 'الحقل غير متاح في هذا الطلب.');
        $command = Validator::make($input, $rules, [
            'dueAt.required_unless' => 'حدّد موعداً للتذكير المتكرّر.',
            'dueAt.date_format' => 'موعد التذكير غير صالح.',
            'title.required' => 'اكتب اسم المهمة الشخصية.',
        ])->validate();

        return $this->ok(PersonalReminders::change($request->user(), $command))
            ->header('Cache-Control', 'private, no-store');
    }
}
