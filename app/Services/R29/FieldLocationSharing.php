<?php

namespace App\Services\R29;

use App\Models\{Employee, Setting, User};
use App\Support\R19HrAccess;
use Carbon\CarbonImmutable;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

final class FieldLocationSharing
{
    private const FRESH_SECONDS = 90;

    public static function eligibility(User $actor): array
    {
        $employee = self::employee($actor);
        $eligible = $employee !== null && self::fieldEmployee($employee);
        $onDuty = $eligible && self::shift($employee, HrWorkflow::state((string) $employee->id), self::now()) !== null;

        return ['eligible' => $eligible, 'onDuty' => $onDuty];
    }

    public static function start(User $actor): array
    {
        return self::mutate($actor, function (Repository $cache, string $key, string $employeeId) use ($actor) {
            $now = self::now();
            $shift = self::requireActiveShift($employeeId, $now);
            $token = Str::random(48);

            $cache->put($key, [
                'shareToken' => $token,
                'actorId' => (string) $actor->id,
                'shift' => $shift,
                'location' => null,
            ], self::FRESH_SECONDS);

            return ['shareToken' => $token];
        });
    }

    public static function update(User $actor, string $token, float $latitude, float $longitude, ?float $accuracy): array
    {
        abort_unless(is_finite($latitude) && is_finite($longitude) && ($accuracy === null || is_finite($accuracy)),
            422, 'إحداثيات الموقع غير صالحة.');

        return self::mutate($actor, function (Repository $cache, string $key, string $employeeId) use ($actor, $token, $latitude, $longitude, $accuracy) {
            $session = $cache->get($key);
            abort_unless(self::ownsSession($actor, $token, $session), 409, 'انتهت جلسة مشاركة الموقع. ابدأ المشاركة مجدداً.');

            $now = self::now();
            $shift = self::requireActiveShift($employeeId, $now);
            abort_unless($session['shift'] === $shift, 409, 'انتهت فترة الدوام المرتبطة بمشاركة الموقع.');

            $capturedAt = $now->toIso8601String();
            $session['location'] = [
                'latitude' => $latitude,
                'longitude' => $longitude,
                'accuracy' => $accuracy,
                'capturedAt' => $capturedAt,
            ];
            $session['capturedTimestamp'] = $now->getTimestamp();
            $cache->put($key, $session, self::FRESH_SECONDS);

            return ['capturedAt' => $capturedAt];
        });
    }

    public static function stop(User $actor, string $token): array
    {
        return self::mutate($actor, function (Repository $cache, string $key) use ($actor, $token) {
            $session = $cache->get($key);
            if ($session !== null) {
                abort_unless(self::ownsSession($actor, $token, $session), 409, 'انتهت جلسة مشاركة الموقع.');
                $cache->forget($key);
            }

            return ['stopped' => true];
        });
    }

    public static function hrRows(User $actor): array
    {
        abort_unless(!$actor->must_change && User::departmentApp((string) $actor->department) === 'hr'
            && R19HrAccess::hr($actor, 'details'), 403);

        $now = self::now();
        $employees = Employee::query()->whereNull('data->archivedAt')->orderBy('id')->get()
            ->filter(self::fieldEmployee(...))->values();
        $identities = $employees->map(fn (Employee $employee) => (string) $employee->id)->all();
        $scheduleKeys = array_map(fn (string $id) => 'r29:hr:'.$id, $identities);
        $cacheKeys = array_map(self::cacheKey(...), $identities);
        $states = Setting::query()->whereIn('id', $scheduleKeys)->pluck('value', 'id');
        $activeUsers = User::query()->whereIn('employee_id', $identities)
            ->where('active', true)->where('must_change', false)->pluck('employee_id', 'id');
        $sessions = self::cache()->many($cacheKeys);
        $rows = $employees->map(function (Employee $employee) use ($states, $sessions, $activeUsers, $now) {
            $id = (string) $employee->id;
            $shift = self::shift($employee, $states->get('r29:hr:'.$id) ?? [], $now);
            $session = $sessions[self::cacheKey($id)] ?? null;
            $location = null;

            if ($shift !== null && is_array($session) && ($session['shift'] ?? null) === $shift
                && (string) $activeUsers->get($session['actorId'] ?? '') === $id
                && ($session['capturedTimestamp'] ?? 0) > $now->getTimestamp() - self::FRESH_SECONDS) {
                $location = $session['location'] ?? null;
            }

            return [
                'employeeId' => $id,
                'name' => (string) ($employee->data['name'] ?? ''),
                'department' => (string) ($employee->department ?? $employee->data['department'] ?? ''),
                'status' => $shift === null ? 'off_duty' : ($location === null ? 'not_sharing' : 'sharing'),
                'location' => $location,
            ];
        })->all();

        return ['asOf' => $now->toIso8601String(), 'timeZone' => $now->timezoneName, 'rows' => $rows];
    }

    private static function requireActiveShift(string $employeeId, CarbonImmutable $now): string
    {
        $employee = Employee::find($employeeId);
        abort_unless($employee !== null && self::fieldEmployee($employee), 403,
            'مشاركة الموقع المباشر متاحة للموظفين الميدانيين.');

        $shift = self::shift($employee, HrWorkflow::state($employeeId), $now);
        abort_if($shift === null, 409, 'تسجيل دخول مفتوح مطلوب لمشاركة الموقع.');

        return $shift;
    }

    private static function shift(Employee $employee, array $state, CarbonImmutable $now): ?string
    {
        $shift = $state['openShift'] ?? FieldAttendance::terminalOpening($employee->data, $now);
        if (empty($shift['id']) || empty($shift['startAt'])) {
            return null;
        }

        try {
            $start = CarbonImmutable::parse($shift['startAt']);
        } catch (\Carbon\Exceptions\InvalidFormatException) {
            return null;
        }

        if ($start->isAfter($now) || $start->addHours(24)->lessThanOrEqualTo($now)) {
            return null;
        }

        return (string) $shift['id'].'|'.$start->getTimestamp();
    }

    private static function fieldEmployee(Employee $employee): bool
    {
        return HrWorkflow::canSelfClock($employee) && Rules::fieldWork($employee->data);
    }

    private static function employee(User $actor): ?Employee
    {
        return $actor->active && !$actor->must_change && $actor->employee_id
            ? Employee::find($actor->employee_id)
            : null;
    }

    private static function ownsSession(User $actor, string $token, mixed $session): bool
    {
        return is_array($session) && ($session['actorId'] ?? '') === (string) $actor->id
            && hash_equals($session['shareToken'] ?? '', $token);
    }

    private static function mutate(User $actor, callable $operation): array
    {
        abort_unless($actor->active && !$actor->must_change && $actor->employee_id, 403);
        $employeeId = (string) $actor->employee_id;
        $key = self::cacheKey($employeeId);
        $cache = self::cache();

        try {
            return $cache->lock($key.':lock', 8)->block(2, fn () => $operation($cache, $key, $employeeId));
        } catch (LockTimeoutException) {
            abort(503, 'تعذّر تحديث مشاركة الموقع الآن. أعد المحاولة.');
        }
    }

    private static function cacheKey(string $employeeId): string
    {
        return 'hr:live-field-location:'.$employeeId;
    }

    private static function cache(): Repository
    {
        $store = config('cache.default');
        return Cache::store(in_array($store, ['array', 'null'], true) ? 'file' : $store);
    }

    private static function now(): CarbonImmutable
    {
        return now()->toImmutable()->setTimezone(config('app.timezone', 'Asia/Damascus'));
    }
}

