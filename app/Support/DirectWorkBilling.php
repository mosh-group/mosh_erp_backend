<?php

namespace App\Support;

use App\Models\{Customer, Setting, User};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Private workday reviews. A billable opinion is neither a price nor an invoice. */
final class DirectWorkBilling
{
    public const PREFIX = '_direct_work_review_';
    public const RESOURCE = 'direct-work-reviews';

    /** Called under the work-presence transaction lock, after DirectWork::apply. */
    public static function submit(User $actor, array $old, array $after, array $details, string $tx): void
    {
        if (($details['billable'] ?? null) !== true) return;
        abort_unless(RecordAccess::own($actor, $old) && RecordAccess::own($actor, $after), 403);
        // Keep the real calendar bounds and the original activity identity.
        // Only time actually worked contributes to the duration shown for review.
        $held = DirectWork::held($old);
        $segmentAt = (int) ($old['directWorkAt'] ?? 0);
        $startedAt = (int) ($old['directWorkFirstAt'] ?? $segmentAt);
        $endedAt = (int) ($held ? ($old['breakAt'] ?? 0) : ($after['updatedAt'] ?? 0));
        $durationMs = (int) ($old['directWorkElapsedMs'] ?? 0) + ($held ? 0 : $endedAt - $segmentAt);
        abort_unless(($held || !empty($old['directWork'])) && empty($after['directWork'])
            && !empty($old['id']) && $old['id'] === ($after['id'] ?? null)
            && $startedAt > 0 && $durationMs >= 0 && $durationMs <= $endedAt - $startedAt
            && ($held || ($segmentAt >= $startedAt && $segmentAt <= $endedAt)),
            409, 'تغيّر توقيت المهمة الجانبية. حدّث الصفحة.');

        // Snapshot the employee's actual department, never one supplied in the close request.
        $employee = $actor->employee;
        $department = DirectWork::department($actor);
        $activityId = 'direct:'.$old['id'].':'.$startedAt;
        $id = hash('sha256', $activityId);
        $review = compact('id', 'activityId', 'department', 'startedAt', 'endedAt', 'durationMs') + [
            'status' => 'pending', 'employeeId' => (string) $employee->id,
            'employeeName' => $employee->data['name'] ?? $actor->name,
            'description' => $details['description'], 'assignedBy' => $details['assignedBy'],
        ];
        R19Store::put(self::PREFIX.$id, $review, 0);
        Audit::record($actor, 'tasks', self::RESOURCE, $id, 'submit', null, compact('activityId', 'department'), $tx);
    }

    private static function pending(User $actor): ?Builder
    {
        if (!$actor->active || $actor->must_change) return null;
        // Bound by the indexed key and the initial version so a poll skips resolved JSON.
        $query = Setting::query()->whereBetween('id', [self::PREFIX.'0', self::PREFIX.'g'])
            ->where('version', 1)->where('value->status', 'pending');
        if ($actor->root()) return $query;
        if (!$actor->employee_id || !DepartmentManagers::eligibleEmployee($actor->employee)
            || !empty($actor->employee->data['deletedAt'])) return null;
        $departments = array_keys(DepartmentManagers::workEffective(), (string) $actor->employee_id, true);
        return $departments ? $query->whereIn('value->department', $departments) : null;
    }

    public static function count(User $actor): int
    {
        return self::pending($actor)?->count() ?? 0;
    }

    public static function inbox(User $actor): array
    {
        $reviews = self::pending($actor)?->orderBy('created_at')->orderBy('id')->get(['value'])
            ->map(fn (Setting $row) => array_intersect_key($row->value, array_flip([
                'id', 'employeeName', 'department', 'startedAt', 'endedAt', 'durationMs', 'description', 'assignedBy',
            ])))->all() ?? [];
        return ['reviews' => $reviews, 'count' => count($reviews)];
    }

    /** The caller holds R19Store::commit's business lock and idempotency key. */
    public static function resolve(User $actor, array $input, string $tx): array
    {
        Validator::make($input, [
            'id' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/D'],
            'decision' => 'required|string|in:approve,reject',
            'customerId' => 'required_if:decision,approve|nullable|string|max:190',
            'reason' => 'required_if:decision,reject|nullable|string|max:500',
        ], [
            'customerId.*' => 'اختر عميلاً مسجلاً ونشطاً.',
            'reason.*' => 'اكتب سبب الرفض بما لا يتجاوز 500 حرف.',
        ])->validate();
        $id = $input['id'];
        $decision = $input['decision'];
        $key = self::PREFIX.$id;
        $review = R19Store::get($key);
        abort_unless($review && $actor->managesWork($review['department'])
            && ($actor->root() || (DepartmentManagers::eligibleEmployee($actor->employee)
                && empty($actor->employee->data['deletedAt']))), 403, 'هذه المهمة الجانبية غير متاحة لحسابك.');
        abort_unless($review['status'] === 'pending', 409, 'سبق اتخاذ قرار بشأن هذه المهمة الجانبية.');
        $change = [
            'status' => $decision === 'approve' ? 'approved' : 'rejected',
            'reviewedAt' => now()->toIso8601String(), 'reviewedBy' => (string) $actor->id, 'reviewer' => $actor->name,
        ];
        $grant = DepartmentManagers::workCoverage()['manual'][$review['department']] ?? null;
        if ($grant && (string) $actor->id === $grant['delegateUserId']) {
            $change['delegationId'] = $grant['id'];
            $change['delegatedBy'] = $grant['managerName'];
        }
        if ($decision === 'approve') {
            $customer = Customer::find(Str::trim($input['customerId']));
            abort_unless(SalesCustomerScope::assigned($actor, $input['customerId']), 403);
            abort_unless($customer && in_array($customer->data['active'] ?? true, [true, 1, '1'], true)
                && empty($customer->data['deletedAt']) && empty($customer->data['archivedAt'])
                && is_string($customer->data['name'] ?? null) && filled($customer->data['name']),
                422, 'اختر عميلاً مسجلاً ونشطاً.');
            $change['customerId'] = (string) $customer->id;
            $change['customer'] = $customer->data['name'];
        } else {
            $change['reason'] = Str::trim($input['reason']);
            abort_unless(preg_match('/[^\s\p{C}]/u', $change['reason']), 422, 'اكتب سبب الرفض.');
        }
        if (isset($change['delegationId'])) {
            Audit::record($actor, 'tasks', WorkDelegations::ACTIONS, $grant['id'], 'action', null, [
                'at' => $change['reviewedAt'],
                'action' => $decision === 'approve' ? 'اعتماد مهمة جانبية' : 'رفض مهمة جانبية',
                'department' => $review['department'], 'actorName' => $actor->name,
                'managerName' => $grant['managerName'], 'reviewId' => $id,
                'title' => $review['description'],
                'selfApproval' => $decision === 'approve' && $review['employeeId'] === $grant['delegateId'],
            ], $tx);
        }
        R19Store::put($key, array_replace($review, $change), $review['_version']);
        Audit::record($actor, 'tasks', self::RESOURCE, $id, $decision, ['status' => 'pending'], $change, $tx);
        return compact('id', 'decision');
    }
}
