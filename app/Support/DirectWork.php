<?php

namespace App\Support;

use App\Models\{Employee, Setting, User, WorkPresence};
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\{Arr, Str};

/** Direct assignments use the employee's existing workday timer and audit trail. */
final class DirectWork
{
    private const SETTINGS = '_direct_work_settings';
    private const START_FIELDS = ['directWorkTitle', 'directWorkAssignedBy', 'directWorkBillable'];
    private const SHORT_TEXT = ['required','string','max:160','regex:/[^\s\p{C}]/u'];
    public const POLICIES = ['default', 'allow', 'deny'];

    public static function department(User $actor): string
    {
        return self::employeeDepartment($actor->employee);
    }

    private static function employeeDepartment(?Employee $employee): string
    {
        $department = (string) ($employee?->department ?: ($employee?->data['department'] ?? ''));
        return $department === 'الخدمات الإدارية' ? 'اللوجستيات' : $department;
    }

    private static function eligible(?Employee $employee): bool
    {
        return DepartmentManagers::eligibleEmployee($employee) && empty($employee->data['deletedAt']);
    }

    public static function enabled(User $actor): bool
    {
        if (!self::eligible($actor->employee)) return false;
        $department = self::department($actor);
        if (!in_array($department, WorkDelegations::departments(), true)) return false;
        $setting = Setting::valueOf(self::SETTINGS);
        // An exception only applies while the employee belongs to the department that granted it.
        return match ($setting['overrides'][$department][$actor->employee->id] ?? 'default') {
            'allow' => true,
            'default' => ($setting['enabled'][$department] ?? false) === true,
            default => false,
        };
    }

    public static function canConfigure(User $actor): bool
    {
        return $actor->root() && $actor->username === 'mosh_admin';
    }

    public static function listing(User $actor): array
    {
        abort_unless(self::canConfigure($actor), 403);
        $setting = Setting::valueOf(self::SETTINGS);
        $departments = WorkDelegations::departments();
        $employees = [];
        foreach (Employee::select(['id', 'data', 'department'])->orderBy('id')->cursor() as $employee) {
            $department = self::employeeDepartment($employee);
            if (!self::eligible($employee) || !in_array($department, $departments, true)) continue;
            $employees[] = [
                'id' => (string) $employee->id,
                'name' => (string) ($employee->data['name'] ?? ''),
                'employeeNo' => (string) ($employee->data['employeeNo'] ?? ''),
                'department' => $department,
                'policy' => $setting['overrides'][$department][$employee->id] ?? 'default',
            ];
        }
        return [
            'departments' => array_map(static fn ($department) => [
                'department'=>$department, 'enabled'=>($setting['enabled'][$department] ?? false) === true,
            ], $departments),
            'employees' => $employees,
            'directWorkEnabled'=>self::enabled($actor),
        ];
    }

    public static function configure(User $actor, array $input): void
    {
        R19Store::commit($actor, 'direct-work-settings', $input, function (string $tx) use ($actor, $input) {
            // R19Store refreshed the account after acquiring the business lock.
            abort_unless(self::canConfigure($actor), 403);
            $setting = R19Store::get(self::SETTINGS);
            $department = $input['department'];
            $flags = $setting['enabled'] ?? [];
            $current = ($flags[$department] ?? false) === true;
            abort_unless($current === $input['expectedEnabled'], 409, 'تغيّر إعداد المهام الجانبية. حدّث الصفحة ثم حاول مجدداً.');
            if (isset($input['employeeId'])) {
                $employeeId = $input['employeeId'];
                $employee = Employee::find($employeeId);
                abort_unless(self::eligible($employee) && (string) $employee->id === $employeeId
                    && self::employeeDepartment($employee) === $department, 409, 'تغيّر الموظف أو قسمه. حدّث القائمة.');
                $old = $setting['overrides'][$department][$employeeId] ?? 'default';
                abort_unless($old === $input['expectedPolicy'], 409, 'تغيّرت صلاحية الموظف. حدّث القائمة.');
                $policy = $input['policy'];
                if ($old !== $policy) {
                    if ($policy === 'default') unset($setting['overrides'][$department][$employeeId]);
                    else $setting['overrides'][$department][$employeeId] = $policy;
                    R19Store::put(self::SETTINGS, $setting, $setting['_version'] ?? 0);
                    Audit::record($actor, 'tasks', 'direct-work-settings', $employeeId, 'configure-employee',
                        ['department'=>$department, 'policy'=>$old], compact('department','policy'), $tx,
                        'تعديل صلاحية بدء المهام الجانبية للموظف');
                }
                return compact('department','employeeId','policy');
            }
            $enabled = $input['enabled'];
            if ($current !== $enabled) {
                $flags[$department] = $enabled;
                $setting['enabled'] = $flags;
                R19Store::put(self::SETTINGS, $setting, $setting['_version'] ?? 0);
                Audit::record($actor, 'tasks', 'direct-work-settings', $department, 'configure',
                    ['enabled'=>$current], ['enabled'=>$enabled], $tx,
                    ($enabled ? 'تفعيل المهام الجانبية لقسم ' : 'إيقاف بدء المهام الجانبية لقسم ').$department);
            }
            return compact('department','enabled');
        });
    }

