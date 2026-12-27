<?php

namespace App\Http\Controllers;

use App\Support\{Audit, MarketingQuestions, MarketingSurveyAccess as Access, MarketingSurveyLock, R19Store};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

final class AssignedMarketingSurveyController extends Controller
{
    // Only original, unmodified questions may populate matching empty guide fields.
    private const GUIDE_PROMPTS = [
        'mq-03' => 'من هو جمهوركم الرئيسي، ومن يؤثّر في قراره بالتواصل معكم؟',
        'mq-05' => 'ما الجهات التي تقدّم عروضاً أو خدمات مشابهة لما تقدّمونه؟',
        'mq-12' => 'ما الانطباع الذي تحبّون أن يبقى لدى الجمهور عن {اسم العميل} بعد مشاهدة المحتوى؟',
        'mq-13' => 'ما الرسالة الأساسية التي تريدون أن يتذكرها الجمهور عنكم؟',
        'mq-14' => 'بأي لغة أو لهجة نخاطب جمهوركم، وما النبرة التي تناسبكم؟',
        'mq-15' => 'ما الذي تحبّونه في الصور والفيديوهات والنصوص، وهل لديكم مثال يعجبكم؟',
        'mq-16' => 'ما الكلمات أو الصور أو الأساليب التي ترفضون استخدامها في محتواكم؟',
        'mq-17' => 'هل هناك ألوان أو خطوط أو تعليمات محددة ينبغي مراعاتها في التصميم؟',
        'mq-18' => 'هل لديكم رابط للشعار أو دليل الهوية أو مراجع بصرية تسمحون لفريقنا باستخدامها؟',
    ];

    public function index(Request $request)
    {
        $user = $request->user();
        $id = $request->validate(['customerId' => 'sometimes|required|string|max:190'])['customerId'] ?? null;
        $data = $id === null ? ['customers' => Access::directory($user)]
            : Access::project(Access::customer($user, $id));
        return $this->ok($data)->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request)
    {
        $user = $request->user();
        abort_unless(Access::employee($user), 403);
        abort_unless($request->isJson(), 415);
        abort_if(strlen($request->getContent()) > 1048576, 413);
        $body = $request->json()->all();
        $rules = [
            'customerId' => 'required|string|max:190', '_version' => 'required|integer|min:1',
            'requestId' => 'required|string|max:128', 'surveyName' => 'nullable|string|max:250',
            'surveyBranches' => 'present|array|list|max:25', 'surveyBranches.*' => 'string|max:100|distinct:strict',
            'discoveryQuestions' => 'required|array|list|max:100',
            'discoveryQuestions.*' => 'array:id,question,group,required,custom,answer,internalNote',
            'discoveryQuestions.*.custom' => 'sometimes|boolean',
            'discoveryQuestions.*.answer' => 'nullable|string|max:3000',
            'discoveryQuestions.*.internalNote' => 'nullable|string|max:3000',
        ];
        abort_if(array_diff_key($body, $rules), 422);
        Validator::make($body, $rules)->validate();
        $fields = MarketingQuestions::fields($body['discoveryQuestions']);
        abort_unless($fields, 422, 'تحقق من صياغة الأسئلة وتفرّد معرّفاتها.');
        foreach ($fields as $i => &$q) {
            $row = $body['discoveryQuestions'][$i];
            $q += ['answer' => $row['answer'] ?? '', 'internalNote' => $row['internalNote'] ?? '',
                'custom' => (bool)($row['custom'] ?? true) || (isset(self::GUIDE_PROMPTS[$q['id']])
                    && self::GUIDE_PROMPTS[$q['id']] !== $q['question'])];
        }
        unset($q);

        $id = $body['customerId'];
        R19Store::commit($user, 'employee-marketing-survey', $body, function ($tx) use ($user, $id, $body, $fields) {
            $customer = Access::customer($user, $id, true);
            MarketingSurveyLock::ensureOpen($customer);
            abort_unless((int)$body['_version'] === $customer->version, 409, 'تغيّر ملف العميل. حدّث الاستبيان أولاً.');
            $data = $customer->data;
            $data['marketingProfile'] = array_replace($data['marketingProfile'] ?? [], [
                'surveyName' => trim($body['surveyName'] ?? ''), 'surveyBranches' => $body['surveyBranches'],
                'discoveryQuestions' => $fields, 'updatedAt' => now()->toIso8601String(), 'updatedBy' => $user->name,
            ]);
            abort_if(strlen(json_encode($data, JSON_THROW_ON_ERROR)) > 2*1024*1024, 413);
            $data['updatedAt'] = now()->toIso8601String();
            $data['updatedBy'] = $user->name;
            $customer->update(['data' => $data, 'version' => $customer->version + 1]);

            $result = ['customerId' => $id, 'version' => $customer->version];
            Audit::record($user, 'marketing', 'marketing-surveys', $id, 'edit', null, $result, $tx);
            return $result;
        });
        return $this->ok(Access::project(Access::customer($user, $id)))->header('Cache-Control', 'private, no-store');
    }
}
