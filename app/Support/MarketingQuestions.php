<?php

namespace App\Support;

use App\Models\{Customer, User};

final class MarketingQuestions
{
    private const LIMIT = 100;

    public static function editor(?User $user): bool
    {
        return $user?->active && !$user->must_change && ($user->root() || $user->allows('marketing', 'edit'));
    }

    public static function eligible(?User $user): bool
    {
        return $user?->active && !$user->must_change
            && (self::editor($user) || MarketingSurveyAccess::employee($user));
    }

    public static function canManage(?User $user, Customer $customer): bool
    {
        return $user?->active && !$user->must_change && (
            (self::editor($user) && RecordAccess::readable($user, 'customers', $customer->document(), 'details'))
            || MarketingSurveyAccess::assigned($user, $customer)
        );
    }

    /** A positive list shared across templates and public forms. Never return a profile row as-is. */
    public static function fields(mixed $rows, bool $template = false): ?array
    {
        if (!is_array($rows) || !array_is_list($rows) || !$rows || count($rows) > self::LIMIT) return null;

        $out = $ids = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row)) return null;
            $id = $row['id'] ?? ($template ? 'Q'.($index + 1) : null);
            $question = $row['question'] ?? null;
            $group = $row['group'] ?? '';
            $required = $row['required'] ?? false;
            if (!is_string($id) || !preg_match('/\A[a-zA-Z0-9_:.\/-]{1,100}\z/', $id) || isset($ids[$id])
                || in_array($id, ['__proto__', 'constructor', 'prototype'], true)
                || !is_string($question) || trim($question) === '' || mb_strlen($question) > 1000
                || !is_string($group) || mb_strlen($group) > 100 || !is_bool($required)) return null;
            $ids[$id] = true;
            $out[] = ['id' => $id, 'question' => trim($question), 'group' => trim($group), 'required' => $required];
        }
        return $out;
    }

    /** The fingerprint covers the whole questionnaire, but not unrelated private notes or changes. */
    public static function survey(array $data): ?array
    {
        $profile = $data['marketingProfile'] ?? null;
        if (!is_array($profile) || !empty($data['deletedAt']) || ($data['active'] ?? true) === false) return null;
        $name = $profile['surveyName'] ?? '';
        if (!is_string($name)) return null;
        if (trim($name) === '') $name = $data['name'] ?? '';
        if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 250) return null;
        $name = trim($name);
        $rows = $profile['discoveryQuestions'] ?? null;
        $fields = self::fields($rows);
        if (!$fields) return null;

        $questions = $custom = [];
        foreach ($fields as $i => $field) {
            $custom[] = (bool) ($rows[$i]['custom'] ?? false);
            $answer = $rows[$i]['answer'] ?? '';
            if (!is_string($answer)) return null;
            if (trim($answer) !== '') continue;
            foreach (['question', 'group'] as $key) {
                $field[$key] = str_replace('{اسم العميل}', $name, $field[$key]);
            }
            $questions[] = $field;
        }
        if (!$questions) return null;
        return [
            'customerName' => $name, 'questions' => $questions,
            'fingerprint' => R19Store::hash([$name, $fields, $custom, array_column($questions, 'id')]),
        ];
    }

    /** Map only nonblank answers to IDs present in the current public snapshot. */
    public static function answers(array $questions, mixed $rows): array
    {
        abort_unless(is_array($rows) && array_is_list($rows) && count($rows) <= count($questions), 422,
            'قائمة الإجابات غير صالحة.');
        $expected = array_column($questions, 'required', 'id');
        $answers = $seen = [];
        foreach ($rows as $item) {
            abort_unless(is_array($item) && count($item) === 2 && is_string($item['id'] ?? null)
                && is_string($item['answer'] ?? null), 422, 'أرسل معرّف السؤال وإجابته النصية فقط.');
            $id = $item['id'];
            abort_unless(isset($expected[$id]) && !isset($seen[$id]), 422, 'السؤال غير متاح أو مكرر.');
            $seen[$id] = true;
            $answer = trim($item['answer']);
            abort_if(mb_strlen($answer) > 3000, 422, 'الحد الأقصى للإجابة ٣٠٠٠ حرف.');
            if (preg_match('/[^\s\p{Z}\p{C}]/u', $answer)) $answers[$id] = $answer;
        }
        abort_unless($answers, 422, 'اكتب إجابة واحدة على الأقل.');
        abort_if(array_diff_key(array_filter($expected), $answers), 422, 'أكمل الإجابات المطلوبة قبل الإرسال.');
        return $answers;
    }
}
