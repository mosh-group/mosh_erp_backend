<?php

namespace App\Support;

use App\Models\{StoredFile, User};

final class PrivateHrFiles
{
    public static function isPrivate(?string $kind): bool
    {
        return in_array($kind, [R19HrCompensation::FILE_KIND, ExternalContactDirectory::FILE_KIND], true);
    }

    public static function authorizeUpload(User $actor, ?string $kind, ?int $size = null): void
    {
        R19HrCompensation::authorizeUpload($actor, $kind);
        if ($kind === ExternalContactDirectory::FILE_KIND) {
            abort_unless(ExternalContactDirectory::canManage($actor), 403);
            abort_if($size !== null && $size > ExternalContactDirectory::PHOTO_MAX_BYTES, 422,
                'حجم صورة جهة الاتصال يجب ألا يتجاوز 10 ميغابايت.');
        }
    }

    public static function canRead(User $actor, StoredFile $file): bool
    {
        return match ($file->kind) {
            R19HrCompensation::FILE_KIND => R19HrCompensation::canReadFile($actor, $file),
            ExternalContactDirectory::FILE_KIND => ExternalContactDirectory::canReadPhoto($actor, $file),
            default => false,
        };
    }
}

