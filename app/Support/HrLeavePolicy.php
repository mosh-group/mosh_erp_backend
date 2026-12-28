<?php

namespace App\Support;

use App\Models\{Setting, User};
use App\Services\R29\HrWorkflow;
use Illuminate\Support\Facades\Validator;

final class HrLeavePolicy
{
    private const HOLIDAYS = '_r19_hr_official_holidays';
    public const PAID_TYPE = 'مدفوعة';

    public static function isManager(string $employeeId): bool
    {
        return $employeeId !== '' && $employeeId === config('hr_leave.manager_employee_id');
    }

    public static function canManage(User $actor): bool
    {
        if ($actor->primaryAdmin()) return true;
        return (string) $actor->id === config('hr_leave.manager_user_id')
            && self::isManager((string) $actor->employee_id)
            && !$actor->must_change
            && R19HrAccess::hr($actor, 'edit');
    }

    public static function holidays(): array
    {
        return Setting::valueOf(self::HOLIDAYS)['holidays'] ?? [];
    }

    public static function holidayOn(string $date): ?array
    {
        foreach (self::holidays() as $holiday) {
            if ($date >= $holiday['startDate'] && $date <= $holiday['endDate']) return $holiday;
        }
        return null;
    }

    public static function addHoliday(User $actor, array $input): array
    {
        abort_unless(self::canManage($actor), 403, 'إضافة العطل الرسمية من صلاحيات مدير الموارد البشرية المحدد.');
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:150'],
            'startDate' => ['required', 'date_format:Y-m-d'],
            'endDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:startDate'],
            'requestId' => ['required', 'string'],
        ])->validate();
        return R19Store::commit($actor, 'hr:official-holiday', $data, function ($tx) use ($actor, $data) {
            abort_unless(self::canManage($actor), 403);
            abort_if($data['startDate'] < HrWorkflow::today(), 422, 'اختر عطلة من اليوم فما بعد.');
            $existing = R19Store::get(self::HOLIDAYS) ?? ['holidays' => [], '_version' => 0];
            $holidays = $existing['holidays'];
            foreach ($holidays as $holiday) {
                abort_if($data['startDate'] <= $holiday['endDate'] && $data['endDate'] >= $holiday['startDate'],
                    422, 'يوجد تاريخ متداخل مع عطلة رسمية مسجلة.');
            }
            $holiday = array_diff_key($data, ['requestId' => true]);
            $holidays[] = $holiday;
            R19Store::put(self::HOLIDAYS, ['holidays' => $holidays], $existing['_version']);
            Audit::record($actor, 'hr', 'official-holidays', $holiday['startDate'], 'create', null, $holiday, $tx);
            return $holiday;
        });
    }
}
