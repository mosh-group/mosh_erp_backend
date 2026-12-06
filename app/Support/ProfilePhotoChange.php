<?php

namespace App\Support;

use App\Models\{Employee, HrRequest, StoredFile, User};
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\{Storage, Validator};

final class ProfilePhotoChange
{
    public const REQUEST_TYPE = 'profile_photo_change';
    public const FILE_KIND = 'hr-profile-photo';
    public const MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
    public const MAX_BYTES = 5 * 1024 * 1024;

    private const PHOTO_FIELDS = ['photoKey', 'photoName', 'photoUpdatedAt'];
    private const RESULT_FIELDS = ['finalSeenAt', 'finalSeenBy', 'resultSeenAt', 'resultSeenBy', 'employeeSeenAt', 'employeeSeenBy'];

    public static function isRequest(array $request): bool
    {
        return ($request['type'] ?? null) === self::REQUEST_TYPE;
    }

    private static function isActiveEmployee(?Employee $employee): bool
    {
        return $employee && empty($employee->data['archivedAt']) && R19HrAccess::activeEmployee($employee);
    }

    public static function authorizeUpload(User $actor, ?int $size): void
    {
        abort_unless($actor->active && !$actor->must_change && self::isActiveEmployee($actor->employee), 403,
            'رفع صورة الحساب متاح للموظف النشط المرتبط بالحساب.');
        abort_if($size !== null && $size > self::MAX_BYTES, 422, 'حجم الصورة يجب ألا يتجاوز 5 ميغابايت.');
    }

    private static function hasReviewAccess(User $actor): bool
    {
        return R19HrAccess::hr($actor, 'details') || R19HrAccess::hr($actor, 'approve');
    }

    public static function canReadRequest(User $actor, array $request): bool
    {
        return $actor->active && !$actor->must_change
            && (RecordAccess::own($actor, $request) || self::hasReviewAccess($actor));
    }

    public static function canDecide(User $actor, array $request): bool
    {
        return !$actor->must_change && R19HrAccess::hr($actor, 'approve') && !RecordAccess::own($actor, $request);
    }

    public static function canReadFile(User $actor, StoredFile $file): bool
    {
        if (!$actor->active || $actor->must_change) {
            return false;
        }
        $requests = HrRequest::whereIn('id', $file->links()->where('resource', 'hr-requests')->select('record_id'))->get();
        if ($requests->isEmpty()) {
            return $file->owner_id === $actor->id && self::isActiveEmployee($actor->employee);
        }
        return $requests->contains(fn (HrRequest $request) => self::isRequest($request->data)
            && ($request->data['data']['profilePhotoKey'] ?? null) === $file->logical_key
            && self::canReadRequest($actor, $request->document()));
    }

    public static function guardOwnProfileWrite(User $actor, ?array $old, array $new): void
    {
        if (!$old || (string) $actor->employee_id !== (string) ($old['id'] ?? '')) {
            return;
        }
        foreach (self::PHOTO_FIELDS as $field) {
            abort_if(($old[$field] ?? '') !== ($new[$field] ?? ''), 403,
                'أرسل طلب تغيير صورة الحساب إلى الموارد البشرية.');
        }
    }

    public static function authorizeRequestWrite(User $actor, string $action, ?array $old, array $new): void
    {
        if ($action === 'create') {
            abort_unless($actor->active && !$actor->must_change && RecordAccess::own($actor, $new), 403);
            return;
        }

        abort_unless($action === 'edit' && $old && self::isRequest($old), 403);
        $metadata = ['_version', 'updatedAt', 'updatedBy', 'createdAt', 'createdBy'];
        if (RecordAccess::own($actor, $old) && ($old['status'] ?? '') !== 'pending'
            && Arr::except($old, [...$metadata, ...self::RESULT_FIELDS]) === Arr::except($new, [...$metadata, ...self::RESULT_FIELDS])) {
            return;
        }

        abort_unless(self::canDecide($actor, $old), 403);
        abort_unless(($old['status'] ?? '') === 'pending', 409, 'أُغلق طلب تغيير الصورة.');
        abort_unless(in_array($new['status'] ?? '', ['approved', 'rejected'], true), 422);
        $decisionFields = [...$metadata, 'status', 'history', 'completedAt'];
        abort_unless(Arr::except($old, $decisionFields) === Arr::except($new, $decisionFields), 422);
    }

