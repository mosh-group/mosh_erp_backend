<?php

namespace App\Support;

use App\Models\{Setting, User};
use Illuminate\Support\Str;

/**
 * One on-site switch and at most one reserved job per worker. Reservation,
 * departure and return use the same transaction lock as the parent request.
 * Driver reports and mileage stay out of requester-facing activity and alerts.
 */
final class OperationsDispatch
{
    public const SERVICES = ['driver', 'maintenance', 'services', 'transport'];
    private const CONFIG = '_ops_dispatch_config';
    public const HISTORY = '_ops_dispatch_history_';

    private static function config(): array
    {
        return Setting::memoizedRead(self::CONFIG, fn()=>R19Store::get(self::CONFIG) ?? ['workers'=>[], 'vehicles'=>[], '_version'=>0]);
    }

    private static function workerKey(string $id): string
    {
        return '_ops_dispatch_worker_'.hash('sha256', $id);
    }

    private static function carKey(string $name): string
    {
        return '_ops_dispatch_car_'.hash('sha256', mb_strtolower(preg_replace('/\s+/u', '', $name)));
    }

    private static function slot(string $id): array
    {
        return R19Store::get(self::workerKey($id)) ?? ['inside'=>false, 'job'=>null, '_version'=>0];
    }

    private static function ownsSlot(User $worker, array $slot): bool
    {
        // An account can later be linked to another employee. That person
        // must check in again and cannot read or act on the previous job.
        $bound = $slot['employeeId'] ?? $slot['job']['workerEmployeeId']
            ?? self::config()['workers'][$worker->id]['employeeId'] ?? $worker->employee_id;
        return (string) $bound === (string) $worker->employee_id;
    }

    private static function eligible(User $account): bool
    {
        return $account->active && !$account->must_change && $account->employee_id
            && DepartmentManagers::eligibleEmployee($account->employee)
            && empty($account->employee->data['deletedAt'])
            && User::departmentApp(AccountAccess::department($account)) === 'logistics';
    }

    private static function specialty(User $actor, array $config): ?string
    {
        $worker = $config['workers'][$actor->id] ?? null;
        return $worker && $worker['employeeId'] === (string) $actor->employee_id && self::eligible($actor)
            ? $worker['specialty'] : null;
    }

    public static function worker(User $actor): bool
    {
        // Specialty is now a property of the assignment. A logistics employee
        // may check in without a manager having to register a specialty first.
        return self::eligible($actor);
    }

    public static function workerOnly(User $actor): bool
    {
        // Preserve the old separation between configured field staff and the
        // department's intake queue when upgrading existing installations.
        return self::specialty($actor, self::config()) !== null;
    }

    public static function sharedFiles(array $request): array
    {
        $dispatch = $request['dispatch'] ?? [];
        return array_values(array_filter($request['files'] ?? [], fn ($f) =>
            !empty($dispatch[!empty($f['voice']) ? 'shareVoice' : 'shareFiles'])));
    }

    private static function availableAccounts(): array
    {
        return User::with('employee')->where('active', true)->where('must_change', false)
            ->whereNotNull('employee_id')->orderBy('name')->get()
            ->filter(fn (User $user) => self::eligible($user))->keyBy('id')->all();
    }

    private static function coordinator(User $actor, string $id): array
    {
        $record = OperationsRequests::get($id);
        $open = $record['status'] === 'new';
        abort_unless($record['type'] === 'logistics' && (OperationsRequests::manager($actor, 'logistics')
            || (($open || $record['ownerId'] === (string) $actor->id) && OperationsRequests::member($actor, 'logistics'))), 403);
        abort_unless($open || $record['status'] === 'active', 409, 'أُغلق الطلب.');
        return $record;
    }

