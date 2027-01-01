<?php
namespace App\Support;

use App\Models\{Customer, Quotation, Setting, User};
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/** Commercial approval belongs to a particular quotation revision. An order
 * is the customer's subsequent confirmation, not the manager's decision. */
final class SalesQuotationReview
{
    private const STALE = 'تغيّر عرض السعر. حدّث القائمة وراجع النسخة الجديدة.';
    private const REVIEW_FIRST = 'يحتاج عرض السعر إلى اعتماد مدير المبيعات أولاً.';

    public static function manager(User $actor): bool
    {
        return $actor->active && !$actor->must_change && $actor->employee_id
            && (DepartmentManagers::normalize(Setting::valueOf('department-managers'))['المبيعات'] ?? null) === (string)$actor->employee_id
            && DepartmentManagers::eligibleEmployee($actor->employee) && empty($actor->employee->data['deletedAt'])
            && $actor->allows('sales','view') && data_get($actor->data, 'moduleOverrides.sales.approve') !== false;
    }

    public static function released(array $quote): bool
    {
        if (($quote['status'] ?? '') === 'cancel') return false;
        return ($quote['salesReview']['state'] ?? '') === 'approved'
            || (!isset($quote['salesReview']) && ($quote['status'] ?? '') === 'order');
    }

    public static function output(User $actor, array $quote): void
    {
        abort_unless(RecordAccess::readable($actor, 'quotations', $quote, 'details')
            && ($actor->allows('sales','print') || (SalesCustomerScope::canWork($actor, 'details')
                && data_get($actor->data, 'moduleOverrides.sales.print') !== false)), 403);
        abort_unless(self::released($quote), 403, self::REVIEW_FIRST);
    }

    private static function commercialFields(array $quote): array
    {
        return Arr::except($quote, ['status','salesReview','id','_version','updatedAt','updatedBy','createdAt','createdBy',
            'sentAt','confirmedAt','cancelledAt','invoiceCreated','chatter','quoteFollowup','salesFollowup','followupNotes']);
    }

    // MySQL can return JSON object keys in a different order. Preserve the
    // order of services and exact text (including "001" versus "1").
    private static function equivalent(mixed $a, mixed $b): bool
    {
        if ($a === $b) return true;
        if ((is_float($a) || is_int($a)) && (is_float($b) || is_int($b))) return $a == $b;
        if (!is_array($a) || !is_array($b) || count($a) !== count($b)) return false;
        foreach ($a as $k => $v) {
            if (!array_key_exists($k, $b) || !self::equivalent($v, $b[$k])) return false;
        }
        return true;
    }

    /** Applies to direct REST writes, batch updates and older clients. */
    public static function guard(User $actor, ?array $old, array &$quote): void
    {
        $to = $quote['status'] ?? 'draft';
        $from = $old['status'] ?? 'draft';
        $state = $old['salesReview']['state'] ?? 'draft';
        if ($state === 'pending') {
            abort_unless(self::manager($actor), 403, 'العرض عند مدير المبيعات للمراجعة.');
            abort_unless($to === $from, 403, self::REVIEW_FIRST);
        }
        if ($old && filled($old['number'] ?? null)) {
            abort_unless(($quote['number'] ?? null) === $old['number'], 422, 'لا يمكن تغيير رقم عرض السعر.');
        }
        QuotationAmounts::normalize($quote);
        $changed = $old && !self::equivalent(self::commercialFields($quote), self::commercialFields($old));
        if ($from === 'order') {
            abort_if($changed, 409, 'تم تثبيت البيع. أنشئ نسخة جديدة لإعادة التسعير.');
            if ($to !== $from) BusinessRules::deleting($actor, 'quotations', $old);
        }
        if ($to === 'order' && $from !== 'order') {
            abort_unless($old && self::released($old) && !$changed, 403, self::REVIEW_FIRST);
            $quote['confirmedAt'] = now()->toIso8601String();
        }
        abort_if($to === 'sent' && $from !== 'sent', 403, 'استخدم إرسال العرض المعتمد.');
        if (!$old || $to === 'cancel' || ($to !== 'order' && $from === 'order')
            || ($changed && $state === 'approved')) {
            $quote['salesReview'] = ['state' => 'draft'];
            if ($to === 'sent') $quote['status'] = 'draft';
        }
    }

