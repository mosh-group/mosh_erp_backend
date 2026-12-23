<?php

namespace App\Support;

use App\Models\{Setting, User, WorkPresence};
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Direct assignments use the employee's existing workday timer and audit trail. */
final class DirectWork
{
    private const SETTINGS = '_direct_work_settings';

    public static function department(User $actor): string
    {
        $employee = $actor->employee;
        $department = (string) ($employee?->department ?: ($employee?->data['department'] ?? ''));
        return $department === 'الخدمات الإدارية' ? 'اللوجستيات' : $department;
    }

    public static function enabled(User $actor): bool
    {
        if (!DepartmentManagers::eligibleEmployee($actor->employee) || !empty($actor->employee->data['deletedAt'])) return false;
        $department = self::department($actor);
        return in_array($department, WorkDelegations::departments(), true)
            && (Setting::valueOf(self::SETTINGS)['enabled'][$department] ?? false) === true;
    }

    public static function canConfigure(User $actor): bool
    {
        return $actor->root() && $actor->username === 'mosh_admin';
    }

    public static function listing(User $actor): array
    {
        abort_unless(self::canConfigure($actor), 403);
        $enabled = Setting::valueOf(self::SETTINGS)['enabled'] ?? [];
        return [
            'departments' => array_map(static fn ($department) => [
                'department'=>$department, 'enabled'=>($enabled[$department] ?? false) === true,
            ], WorkDelegations::departments()),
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
            $enabled = $input['enabled'];
            if ($current !== $enabled) {
                $flags[$department] = $enabled;
                R19Store::put(self::SETTINGS, ['enabled'=>$flags], $setting['_version'] ?? 0);
                Audit::record($actor, 'tasks', 'direct-work-settings', $department, 'configure',
                    ['enabled'=>$current], ['enabled'=>$enabled], $tx,
                    ($enabled ? 'تفعيل المهام الجانبية لقسم ' : 'إيقاف بدء المهام الجانبية لقسم ').$department);
            }
            return compact('department','enabled');
        });
    }

    public static function apply(User $actor, ?array $old, array &$presence, int $now): void
    {
        $worker = (string) $presence['employeeId'];
        $started = !empty($old['directWork']);
        $running = !empty($presence['directWork']);
        $details = array_key_exists('directWorkDetails', $presence);
        $startAt = $old['directWorkAt'] ?? 0;
        BusinessRules::need(!array_key_exists('directWorkAt', $presence) || $presence['directWorkAt'] === $startAt,
            'يُسجّل وقت المهمة الجانبية تلقائياً.');
        BusinessRules::need(!isset($old['employeeId']) || (string) $old['employeeId'] === $worker, 'لا يمكن تغيير صاحب سجل العمل.');
        if (!$started && !$running) {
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
                // Re-read the employee's actual department under the work-presence lock.
                BusinessRules::need(self::enabled($actor->load('employee')), 'لا يمكنك بدء مهمة جانبية جديدة لأنّ الميزة متوقفة في قسمك حالياً.');
                BusinessRules::need(in_array($old['mode'] ?? '', ['active','break'], true),
                    'ابدأ يوم العمل قبل تسجيل مهمة جانبية.');
                // Never start a second clock under an alternate presence id.
                BusinessRules::need(!WorkPresence::where('employee_id', $worker)->where('id', '!=', $presence['id'])
                    ->whereIn('data->mode', ['active','break'])->exists(), 'لديك سجل عمل آخر نشط. حدّث الصفحة.');
                TaskExecutionClock::ensureAvailable($worker);
            }
            $presence['directWorkAt'] = $started ? $startAt : $now;
            return;
        }

        $note = $presence['directWorkDetails'] ?? null;
        if (is_array($note)) {
            foreach (['description', 'assignedBy'] as $key) {
                if (is_string($note[$key] ?? null)) $note[$key] = Str::trim($note[$key]);
            }
        }
        Validator::make(['details' => $note], [
            'details' => 'required|array:description,assignedBy,billable',
            'details.description' => ['required','string','max:1000','regex:/[^\s\p{C}]/u'],
            'details.assignedBy' => ['required','string','max:160','regex:/[^\s\p{C}]/u'],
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
    }
}
