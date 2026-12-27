<?php
namespace App\Models;

use App\Support\{ManagerTaskDistribution, PersonalTask, SocialDepartments, SocialSubtaskFlow, TaskHandoff};

class Task extends DataRecord
{
    protected $table = 'tasks';
    public function document(): array
    {
        return TaskHandoff::resolveDelivery(ManagerTaskDistribution::resolveQueue(parent::document()));
    }

    public function getDepartmentAttribute(?string $value): ?string
    {
        if (!in_array($value, SocialDepartments::FORMER, true)) return $value;
        return SocialDepartments::task($value, $this->attributes['employee_id'] ?? $this->attributes['assigneeId']
            ?? $this->data['assigneeId'] ?? $this->data['employeeId'] ?? null);
    }

    public function getDataAttribute(?string $value): ?array
    {
        $data = $this->fromJson($value);
        if (!in_array($data['department'] ?? null, SocialDepartments::FORMER, true)) return $data;
        $data['department'] = SocialDepartments::task($data['department'], $data['assigneeId'] ?? $data['employeeId'] ?? null);
        if ($data['department'] === SocialSubtaskFlow::MARKETING && empty($data['socialFlow'])
            && empty($data['parentTaskId']) && !PersonalTask::matches($data)
            && empty($data['sharedDistributionRoot']) && empty($data['sharedDistributionChild'])
            && empty($data['sharedTeamContainer']) && empty($data['sharedRootTaskId'])) {
            $data['socialMediaTask'] = true;
        }
        return $data;
    }

    public function employee() { return $this->belongsTo(Employee::class, 'employee_id'); }
    public function customer() { return $this->belongsTo(Customer::class, 'customer_id'); }
    public function parent() { return $this->belongsTo(Task::class, 'parent_id'); }
    public function quotation() { return $this->belongsTo(Quotation::class, 'quotation_id'); }
    public function children() { return $this->hasMany(Task::class, 'parent_id'); }
}
