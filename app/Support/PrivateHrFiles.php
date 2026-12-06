<?php

namespace App\Support;

use App\Models\{HrRequest, StoredFile, User};

final class PrivateHrFiles
{
    public const MEDICAL_REPORT = 'hr-medical-report';
    public const MEDICAL_REPORT_TYPES = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];

    public static function isPrivate(?string $kind): bool
    {
        return in_array($kind, [R19HrCompensation::FILE_KIND, ExternalContactDirectory::FILE_KIND, self::MEDICAL_REPORT, ProfilePhotoChange::FILE_KIND], true);
    }

    public static function authorizeUpload(User $actor, ?string $kind, ?int $size = null): void
    {
        R19HrCompensation::authorizeUpload($actor, $kind);
        if ($kind === ProfilePhotoChange::FILE_KIND) {
            ProfilePhotoChange::authorizeUpload($actor, $size);
        }
        if ($kind === self::MEDICAL_REPORT) {
            abort_unless($actor->employee_id || $actor->allows('hr', 'create'), 403);
        }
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
            self::MEDICAL_REPORT => self::canReadMedicalReport($actor, $file),
            ProfilePhotoChange::FILE_KIND => ProfilePhotoChange::canReadFile($actor, $file),
            default => false,
        };
    }

    private static function canReadMedicalReport(User $actor, StoredFile $file): bool
    {
        if (!$actor->active || $actor->must_change) {
            return false;
        }
        if ((string) $file->owner_id === (string) $actor->id) {
            return true;
        }

        $requests = $file->links()->where('resource', 'hr-requests')->select('record_id');
        return HrRequest::whereIn('id', $requests)->get()->contains(function (HrRequest $request) use ($actor, $file) {
            $record = $request->document();
            return ($record['type'] ?? null) === 'sick_leave'
                && ($record['data']['medicalReportKey'] ?? null) === $file->logical_key
                && RecordAccess::readable($actor, 'hr-requests', $record, 'details');
        });
    }
}

