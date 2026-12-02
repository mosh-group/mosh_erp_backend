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
        unset($data['employeeNoChangedAt']);
        if (isset($old['employeeNoChangedAt'])) $data['employeeNoChangedAt'] = $old['employeeNoChangedAt'];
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
            if ($requested === '' && Rules::usesTerminal($data)) {
                $requested = trim((string) ($data['zktecoEnrollmentNumber'] ?? ''));
            }
            $data['employeeNo'] = self::reserve($requested);
        }
        $data['zktecoSameAsEmployeeNo'] = true;
        $data['zktecoEnrollmentNumber'] = Rules::usesTerminal($data) ? $data['employeeNo'] : '';
    }

    /** Called inside the versioned HR transaction while the employee row is locked. */
    public static function correct(Employee $employee, string $requested): array
    {
        $data = $employee->data;
        abort_unless(empty($data['employeeNoChangedAt']), 409, 'تم استخدام تعديل الرقم لمرة واحدة');
        $number = self::normalize($requested);
        if ($number === null) {
            throw ValidationException::withMessages(['employeeNo'=>'أدخل رقم موظف صحيحاً من 1 إلى 12 خانة.']);
        }
        if ($number === (string) ($data['employeeNo'] ?? '')) {
            throw ValidationException::withMessages(['employeeNo'=>'اختر رقماً مختلفاً عن الرقم الحالي.']);
        }
        $data['employeeNo'] = self::reserve($number, (string) $employee->id);
        if (Rules::usesTerminal($data)) {
            $data['zktecoSameAsEmployeeNo'] = true;
            $data['zktecoEnrollmentNumber'] = $data['employeeNo'];
            $data['zktecoExempt'] = false;
        }
        $data['employeeNoChangedAt'] = now()->toIso8601String();
        return $data;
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

    private static function reserve(string $requested, ?string $excludedEmployeeId = null): string
    {
        $number = self::normalize($requested);
        if ($requested !== '' && $number === null) {
            throw ValidationException::withMessages(['employeeNo'=>'أدخل رقم موظف صحيحاً من 1 إلى 12 خانة.']);
        }

        // Employee number writes are serialized by the enclosing business transaction.
        // Previous numbers and device mappings keep their original stored values.
        $maximum = 0;
        $used = [];
        foreach (Employee::query()->select(['id', 'data'])->cursor() as $employee) {
            if ((string) $employee->id === $excludedEmployeeId) continue;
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
        $mappings = ZktecoEmployeeMapping::query();
        if ($excludedEmployeeId !== null) $mappings->where('employee_id', '!=', $excludedEmployeeId);
        foreach ($mappings->distinct()->pluck('enrollment_number') as $enrollment) {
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
