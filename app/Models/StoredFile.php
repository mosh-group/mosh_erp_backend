<?php

namespace App\Models;

use App\Support\{ExternalContactDirectory, PrivateHrFiles, ProfilePhotoChange, R19HrCompensation};
use Illuminate\Database\Eloquent\{Builder, Model};

/**
 * @method static Builder<StoredFile> includingHrCompensation()
 * @method static Builder<StoredFile> includingPrivateHrAttachments()
 */
class StoredFile extends Model
{
    private const HR_COMPENSATION_SCOPE = 'private-hr-compensation';
    private const HR_EXTERNAL_CONTACT_SCOPE = 'private-hr-external-contact';
    private const HR_MEDICAL_REPORT_SCOPE = 'private-hr-medical-report';
    private const HR_PROFILE_PHOTO_SCOPE = 'private-hr-profile-photo';

    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];

    protected static function booted(): void
    {
        // Dedicated attachments are accessible through the HR file ACL.
        // Generic records and share/export flows cannot select them.
        static::addGlobalScope(self::HR_COMPENSATION_SCOPE, function (Builder $query) {
            $query->where($query->qualifyColumn('kind'), '!=', R19HrCompensation::FILE_KIND);
        });
        static::addGlobalScope(self::HR_EXTERNAL_CONTACT_SCOPE, function (Builder $query) {
            $query->where($query->qualifyColumn('kind'), '!=', ExternalContactDirectory::FILE_KIND);
        });
        static::addGlobalScope(self::HR_MEDICAL_REPORT_SCOPE, function (Builder $query) {
            $query->where($query->qualifyColumn('kind'), '!=', PrivateHrFiles::MEDICAL_REPORT);
        });
        static::addGlobalScope(self::HR_PROFILE_PHOTO_SCOPE, function (Builder $query) {
            $query->where($query->qualifyColumn('kind'), '!=', ProfilePhotoChange::FILE_KIND);
        });
    }

    public function scopeIncludingHrCompensation(Builder $query): Builder
    {
        return $query->withoutGlobalScope(self::HR_COMPENSATION_SCOPE);
    }

    public function scopeIncludingPrivateHrAttachments(Builder $query): Builder
    {
        return $query->withoutGlobalScopes([self::HR_COMPENSATION_SCOPE, self::HR_EXTERNAL_CONTACT_SCOPE, self::HR_MEDICAL_REPORT_SCOPE, self::HR_PROFILE_PHOTO_SCOPE]);
    }

    public function links() { return $this->hasMany(FileLink::class, 'file_id'); }
    public function owner() { return $this->belongsTo(User::class, 'owner_id'); }
    public function document(): array { return ['key'=>$this->logical_key,'name'=>$this->name,'mime'=>$this->mime,'kind'=>$this->kind,'size'=>(int)$this->size]; }
}