    private static function fleet(array $config, bool $manager, ?array $driverJob = null): array
    {
        $keys = array_map(self::carKey(...), $config['vehicles']);
        $cars = Setting::whereIn('id', $keys)->get()->keyBy('id');
        $out = [];
        foreach ($config['vehicles'] as $index => $name) {
            $doc = $cars->get($keys[$index]);
            $car = $doc?->value ?? [];
            $reserved = !empty($car['reserved']);
            $away = !$reserved && !empty($car['workerId']);
            $disabled = !empty($car['disabled']);
            $item = ['name'=>$name, 'reading'=>$car['reading'] ?? null];
            if ($driverJob) {
                // Older clients may still have an unassigned vehicle on a job.
                $assigned = $driverJob['vehicle'] ?? '';
                if ($disabled || $away || ($assigned !== '' && $assigned !== $name)
                    || ($reserved && ($car['id'] ?? '') !== $driverJob['id'])) continue;
                $out[] = $item;
                continue;
            }
            $out[] = $item + compact('reserved', 'away', 'disabled') + [
                'version'=>$doc?->version ?? 0,
                'driver'=>$manager ? ($car['workerName'] ?? '') : '', 'destination'=>$manager ? ($car['destination'] ?? '') : '',
                'reason'=>$manager ? ($car['reason'] ?? '') : '', 'disabledAt'=>$car['disabledAt'] ?? null,
            ];
        }
        return $out;
    }

    private static function roster(array $config, bool $manager): array
    {
        $candidates = self::availableAccounts();
        $keys = array_map(self::workerKey(...), array_map('strval', array_keys($candidates)));
        $slots = Setting::whereIn('id', $keys)->get()->keyBy('id');
        $workers = [];
        foreach ($candidates as $candidate) {
            $slot = $slots->get(self::workerKey((string) $candidate->id))?->value ?? [];
            $job = $slot['job'] ?? null;
            $workers[] = ['id'=>(string) $candidate->id, 'name'=>$candidate->name,
                'specialty'=>$job['specialty'] ?? self::specialty($candidate, $config),
                'inside'=>!empty($slot['inside']) && self::ownsSlot($candidate, $slot), 'busy'=>(bool) $job, 'startedAt'=>$job['startedAt'] ?? null,
                'pausedAt'=>$job['pausedAt'] ?? null, 'pausedSeconds'=>$job['pausedSeconds'] ?? 0];
        }
        return ['workers'=>$workers, 'vehicles'=>self::fleet($config, $manager)];
    }

    public static function overview(User $actor): array
    {
        abort_unless(OperationsRequests::manager($actor, 'logistics'), 403);
        return self::roster(self::config(), true);
    }

    public static function state(User $actor, string $mode, string $id): array
    {
        $config = self::config();
        if ($mode === 'worker') {
            abort_unless(self::eligible($actor), 403);
            $slot = self::slot((string) $actor->id);
            $job = $slot['job'];
            if (!self::ownsSlot($actor, $slot)) {
                abort_if($job, 403);
                $slot['inside'] = false;
            }
            if ($job) {
                $row = OperationsRequests::get($job['id']);
                abort_unless(($row['workerId'] ?? '') === (string) $actor->id && empty($row['pendingConfirmation']), 409);
                $job['details'] ??= $row['details'];
                $job['due'] = $row['due'];
                $job['files'] = self::sharedFiles($row);
            }
            $specialty = $job['specialty'] ?? 'services';
            return ['specialty'=>$specialty, 'job'=>$job, 'inside'=>$slot['inside'], 'version'=>$slot['_version'],
                'vehicles'=>($specialty === 'driver' && !$job['startedAt']) ? self::fleet($config, false, $job) : []];
        }
        if ($mode === 'settings') return ['version'=>$config['_version']] + self::overview($actor);

        if ($id === '') {
            abort_unless(OperationsRequests::member($actor, 'logistics'), 403);
            $row = ['id'=>'', '_version'=>0, 'creatorName'=>$actor->name, 'department'=>AccountAccess::department($actor)];
        } else {
            $row = self::coordinator($actor, $id);
        }

        $job = $row['dispatch'] ?? null;
        if (!$job && !empty($row['workerId'])) {
            $previous = self::slot($row['workerId'])['job'];
            if (($previous['id'] ?? null) === $id) $job = $previous;
        }
        return ['id'=>$id, 'version'=>$row['_version'], 'title'=>$row['title'] ?? '', 'details'=>$row['details'] ?? '',
            'creatorName'=>$row['creatorName'], 'department'=>$row['department'] ?? '',
            'requestNo'=>$row['requestNo'] ?? '', 'taskNo'=>$row['taskNo'] ?? '',
            'files'=>$row['files'] ?? [], 'destination'=>$row['destination'] ?? '',
            'due'=>($row['due'] ?? '') ?: ($row['neededDate'] ?? ''), 'time'=>$row['neededTime'] ?? '',
            'job'=>$job] + self::roster($config, OperationsRequests::manager($actor, 'logistics'));
    }

