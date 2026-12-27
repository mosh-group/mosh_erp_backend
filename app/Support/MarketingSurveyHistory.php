<?php

namespace App\Support;

use App\Models\{Customer, Setting, User};
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\{Crypt, DB};
use Illuminate\Support\Str;

/**
 * Encrypted, append-only pre-change copies. The list reads encrypted metadata
 * only. No answers, private notes or tokens enter the shared transaction log.
 */
final class MarketingSurveyHistory
{
    private static function prefix(Customer $customer): string
    {
        return 'marketing-survey-history:'.hash('sha256', (string) $customer->id).':';
    }

    /** Project the survey only. Old text-only discovery questions are still restorable. */
    private static function snapshot(array $data): array
    {
        $profile = $data['marketingProfile'] ?? [];
        $questions = [];
        foreach ((array) ($profile['discoveryQuestions'] ?? []) as $i => $row) {
            if (is_string($row)) $row = ['id' => 'QX'.$i, 'question' => $row, 'custom' => true];
            if (!is_array($row)) continue;
            $questions[] = array_filter(Arr::only($row, [
                'id', 'question', 'group', 'required', 'custom', 'answer', 'internalNote',
            ]), 'is_scalar');
        }
        return [
            'surveyName' => is_string($profile['surveyName'] ?? null) ? $profile['surveyName'] : '',
            'surveyBranches' => array_values(array_filter((array) ($profile['surveyBranches'] ?? []), 'is_string')),
            'questions' => $questions,
        ];
    }

    private static function seal(string $key, array $value): string
    {
        return Crypt::encryptString(json_encode([$key, $value], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private static function open(string $key, string $value): array
    {
        [$boundKey, $decoded] = json_decode(Crypt::decryptString($value), true, 512, JSON_THROW_ON_ERROR);
        abort_unless($boundKey === $key, 409, 'تعذّر التحقق من النسخة المحفوظة.');
        return $decoded;
    }

    /** Invoked by the Customer model inside the same transaction as the customer update. */
    public static function record(Customer $customer): void
    {
        if (!$customer->wasChanged('data')) return;
        $before = self::snapshot($customer->getOriginal('data') ?? []);
        if (R19Store::hash($before) === R19Store::hash(self::snapshot($customer->data))) return;

        $source = match (true) {
            request()->is('api/public/marketing-survey/submit') => 'customer',
            request()->is('api/marketing/surveys/restore') => 'restore',
            default => 'editor',
        };
        if ($source !== 'restore' && !$before['questions'] && !$before['surveyBranches']
            && $before['surveyName'] === '') return;

        $id = (string) Str::ulid();
        $key = self::prefix($customer).$id;
        $summary = [
            'id' => $id, 'createdAt' => now()->toIso8601String(), 'source' => $source,
            'actor' => $source === 'customer' ? 'العميل عبر الاستبيان' : (request()->user()?->name ?? 'النظام'),
            'questionCount' => count($before['questions']),
            'answeredCount' => count(array_filter($before['questions'], fn ($row) => filled($row['answer'] ?? null))),
        ];
        Setting::create(['id' => $key, 'version' => 1, 'value' => [
            'summary' => self::seal($key.':summary', $summary),
            'survey' => self::seal($key.':survey', $before),
        ]]);
    }

    public static function forget(Customer $customer): void
    {
        Setting::where('id', 'like', self::prefix($customer).'%')->delete();
    }

    private static function version(Customer $customer, string $id): array
    {
        $key = self::prefix($customer).$id;
        $row = Setting::find($key);
        abort_unless($row, 404, 'النسخة غير موجودة.');
        return self::open($key.':summary', $row->value['summary'])
            + self::open($key.':survey', $row->value['survey']);
    }

    public static function history(User $user, string $customerId, ?string $versionId): array
    {
        abort_unless(MarketingSurveyLock::manager($user), 403);
        $customer = Customer::findOrFail($customerId);
        abort_if(!empty($customer->data['deletedAt']), 404);
        if ($versionId !== null) return ['version' => self::version($customer, $versionId)];
        $rows = Setting::where('id', 'like', self::prefix($customer).'%')->orderByDesc('id')
            ->get(['id', 'value->summary as summary']);
        return ['versions' => $rows->map(fn (Setting $row) => self::open($row->id.':summary', $row->summary))->all()];
    }

    public static function restore(User $user, string $customerId, string $versionId, int $version): array
    {
        abort_unless(MarketingSurveyLock::manager($user), 403);
        return DB::transaction(function () use ($user, $customerId, $versionId, $version) {
            $locked = DB::table('app_locks')->where('id', 'business')->increment('revision');
            abort_unless($locked === 1, 503);
            $manager = User::find($user->id);
            abort_unless($manager && $manager->auth_version === $user->auth_version
                && $manager->employee_id === $user->employee_id && MarketingSurveyLock::manager($manager), 403);

            $customer = Customer::whereKey($customerId)->lockForUpdate()->firstOrFail();
            $data = $customer->data;
            abort_if(!empty($data['deletedAt']) || ($data['active'] ?? true) === false, 404);
            abort_unless($version === $customer->version, 409, 'تغيّر ملف العميل. حدّث الملف قبل استعادة النسخة.');
            $target = self::version($customer, $versionId);
            $data['updatedAt'] = now()->toIso8601String();
            $data['updatedBy'] = $manager->name;
            $data['marketingProfile'] = array_replace($data['marketingProfile'] ?? [], [
                'surveyName' => $target['surveyName'], 'surveyBranches' => $target['surveyBranches'],
                'discoveryQuestions' => $target['questions'],
                'updatedAt' => $data['updatedAt'], 'updatedBy' => $manager->name,
            ]);
            abort_if(R19Store::hash(self::snapshot($customer->data)) === R19Store::hash(self::snapshot($data)),
                409, 'هذه النسخة مطابقة للاستبيان الحالي.');

            // Only the verified restore may bypass editing restrictions. The existing lock
            // is preserved, and the observer records the displaced survey for reversal.
            MarketingSurveyLock::allowRestore($manager, $customer, fn () => $customer->update([
                'data' => $data, 'version' => $customer->version + 1,
            ]));
            MarketingSurveys::invalidate($customer);
            Audit::record($manager, 'marketing', 'marketing-surveys', $customer->id, 'restore', null,
                ['versionId' => $versionId, 'version' => $customer->version]);
            return ['success' => true, '_version' => $customer->version];
        }, 3);
    }
}
