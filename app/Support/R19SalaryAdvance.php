<?php

namespace App\Support;

use App\Models\{Employee, HrRequest};
use App\Services\R29\Rules;

final class R19SalaryAdvance
{
    private const CURRENCIES = ['USD', 'SYP', 'EUR', 'AED', 'SAR', 'LBP', 'JOD', 'TRY', 'EGP'];

    public static function limit(Employee $employee): array
    {
        $zone = (string) config('app.timezone', 'Asia/Damascus');
        $now = now($zone);
        $month = $now->format('Y-m');
        $today = $now->toDateString();
        $monthDays = $now->daysInMonth;
        $asOf = $now->getTimestampMs();
        $person = ['id'=>(string) $employee->id, 'name'=>$employee->data['name']??'', 'department'=>$employee->department??''];
        $days = [];
        foreach ($employee->data['attendanceRecords'] ?? [] as $record) {
            $day = $record['date'] ?? $record['workDate'] ?? '';
            if (!is_string($day) || !str_starts_with($day, $month.'-') || $day > $today || !Rules::date($day)) continue;
            if (!in_array($record['status'] ?? 'approved', ['approved', 'completed'], true)) continue;
            $days[$day][] = $record;
        }
        $worked = 0;
        foreach ($days as $date => $records) {
            $row = R19Attendance::calculate($person, $date, $records, null, $asOf, $zone);
            if ($row && $row['complete'] && $row['total'] > 0) $worked++;
        }
        $salary = R19HrCompensation::monthlySalary($employee);
        $hasSalary = bccomp($salary, '0', 2) > 0;
        $maxAmount = bcdiv(bcmul($salary, (string) $worked, 2), (string) $monthDays, 2);
        $currency = strtoupper((string) ($employee->data['payrollCurrency'] ?? $employee->data['currency'] ?? 'SYP'));
        if (!in_array($currency, self::CURRENCIES, true)) $currency = 'SYP';
        $alreadyRequested = HrRequest::where('employee_id', (string) $employee->id)
            ->where('data->type', 'advance')->get(['data', 'created_at'])
            ->contains(fn (HrRequest $request) => str_starts_with(
                $request->data['createdDate'] ?? $request->created_at?->setTimezone($zone)->format('Y-m-d') ?? '', $month.'-'));
        return ['month'=>$month, 'monthDays'=>$monthDays, 'workedDays'=>$worked, 'hasSalary'=>$hasSalary,
            'maxAmount'=>$maxAmount, 'currency'=>$currency, 'alreadyRequested'=>$alreadyRequested];
    }

    public static function enforce(Employee $employee, array $request): void
    {
        abort_unless(R19HrAccess::activeEmployee($employee) && empty($employee->data['archivedAt']), 422, 'ملف الموظف غير نشط.');
        $limit = self::limit($employee);
        abort_if($limit['alreadyRequested'], 422, 'قدّمت طلب سلفة لهذا الشهر. يسمح بطلب واحد بالشهر.');
        abort_unless($limit['hasSalary'], 422, 'اطلب من الموارد البشرية تسجيل راتبك الشهري.');
        abort_unless($limit['currency'] === $request['currency'], 422, 'عملة السلفة يجب أن تطابق عملة الراتب.');
        abort_if(bccomp((string) $request['amount'], $limit['maxAmount'], 2) > 0, 422, 'المبلغ يتجاوز حد السلفة حسب أيام حضورك.');
    }
}