    private static function checkVersion(array $doc, array $input): void
    {
        abort_unless((int) $input['version'] === $doc['_version'], 409, 'تغيّرت البيانات. حدّث اللوحة وأعد المحاولة.');
    }

    private static function configure(User $actor, array $input): void
    {
        abort_unless(OperationsRequests::manager($actor, 'logistics'), 403);
        $old = self::config();
        self::checkVersion($old, $input);
        $workers = $old['workers'];
        if (isset($input['workers'])) {
            $workers = self::legacyRoster($input['workers'], $old['workers']);
        }
        $vehicles = $input['vehicles'];
        $keys = array_map(self::carKey(...), $vehicles);
        abort_if(count(array_unique($keys)) !== count($keys), 422, 'أدخل اسماً ورقماً مميزاً لكل سيارة.');
        foreach (array_diff($old['vehicles'], $vehicles) as $name) {
            $car = R19Store::get(self::carKey($name));
            abort_if(!empty($car['workerId']) || !empty($car['disabled']), 409, 'لا يمكن حذف سيارة محجوزة أو متوقفة عن الخدمة.');
        }
        R19Store::put(self::CONFIG, compact('workers', 'vehicles'), $old['_version']);
    }

    private static function legacyRoster(array $input, array $old): array
    {
        $candidates = self::availableAccounts();
        $workers = [];
        $linked = [];
        foreach ($input as $member) {
            $account = $candidates[$member['id']] ?? null;
            abort_unless($account && !isset($linked[$account->employee_id]), 422, 'اختر حساباً فعالاً واحداً لكل موظف لوجستيات.');
            $linked[$account->employee_id] = true;
            $workers[$member['id']] = ['employeeId'=>(string) $account->employee_id, 'specialty'=>$member['specialty']];
        }
        foreach ($old as $id => $worker) {
            if (($workers[$id] ?? null) === $worker) continue;
            $slot = self::slot((string) $id);
            abort_if($slot['job'], 409, 'لا يمكن تغيير اختصاص منفّذ لديه طلب لم ينتهِ.');
        }
        return $workers;
    }

    private static function vehicle(string $name): array
    {
        abort_unless(in_array($name, self::config()['vehicles'], true), 422, 'اختر السيارة من القائمة.');
        return R19Store::get(self::carKey($name)) ?? ['_version'=>0];
    }

    private static function vehicleStatus(User $actor, array $input): void
    {
        abort_unless(OperationsRequests::manager($actor, 'logistics'), 403);
        $name = $input['vehicle'];
        $car = self::vehicle($name);
        self::checkVersion($car, $input);
        abort_if(!empty($car['workerId']), 409, 'السيارة في مشوار أو محجوزة. لا يمكن تغيير حالتها الآن.');
        abort_if(!empty($car['disabled']) === $input['disabled'], 409, 'الحالة مطبّقة مسبقاً.');
        $next = ['reading'=>$car['reading'] ?? null];
        $now = now();
        if ($input['disabled']) {
            $reason = Str::trim($input['reason'] ?? '');
            abort_if($reason === '', 422, 'حدّد سبب إيقاف السيارة.');
            if (!empty($input['id'])) {
                $r = OperationsRequests::get($input['id']);
                abort_unless($r['type'] === 'logistics' && ($r['dispatch']['vehicle'] ?? '') === $name
                    && !empty($r['dispatch']['endedAt']), 422, 'المشوار لا يخص هذه السيارة.');
                $next += ['id'=>$r['id'], 'requestNo'=>$r['requestNo']];
            }
            $next += ['disabled'=>true, 'reason'=>$reason, 'disabledAt'=>$now->toIso8601String(),
                'disabledByName'=>$actor->name, 'disabledBy'=>(string) $actor->id];
        } else {
            $history = array_intersect_key($car, array_flip(['id','requestNo','reason','disabledAt','disabledBy','disabledByName']));
            $history += ['kind'=>'downtime','vehicle'=>$name, 'restoredByName'=>$actor->name, 'restoredBy'=>(string) $actor->id,
                'restoredAt'=>$now->toIso8601String(), 'seconds'=>max(0,$now->timestamp - strtotime($car['disabledAt']))];
            R19Store::put(self::HISTORY.(string) Str::ulid(), $history, 0);
        }
        R19Store::put(self::carKey($name), $next, $car['_version']);
    }

