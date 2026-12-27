<?php

namespace App\Support;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** One closing audit event per assignment, regardless of pauses or billing decisions. */
final class DirectWorkArchive
{
    private static function visible(User $actor): Builder
    {
        $events = DB::table('audit_events as a')
            ->leftJoin('employees as e', 'e.id', '=', 'a.after_data->employeeId')
            ->where('a.resource', 'work-presence')
            ->whereNotNull('a.after_data->directWorkDetails')
            ->select(['a.id', 'a.actor_name', 'e.department as dept_index', 'e.data->department as dept_profile',
                'a.after_data->employeeId as worker_id', 'a.after_data->name as worker_name',
                'a.after_data->directWorkDepartment as closed_department',
                'a.before_data->directWorkTitle as task_title',
                'a.after_data->directWorkDetails->description as description',
                'a.after_data->directWorkDetails->assignedBy as assigned_by',
                'a.after_data->directWorkDetails->billable as requested',
                'a.before_data->mode as prior_mode',
                'a.before_data->directWorkFirstAt as first_at', 'a.before_data->directWorkAt as segment_at',
                'a.before_data->directWorkElapsedMs as prior_ms', 'a.after_data->updatedAt as closed_at']);

        // Use a department recorded at completion. Only legacy rows may need the current profile.
        $integer = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true) ? 'signed' : 'bigint';
        $records = DB::query()->fromSub($events, 'ev')
            ->select(['ev.id', 'ev.worker_id', 'ev.task_title', 'ev.description', 'ev.assigned_by'])
            ->selectRaw("coalesce(nullif(ev.worker_name, ''), ev.actor_name) as employee_name")
            ->selectRaw("coalesce(ev.closed_department, case
                when nullif(ev.dept_index, '') <> nullif(ev.dept_profile, '') then ''
                when coalesce(nullif(ev.dept_index, ''), ev.dept_profile) = ? then ?
                else coalesce(nullif(ev.dept_index, ''), ev.dept_profile, '') end) as department",
                ['الخدمات الإدارية', 'اللوجستيات'])
            ->selectRaw("case when cast(ev.requested as char(5)) in ('true','1') then 1 else 0 end as billable")
            ->selectRaw("cast(coalesce(ev.first_at, ev.segment_at) as $integer) as started_at")
            ->selectRaw("cast(ev.closed_at as $integer) as ended_at")
            ->selectRaw("coalesce(cast(ev.prior_ms as $integer), 0) + case when ev.prior_mode = 'break' then 0
                else cast(ev.closed_at as $integer) - cast(ev.segment_at as $integer) end as duration_ms");

        $query = DB::query()->fromSub($records, 'archive');
        if (!$actor->root()) {
            $worker = (string) $actor->employee_id;
            if ($worker === '') return $query->whereRaw('1 = 0');
            $managed = DepartmentManagers::eligibleEmployee($actor->employee) && empty($actor->employee->data['deletedAt'])
                ? array_keys(DepartmentManagers::workEffective(), $worker, true) : [];
            $query->where(fn (Builder $q) => $q->where('worker_id', $worker)
                ->orWhereIn('department', array_filter($managed)));
        }
        return $query;
    }

    public static function listing(User $actor, array $filters): array
    {
        $timeZone = config('app.timezone', 'Asia/Damascus');
        $page = (int) ($filters['page'] ?? 1);
        $perPage = (int) ($filters['perPage'] ?? 25);
        $query = self::visible($actor);
        // Only staff with a visible completion belong in the picker. Keep the
        // last visible name and department even after a rename or transfer.
        $employees = (clone $query)->select('worker_id', 'employee_name', 'department')
            ->groupBy('worker_id', 'employee_name', 'department')->orderByRaw('max(ended_at) desc')
            ->orderBy('department')->orderBy('employee_name')->get()->uniqueStrict('worker_id')
            ->sortBy('employee_name')->values()->map(fn ($r) => [
                'id'=>(string) $r->worker_id, 'name'=>$r->employee_name, 'department'=>$r->department,
            ])->all();

        if (isset($filters['from'])) {
            $query->where('ended_at', '>=', CarbonImmutable::parse($filters['from'], $timeZone)->startOfDay()->getTimestampMs());
        }
        if (isset($filters['to'])) {
            $query->where('ended_at', '<', CarbonImmutable::parse($filters['to'], $timeZone)->startOfDay()->addDay()->getTimestampMs());
        }
        if (isset($filters['employeeId'])) $query->where('worker_id', $filters['employeeId']);
        if (isset($filters['billable'])) $query->where('billable', (int) $filters['billable']);
        $term = trim($filters['q'] ?? '');
        if ($term !== '') {
            $pattern = '%'.strtr(mb_strtolower($term), ['!'=>'!!', '%'=>'!%', '_'=>'!_']).'%';
            $query->where(function (Builder $q) use ($pattern) {
                foreach (['task_title', 'description', 'assigned_by', 'employee_name', 'worker_id'] as $field) {
                    $q->orWhereRaw("lower($field) like ? escape '!'", [$pattern]);
                }
            });
        }

        $totals = (clone $query)->selectRaw('count(*) as total, sum(duration_ms) as duration_ms')->first();
        $items = $query->orderByDesc('ended_at')->orderByDesc('id')->forPage($page, $perPage)
            ->get()->map(fn ($r) => [
                'id'=>$r->id, 'employeeId'=>(string) $r->worker_id, 'employeeName'=>$r->employee_name,
                'department'=>$r->department, 'title'=>filled($r->task_title) ? $r->task_title : $r->description,
                'description'=>$r->description, 'assignedBy'=>$r->assigned_by, 'billable'=>(bool) $r->billable,
                'startedAt'=>(int) $r->started_at, 'endedAt'=>(int) $r->ended_at, 'durationMs'=>(int) $r->duration_ms,
            ])->all();
        return compact('items', 'page', 'perPage', 'employees', 'timeZone') + [
            'total'=>(int) $totals->total, 'durationMs'=>(int) $totals->duration_ms,
        ];
    }
}
