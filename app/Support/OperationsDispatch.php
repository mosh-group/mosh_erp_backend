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
    private const HISTORY = '_ops_dispatch_history_';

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
        return self::specialty($actor, self::config()) !== null;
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
        abort_unless($record['type'] === 'logistics' && (OperationsRequests::manager($actor, 'logistics')
            || ($record['ownerId'] === (string) $actor->id && self::eligible($actor) && $actor->allows('logistics', 'view'))), 403);
        abort_unless($record['status'] === 'active', 409, 'استلم الطلب قبل تعيين منفذ.');
        return $record;
    }

    private static function fleet(array $config, bool $includeBusy): array
    {
        $keys = array_map(self::carKey(...), $config['vehicles']);
        $cars = Setting::whereIn('id', $keys)->get()->keyBy('id');
        $out = [];
        foreach ($config['vehicles'] as $index => $name) {
            $car = $cars->get($keys[$index])?->value ?? [];
            $away = !empty($car['workerId']);
            if ($away && !$includeBusy) continue;
            $out[] = ['name'=>$name, 'reading'=>$car['reading'] ?? null, 'away'=>$away,
                'driver'=>$car['workerName'] ?? '', 'destination'=>$car['destination'] ?? ''];
        }
        return $out;
    }

    public static function state(User $actor, string $mode, string $id): array
    {
        $config = self::config();
        if ($mode === 'worker') {
            $specialty = self::specialty($actor, $config);
            abort_unless($specialty, 403);
            $slot = self::slot((string) $actor->id);
            $job = $slot['job'];
            if ($job) {
                $row = OperationsRequests::get($job['id']);
                abort_unless(($row['workerId'] ?? '') === (string) $actor->id, 409);
                $job['details'] = $row['details'];
                $job['due'] = $row['due'] ?: ($row['neededDate'] ?? '');
            }
            return ['specialty'=>$specialty, 'job'=>$job, 'inside'=>$slot['inside'], 'version'=>$slot['_version'],
                'vehicles'=>($specialty === 'driver' && $job && !$job['startedAt']) ? self::fleet($config, false) : []];
        }

        $manage = $mode === 'settings';
        if ($manage) abort_unless(OperationsRequests::manager($actor, 'logistics'), 403);
        $row = $manage ? null : self::coordinator($actor, $id);
        $candidates = self::availableAccounts();
        $keys = array_map(self::workerKey(...), array_map('strval', array_keys($candidates)));
        $slots = Setting::whereIn('id', $keys)->get()->keyBy('id');
        $workers = [];
        foreach ($candidates as $candidate) {
            $specialty = self::specialty($candidate, $config);
            if (!$manage && !$specialty) continue;
            $slot = $slots->get(self::workerKey((string) $candidate->id))?->value;
            $job = $slot['job'] ?? null;
            $workers[] = ['id'=>(string) $candidate->id, 'name'=>$candidate->name, 'specialty'=>$specialty,
                'inside'=>$slot['inside'] ?? false, 'busy'=>(bool) $job, 'startedAt'=>$job['startedAt'] ?? null];
        }
        if ($manage) return ['version'=>$config['_version'], 'workers'=>$workers, 'vehicles'=>self::fleet($config, true)];

        $job = empty($row['workerId']) ? null : self::slot($row['workerId'])['job'];
        return ['id'=>$row['id'], 'title'=>$row['title'], 'version'=>$row['_version'], 'workers'=>$workers,
            'destination'=>$row['destination'] ?? '', 'due'=>$row['due'] ?: ($row['neededDate'] ?? ''), 'time'=>$row['neededTime'] ?? '',
            'job'=>($job['id'] ?? null) === $row['id'] ? $job : null];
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
        $candidates = self::availableAccounts();
        $workers = [];
        $linked = [];
        foreach ($input['workers'] as $member) {
            $account = $candidates[$member['id']] ?? null;
            abort_unless($account && !isset($linked[$account->employee_id]), 422, 'اختر حساباً فعالاً واحداً لكل موظف لوجستيات.');
            $linked[$account->employee_id] = true;
            $workers[$member['id']] = ['employeeId'=>(string) $account->employee_id, 'specialty'=>$member['specialty']];
        }
        foreach ($old['workers'] as $id => $worker) {
            if (($workers[$id] ?? null) === $worker) continue;
            $slot = self::slot((string) $id);
            abort_if($slot['job'], 409, 'لا يمكن تغيير اختصاص منفّذ لديه طلب لم ينتهِ.');
            if ($slot['inside']) R19Store::put(self::workerKey((string) $id), ['inside'=>false, 'job'=>null], $slot['_version']);
        }
        $vehicles = $input['vehicles'];
        $keys = array_map(self::carKey(...), $vehicles);
        abort_if(count(array_unique($keys)) !== count($keys), 422, 'أدخل اسماً ورقماً مميزاً لكل سيارة.');
        foreach (array_diff($old['vehicles'], $vehicles) as $name) {
            abort_if(!empty(R19Store::get(self::carKey($name))['workerId']), 409, 'لا يمكن حذف سيارة في مشوار.');
        }
        R19Store::put(self::CONFIG, compact('workers', 'vehicles'), $old['_version']);
    }

    private static function assign(User $actor, array $input): void
    {
        $r = self::coordinator($actor, $input['id']);
        self::checkVersion($r, $input);
        if ($input['action'] === 'release') {
            $id = $r['workerId'] ?? '';
            abort_unless($id !== '', 409);
            $slot = self::slot($id);
            abort_unless(($slot['job']['id'] ?? null) === $r['id'] && !$slot['job']['startedAt'], 409,
                'لا يمكن إلغاء التعيين بعد بدء التنفيذ.');
            $slot['job'] = null;
            R19Store::put(self::workerKey($id), $slot, $slot['_version']);
            $r['workerId'] = $r['workerName'] = '';
            $r['stage'] = 'بانتظار تعيين منفّذ';
            $r['lastUpdate'] = 'تم إلغاء تعيين المنفّذ قبل بدء التنفيذ.';
            $saved = OperationsRequests::store($actor, $r, $r['lastUpdate'], [$r['creatorId']]);
            if ($id !== $r['creatorId']) R19Notifications::operation($actor, $id, $saved, '', released:true);
            return;
        }
        abort_if(!empty($r['workerId']), 409, 'الطلب مسند مسبقاً.');
        $worker = User::findOrFail($input['workerId']);
        $specialty = $input['specialty'];
        abort_unless(self::specialty($worker, self::config()) === $specialty, 422, 'اختر منفذاً من الاختصاص المطلوب.');
        $id = (string) $worker->id;
        $slot = self::slot($id);
        abort_unless($slot['inside'] && !$slot['job'], 409, 'الموظف غير متوفر حالياً.');
        $r['workerId'] = $id;
        $r['workerName'] = $worker->name;
        $r['stage'] = 'تم تعيين المنفّذ';
        $slot['job'] = [
            'id'=>$r['id'], 'requestNo'=>$r['requestNo'], 'title'=>$r['title'], 'creatorName'=>$r['creatorName'],
            'ownerId'=>$r['ownerId'], 'assignedBy'=>(string) $actor->id, 'assignedByName'=>$actor->name,
            'workerId'=>$id, 'workerName'=>$worker->name, 'specialty'=>$specialty,
            'destination'=>$input['destination'] ?? $r['destination'] ?? '', 'time'=>$input['time'] ?? $r['neededTime'] ?? '',
            'assignedAt'=>now()->toIso8601String(), 'startedAt'=>null,
        ];
        R19Store::put(self::workerKey($id), $slot, $slot['_version']);
        $r['lastUpdate'] = 'تم إسناد الطلب إلى '.$worker->name;
        OperationsRequests::store($actor, $r, $r['lastUpdate'], [$id, $r['creatorId']]);
    }

    /** A vehicle is reserved only while its driver is actually on the road. */
    private static function move(array &$job, array $input, array $config): void
    {
        $out = $input['action'] === 'start';
        $name = $out ? ($input['vehicle'] ?? '') : $job['vehicle'];
        abort_unless(in_array($name, $config['vehicles'], true), 422, 'اختر السيارة من القائمة.');
        $key = self::carKey($name);
        $car = R19Store::get($key) ?? ['_version'=>0];
        abort_unless(isset($input['reading']), 422, 'أدخل قراءة عدّاد السيارة.');
        $reading = (int) $input['reading'];
        abort_if($reading < ($car['reading'] ?? 0), 422, 'قراءة العدّاد أقل من القراءة السابقة.');
        if ($out) {
            abort_if(!empty($car['workerId']), 409, 'السيارة في مشوار مع سائق آخر.');
            $job['vehicle'] = $name;
            $job['startReading'] = $reading;
            $saved = array_intersect_key($job, array_flip(['id','workerId','workerName','destination']));
        } else {
            abort_unless(($car['id'] ?? '') === $job['id'] && $car['workerId'] === $job['workerId'], 409);
            $job['endReading'] = $reading;
            $job['distance'] = $reading - $job['startReading'];
            $saved = [];
        }
        R19Store::put($key, $saved + ['reading'=>$reading], $car['_version']);
    }

    private static function workerAction(User $actor, array $input): void
    {
        $config = self::config();
        $specialty = self::specialty($actor, $config);
        abort_unless($specialty, 403);
        $key = self::workerKey((string) $actor->id);
        $slot = self::slot((string) $actor->id);
        self::checkVersion($slot, $input);
        if ($input['action'] === 'presence') {
            abort_if($slot['job'], 409, 'أنه الطلب أو اطلب إلغاء التعيين قبل مغادرة الشركة.');
            $slot['inside'] = (bool) $input['inside'];
            R19Store::put($key, $slot, $slot['_version']);
            return;
        }
        $job = $slot['job'];
        abort_unless($job && $job['id'] === $input['id'] && $slot['inside'], 409, 'لا يوجد طلب مطابق حالياً.');
        $r = OperationsRequests::get($job['id']);
        abort_unless($r['type'] === 'logistics' && $r['status'] === 'active'
            && $r['workerId'] === (string) $actor->id, 409, 'تغيّرت حالة الطلب.');
        $driver = $specialty === 'driver';
        $start = $input['action'] === 'start';
        abort_if($start === (bool) $job['startedAt'], 409, 'تحقّق من بدء التنفيذ أو إنهائه.');
        if ($driver) self::move($job, $input, $config);
        $now = now();
        if ($start) {
            $job['startedAt'] = $now->toIso8601String();
            $slot['job'] = $job;
            $r['stage'] = $driver ? 'في مشوار' : 'قيد التنفيذ';
            $text = $driver ? 'انطلق السائق إلى '.$job['destination'] : 'بدأ تنفيذ الخدمة.';
        } else {
            $flags = $input['flags'] ?? [];
            abort_if(!$driver && $flags, 422);
            if (in_array('extra', $flags, true)) {
                abort_if(empty($input['extraRoute']) || empty($input['extraBy']), 422, 'اكتب مسار المشاوير الإضافية ومن طلبها.');
                $job['extraRoute'] = $input['extraRoute'];
                $job['extraBy'] = $input['extraBy'];
            }
            $job['flags'] = $flags;
            $job['notes'] = $input['notes'] ?? '';
            $job['endedAt'] = $now->toIso8601String();
            $job['seconds'] = max(0, $now->timestamp - strtotime($job['startedAt']));
            R19Store::put(self::HISTORY.(string) Str::ulid(), $job, 0);
            $slot['job'] = null;
            $r['status'] = 'done';
            $r['stage'] = 'تم التنفيذ';
            $text = $r['result'] = $driver ? 'تم المشوار والرجوع إلى الشركة.' : 'تم تنفيذ الخدمة.';
        }
        R19Store::put($key, $slot, $slot['_version']);
        $r['lastUpdate'] = $text;
        $notifyReport = !$start && ($job['flags'] || $job['notes'] !== '')
            && $r['ownerId'] !== (string) $actor->id;
        $recipients = array_unique([$r['ownerId'], $r['creatorId']]);
        if ($notifyReport) $recipients = array_diff($recipients, [$r['ownerId']]);
        $saved = OperationsRequests::store($actor, $r, $text, $recipients);
        if ($notifyReport) R19Notifications::operation($actor, $r['ownerId'], $saved, $text.' توجد ملاحظات في سجل الحركة.');
    }

    public static function execute(User $actor, array $input, string $tx): array
    {
        match ($input['action']) {
            'config' => self::configure($actor, $input),
            'assign', 'release' => self::assign($actor, $input),
            default => self::workerAction($actor, $input),
        };
        Audit::record($actor, 'logistics', 'operations-dispatch', $input['id'] ?? (string) $actor->id,
            $input['action'], null, null, $tx);
        return ['saved'=>true];
    }

    public static function history(User $actor, array $filter): array
    {
        $query = Setting::whereBetween('id', [self::HISTORY.'0', self::HISTORY.'Z']);
        if (!OperationsRequests::manager($actor, 'logistics')) {
            abort_unless(self::eligible($actor), 403);
            $query->where(fn ($q) => $q->where('value->workerId', (string) $actor->id)
                ->orWhere('value->ownerId', (string) $actor->id));
        }
        if (isset($filter['before'])) $query->where('id', '<', self::HISTORY.$filter['before']);
        if (isset($filter['vehicle'])) $query->where('value->vehicle', $filter['vehicle']);
        $list = $query->orderByDesc('id')->limit(31)->get();
        return ['entries'=>$list->take(30)->pluck('value')->all(),
            'before'=>$list->count() > 30 ? substr($list[29]->id, strlen(self::HISTORY)) : null];
    }
}