    private static function release(User $actor, array $input): void
    {
        $r = self::coordinator($actor, $input['id']);
        self::checkVersion($r, $input);
        $id = $r['workerId'] ?? '';
        abort_unless($id !== '' && empty($r['pendingConfirmation']), 409);
        $slot = self::slot($id);
        $job = $slot['job'];
        abort_unless(($job['id'] ?? null) === $r['id'] && !$job['startedAt'], 409,
            'لا يمكن إلغاء التعيين بعد بدء التنفيذ.');
        if (!empty($job['vehicle'])) {
            $car = self::vehicle($job['vehicle']);
            self::checkReservation($job, $car);
            R19Store::put(self::carKey($job['vehicle']), ['reading'=>$car['reading'] ?? null], $car['_version']);
        }
        $slot['job'] = null;
        R19Store::put(self::workerKey($id), $slot, $slot['_version']);
        unset($r['dispatch']);
        $r['workerId'] = $r['workerName'] = '';
        $r['stage'] = 'بانتظار تعيين منفّذ';
        $r['lastUpdate'] = 'تم إلغاء تعيين المنفّذ قبل بدء التنفيذ.';
        $saved = OperationsRequests::store($actor, $r, $r['lastUpdate'], [$r['creatorId']]);
        if ($id !== $r['creatorId']) R19Notifications::operation($actor, $id, $saved, '', released:true);
    }

    private static function assign(User $actor, array $input): string
    {
        $r = OperationsRequests::prepareDispatch($actor, $input);
        abort_if(!empty($r['workerId']) || !empty($r['pendingConfirmation']), 409, 'الطلب مسند مسبقاً.');
        $worker = User::findOrFail($input['workerId']);
        abort_unless(self::eligible($worker), 422, 'اختر موظفاً من قسم الخدمات الإدارية.');
        $id = (string) $worker->id;
        $slot = self::slot($id);
        abort_unless($slot['inside'] && !$slot['job'] && self::ownsSlot($worker, $slot), 409, 'الموظف غير متوفر حالياً.');
        $specialty = $input['specialty'];
        $r['workerId'] = $id;
        $r['workerName'] = $worker->name;
        $r['stage'] = $specialty === 'driver' ? 'بانتظار الانطلاق' : 'بانتظار بدء التنفيذ';
        $job = [
            'id'=>$r['id'], 'requestNo'=>$r['requestNo'], 'title'=>$r['title'], 'creatorName'=>$r['creatorName'],
            'taskNo'=>$r['taskNo'] ?? '', 'taskId'=>$r['taskId'] ?? '',
            'ownerId'=>$r['ownerId'], 'assignedBy'=>(string) $actor->id, 'assignedByName'=>$actor->name,
            'workerId'=>$id, 'workerEmployeeId'=>(string) $worker->employee_id, 'workerName'=>$worker->name, 'specialty'=>$specialty,
            // A cleared field is intentional. Only older clients omit these fields.
            'destination'=>array_key_exists('destination',$input) ? ($input['destination'] ?? '') : ($r['destination'] ?? ''),
            'time'=>array_key_exists('time',$input) ? ($input['time'] ?? '') : ($r['neededTime'] ?? ''),
            'due'=>$r['due'],
            'details'=>Str::trim(array_key_exists('details',$input) ? ($input['details'] ?? '') : ($r['details'] ?? '')),
            'shareFiles'=>$input['shareFiles'] ?? false, 'shareVoice'=>$input['shareVoice'] ?? false,
            'assignedAt'=>now()->toIso8601String(), 'startedAt'=>null, 'pausedAt'=>null, 'pausedSeconds'=>0,
            'pauseReason'=>'', 'pauses'=>[],
        ];
        if (!empty($r['autoTitle'])) {
            if (!$job['shareVoice']) $job['title'] = 'طلب لوجستي';
            abort_unless($job['details'] !== '' || ($job['shareVoice'] && collect($r['files'])->contains('voice', true)),
                422, 'اكتب المطلوب للمنفّذ أو أرسل له التسجيل الصوتي.');
        }
        if ($specialty === 'driver') {
            // Already accepted jobs sent by the old interface used driver selection on departure.
            $legacy = !empty($input['id']) && !array_intersect_key($input, array_flip(['details','due','shareFiles','shareVoice','vehicle']))
                && OperationsRequests::get($input['id'])['status'] === 'active';
            if (!$legacy) {
                $job['vehicle'] = $input['vehicle'] ?? '';
                $car = self::vehicle($job['vehicle']);
                self::checkAvailable($car);
                R19Store::put(self::carKey($job['vehicle']), self::trip($job, $car['reading'] ?? null, true), $car['_version']);
            }
        } else {
            abort_if(!empty($input['vehicle']), 422, 'تخصيص السيارة يتطلب اختيار مشوار.');
        }
        $r['dispatch'] = $slot['job'] = $job;
        R19Store::put(self::workerKey($id), $slot, $slot['_version']);
        $r['lastUpdate'] = 'تم إسناد الطلب إلى '.$worker->name;
        OperationsRequests::store($actor, $r, $r['lastUpdate'], [$id, $r['creatorId']]);
        return $r['id'];
    }

