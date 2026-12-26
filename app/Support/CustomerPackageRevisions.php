<?php

namespace App\Support;

use App\Models\{Task, User};

/** The effective marketing manager starts revisions from the customer package. */
trait CustomerPackageRevisions
{
    public static function canManageRevisions(User $actor): bool
    {
        return ManagerTaskDistribution::canDistribute($actor, SocialSubtaskFlow::MARKETING)
            && SocialSubtaskFlow::canExecuteMarketingAssignment($actor)
            && self::permissions($actor)['view'];
    }

    public static function marketingOwner(array $task): string
    {
        $follow = $task['followUp'] ?? [];
        $sender = ($follow['senderDepartment'] ?? '') === SocialSubtaskFlow::MARKETING
            && TaskFollowUp::publishingRoute($follow) ? ($follow['senderId'] ?? '') : '';
        return (string) ($task['socialFlow']['keyAccountId'] ?? $follow['marketingOwner']
            ?? $task['keyAccountFlow']['ownerEmployeeId'] ?? $sender);
    }

    public static function publishedForRevision(array $task): bool
    {
        $flow = $task['socialFlow'] ?? $task['followUp'] ?? [];
        return ($task['status'] ?? '') === 'completed' && !empty($flow['publishedAt'])
            && ($flow['stage'] ?? '') === 'completed'
            && self::done($task) && empty($task['finance21InvoiceId'])
            && empty($task['finance21ExternalInvoice']) && self::reopenableRoot($task);
    }

    /** The detail projection already excluded incomplete branches. Read only eligibility fields. */
    private static function addRevisionActions(User $viewer, array &$detail): void
    {
        if (self::complete($detail['targets'], $detail['counts']) || !self::canManageRevisions($viewer)) return;
        $ids = array_column(array_filter($detail['tasks'], static fn ($task) =>
            $task['done'] && $task['status'] === 'completed' && $task['employeeState'] === 'finished'), 'id');
        if (!$ids || self::invoices([$detail['id']])) return;
        $fields = ['customerPackageId', 'customerId', 'packageItemType', 'employeeState', 'assigneeId', 'assignee',
            'parentTaskId', 'archivedAt', 'deletedAt', 'origin', 'sharedDistributionRoot', 'sharedDistributionChild',
            'sharedTeamContainer', 'sharedRootTaskId', 'sharedNodeType', 'assignmentMode', 'returnedForRevision',
            'finance21InvoiceId', 'finance21ExternalInvoice', 'socialFlow', 'followUp', 'keyAccountFlow', 'workTiming'];
        $versions = [];
        foreach (array_chunk($ids, 400) as $chunk) {
            $rows = Task::whereKey($chunk)->whereNull('parent_id')->where('data->customerPackageId', $detail['id'])
                ->get(['id','version','department','status', ...array_map(fn ($key) => "data->$key as $key", $fields)]);
            foreach ($rows as $row) {
                $task = $row->getAttributes();
                // MySQL can project an explicit JSON null as text, e.g. archivedAt after a restore.
                // The write path still validates the original document under the business lock.
                foreach (['archivedAt', 'deletedAt', 'parentTaskId', 'sharedRootTaskId', 'assigneeId',
                    'assignee', 'finance21InvoiceId', 'finance21ExternalInvoice'] as $key) {
                    if (($task[$key] ?? null) === 'null') $task[$key] = null;
                }
                foreach (['socialFlow', 'followUp', 'keyAccountFlow', 'workTiming', 'sharedDistributionRoot',
                    'sharedDistributionChild', 'sharedTeamContainer'] as $key) {
                    $task[$key] = json_decode($task[$key] ?? 'null', true);
                }
                if ($task['customerId'] === $detail['customerId'] && self::publishedForRevision($task)) {
                    $versions[$row->id] = $row->version;
                }
            }
        }
        if (!$versions || self::hasTaskInvoices(array_keys(self::taskTree($detail['id'])), true)) return;
        foreach ($detail['tasks'] as &$item) {
            if (isset($versions[$item['id']])) {
                $item['canRequestRevision'] = true;
                $item['version'] = $versions[$item['id']];
            }
        }
    }
}
