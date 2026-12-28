<?php

namespace App\Support;

use App\Models\{FileLink, StoredFile, User};
use Illuminate\Support\Facades\{DB, Storage, Validator};
use Illuminate\Support\Str;

final class ExternalContactDirectory
{
    public const FILE_KIND = 'hr-external-contact';
    public const PHOTO_MAX_BYTES = 10 * 1024 * 1024;
    public const PHOTO_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
    private const RESOURCE = 'r19-hr-external-contact';
    private const PREFIX = '_r19_hr_external_contact_';
    private const OPTIONAL_FIELDS = ['mobile1', 'mobile2', 'address', 'portfolioUrl', 'projectRate', 'dailyRate', 'photoKey'];
    private const RATES = ['projectRate', 'dailyRate'];

    public static function canManage(User $actor): bool
    {
        if ($actor->primaryAdmin()) return true;
        $accounts = config('mosh.external_contact_accounts', []);
        $employeeId = $accounts[(string) $actor->id] ?? null;

        return $actor->active && !$actor->must_change && $employeeId !== null && $employeeId === (string) $actor->employee_id;
    }

    public static function canReadPhoto(User $actor, StoredFile $file): bool
    {
        if (!self::canManage($actor)) {
            return false;
        }

        return FileLink::where('file_id', $file->id)->where('resource', self::RESOURCE)->exists()
            || ((string) $file->owner_id === (string) $actor->id && !$file->links()->exists());
    }

    public static function list(User $actor): array
    {
        self::authorize($actor);

        return DB::transaction(function () {
            $contacts = array_reverse(R19Store::documents(self::PREFIX));
            $ids = array_values(array_unique(array_filter(array_column($contacts, 'fileId'))));
            $files = [];
            foreach (array_chunk($ids, 400) as $batch) {
                foreach (StoredFile::includingPrivateHrAttachments()->where('kind', self::FILE_KIND)->whereIn('id', $batch)->get() as $file) {
                    if ($file->kind === self::FILE_KIND) {
                        $files[$file->id] = $file;
                    }
                }
            }

            return [
                'contacts' => array_map(fn (array $record) => self::project($record, $files[$record['fileId'] ?? ''] ?? null), $contacts),
                'canManage' => true,
            ];
        });
    }

    public static function save(User $actor, array $input, ?string $id = null): array
    {
        self::authorize($actor);
        foreach (self::OPTIONAL_FIELDS as $field) {
            if (($input[$field] ?? null) === '') {
                $input[$field] = null;
            }
        }
        $rateRule = ['nullable', 'numeric', 'regex:/^[0-9]{1,12}(?:\.[0-9]{1,2})?$/D'];
        $values = Validator::make($input, [
            'type' => ['required', 'in:influencer,freelancer'],
            'fullName' => ['required', 'string', 'max:200'],
            'mobile1' => ['nullable', 'string', 'max:50'],
            'mobile2' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:1000'],
            'portfolioUrl' => ['nullable', 'string', 'max:2048', 'url:http,https'],
            'projectRate' => $rateRule,
            'dailyRate' => $rateRule,
            'photoKey' => ['nullable', 'string', 'max:190'],
            '_version' => $id === null ? ['prohibited'] : ['required', 'integer', 'min:1'],
            'requestId' => ['required', 'string', 'min:8', 'max:128', 'regex:/^[A-Za-z0-9_.:-]+$/D'],
        ])->validate();
        $receipt = R19Store::commit($actor, self::RESOURCE.':'.($id ?? 'create'), $values,
            function (string $transaction) use ($actor, $id, $values) {
                self::authorize($actor);
                $contactId = $id ?? (string) Str::ulid();
                $key = self::PREFIX.$contactId;
                $old = $id === null ? null : R19Store::get($key);
                abort_if($id !== null && $old === null, 404, 'جهة الاتصال غير موجودة.');
                $version = $old['_version'] ?? 0;
                abort_unless((int) ($values['_version'] ?? 0) === $version, 409, 'تغير السجل. حدّث القائمة قبل الحفظ.');

                $record = array_replace($old ?? [], array_intersect_key($values, array_flip([
                    'type', 'fullName', 'mobile1', 'mobile2', 'address', 'portfolioUrl', ...self::RATES,
                ])), ['id' => $contactId]);
                foreach (self::RATES as $field) {
                    if (isset($record[$field])) {
                        $record[$field] = bcadd((string) $record[$field], '0', 2);
                    }
                }
                if (array_key_exists('photoKey', $values)) {
                    $record['fileId'] = self::linkPhoto($actor, $contactId, $values['photoKey']);
                }
                R19Store::put($key, $record, $version);
                Audit::record($actor, 'hr', self::RESOURCE, $contactId, $id === null ? 'create' : 'update', transaction: $transaction);

                return ['id' => $contactId];
            });

        self::authorize($actor);
        return DB::transaction(function () use ($receipt) {
            $record = R19Store::get(self::PREFIX.$receipt['id']);
            abort_unless($record, 404, 'جهة الاتصال غير موجودة.');
            $file = !empty($record['fileId'])
                ? StoredFile::includingPrivateHrAttachments()->where('kind', self::FILE_KIND)->find($record['fileId'])
                : null;

            return self::project($record, $file);
        });
    }

    private static function authorize(User $actor): void
    {
        abort_unless(self::canManage($actor), 403);
    }

    private static function linkPhoto(User $actor, string $id, ?string $key): ?string
    {
        $current = FileLink::where(['resource' => self::RESOURCE, 'record_id' => $id]);
        if ($key === null) {
            $current->delete();

            return null;
        }

        $file = StoredFile::includingPrivateHrAttachments()->where('kind', self::FILE_KIND)
            ->where('logical_key', $key)->lockForUpdate()->first();
        abort_unless($file?->kind === self::FILE_KIND && in_array($file->mime, self::PHOTO_TYPES, true), 422,
            'ارفع صورة من نموذج جهة الاتصال.');
        $alreadyLinked = (clone $current)->where('file_id', $file->id)->exists();
        abort_unless($alreadyLinked || ((string) $file->owner_id === (string) $actor->id && !$file->links()->exists()), 403);
        abort_unless(Storage::disk('local')->exists($file->path), 422, 'ملف الصورة غير موجود. أعد رفعه.');

        $current->where('file_id', '!=', $file->id)->delete();
        FileLink::firstOrCreate(['resource' => self::RESOURCE, 'record_id' => $id, 'file_id' => $file->id]);

        return (string) $file->id;
    }

    private static function project(array $record, ?StoredFile $file): array
    {
        return [
            'id' => $record['id'],
            'type' => $record['type'],
            'fullName' => $record['fullName'],
            'mobile1' => $record['mobile1'] ?? null,
            'mobile2' => $record['mobile2'] ?? null,
            'address' => $record['address'] ?? null,
            'portfolioUrl' => $record['portfolioUrl'] ?? null,
            'projectRate' => $record['projectRate'] ?? null,
            'dailyRate' => $record['dailyRate'] ?? null,
            'photo' => $file?->kind === self::FILE_KIND ? $file->document() : null,
            '_version' => $record['_version'],
        ];
    }
}