    private static function trip(array $job, ?int $reading, bool $reserved): array
    {
        return array_intersect_key($job, array_flip(['id','workerId','workerName','destination'])) + compact('reading', 'reserved');
    }

    private static function checkAvailable(array $car): void
    {
        abort_if(!empty($car['disabled']), 409, 'السيارة متوقفة عن الخدمة.');
        abort_if(!empty($car['workerId']), 409, 'السيارة محجوزة أو في مشوار.');
    }

    private static function checkReservation(array $job, array $car): void
    {
        abort_unless(!empty($car['reserved']) && empty($car['disabled']) && $car['id'] === $job['id']
            && $car['workerId'] === $job['workerId'], 409, 'تغيّر حجز السيارة.');
    }

    private static function move(array &$job, array $input): void
    {
        $out = $input['action'] === 'start';
        $name = $job['vehicle'] ?? $input['vehicle'] ?? '';
        abort_if(isset($input['vehicle']) && $input['vehicle'] !== $name, 422, 'استخدم السيارة المحددة للمشوار.');
        $car = self::vehicle($name);
        abort_unless(isset($input['reading']), 422, 'أدخل قراءة عدّاد السيارة.');
        $reading = (int) $input['reading'];
        abort_if($reading < ($car['reading'] ?? 0), 422, 'قراءة العدّاد أقل من القراءة السابقة.');
        if ($out) {
            if (isset($job['vehicle'])) self::checkReservation($job, $car);
            else self::checkAvailable($car);
            $job['vehicle'] = $name;
            $job['startReading'] = $reading;
            $saved = self::trip($job, $reading, false);
        } else {
            abort_unless(($car['id'] ?? '') === $job['id'] && $car['workerId'] === $job['workerId'] && empty($car['reserved']), 409);
            $job['endReading'] = $reading;
            $job['distance'] = $reading - $job['startReading'];
            $saved = compact('reading');
        }
        R19Store::put(self::carKey($name), $saved, $car['_version']);
    }

