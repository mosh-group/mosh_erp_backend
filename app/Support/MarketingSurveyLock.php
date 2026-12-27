<?php

namespace App\Support;

use App\Models\{Customer, Setting, User};
use App\Services\R34\CommandContext;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/** Lock state lives outside customer JSON, so importing or undoing customer data cannot unlock a survey. */
final class MarketingSurveyLock
{
    private const PREFIX = '_marketing_survey_lock:';
    private const RESTORE = 'marketing-survey-manager-restore';
    private const FIELDS = ['discoveryQuestions', 'surveyName', 'surveyBranches'];

    public static function manager(User $user): bool
    {
        if (!$user->active || $user->must_change) return false;
        if ($user->root()) return true;
        $primary = DepartmentManagers::coverage()['primary'][SocialSubtaskFlow::MARKETING] ?? null;
        return $primary && $primary === $user->employee_id && DepartmentManagers::eligibleEmployee($user->employee)
            && empty($user->employee->data['deletedAt']);
    }

    private static function key(Customer $customer): string
    {
        return self::PREFIX.hash('sha256', (string)$customer->id);
    }

    public static function locked(Customer $customer): bool
    {
        return (bool)(R19Store::get(self::key($customer))['locked'] ?? false);
    }

    public static function ensureOpen(Customer $customer): void
    {
        abort_if(self::locked($customer), 409, 'الاستبيان مقفل. اطلب موافقة مدير التسويق لتعديله.');
    }

    /** The history service has already selected an immutable saved version and locked this customer. */
    public static function allowRestore(User $user, Customer $customer, callable $restore): mixed
    {
        abort_unless(self::manager($user), 403);
        return CommandContext::run(self::RESTORE, (string)spl_object_id($customer), $restore);
    }

    public static function guard(Customer $customer): void
    {
        if (!$customer->isDirty('data') || CommandContext::permits(self::RESTORE, (string)spl_object_id($customer))) return;
        $before = Arr::only((array)($customer->getOriginal('data')['marketingProfile'] ?? []), self::FIELDS);
        $after = Arr::only((array)($customer->data['marketingProfile'] ?? []), self::FIELDS);
        // JSON object key order can change across database drivers. The order of the question list matters.
        if ($before !== $after && R19Store::hash($before) !== R19Store::hash($after)) self::ensureOpen($customer);
    }

    public static function forget(Customer $customer): void
    {
        Setting::whereKey(self::key($customer))->delete();
    }

    private static function validateCompletion(Customer $customer): void
    {
        $rows = $customer->data['marketingProfile']['discoveryQuestions'] ?? [];
        $fields = MarketingQuestions::fields($rows);
        abort_unless($fields, 422, 'أضف أسئلة الاستبيان واحفظ الإجابات قبل الإنهاء.');
        $answers = array_map(static fn (array $row) => [
            'id'=>$row['id'], 'answer'=>$row['answer'] ?? '',
        ], $rows);
        MarketingQuestions::answers($fields, $answers);
    }

    private static function completed(Customer $customer, ?User $actor): array
    {
        return [
            'customerId'=>$customer->id, 'locked'=>true, 'pending'=>false,
            'completedAt'=>now()->toIso8601String(), 'completedBy'=>$actor?->name ?? 'العميل عبر الاستبيان',
            'completedById'=>$actor?->id,
        ];
    }

    /** The single-use guest submission already owns the business lock and advances the customer version. */
    public static function completeSubmission(Customer $customer): void
    {
        $key = self::key($customer);
        $previous = R19Store::get($key);
        abort_if(!empty($previous['locked']), 410);
        $record = self::completed($customer, null);
        R19Store::put($key, $record, $previous['_version'] ?? 0);
        Audit::record(null, 'marketing', 'marketing-survey-locks', $customer->id, 'complete', null, $record);
    }

    private static function customer(User $actor, string $id, bool $write = false): Customer
    {
        $manager = self::manager($actor);
        abort_unless($manager || MarketingQuestions::eligible($actor), 403);
        $customer = Customer::query()->when($write, fn ($q) => $q->lockForUpdate())->find($id);
        abort_unless($customer && empty($customer->data['deletedAt'])
            && ($manager || MarketingQuestions::canManage($actor, $customer)), 404);
        return $customer;
    }

    private static function ownRequest(User $actor, array $record): bool
    {
        return ($record['requesterId'] ?? null) === $actor->id
            || ($actor->employee_id && ($record['requesterEmployeeId'] ?? null) === $actor->employee_id);
    }