    /** Only the break command can persist breakSlots. It is never an input field. */
    public static function held(?array $presence): bool
    {
        return ($presence['mode'] ?? '') === 'break' && is_array($presence['breakSlots'] ?? null)
            && in_array(WorkSlots::DIRECT, $presence['breakSlots'], true);
    }

    private static function validateStartFields(array &$presence): void
    {
        $rules = ['directWorkTitle' => self::SHORT_TEXT];
        // Legacy clients send neither field and supply both in the closing note.
        if (array_key_exists('directWorkAssignedBy', $presence) || array_key_exists('directWorkBillable', $presence)) {
            $rules['directWorkAssignedBy'] = self::SHORT_TEXT;
            $rules['directWorkBillable'] = 'required|boolean:strict';
        }
        foreach (['directWorkTitle', 'directWorkAssignedBy'] as $key) {
            if (is_string($presence[$key] ?? null)) $presence[$key] = Str::trim($presence[$key]);
        }
        Validator::make($presence, $rules, [
            'directWorkTitle.*'=>'اكتب وصفاً للمهمة الجانبية بما لا يتجاوز 160 حرفاً.',
            'directWorkAssignedBy.*'=>'اكتب اسم من كلّفك بالعمل بما لا يتجاوز 160 حرفاً.',
            'directWorkBillable.*'=>'حدّد هل يحتاج هذا العمل إلى فوترة.',
        ])->validate();
    }

