<?php

namespace App\Support;

use App\Models\{Customer, User};
use Illuminate\Support\Arr;

/** The employee survey workspace does not grant general customer or plan access. */
final class MarketingSurveyAccess
{
    public static function employee(User $user): bool
    {
        $access = $user->marketingEmployeePermissions();
        return $user->active && !$user->must_change && !$user->marketingTasksOnly()
            && !empty($access['view']) && !empty($access['details']) && !empty($access['status'])
            && data_get($user->data, 'moduleOverrides.marketing.edit') !== false;
    }

    private static function customers()
    {
        // Marketing staff share the questionnaire directory, even before a task exists.
        return Customer::query()->whereNull('data->deletedAt')
            ->where(fn ($q) => $q->whereNull('data->active')->orWhere('data->active', true));
    }

    public static function assigned(User $user, Customer $customer): bool
    {
        $data = $customer->data;
        return self::employee($user) && empty($data['deletedAt']) && ($data['active'] ?? true) === true;
    }

    public static function directory(User $user): array
    {
        abort_unless(self::employee($user), 403);
        return self::customers()->orderBy('data->name')->orderBy('id')
            ->get(['id', 'data->name as name', 'data->nameAr as nameAr'])
            ->map(fn (Customer $c) => ['id' => $c->id, 'name' => $c->name ?? $c->nameAr ?? ''])->all();
    }

    public static function customer(User $user, string $id, bool $lock = false): Customer
    {
        abort_unless(self::employee($user), 403);
        return self::customers()->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
    }

    public static function project(Customer $customer): array
    {
        $d = $customer->data;
        $private = CustomerContacts::isPrivate($customer);
        $m = (array)($d['marketingProfile'] ?? []);
        $p = Arr::only($m, ['surveyName', 'surveyBranches', 'discoveryQuestions']);
        if (!$private && !isset($p['surveyBranches']) && is_array($d['industryBranches'] ?? null)) {
            $p['surveyBranches'] = array_values(array_filter($d['industryBranches'], 'is_string'));
        }
        if (is_array($p['discoveryQuestions'] ?? null)) {
            $p['discoveryQuestions'] = array_map(static fn ($row) => is_string($row) ? $row :
                Arr::only((array)$row, ['id','question','group','required','custom','answer','internalNote']),
                $p['discoveryQuestions']);
        }
        $p['guide'] = Arr::only((array)($m['guide'] ?? []), [
            'audience','brandEssence','tone','keyMessages','likes','dislikes','competitors','colors','fonts',
        ]);
        return ['id' => $customer->id, '_version' => $customer->version,
            'name' => $d['name'] ?? $d['nameAr'] ?? '', ...($private ? ['customerPrivate' => true] : ['industry' => $d['industry'] ?? '']),
            'marketingProfile' => $p];
    }
}