    public static function prepare(User $actor, Employee $employee, array &$request): void
    {
        abort_unless(self::isActiveEmployee($employee), 403);
        $prior = HrRequest::where('employee_id', $employee->id)->where('data->type', self::REQUEST_TYPE)
            ->whereIn('status', ['pending', 'approved'])->pluck('status');
        abort_if($prior->contains('approved'), 409, 'تم تغيير صورة حسابك مرة واحدة.');
        abort_if($prior->contains('pending'), 409, 'عندك طلب تغيير صورة قيد المراجعة.');

        $input = Validator::make($request['data'] ?? [], ['profilePhotoKey' => 'required|string|max:190'])->validate();
        $file = self::file($input['profilePhotoKey']);
        abort_unless($file->owner_id === $actor->id, 403, 'اختر صورة رفعتها من حسابك.');
        abort_if($file->links()->exists(), 409, 'الصورة مرتبطة بطلب سابق.');

        $request['data'] = [
            'profilePhotoKey' => $file->logical_key,
            'profilePhotoName' => $file->name,
            'previousProfilePhotoKey' => $employee->data['photoKey'] ?? '',
        ];
        $request['history'] = [];
    }

    public static function fileForRequest(array $request): StoredFile
    {
        return self::file((string) ($request['data']['profilePhotoKey'] ?? ''));
    }

    public static function apply(User $reviewer, array $request, string $transactionId): array
    {
        abort_unless(self::canDecide($reviewer, $request), 403);
        $employee = Employee::query()->lockForUpdate()->find($request['employeeId']);
        abort_unless(self::isActiveEmployee($employee), 422, 'ملف الموظف غير نشط.');
        abort_if(HrRequest::where('employee_id', $employee->id)->where('data->type', self::REQUEST_TYPE)
            ->where('status', 'approved')->whereKeyNot($request['id'])->exists(), 409, 'تم تغيير صورة هذا الحساب مرة واحدة.');
        abort_unless(($employee->data['photoKey'] ?? '') === ($request['data']['previousProfilePhotoKey'] ?? ''),
            409, 'تغيّرت الصورة الحالية. يمكن رفض الطلب وإرسال طلب جديد.');
        $file = self::fileForRequest($request);
        abort_unless($file->links()->where('resource', 'hr-requests')->where('record_id', $request['id'])->exists(), 422);

        $before = $employee->document();
        Records::replaceEmployeePhotoLink($employee, $file);
        $at = now()->toIso8601String();
        $employee->update([
            'data' => array_replace($employee->data, [
                'photoKey' => $file->logical_key,
                'photoName' => $file->name,
                'photoUpdatedAt' => $at,
                'updatedAt' => $at,
                'updatedBy' => $reviewer->name,
            ]),
            'version' => $employee->version + 1,
        ]);
        $after = $employee->document();
        Audit::record($reviewer, 'hr', 'employees', (string) $employee->id, 'profile_photo_approved', $before, $after, $transactionId);

        return ['resource' => 'employees', 'id' => (string) $employee->id, 'before' => $before, 'after' => $after];
    }

    private static function file(string $key): StoredFile
    {
        $file = StoredFile::includingPrivateHrAttachments()->where('kind', self::FILE_KIND)
            ->where('logical_key', $key)->first();
        abort_unless($file && in_array($file->mime, self::MIME_TYPES, true)
            && (int) $file->size > 0 && (int) $file->size <= self::MAX_BYTES
            && Storage::disk('local')->exists($file->path), 422, 'ارفع صورة JPG أو PNG أو WebP صالحة.');

        return $file;
    }
}