    private static function state(User $actor, Customer $customer, array $record): array
    {
        $manager = self::manager($actor);
        return [
            '_version'=>$customer->version, 'locked'=>$record['locked'] ?? false,
            'canManage'=>$manager, 'pending'=>$record['pending'] ?? false,
            'canDecide'=>$manager && !empty($record['pending']) && !self::ownRequest($actor, $record),
            'completedAt'=>$record['completedAt'] ?? null, 'completedBy'=>$record['completedBy'] ?? null,
            'requestedBy'=>$record['requestedBy'] ?? null, 'requestedAt'=>$record['requestedAt'] ?? null,
            'reason'=>$record['reason'] ?? null, 'decision'=>$record['decision'] ?? null,
            'decidedBy'=>$record['decidedBy'] ?? null, 'decidedAt'=>$record['decidedAt'] ?? null,
            'decisionReason'=>$record['decisionReason'] ?? null,
        ];
    }

    public static function status(User $actor, string $id): array
    {
        $customer = self::customer($actor, $id);
        return self::state($actor, $customer, R19Store::get(self::key($customer)) ?? []);
    }

    public static function requests(User $actor): array
    {
        abort_unless(self::manager($actor), 403);
        $queue = Setting::query()->whereRaw('substr(id, 1, ?) = ?', [strlen(self::PREFIX), self::PREFIX])
            ->where('value->pending', true)->get(['value'])->pluck('value')->sortBy('requestedAt');
        $customers = Customer::whereKey($queue->pluck('customerId')->all())
            ->whereNull('data->deletedAt')->get(['id', 'data', 'version'])->keyBy('id');
        $out = [];
        foreach ($queue as $record) {
            $customer = $customers->get($record['customerId']);
            if (!$customer) continue;
            $out[] = [
                'customerId'=>$customer->id, 'customerName'=>$customer->data['name'] ?? '',
                'requestedBy'=>$record['requestedBy'], 'reason'=>$record['reason'],
                'requestedAt'=>$record['requestedAt'], '_version'=>$customer->version,
                'canDecide'=>!self::ownRequest($actor, $record),
            ];
        }
        return ['requests'=>$out];
    }

    public static function change(User $user, array $input): array
    {
        return DB::transaction(function () use ($user, $input) {
            abort_unless(DB::table('app_locks')->where('id', 'business')->increment('revision') === 1, 503);
            $actor = $user->fresh();
            abort_unless($actor && $actor->auth_version === $user->auth_version
                && $actor->employee_id === $user->employee_id, 403);
            $action = $input['action'];
            if (in_array($action, ['approve', 'reject'], true)) abort_unless(self::manager($actor), 403);
            $customer = self::customer($actor, $input['customerId'], true);
            abort_unless($customer->version === (int)$input['_version'], 409, 'تغيّر ملف العميل. حدّث البيانات ثم أعد المحاولة.');
            $key = self::key($customer);
            $old = R19Store::get($key) ?? [];
            $record = $old;
            $now = now()->toIso8601String();
            $reason = trim($input['reason'] ?? '');
            if ($action === 'complete') {
                abort_if(!empty($old['locked']), 409, 'الاستبيان مقفل بالفعل.');
                self::validateCompletion($customer);
                $record = self::completed($customer, $actor);
                MarketingSurveys::invalidate($customer);
            } elseif ($action === 'request') {
                abort_unless(!empty($old['locked']), 409, 'الاستبيان مفتوح للتعديل.');
                abort_if(!empty($old['pending']), 409, 'يوجد طلب تعديل بانتظار القرار.');
                $record = array_replace($record, [
                    'pending'=>true, 'requestedAt'=>$now, 'requestedBy'=>$actor->name,
                    'requesterId'=>$actor->id, 'requesterEmployeeId'=>$actor->employee_id,
                    'reason'=>$reason, 'decision'=>null, 'decidedBy'=>null, 'decidedById'=>null,
                    'decidedAt'=>null, 'decisionReason'=>null,
                ]);
            } else {
                abort_unless(in_array($action, ['approve', 'reject'], true) && self::manager($actor), 403);
                abort_unless(!empty($old['locked']) && !empty($old['pending']), 409, 'لا يوجد طلب تعديل معلّق.');
                abort_if(self::ownRequest($actor, $old), 403, 'لا يمكنك البت في طلبك الشخصي.');
                $record = array_replace($record, [
                    'locked'=>$action !== 'approve', 'pending'=>false, 'decision'=>$action,
                    'decidedBy'=>$actor->name, 'decidedById'=>$actor->id, 'decidedAt'=>$now, 'decisionReason'=>$reason,
                ]);
            }
            R19Store::put($key, $record, $old['_version'] ?? 0);
            // Invalidate stale decisions, open editors and ordinary undo requests from before this transition.
            $customer->update(['version'=>$customer->version + 1]);
            Audit::record($actor, 'marketing', 'marketing-survey-locks', $customer->id, $action,
                null, Arr::except($record, ['_version']));
            return self::state($actor, $customer, $record);
        }, 3);
    }
}