    public static function apply(User $actor, ?array $old, array &$presence, int $now): void
    {
        $worker = (string) $presence['employeeId'];
        $started = !empty($old['directWork']);
        $held = self::held($old);
        $running = !empty($presence['directWork']);
        $details = array_key_exists('directWorkDetails', $presence);
        $startAt = $old['directWorkAt'] ?? 0;
        $startFields = Arr::only($presence, self::START_FIELDS);
        if ($started || $held) {
            BusinessRules::need($startFields === Arr::only($old, self::START_FIELDS),
                'لا يمكن تغيير بيانات المهمة الجانبية بعد بدئها.');
        } elseif ($startFields) {
            BusinessRules::need($running, 'أدخل بيانات المهمة الجانبية عند بدئها فقط.');
        }
        BusinessRules::need(!array_key_exists('directWorkAt', $presence) || $presence['directWorkAt'] === $startAt,
            'يُسجّل وقت المهمة الجانبية تلقائياً.');
        BusinessRules::need(!isset($old['employeeId']) || (string) $old['employeeId'] === $worker, 'لا يمكن تغيير صاحب سجل العمل.');
        if (self::held($presence)) {
            // Freeze this interval once. Do not bill it or ask for a closing
            // note until the employee actually finishes the side assignment.
            abort_unless(RecordAccess::own($actor, $presence), 403);
            BusinessRules::need($started && !$running && !$details && $startAt > 0 && $startAt <= $now,
                'تعذّر إيقاف المهمة الجانبية مؤقتاً. حدّث اللوحة.');
            $presence['directWorkFirstAt'] = $old['directWorkFirstAt'] ?? $startAt;
            $presence['directWorkElapsedMs'] = ($old['directWorkElapsedMs'] ?? 0) + ($now - $startAt);
            $presence['directWorkAt'] = 0;
            return;
        }
        if ($held) {
            $resume = $running && is_array($presence['workOrder'] ?? null)
                && in_array(WorkSlots::DIRECT, $presence['workOrder'], true);
            BusinessRules::need($resume || (!$running && $presence['mode'] === 'off'),
                'أنهِ الاستراحة لاستئناف المهمة الجانبية أو سجّل تفاصيلها عند إنهاء الدوام.');
        }
        if (!$started && !$held && !$running) {
            BusinessRules::need(!$details, 'لا توجد مهمة جانبية قيد التنفيذ.');
            if (($old['mode'] ?? 'off') === 'off' && $presence['mode'] !== 'off') {
                BusinessRules::need(!WorkPresence::where('employee_id', $worker)->where('data->directWork', true)->exists(),
                    'لديك مهمة جانبية قيد التنفيذ. حدّث الصفحة لإنهائها.');
            }
            return;
        }

        abort_unless(RecordAccess::own($actor, $presence), 403, 'تسجيل المهمة الجانبية متاح لصاحب السجل فقط.');
        $presence['directWork'] = $running;
        if ($running) {
            BusinessRules::need($presence['mode'] === 'active' && empty($presence['noWork']) && !$details,
                'أنهِ المهمة الجانبية وسجّل تفاصيلها قبل تغيير حالة العمل.');
            if (!$started) {
                // Losing permission to start new work must not strand a held assignment.
                BusinessRules::need($held || self::enabled($actor->load('employee')), 'لا يمكنك بدء مهمة جانبية جديدة لأنّ الميزة غير مفعّلة لحسابك حالياً.');
                BusinessRules::need(in_array($old['mode'] ?? '', ['active','break'], true),
                    'ابدأ يوم العمل قبل تسجيل مهمة جانبية.');
                // Never start a second clock under an alternate presence id.
                BusinessRules::need(!WorkPresence::where('employee_id', $worker)->where('id', '!=', $presence['id'])
                    ->whereIn('data->mode', ['active','break'])->exists(), 'لديك سجل عمل آخر نشط. حدّث الصفحة.');
                $parallel = array_key_exists('workOrder', $presence);
                if (!$held && ($parallel || $startFields)) self::validateStartFields($presence);
                WorkSlots::checkStart($worker, null, $parallel);
            }
            $presence['directWorkAt'] = $started ? $startAt : $now;
            return;
        }

        $note = $presence['directWorkDetails'] ?? null;
        if (is_array($note)) {
            foreach (['description', 'assignedBy'] as $key) {
                if (is_string($note[$key] ?? null)) $note[$key] = Str::trim($note[$key]);
            }
            if (isset($old['directWorkAssignedBy'], $old['directWorkBillable'])) {
                // A client may echo the saved answers, but cannot change them at close.
                $saved = ['assignedBy'=>$old['directWorkAssignedBy'], 'billable'=>$old['directWorkBillable']];
                foreach ($saved as $key => $value) {
                    BusinessRules::need(!array_key_exists($key, $note) || $note[$key] === $value,
                        'لا يمكن تغيير بيانات التكليف والفوترة عند إنهاء المهمة الجانبية.');
                    $note[$key] = $value;
                }
            }
        }
        Validator::make(['details' => $note], [
            'details' => 'required|array:description,assignedBy,billable',
            'details.description' => ['required','string','max:1000','regex:/[^\s\p{C}]/u'],
            'details.assignedBy' => self::SHORT_TEXT,
            'details.billable' => 'required|boolean:strict',
        ], [
            'details.required' => 'سجّل تفاصيل المهمة الجانبية قبل إنهائها.',
            'details.array' => 'تحقّق من حقول المهمة الجانبية.',
            'details.description.*' => 'اكتب ما أنجزته بما لا يتجاوز 1000 حرف.',
            'details.assignedBy.*' => 'اكتب اسم من كلّفك بالعمل بما لا يتجاوز 160 حرفاً.',
            'details.billable.*' => 'حدّد هل يحتاج هذا العمل إلى فوترة.',
        ])->validate();
        $presence['directWorkDetails'] = $note;
        $presence['directWorkAt'] = 0;
        Arr::forget($presence, self::START_FIELDS);
        unset($presence['directWorkFirstAt'], $presence['directWorkElapsedMs']);
    }
}
