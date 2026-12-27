<?php

namespace App\Support;

use App\Models\{Customer, Setting, User};
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * One current invitation per customer. Only digests are persisted. The reverse
 * index is an exact key lookup, never a scan of customer or settings records.
 */
final class MarketingSurveys
{
    private const UNAVAILABLE = 'هذا الرابط غير متاح. اطلب رابطاً جديداً من فريق التسويق.';
    private const INDEX = '_marketing_link:';
    private const GUIDE = [
        'mq-03' => 'audience', 'mq-05' => 'competitors', 'mq-12' => 'brandEssence',
        'mq-13' => 'keyMessages', 'mq-14' => 'tone', 'mq-15' => 'likes',
        'mq-16' => 'dislikes', 'mq-17' => 'colors', 'mq-18' => 'references',
    ];

    private static function key(Customer $customer): string
    {
        return '_marketing_survey:'.hash('sha256', (string) $customer->id);
    }

    private static function customer(User $user, string $id, bool $write = false): Customer
    {
        abort_unless(MarketingQuestions::eligible($user), 403);
        $query = Customer::whereKey($id);
        if ($write) $query->lockForUpdate();
        $customer = $query->first();
        if ($write) {
            $fresh = User::find($user->id);
            abort_unless(MarketingQuestions::eligible($fresh) && $fresh->auth_version === $user->auth_version
                && $fresh->employee_id === $user->employee_id, 403);
            $user = $fresh;
        }
        abort_unless($customer && empty($customer->data['deletedAt'])
            && MarketingQuestions::canManage($user, $customer), 404);
        return $customer;
    }

    private static function projection(?array $record): array
    {
        $status = $record['status'] ?? 'none';
        if ($status === 'active' && now()->gte($record['expiresAt'])) $status = 'expired';
        return [
            'status' => $status,
            'questionCount' => $record['questionCount'] ?? 0,
            'createdAt' => $record['createdAt'] ?? null,
            'expiresAt' => $record['expiresAt'] ?? null,
            'submittedAt' => $record['submittedAt'] ?? null,
        ];
    }

    public static function status(User $user, string $id): array
    {
        $customer = self::customer($user, $id);
        $record = R19Store::get(self::key($customer));
        $result = self::projection($record);
        if ($result['status'] === 'active' && !self::currentSurvey($record, $customer)) $result['status'] = 'stale';
        return $result;
    }

    public static function issue(User $user, string $id, ?int $version): array
    {
        return DB::transaction(function () use ($user, $id, $version) {
            $customer = self::customer($user, $id, true);
            MarketingSurveyLock::ensureOpen($customer);
            abort_if($version !== null && $version !== $customer->version, 409, 'تغيّر ملف العميل. حدّث الملف قبل إنشاء الرابط.');
            $survey = MarketingQuestions::survey($customer->data);
            abort_unless($survey, 422, 'تحقق من اسم العميل والأسئلة المحفوظة. يجب أن يتوفر سؤال واحد بلا إجابة على الأقل.');
            $key = self::key($customer);
            $previous = R19Store::get($key);
            if (isset($previous['digest'])) Setting::whereKey(self::INDEX.$previous['digest'])->delete();

            $token = bin2hex(random_bytes(32));
            $digest = hash('sha256', $token);
            $now = now()->toImmutable();
            $record = [
                'status' => 'active', 'issuer' => $user->id, 'employeeId' => $user->employee_id, 'digest' => $digest,
                'fingerprint' => $survey['fingerprint'], 'questionCount' => count($survey['questions']),
                'createdAt' => $now->toIso8601String(), 'expiresAt' => $now->addDays(14)->toIso8601String(),
            ];
            R19Store::put(self::INDEX.$digest, ['customerId' => $customer->id], 0);
            R19Store::put($key, $record, $previous['_version'] ?? 0);
            Audit::record($user, 'marketing', 'marketing-surveys', $customer->id, 'issue');
            return ['token' => $token] + self::projection($record);
        }, 3);
    }

    public static function revoke(User $user, string $id): array
    {
        return DB::transaction(function () use ($user, $id) {
            $customer = self::customer($user, $id, true);
            $record = R19Store::get(self::key($customer));
            if (($record['status'] ?? null) === 'active') {
                $record = self::finish($customer, $record, 'revoked');
                Audit::record($user, 'marketing', 'marketing-surveys', $customer->id, 'revoke');
            }
            return self::projection($record);
        }, 3);
    }

