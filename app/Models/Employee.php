<?php
namespace App\Models;

use App\Support\SocialDepartments;

class Employee extends DataRecord
{
    protected $table = 'employees';
    public function getDepartmentAttribute(?string $value): ?string
    {
        return SocialDepartments::employee($value, $this->attributes['id'] ?? null);
    }

    public function getDataAttribute(?string $value): ?array
    {
        $data = $this->fromJson($value);
        if (isset($data['department'])) $data['department'] = $this->getDepartmentAttribute($data['department']);
        return $data;
    }

    public function tasks() { return $this->hasMany(Task::class, 'employee_id'); }
    public function account() { return $this->hasOne(User::class, 'employee_id'); }
}
