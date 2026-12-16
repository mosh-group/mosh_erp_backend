<?php

namespace App\Services\R34;

use App\Models\{AuditEvent, Service, Task, User};
use App\Support\{Audit, Money, R19Store, RecordAccess, Records};
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class TaskServices
{
    private const PRICE_RULE = 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D';

    public static function normalizeCatalogPricing(array &$record): void
    {
        $pricing = Validator::make($record, [
            'defaultUnitPrice' => ['nullable', self::PRICE_RULE],
            'defaultCurrency' => 'nullable|string|size:3',
        ])->validate();
        if (isset($pricing['defaultCurrency'])) {
            Money::currency($pricing['defaultCurrency']);
        }
        if (isset($pricing['defaultUnitPrice'])) {
            $record['defaultUnitPrice'] = self::price($pricing['defaultUnitPrice']);
        }
    }

    private static function price(string|int|float $value): string
    {
        return bcadd((string) $value, '0', 2);
    }

    private static function salesEditor(User $actor): bool
    {
        return $actor->active && !$actor->must_change
            && $actor->allows('sales', 'view') && $actor->allows('sales', 'edit');
    }

    private static function activeTask(array $task): bool
    {
        return empty($task['deletedAt']) && in_array($task['status'] ?? 'in_progress', ['new', 'in_progress'], true);
    }

    private static function hasNormalEdit(User $actor, array $task): bool
    {
        return RecordAccess::readable($actor, 'tasks', $task, 'details')
            && RecordAccess::readable($actor, 'tasks', $task)
            && ($actor->allows(RecordAccess::module('tasks', $task), 'edit')
                || $actor->manages((string) ($task['department'] ?? '')));
    }

    private static function legacyCreatedBy(User $actor)
    {
        return AuditEvent::where('actor_id', $actor->id)->where('resource', 'tasks')->where('action', 'create');
    }

    private static function scopedTaskAvailable(User $actor, array $task): bool
    {
        return RecordAccess::taskDepartmentAccess($actor, $task['department'] ?? null, 'details') !== 'none';
    }

    private static function canManage(User $actor, Task $task): bool
    {
        $data = $task->document();
        if (!self::salesEditor($actor) || !self::activeTask($data)) return false;
        if (self::hasNormalEdit($actor, $data)) return true;

        if (!$actor->isSalesTaskDelegate() || !self::scopedTaskAvailable($actor, $data)) return false;
        if (isset($data['creatorId'])) return (string) $data['creatorId'] === (string) $actor->id;

        return self::legacyCreatedBy($actor)->where('record_id', $task->id)->exists();
    }

    /** @param iterable<Task> $rows */
    public static function manageableCompanyIds(User $actor, iterable $rows): array
    {
        if (!$actor->isSalesTaskDelegate() || !self::salesEditor($actor)) return [];

        $owned = [];
        $legacy = [];
        foreach ($rows as $task) {
            $data = $task->document();
            if (!self::activeTask($data) || !self::scopedTaskAvailable($actor, $data)) continue;
            $id = (string) $task->id;
            if (!isset($data['creatorId'])) {
                $legacy[] = $id;
            } elseif ((string) $data['creatorId'] === (string) $actor->id) {
                $owned[$id] = true;
            }
        }
        if ($legacy) {
            foreach (self::legacyCreatedBy($actor)->whereIn('record_id', $legacy)->pluck('record_id') as $id) {
                $owned[(string) $id] = true;
            }
        }

        return $owned;
    }

    private static function details(User $actor, Task $task): array
    {
        $data = $task->document();
        return [
            'taskId' => (string) $task->id,
            '_version' => $task->version,
            'items' => array_values($data['taskServices'] ?? []),
            'canCreateService' => $actor->allows('sales', 'create'),
        ];
    }

    public static function show(User $actor, string $taskId): array
    {
        $task = Task::findOrFail($taskId);
        abort_unless(self::canManage($actor, $task), 403, 'تعديل خدمات هذه المهمة غير متاح لهذا الحساب.');

        return self::details($actor, $task);
    }

    private static function normalizeLine(array $input): array
    {
        $values = Validator::make($input, [
            'serviceId' => 'required_without:newService|prohibits:newService|nullable|string|max:190',
            'newService' => 'required_without:serviceId|nullable|array:name,category,serviceDescription',
            'newService.name' => 'required_with:newService|string|max:500',
            'newService.category' => 'nullable|string|max:150',
            'newService.serviceDescription' => 'nullable|string|max:4000',
            'unitPrice' => ['required', self::PRICE_RULE],
            'currency' => 'required|string|size:3',
            'quantity' => 'required|integer|between:1,999999999',
        ])->validate();
        Money::currency($values['currency']);
        $values['unitPrice'] = self::price($values['unitPrice']);
        $values['quantity'] = (int) $values['quantity'];

        return $values;
    }

    private static function saveLine(User $actor, array $values, string $tx): array
    {
        $newServiceId = null;
        if (isset($values['newService'])) {
            abort_unless($actor->allows('sales', 'create'), 403, 'إنشاء خدمة في الكتالوج يحتاج صلاحية المبيعات.');
            $newServiceId = 'SRV-'.Str::ulid().'-C';
            $service = Records::change($actor, [
                'resource' => 'services',
                'action' => 'create',
                'id' => $newServiceId,
                'data' => [
                    'name' => $values['newService']['name'],
                    'category' => $values['newService']['category'] ?? '',
                    'serviceDescription' => $values['newService']['serviceDescription'] ?? '',
                    'serviceCode' => $newServiceId,
                    'active' => true,
                    'defaultUnitPrice' => $values['unitPrice'],
                    'defaultCurrency' => $values['currency'],
                ],
            ], $tx)['after'];
        } else {
            $service = Service::findOrFail($values['serviceId'])->document();
            abort_if(($service['active'] ?? true) === false || !empty($service['deletedAt']), 422, 'الخدمة المحددة غير فعّالة.');
            abort_unless(self::canReadCatalog($actor, $service), 403);
        }

        return [
            'line' => [
                'id' => (string) Str::ulid(),
                'serviceId' => (string) $service['id'],
                'name' => (string) $service['name'],
                'category' => (string) ($service['category'] ?? ''),
                'description' => (string) ($service['serviceDescription'] ?? ''),
                'unitPrice' => $values['unitPrice'],
                'currency' => $values['currency'],
                'quantity' => $values['quantity'],
                'total' => bcmul($values['unitPrice'], (string) $values['quantity'], 2),
            ],
            'newServiceId' => $newServiceId,
        ];
    }

    private static function canReadCatalog(User $actor, array $service): bool
    {
        return RecordAccess::readable($actor, 'services', $service, 'details')
            || RecordAccess::readable($actor, 'services', $service, 'list');
    }

    public static function append(User $actor, array $input): array
    {
        $values = Validator::make($input, [
            'taskId' => 'required|string|max:190',
            '_version' => 'required|integer|min:1',
            'requestId' => 'required|string',
        ])->validate() + self::normalizeLine($input);
        $values['_version'] = (int) $values['_version'];

        $result = R19Store::commit($actor, 'r34:task-services:'.$values['taskId'], $values, function (string $tx) use ($actor, $values) {
            $task = Task::query()->lockForUpdate()->findOrFail($values['taskId']);
            abort_unless(self::canManage($actor, $task), 403, 'تعديل خدمات هذه المهمة غير متاح لهذا الحساب.');
            abort_unless($task->version === $values['_version'], 409, 'تغيّرت المهمة. حدّث الخدمات ثم جرّب مجدداً.');

            $document = $task->document();
            $existing = $document['taskServices'] ?? [];
            abort_if(count($existing) >= 500, 422, 'تم بلوغ الحد المسموح لخدمات المهمة.');
            $saved = self::saveLine($actor, $values, $tx);
            $existing[] = $saved['line'];
            $task->update([
                'data' => array_replace($task->data, [
                    'taskServices' => $existing,
                    'updatedAt' => now()->toIso8601String(),
                    'updatedBy' => $actor->name,
                ]),
                'version' => $task->version + 1,
            ]);
            Audit::record($actor, 'sales', 'tasks', (string) $task->id, 'task-service-added', $document, $task->document(), $tx);

            return ['taskId' => (string) $task->id, 'serviceId' => $saved['newServiceId']];
        });

        $task = Task::findOrFail($result['taskId']);
        abort_unless(self::canManage($actor, $task), 403, 'تعديل خدمات هذه المهمة غير متاح لهذا الحساب.');
        $response = self::details($actor, $task);
        $document = $task->document();
        if (RecordAccess::readable($actor, 'tasks', $document, 'details')) {
            $response['task'] = RecordAccess::document($actor, 'tasks', $document);
        }
        if ($result['serviceId'] !== null && ($service = Service::find($result['serviceId'])?->document())
            && self::canReadCatalog($actor, $service)) {
            $response['service'] = RecordAccess::document($actor, 'services', $service);
        }

        return $response;
    }
}