    private static function pauseOrResume(array &$job, array $input, int $timestamp, string $stamp): string
    {
        abort_if($job['specialty'] === 'driver', 422, 'لا يمكن تعليق المشوار.');
        abort_unless($job['startedAt'], 409, 'ابدأ التنفيذ أولاً.');
        if ($input['action'] === 'pause') {
            abort_if(!empty($job['pausedAt']), 409, 'العمل معلّق بالفعل.');
            $job['pauseReason'] = Str::trim($input['reason']);
            abort_if($job['pauseReason'] === '', 422, 'اكتب سبب التعليق.');
            $job['pausedAt'] = $stamp;
            return 'تم تعليق التنفيذ.';
        }
        abort_if(empty($job['pausedAt']), 409, 'العمل غير معلّق.');
        $duration = max(0, $timestamp - strtotime($job['pausedAt']));
        $job['pauses'][] = ['pausedAt'=>$job['pausedAt'], 'resumedAt'=>$stamp, 'reason'=>$job['pauseReason'], 'seconds'=>$duration];
        $job['pausedSeconds'] = ($job['pausedSeconds'] ?? 0) + $duration;
        $job['pausedAt'] = null;
        $job['pauseReason'] = '';
        return 'تم استئناف التنفيذ.';
    }

    private static function finish(array &$job, array $input, int $timestamp, string $stamp): void
    {
        abort_if(!empty($job['pausedAt']), 409, 'استأنف التنفيذ قبل إنهاء العمل.');
        $flags = $input['flags'] ?? [];
        if (in_array('extra', $flags, true)) {
            abort_if(empty($input['extraRoute']) || empty($input['extraBy']), 422, 'اكتب مسار المشاوير الإضافية ومن طلبها.');
            $job['extraRoute'] = $input['extraRoute'];
            $job['extraBy'] = $input['extraBy'];
        }
        $job['flags'] = $flags;
        $job['notes'] = $input['notes'] ?? '';
        $job['endedAt'] = $stamp;
        $job['waitSeconds'] ??= max(0, strtotime($job['startedAt']) - strtotime($job['assignedAt']));
        $job['pausedSeconds'] ??= 0;
        $job['seconds'] = max(0, $timestamp - strtotime($job['startedAt']) - $job['pausedSeconds']);
        $job['totalSeconds'] = max(0, $timestamp - strtotime($job['assignedAt']));
        $job['historyId'] = (string) Str::ulid();
        R19Store::put(self::HISTORY.$job['historyId'], $job, 0);
    }

    public static function recordConfirmation(array $job): void
    {
        $key = self::HISTORY.$job['historyId'];
        $entry = R19Store::get($key);
        abort_unless($entry && $entry['id'] === $job['id'] && empty($entry['confirmedAt']), 409);
        $entry += array_intersect_key($job, array_flip(['confirmedAt', 'confirmationWaitSeconds', 'confirmedBy', 'confirmedByName']));
        R19Store::put($key, $entry, $entry['_version']);
    }

