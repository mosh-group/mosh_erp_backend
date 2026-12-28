<?php

namespace App\Support;

use App\Models\{Setting, User};
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class CompanyFollowup
{
    private const PREFIX = '_mosh_private_company_followup_';
    private const RESOURCE = 'company-followup';

    public static function canAccess(User $actor): bool
    {
        if ($actor->primaryAdmin()) return true;
        return AccountAccess::allowedActiveEmployee($actor, config('mosh.company_followup_accounts', [])) !== null;
    }

    private static function authorize(User $actor): void
    {
        abort_unless(self::canAccess($actor), 403, 'متابعة الشركات متاحة للحساب المخصص.');
    }

    private static function prefix(User $actor): string
    {
        return self::PREFIX.$actor->id.'_';
    }

    private static function key(User $actor, int $year, int $month): string
    {
        abort_unless($year >= 1 && $year <= 9999 && $month >= 0 && $month <= 12, 422, 'الفترة المحددة غير صالحة.');
        return self::prefix($actor).sprintf('%04d_%02d', $year, $month);
    }

    public static function periods(User $actor): array
    {
        self::authorize($actor);
        $prefix = self::prefix($actor);
        $records = Setting::query()->whereRaw('substr(id, 1, ?) = ?', [strlen($prefix), $prefix])
            ->whereNull('value->_periodDeleted')
            ->orderByDesc('id')->get(['id', 'version']);
        $items = [];
        foreach ($records as $record) {
            $period = substr($record->id, strlen($prefix));
            if (!preg_match('/\A([0-9]{4})_(0[0-9]|1[0-2])\z/', $period, $parts) || $parts[1] === '0000') continue;
            $items[] = ['year' => (int) $parts[1], 'month' => (int) $parts[2], 'version' => $record->version];
        }
        return ['items' => $items];
    }

    public static function show(User $actor, int $year, int $month): array
    {
        self::authorize($actor);
        $record = R19Store::get(self::key($actor, $year, $month)) ?? [];
        $deleted = !empty($record['_periodDeleted']);
        return [
            'year' => $year,
            'month' => $month,
            'version' => $record['_version'] ?? 0,
            'rows' => $deleted ? [] : ($record['rows'] ?? []),
        ] + ($deleted ? ['deleted' => true] : []);
    }

    public static function save(User $actor, int $year, int $month, array $input): array
    {
        self::authorize($actor);
        $key = self::key($actor, $year, $month);
        $values = Validator::make($input, [
            'version' => ['required', 'integer', 'min:0'],
            'requestId' => ['required', 'string'],
            'rows' => ['present', 'array', 'list', 'max:5000'],
        ])->validate();
        $values['rows'] = self::normalizeRows($values['rows']);

        R19Store::commit($actor, self::RESOURCE.':save:'.$key, $values,
            function (string $transaction) use ($actor, $key, $values, $year, $month) {
                self::authorize($actor);
                $saved = R19Store::put($key, ['rows' => $values['rows']], (int) $values['version']);
                Audit::record($actor, 'admin', self::RESOURCE, $key, 'save-period',
                    after: ['year' => $year, 'month' => $month, 'version' => $saved['_version']], transaction: $transaction);
                return ['version' => $saved['_version']];
            });

        return self::show($actor, $year, $month);
    }

    private static function normalizeRows(array $rows): array
    {
        foreach ($rows as $index => &$row) {
            if (!is_array($row) || !array_is_list($row) || count($row) > 18) {
                throw ValidationException::withMessages(['rows.'.$index => 'يجب أن يحتوي كل سطر على 18 خانة على الأكثر.']);
            }
            foreach ($row as $column => $cell) {
                if ($cell !== null && (!is_string($cell) || mb_strlen($cell, 'UTF-8') > 3000)) {
                    throw ValidationException::withMessages(['rows.'.$index.'.'.$column => 'أدخل نصاً من 3000 حرف على الأكثر في الخانة.']);
                }
                $row[$column] = $cell ?? '';
            }
        }
        unset($row);
        return $rows;
    }

    public static function delete(User $actor, int $year, int $month, array $input): array
    {
        self::authorize($actor);
        $key = self::key($actor, $year, $month);
        $values = Validator::make($input, [
            'version' => ['required', 'integer', 'min:1'],
            'requestId' => ['required', 'string'],
        ])->validate();

        R19Store::commit($actor, self::RESOURCE.':delete:'.$key, $values,
            function (string $transaction) use ($actor, $key, $values, $year, $month) {
                self::authorize($actor);
                $record = R19Store::get($key);
                $version = (int) $values['version'];
                abort_if($record === null || (int) $record['_version'] !== $version || !empty($record['_periodDeleted']),
                    409, 'تغيّر الجدول. حدّثه قبل الحذف.');
                $saved = R19Store::put($key, ['_periodDeleted' => true], $version);
                Audit::record($actor, 'admin', self::RESOURCE, $key, 'delete-period',
                    after: ['year' => $year, 'month' => $month, 'version' => $saved['_version']], transaction: $transaction);
                return ['version' => $saved['_version']];
            });

        return self::show($actor, $year, $month);
    }
}