    public static function apply(User $actor, array $input): array
    {
        return DB::transaction(function () use ($actor, $input) {
            $action = $input['action'];
            $lock = DB::table('app_locks')->where('id', 'business');
            $locked = DB::connection()->getDriverName() === 'sqlite' && $action !== 'authorize-output'
                ? $lock->increment('revision', 0) : $lock->lockForUpdate()->first();
            abort_unless($locked, 503);
            $user = $actor->fresh();
            abort_unless($user && $user->active && !$user->must_change && $user->auth_version === $actor->auth_version
                && $user->employee_id === $actor->employee_id, 403);
            $row = Quotation::lockForUpdate()->findOrFail($input['id']);
            $old = $row->document();
            abort_unless(RecordAccess::readable($user, 'quotations', $old, 'details'), 403);
            abort_unless($row->version === $input['version'], 409, self::STALE);
            if ($action === 'authorize-output') {
                self::output($user, $old);
                return ['quotation' => $old];
            }
            $manager = self::manager($user);
            abort_unless($manager || ($action === 'submit'
                && ($user->allows('sales','edit') || SalesCustomerScope::canWork($user,'edit'))), 403);
            $state = $old['salesReview']['state'] ?? 'draft';
            $allowed = match ($action) {
                'submit' => ['draft','returned'],
                'approve' => ['draft','returned','pending'],
                'return' => ['pending'],
            };
            abort_unless(in_array($state, $allowed, true)
                && in_array($old['status'] ?? 'draft', ['draft','sent'], true), 409, self::STALE);
            $data = $row->data;
            if ($action !== 'return') {
                $customer = Customer::find($row->customer_id ?: ($data['customerId'] ?? ''));
                abort_unless($customer && empty($customer->data['deletedAt'])
                    && ($customer->data['name'] ?? null) === ($data['customer'] ?? ''), 422, 'راجع العميل المرتبط بالعرض.');
                QuotationAmounts::normalize($data, true);
                // Apply the same rounding and invoice limits used by accounting before approval.
                $currency = QuotationAmounts::currency($data);
                Money::totals(QuotationAmounts::invoiceLines($data, $currency), $currency);
            }
            if ($action === 'submit') {
                $primary = DepartmentManagers::normalize(Setting::valueOf('department-managers'))['المبيعات'] ?? '';
                abort_unless($primary && User::where('employee_id', $primary)->where('active', true)
                    ->get()->contains(fn(User $account) => self::manager($account)
                        && RecordAccess::readable($account, 'quotations', $old, 'details')), 422,
                    'لا يوجد مدير مبيعات متاح لاعتماد العرض. راجع الإدارة.');
            }
            $note = trim($input['note'] ?? '');
            abort_if($action === 'return' && $note === '', 422, 'اكتب التعديل المطلوب.');
            $at = now()->toIso8601String();
            $data['salesReview'] = [
                'revision' => $row->version + 1,
                'state' => ['submit'=>'pending','approve'=>'approved','return'=>'returned'][$action],
                'byId' => (string)$user->id, 'by' => $user->name, 'at' => $at, 'note' => $note,
                'submittedBy' => $action === 'submit' ? (string)$user->id : ($old['salesReview']['submittedBy'] ?? null),
            ];
            $data['updatedAt'] = $at;
            $data['updatedBy'] = $user->name;
            $lock->increment('revision');
            $row->update(['data' => $data, 'version' => $row->version + 1]);
            $after = $row->document();
            Audit::record($user, 'sales', 'quotations', $row->id, $action, $old, $after);
            return ['quotation' => $after];
        }, 3);
    }
}