    private static function workerAction(User $actor, array $input): void
    {
        abort_unless(self::eligible($actor), 403);
        $key = self::workerKey((string) $actor->id);
        $slot = self::slot((string) $actor->id);
        self::checkVersion($slot, $input);
        $action = $input['action'];
        if ($action === 'presence') {
            abort_if($slot['job'], 409, 'أنه الطلب أو اطلب إلغاء التعيين قبل مغادرة الشركة.');
            $slot['inside'] = $input['inside'];
            $slot['employeeId'] = (string) $actor->employee_id;
            R19Store::put($key, $slot, $slot['_version']);
            return;
        }
        abort_unless(self::ownsSlot($actor, $slot), 403);
        $job = $slot['job'];
        abort_unless($job && $job['id'] === $input['id'] && $slot['inside'], 409, 'لا يوجد طلب مطابق حالياً.');
        $r = OperationsRequests::get($job['id']);
        abort_unless($r['type'] === 'logistics' && $r['status'] === 'active' && empty($r['pendingConfirmation'])
            && $r['workerId'] === (string) $actor->id, 409, 'تغيّرت حالة الطلب.');
        $job['due'] = $r['due'];
        $job['workerEmployeeId'] ??= (string) $actor->employee_id;
        $driver = $job['specialty'] === 'driver';
        $now = now();
        $stamp = $now->toIso8601String();
        $recipients = [$r['ownerId']];
        if ($job['assignedBy'] !== $r['ownerId']) {
            $assigner = User::find($job['assignedBy']);
            if ($assigner && OperationsRequests::manager($assigner, 'logistics')) $recipients[] = $job['assignedBy'];
        }
        if ($action === 'pause' || $action === 'resume') {
            $text = self::pauseOrResume($job, $input, $now->timestamp, $stamp);
            $r['stage'] = $action === 'pause' ? 'معلّق' : 'قيد التنفيذ';
        } else {
            $start = $action === 'start';
            abort_if($start === (bool) $job['startedAt'], 409, 'تحقّق من بدء التنفيذ أو إنهائه.');
            if ($driver) self::move($job, $input);
            else abort_if(isset($input['vehicle']) || isset($input['reading']) || !empty($input['flags'])
                || isset($input['extraRoute']) || isset($input['extraBy']), 422, 'هذه البيانات تخص المشاوير فقط.');
            if ($start) {
                $job['startedAt'] = $stamp;
                $job['waitSeconds'] = max(0, $now->timestamp - strtotime($job['assignedAt']));
                $r['stage'] = $driver ? 'في مشوار' : 'قيد التنفيذ';
                $text = $driver ? 'انطلق السائق إلى '.$job['destination'] : 'بدأ تنفيذ الخدمة.';
                $recipients[] = $r['creatorId'];
            } else {
                self::finish($job, $input, $now->timestamp, $stamp);
                $r['pendingConfirmation'] = true;
                $r['stage'] = 'بانتظار تأكيد التنفيذ';
                $text = $driver ? 'رجع السائق إلى الشركة، بانتظار تأكيد التنفيذ.' : 'أنهى الموظف العمل، بانتظار تأكيد التنفيذ.';
            }
        }
        // Keep the original request assigned for supervisory review, but release
        // the worker and vehicle as soon as work finishes, in this transaction.
        $r['dispatch'] = $job;
        $slot['job'] = $action === 'finish' ? null : $job;
        R19Store::put($key, $slot, $slot['_version']);
        $r['lastUpdate'] = $text;
        $report = $action === 'finish' && ($job['flags'] || $job['notes'] !== '');
        if ($report) $recipients = array_diff($recipients, [$r['ownerId']]);
        $saved = OperationsRequests::store($actor, $r, $text, $recipients);
        if ($report && $r['ownerId'] !== (string) $actor->id) {
            R19Notifications::operation($actor, $r['ownerId'], $saved, $text.' توجد ملاحظات في سجل الحركة.');
        }
    }

    public static function execute(User $actor, array $input, string $tx): array
    {
        $id = $input['id'] ?? null;
        match ($input['action']) {
            'config' => self::configure($actor, $input),
            'vehicle' => self::vehicleStatus($actor, $input),
            'assign' => $id = self::assign($actor, $input),
            'release' => self::release($actor, $input),
            default => self::workerAction($actor, $input),
        };
        Audit::record($actor, 'logistics', 'operations-dispatch', $id ?? $input['vehicle'] ?? (string) $actor->id,
            $input['action'], null, null, $tx);
        return ['saved'=>true] + ($id ? ['id'=>$id] : []);
    }

    public static function history(User $actor, array $filter): array
    {
        $query = Setting::whereBetween('id', [self::HISTORY.'0', self::HISTORY.'Z']);
        if (!OperationsRequests::manager($actor, 'logistics')) {
            abort_unless(self::eligible($actor), 403);
            $query->where(fn ($q) => $q->where('value->ownerId', (string) $actor->id)
                ->orWhere(fn ($worked) => $worked->where('value->workerId', (string) $actor->id)
                    ->where(fn ($identity) => $identity->whereNull('value->workerEmployeeId')
                        ->orWhere('value->workerEmployeeId', (string) $actor->employee_id))));
        }
        if (isset($filter['before'])) $query->where('id', '<', self::HISTORY.$filter['before']);
        if (isset($filter['vehicle'])) $query->where('value->vehicle', $filter['vehicle']);
        $list = $query->orderByDesc('id')->limit(31)->get();
        return ['entries'=>$list->take(30)->pluck('value')->all(),
            'before'=>$list->count() > 30 ? substr($list[29]->id, strlen(self::HISTORY)) : null];
    }
}