    private static function finish(Customer $customer, array $record, string $status): array
    {
        Setting::whereKey(self::INDEX.$record['digest'])->delete();
        unset($record['digest'], $record['fingerprint']);
        $record['status'] = $status;
        if ($status === 'submitted') $record['submittedAt'] = now()->toIso8601String();
        return R19Store::put(self::key($customer), $record, $record['_version']);
    }

    public static function invalidate(Customer $customer): void
    {
        $record = R19Store::get(self::key($customer));
        if (($record['status'] ?? null) === 'active') self::finish($customer, $record, 'stale');
    }

    /** Invalidate even if someone later undoes a question change or restores an archived customer. */
    public static function customerChanged(Customer $customer, bool $deleted = false): void
    {
        $key = self::key($customer);
        $record = R19Store::get($key);
        if (!$record) return;
        if ($deleted) {
            if (isset($record['digest'])) Setting::whereKey(self::INDEX.$record['digest'])->delete();
            Setting::whereKey($key)->delete();
        } elseif ($record['status'] === 'active'
            && (MarketingQuestions::survey($customer->data)['fingerprint'] ?? null) !== $record['fingerprint']) {
            self::finish($customer, $record, 'stale');
        }
    }

    private static function currentSurvey(array $record, Customer $customer): ?array
    {
        if (MarketingSurveyLock::locked($customer)) return null;
        $survey = MarketingQuestions::survey($customer->data);
        if (!$survey || $survey['fingerprint'] !== $record['fingerprint']) return null;
        $issuer = User::find($record['issuer']);
        if (!MarketingQuestions::canManage($issuer, $customer) || $issuer->employee_id !== $record['employeeId']) return null;
        return Arr::only($survey, ['customerName', 'questions']);
    }

    private static function lookup(mixed $token): array
    {
        abort_unless(is_string($token) && preg_match('/\A[a-f0-9]{64}\z/', $token), 410, self::UNAVAILABLE);
        $digest = hash('sha256', $token);
        $entry = R19Store::get(self::INDEX.$digest);
        abort_unless($entry, 410, self::UNAVAILABLE);
        return [$entry['customerId'], $digest];
    }

    private static function resolve(string $id, string $digest, bool $write = false): array
    {
        $query = Customer::whereKey($id);
        if ($write) $query->lockForUpdate();
        $customer = $query->first();
        abort_unless($customer, 410, self::UNAVAILABLE);
        $record = R19Store::get(self::key($customer));
        abort_unless(self::projection($record)['status'] === 'active'
            && hash_equals($record['digest'], $digest), 410, self::UNAVAILABLE);
        $survey = self::currentSurvey($record, $customer);
        abort_unless($survey, 410, self::UNAVAILABLE);
        return [$survey, $record, $customer];
    }

    public static function preview(mixed $token): array
    {
        return self::resolve(...self::lookup($token))[0];
    }

    public static function submit(mixed $token, mixed $answers): void
    {
        // Reject random tokens before locking. Recheck against the current invitation
        // under the ERP transaction lock so simultaneous staff edits cannot get lost.
        [$id, $digest] = self::lookup($token);
        DB::transaction(function () use ($id, $digest, $answers) {
            $locked = DB::table('app_locks')->where('id', 'business')->increment('revision');
            abort_unless($locked === 1, 503, 'تعذّر حفظ الإجابات حالياً.');
            [$survey, $record, $customer] = self::resolve($id, $digest, true);
            $map = MarketingQuestions::answers($survey['questions'], $answers);
            $data = $customer->data;
            $profile = &$data['marketingProfile'];
            foreach ($profile['discoveryQuestions'] as &$question) {
                $key = $question['id'];
                if (!isset($map[$key])) continue;
                $question['answer'] = $map[$key];
                $field = self::GUIDE[$key] ?? null;
                if ($field && !($question['custom'] ?? false)
                    && is_array($profile['guide'] ?? []) && blank($profile['guide'][$field] ?? null)) {
                    $profile['guide'][$field] = $map[$key];
                }
            }
            unset($question);
            $record = self::finish($customer, $record, 'submitted');
            $profile['updatedAt'] = $data['updatedAt'] = $record['submittedAt'];
            $profile['updatedBy'] = $data['updatedBy'] = 'العميل عبر الاستبيان';
            $customer->update(['data' => $data, 'version' => $customer->version + 1]);
            MarketingSurveyLock::completeSubmission($customer);
            Audit::record(null, 'marketing', 'marketing-surveys', $id, 'submit', null,
                ['answerCount' => count($map), 'version' => $customer->version]);
        }, 3);
    }
}
