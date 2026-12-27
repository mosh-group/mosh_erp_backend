<?php

namespace App\Support;

use App\Models\{Setting, User};
use Illuminate\Support\Facades\{Crypt, DB};
use Illuminate\Support\Str;

/** These templates are private to the account, outside customer documents and shared undo history. */
final class MarketingTemplates
{
    private const LIMIT = 50;

    private static function key(User $user): string
    {
        return '_marketing_templates:'.R19Store::hash([$user->id, $user->employee_id]);
    }

    public static function forget(User $user): void
    {
        Setting::whereKey(self::key($user))->delete();
    }

    public static function index(User $user): array
    {
        abort_unless(MarketingQuestions::eligible($user), 403);
        return ['templates' => self::read($user, R19Store::get(self::key($user)))];
    }

    private static function read(User $user, ?array $record): array
    {
        if (!$record) return [];
        $stored = json_decode(Crypt::decryptString($record['sealed']), true, 512, JSON_THROW_ON_ERROR);
        abort_unless($stored['owner'] === $user->id, 403);
        return $stored['templates'];
    }

    public static function save(User $user, string $name, mixed $rows): array
    {
        abort_unless(MarketingQuestions::eligible($user), 403);
        $questions = MarketingQuestions::fields($rows, true);
        abort_unless($questions, 422, 'تحقق من الأسئلة. يمكن حفظ ما يصل إلى ١٠٠ سؤال في القالب.');
        return self::change($user, ['id' => (string) Str::ulid(), 'name' => trim($name), 'questions' => $questions]);
    }

    public static function delete(User $user, string $id): array
    {
        return self::change($user, null, $id);
    }

    private static function change(User $user, ?array $new, ?string $delete = null): array
    {
        return DB::transaction(function () use ($user, $new, $delete) {
            $owner = User::whereKey($user->id)->lockForUpdate()->first();
            abort_unless(MarketingQuestions::eligible($owner) && $owner->auth_version === $user->auth_version
                && $owner->employee_id === $user->employee_id, 403);
            $key = self::key($owner);
            $current = R19Store::get($key);
            $templates = self::read($owner, $current);
            if ($new) {
                abort_if(count($templates) >= self::LIMIT, 422, 'لديك ٥٠ قالباً. احذف قالباً قبل إضافة آخر.');
                array_unshift($templates, $new);
            } else {
                $index = array_search($delete, array_column($templates, 'id'), true);
                abort_if($index === false, 404, 'القالب غير موجود.');
                array_splice($templates, $index, 1);
            }
            $payload = ['owner' => $owner->id, 'templates' => $templates];
            $sealed = Crypt::encryptString(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            R19Store::put($key, ['sealed' => $sealed], $current['_version'] ?? 0);
            return ['templates' => $templates, 'id' => $new['id'] ?? $delete];
        }, 3);
    }
}
