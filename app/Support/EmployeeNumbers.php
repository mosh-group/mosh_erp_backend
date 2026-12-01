<?php

namespace App\Support;

use App\Models\{Employee, ZktecoEmployeeMapping};
use App\Services\R29\Rules;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class EmployeeNumbers
{
    public static function apply(?array $old, array &$data): void
    {
        if ($old) {
            $number = $old['employeeNo'] ?? null;
            if ($number !== null && $number !== '') {
                BusinessRules::need(($data['employeeNo'] ?? null) === $number, 'رقم الموظف ثابت بعد إنشاء الملف.');
            } elseif (array_key_exists('employeeNo', $old)) {
                $data['employeeNo'] = $number;
            } else {
                unset($data['employeeNo']);
            }
            if (empty($old['zktecoSameAsEmployeeNo'])) {
                unset($data['zktecoSameAsEmployeeNo']);
                return;
            }
        } else {
            Validator::make($data, [
                'employeeNo' => 'nullable|string|max:100',
                'zktecoEnrollmentNumber' => 'nullable|string|max:100',
            ])->validate();

            $requested = trim((string) ($data['employeeNo'] ?? ''));
            // Older callers can still supply an existing terminal ID on initial enrollment.
            if ($requested === '' && Rules::mode($data) === 'fingerprint') {
                $requested = trim((string) ($data['zktecoEnrollmentNumber'] ?? ''));
            }
            $data['employeeNo'] = self::reserve($requested);
        }
        $data['zktecoSameAsEmployeeNo'] = true;
        $data['zktecoEnrollmentNumber'] = Rules::mode($data) === 'fingerprint' ? $data['employeeNo'] : '';
    }

    private static function normalize(mixed $value): ?string
    {
        $text = strtr(trim((string) $value), [
            '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
            '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
        ]);
        if (!preg_match('/^(?:EMP[-\/])?([0-9]+)$/iD', $text, $matches)) return null;

        $number = ltrim($matches[1], '0');
        return $number !== '' && strlen($number) <= 12 ? $number : null;
    }

    private static function reserve(string $requested): string
    {
        $number = self::normalize($requested);
        if ($requested !== '' && $number === null) {
            throw ValidationException::withMessages(['employeeNo'=>'أدخل رقم موظف صحيحاً من 1 إلى 12 خانة.']);
        }

        // Employee creation is serialized by the enclosing business transaction.
        // Previous numbers and device mappings keep their original stored values.
        $maximum = 0;
        $used = [];
        foreach (Employee::query()->select(['id', 'data'])->cursor() as $employee) {
            $current = self::normalize($employee->data['employeeNo'] ?? '');
            if ($current !== null) {
                $maximum = max($maximum, (int) $current);
                $used[$current] = true;
            }
            if (preg_match('/^EMP\/([0-9]{1,12})$/iD', (string) $employee->id, $match)) {
                $maximum = max($maximum, (int) $match[1]);
            }
            $enrollment = self::normalize($employee->data['zktecoEnrollmentNumber'] ?? '');
            if ($enrollment !== null) $used[$enrollment] = true;
        }
        foreach (ZktecoEmployeeMapping::query()->distinct()->pluck('enrollment_number') as $enrollment) {
            $existing = self::normalize($enrollment);
            if ($existing !== null) $used[$existing] = true;
        }

        if ($number !== null) {
            if (isset($used[$number])) {
                throw ValidationException::withMessages(['employeeNo'=>'رقم الموظف أو البصمة مستخدم مسبقاً.']);
            }
            return $number;
        }

        $candidate = $maximum+1;
        while (isset($used[$candidate])) $candidate++;
        if ($candidate > 999999999999) {
            throw ValidationException::withMessages(['employeeNo'=>'أدخل رقم موظف صحيحاً من 1 إلى 12 خانة.']);
        }
        return (string) $candidate;
    }
}
