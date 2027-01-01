<?php

namespace App\Support;

use App\Models\{Setting, User};
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Change an agreed quantity only after a designated reviewer accepts the request. */
trait CustomerPackageReductions
{
    private static function canSubmitReduction(User $actor): bool
    {
        if (!$actor->active || $actor->must_change || !$actor->employee_id) return false;
        $appointed = DepartmentManagers::coverage()['primary'];
        return in_array($actor->employee_id, [$appointed['المبيعات'] ?? null, $appointed['التسويق'] ?? null], true)
            && DepartmentManagers::eligibleEmployee($actor->employee) && empty($actor->employee->data['deletedAt'])
            && self::permissions($actor)['view'];
    }

    private static function addReductionActions(User $actor, array $package, array &$detail): void
    {
        $submitter = self::canSubmitReduction($actor);
        $reviewer = TaskPricing::canApprove($actor);
        $request = $package['latestReduction'] ?? null;
        if (!$submitter && !$reviewer && ($request['requestedById'] ?? null) !== (string) $actor->id) return;
        if ($request) $detail['latestReduction'] = $request;
        if (($request['status'] ?? '') === 'pending') {
            if ($reviewer) $detail['canReviewReduction'] = true;
        } elseif ($submitter && !isset($package['finishedAt']) && array_sum($package['targets']) > 1
            && !self::invoices([$package['id']])) {
            $detail['canRequestReduction'] = true;
        }
        if (isset($detail['canRequestReduction']) || isset($detail['canReviewReduction'])) {
            $detail['reductionVersion'] = $package['_version'];
        }
    }

    /** Both review inboxes read the same pending request; a decision clears it for both. */
    public static function pendingReductionReviews(User $actor): array
    {
        if (!TaskPricing::canApprove($actor)) return [];
        return Setting::whereRaw('substr(id, 1, ?) = ?', [strlen(self::PREFIX), self::PREFIX])
            ->whereNull('value->archive')->where('value->latestReduction->status', 'pending')
            ->when(SalesCustomerAssignments::restricted($actor), fn ($query) =>
                $query->whereIn('value->customerId', SalesCustomerAssignments::ids($actor)))
            ->get(['value->id as packageId', 'value->number as packageNumber', 'value->name as packageName',
                'value->latestReduction as reduction'])
            ->map(static fn ($row) => ['id' => $row->packageId, 'number' => $row->packageNumber,
                'name' => $row->packageName, 'latestReduction' => json_decode($row->reduction, true, 512, JSON_THROW_ON_ERROR)])
            ->all();
    }

    private static function requireOpenAgreement(array $package): void
    {
        abort_if(isset($package['finishedAt']) || self::invoices([$package['id']]), 409,
            'لا يمكن تخفيض بنود باقة منتهية أو مرتبطة بفاتورة.');
    }

    public static function requestReduction(User $actor, string $id, array $input): array
    {
        abort_unless(self::canSubmitReduction($actor), 403);
        $values = Validator::make($input, [
            'requestId' => 'required|string', 'version' => 'required|integer|min:1',
            'kind' => 'required|in:'.implode(',', self::TYPES), 'target' => 'required|integer:strict|between:0,999',
            'reason' => 'required|string|max:1000',
        ])->validate();
        $values['reason'] = trim($values['reason']);
        abort_unless(preg_match('/[^\s\p{C}]/u', $values['reason']), 422, 'اكتب سبب تخفيض العدد.');
        R19Store::commit($actor, 'customer-packages:reduce:'.$id, $values, function (string $tx) use ($actor, $id, $values) {
            abort_unless(self::canSubmitReduction($actor), 403);
            $package = self::find($id);
            abort_unless(SalesCustomerScope::assigned($actor, $package['customerId']), 404);
            abort_unless($package['_version'] === (int) $values['version'], 409, 'تغيّرت الباقة. حدّث التفاصيل قبل إرسال الطلب.');
            self::requireOpenAgreement($package);
            abort_if(($package['latestReduction']['status'] ?? '') === 'pending', 409, 'يوجد طلب تخفيض بانتظار الموافقة.');
            $from = $package['targets'][$values['kind']];
            abort_unless($values['target'] < $from && array_sum($package['targets']) - $from + $values['target'] > 0,
                422, 'اختر عدداً أقل وأبقِ بنداً واحداً على الأقل ضمن الباقة.');
            $principal = User::where('username', 'mosh_admin')->first();
            abort_unless($principal?->primaryAdmin() || (($executive = TaskPricing::executive())
                && SalesCustomerScope::assigned($executive, $package['customerId'])), 409, 'لا يوجد حساب موافقة متاح حالياً.');
            $request = [
                'id' => (string) Str::ulid(), 'status' => 'pending', 'kind' => $values['kind'], 'from' => $from,
                'target' => $values['target'], 'reason' => $values['reason'], 'requestedById' => (string) $actor->id,
                'requestedBy' => $actor->name, 'requestedAt' => now()->toIso8601String(),
            ];
            $package['latestReduction'] = $request;
            R19Store::put(self::PREFIX.$id, $package, (int) $values['version']);
            Audit::record($actor, 'sales', 'customer-packages', $id, 'request-reduction', null, $request, $tx);
            return ['id' => $id];
        });
        return self::show($actor, $id);
    }

    public static function reviewReduction(User $actor, string $id, string $reductionId, array $input): array
    {
        abort_unless(TaskPricing::canApprove($actor), 403);
        $values = Validator::make($input, [
            'requestId' => 'required|string', 'version' => 'required|integer|min:1', 'decision' => 'required|in:approve,reject',
        ])->validate();
        R19Store::commit($actor, 'customer-packages:decision:'.$id.':'.$reductionId, $values,
            function (string $tx) use ($actor, $id, $reductionId, $values) {
                abort_unless(TaskPricing::canApprove($actor), 403);
                $package = self::find($id);
                abort_unless(SalesCustomerScope::assigned($actor, $package['customerId']), 404);
                $request = $package['latestReduction'] ?? [];
                abort_unless(($request['id'] ?? '') === $reductionId && $request['status'] === 'pending',
                    409, 'صدر قرار على الطلب أو تغيّر. حدّث تفاصيل الباقة.');
                $approve = $values['decision'] === 'approve';
                if ($approve) {
                    self::requireOpenAgreement($package);
                    $kind = $request['kind'];
                    abort_unless($package['targets'][$kind] === $request['from'], 409, 'تغيّر العدد المتفق عليه.');
                    $used = self::linkedTasks([$id])->where('data->packageItemType', $kind)->count();
                    abort_if($used > $request['target'], 409, 'عدد المهام المرتبطة أكبر من العدد المطلوب. راجع المهام ثم أعد الموافقة.');
                    $package['targets'][$kind] = $request['target'];
                }
                $package['latestReduction'] = array_replace($request, [
                    'status' => $approve ? 'approved' : 'rejected', 'reviewedById' => (string) $actor->id,
                    'reviewedBy' => $actor->name, 'reviewedAt' => now()->toIso8601String(),
                ]);
                R19Store::put(self::PREFIX.$id, $package, (int) $values['version']);
                Audit::record($actor, 'sales', 'customer-packages', $id, 'review-reduction', $request, $package['latestReduction'], $tx);
                return ['id' => $id];
            });
        return self::show($actor, $id);
    }
}
