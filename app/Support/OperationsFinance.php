<?php

namespace App\Support;

use App\Models\{Setting, User};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\{Storage, Validator};

/**
 * Commercial terms never travel inside the operations request, its events,
 * the general file repository or idempotency responses. Each read, including
 * an attachment read, checks the live assignment and the current policy.
 */
final class OperationsFinance
{
    private const POLICY = '_ops_authority';
    private const PREFIX = '_ops_finance:';
    private const STAGES = [
        'pending' => 'بانتظار الموافقة المالية',
        'revision' => 'مطلوب تعديل العرض',
        'rejected' => 'رُفض طلب الشراء',
        'approved' => 'تمت الموافقة وبانتظار الشراء',
        'purchased' => 'تم الشراء وبانتظار التسليم',
    ];

    public static function configure(User $u): bool
    {
        return $u->active && !$u->must_change && ($u->root() || ($u->administration() && $u->allows('admin', 'edit')));
    }

    public static function officer(User $u, array $r): bool
    {
        return $r['type'] === 'purchase' && ($r['ownerId'] ?? '') === (string) $u->id
            && OperationsRequests::member($u, 'purchase');
    }

    public static function accountant(User $u): bool
    {
        return self::enabled($u) && AccountAccess::department($u) === 'المحاسبة'
            && $u->allows('accounting', 'view') && $u->allows('accounting', 'details');
    }

    private static function enabled(User $u): bool
    {
        return $u->active && !$u->must_change && ($u->root() || ($u->employee
            && R19HrAccess::activeEmployee($u->employee) && empty($u->employee->data['archivedAt'])
            && empty($u->employee->data['deletedAt'])));
    }

    private static function policy(): array
    {
        return R19Store::get(self::POLICY) ?? ['levels' => [], '_version' => 0, 'currency' => ''];
    }

    private static function directory(?array $ids = null): array
    {
        $query = User::where('active', true);
        if ($ids !== null) $query->whereKey($ids);
        return $query->with('employee')->orderBy('name')->get()->filter(self::enabled(...))->values()->map(fn (User $u) => [
            'id' => (string) $u->id, 'name' => (string) $u->name, 'department' => (string) $u->department,
        ])->all();
    }

    public static function settings(User $u): array
    {
        abort_unless(self::configure($u), 403);
        return self::policy() + ['accounts' => self::directory()];
    }

    public static function setLevels(User $u, array $input, string $tx): array
    {
        abort_unless(self::configure($u), 403);
        $v = Validator::make($input, [
            'version' => 'required|integer|min:0',
            'currency' => 'required|string|size:3',
            'levels' => 'required|array|list|min:1|max:25',
            'levels.*' => 'required|array:limit,inclusive,accounts',
            'levels.*.limit' => 'present|nullable|string|max:20',
            'levels.*.inclusive' => 'required|boolean',
            'levels.*.accounts' => 'required|array|list|min:1|max:50',
            'levels.*.accounts.*' => 'required|string|max:190',
        ])->validate();
        $currency = $v['currency'];
        Money::currency($currency);
        $before = self::policy();
        $version = (int) $v['version'];
        abort_unless($before['_version'] === $version, 409, 'تغيّرت مستويات الموافقات. أعد فتح الإعدادات.');
        $levels = $v['levels'];
        $previous = 0;
        foreach ($levels as $i => &$level) {
            $level['inclusive'] = (bool) $level['inclusive'];
            if ($i === count($levels) - 1) {
                abort_if($level['limit'] !== null, 422, 'يجب أن يشمل المستوى الأخير كل المبالغ الأعلى.');
                $level['inclusive'] = true;
            } else {
                $amount = Money::minor($level['limit'], $currency);
                $maximum = $amount - ($level['inclusive'] ? 0 : 1);
                abort_if($maximum <= $previous, 422, 'رتّب الحدود المالية تصاعدياً مع مبلغ واحد على الأقل لكل مستوى.');
                $previous = $maximum;
                $level['limit'] = Money::digits($level['limit']);
            }
            $level['accounts'] = array_values(array_unique($level['accounts']));
        }
        unset($level);
        $ids = array_unique(array_merge(...array_column($levels, 'accounts')));
        abort_if(array_diff($ids, array_column(self::directory($ids), 'id')), 422, 'حدّد حسابات فعّالة فقط.');
        if (self::samePolicy($before, $levels, $currency)) return ['version' => $version];
        $saved = R19Store::put(self::POLICY, compact('currency', 'levels'), $version);
        // Keep a revoked decision out of the old inbox and make the next action explicit for the buyer.
        foreach (self::withRequests(self::query()->where('value->status', 'pending')) as [$r, $record]) {
            if ($r['status'] !== 'active' || $r['financeStatus'] !== 'pending') continue;
            unset($record['assignedTo'], $record['assignedName']);
            $record['status'] = 'revision';
            $record['reviewNote'] = 'تغيّرت مستويات الموافقات. راجع العروض وأعد إرسال الطلب.';
            self::save($u, $r, $record, 'policy-change', [$r['ownerId']], $tx);
        }
        Audit::record($u, 'admin', 'operations-finance-settings', self::POLICY, 'update',
            ['version' => $version], ['version' => $saved['_version']], $tx);
        return ['version' => $saved['_version']];
    }

    private static function samePolicy(array $before, array $levels, string $currency): bool
    {
        if ($before['currency'] !== $currency || count($before['levels']) !== count($levels)) return false;
        foreach ($levels as $i => $level) {
            $old = $before['levels'][$i];
            if (array_diff($level['accounts'], $old['accounts']) || array_diff($old['accounts'], $level['accounts'])) return false;
            if ($level['limit'] !== null && (Money::minor($old['limit'], $currency) + (int) $old['inclusive']
                !== Money::minor($level['limit'], $currency) + (int) $level['inclusive'])) return false;
        }
        return true;
    }

    /** Only candidates for the selected level are eligible, never the preparer or requester. */
    private static function candidates(array $policy, array $r): array
    {
        $excluded = [$r['creatorId'], $r['ownerId']];
        $eligible = array_diff(array_merge(...array_column($policy['levels'], 'accounts')), $excluded);
        $accounts = array_column(self::directory(array_unique($eligible)), null, 'id');
        foreach ($policy['levels'] as &$level) {
            $level['accounts'] = array_values(array_intersect_key($accounts, array_flip($level['accounts'])));
        }
        return $policy;
    }

    private static function level(array $policy, int $minor): int
    {
        foreach ($policy['levels'] as $index => $row) {
            if ($row['limit'] === null) return $index;
            $max = Money::minor($row['limit'], $policy['currency']);
            if ($minor < $max || ($row['inclusive'] && $minor === $max)) return $index;
        }
        abort(422, 'اضبط مستويات الموافقات المالية أولاً.');
    }

    private static function recipient(array $policy, int $tier, ?string $id): array
    {
        $accounts = $policy['levels'][$tier]['accounts'];
        abort_unless($accounts, 422, 'لا يوجد صاحب صلاحية متاح لهذا المبلغ. راجع مستويات الموافقات.');
        if (!$id && count($accounts) === 1) return $accounts[0];
        foreach ($accounts as $account) if ($account['id'] === $id) return $account;
        abort(422, 'اختر صاحب صلاحية من المستوى المحدد لهذا المبلغ.');
    }

    private static function reviewable(User $u, array $r, array $record, array $policy): bool
    {
        return self::enabled($u) && $r['status'] === 'active'
            && ($r['financeStatus'] ?? '') === 'pending' && ($record['status'] ?? '') === 'pending'
            && $record['officerId'] === $r['ownerId'] && $record['policyVersion'] === $policy['_version']
            && $record['assignedTo'] === (string) $u->id
            && in_array((string) $u->id, $policy['levels'][$record['tier']]['accounts'] ?? [], true);
    }

    /** Dashboard receives only safe request headings for the current account. */
    public static function inbox(User $u): array
    {
        if (!$u->active || $u->must_change) return [];
        $policy = self::policy();
        if (!in_array((string) $u->id, array_merge(...array_column($policy['levels'], 'accounts')), true)) return [];
        $requests = [];
        $query = self::query()->where('value->status', 'pending')->where('value->assignedTo', (string) $u->id);
        foreach (self::withRequests($query) as [$r, $record]) {
            if (self::reviewable($u, $r, $record, $policy)) $requests[] = self::heading($r);
        }
        return $requests;
    }

    private static function query(): Builder
    {
        // The first character of a 128-bit ULID is always 0–7, also under MySQL unicode_ci.
        return Setting::query()->whereBetween('id', [self::PREFIX.'0', self::PREFIX.'8'])->orderByDesc('updated_at');
    }

    private static function withRequests(Builder $query): \Generator
    {
        foreach ($query->get(['value','version'])->chunk(250) as $page) {
            $requests = OperationsRequests::getMany($page->pluck('value.id')->all());
            foreach ($page as $item) {
                $record = $item->value;
                $r = $requests[$record['id']] ?? null;
                if ($r && $r['type'] === 'purchase') yield [$r, $record + ['_version' => $item->version]];
            }
        }
    }

    private static function heading(array $r): array
    {
        return array_intersect_key($r, array_flip(['id', 'requestNo', 'title', 'stage']));
    }

    private static function accountingVisible(User $u, array $r, array $record): bool
    {
        return in_array($record['status'] ?? '', ['approved', 'purchased'], true)
            && $record['status'] === ($r['financeStatus'] ?? '') && $r['status'] !== 'failed'
            && $r['creatorId'] !== (string) $u->id && self::accountant($u);
    }

    public static function queues(User $u): array
    {
        $accounting = [];
        if (self::accountant($u)) {
            foreach (self::withRequests(self::query()->whereIn('value->status', ['approved', 'purchased'])) as [$r, $record]) {
                if (self::accountingVisible($u, $r, $record)) $accounting[] = self::heading($r);
            }
        }
        return ['pending' => self::inbox($u), 'accounting' => $accounting, 'canAccount' => self::accountant($u)];
    }

    public static function show(User $u, string $id): array
    {
        $r = OperationsRequests::get($id);
        abort_unless($r['type'] === 'purchase', 404);
        $record = R19Store::get(self::PREFIX.$id) ?? ['_version' => 0, 'status' => '', 'quotes' => []];
        $policy = self::policy();
        $owner = self::officer($u, $r);
        $approver = self::reviewable($u, $r, $record, $policy);
        $accounting = !$owner && !$approver && self::accountingVisible($u, $r, $record);
        abort_unless($owner || $approver || $accounting, 403);
        if ($accounting) {
            // Accounting receives the signed-off offer only. No competing bids or private notes.
            $winner = $record['quotes'][$record['chosen']];
            unset($winner['quotedAmount']);
            $record = array_intersect_key($record, array_flip(['status', 'currency', 'approvedBy', 'approvedAt']));
            $record['quotes'] = [$winner];
            $record['chosen'] = 0;
        } elseif (!$owner) {
            unset($record['history']);
        }
        return self::heading($r) + [
            'details' => $r['details'], 'version' => $r['_version'], 'record' => $record,
            'canSubmit' => $owner && $r['status'] === 'active' && $record['status'] !== 'purchased',
            'canDecide' => $approver, 'canRecordPurchase' => $owner && $r['status'] === 'active' && $record['status'] === 'approved',
            'policy' => $accounting ? null : self::candidates($policy, $r),
        ];
    }

    public static function attachment(User $u, string $id, string $key): array
    {
        foreach (self::show($u, $id)['record']['quotes'] as $offer) {
            if (($offer['file']['key'] ?? '') === $key) return $offer['file'];
        }
        abort(404);
    }

    private static function lockedRequest(string $id, int $version): array
    {
        $r = OperationsRequests::get($id);
        abort_unless($r['type'] === 'purchase' && $r['status'] === 'active', 409, 'الطلب غير متاح للمراجعة.');
        abort_if($r['_version'] !== $version, 409, 'تغيّر الطلب. أعد فتحه للاطّلاع على أحدث نسخة.');
        return $r;
    }

    private static function save(User $u, array $r, array $record, string $event, array $notify, string $tx): array
    {
        $id = $r['id'];
        $status = $record['status'];
        $record['history'][] = [
            'action' => $event, 'by' => (string) $u->name, 'accountId' => (string) $u->id,
            'at' => now()->toIso8601String(), 'note' => $record['reviewNote'] ?? '',
            'assignedName' => $record['assignedName'] ?? '',
            'supplier' => $record['quotes'][$record['chosen'] ?? $record['recommendation']]['supplier'],
            'amount' => $record['quotes'][$record['chosen'] ?? $record['recommendation']]['amount'],
            'currency' => $record['currency'],
        ];
        $version = $record['_version'];
        R19Store::put(self::PREFIX.$id, $record, $version);
        $r['financeStatus'] = $status;
        $r['stage'] = self::STAGES[$status];
        OperationsRequests::store($u, $r, $r['stage'], $notify);
        Audit::record($u, 'purchases', 'operations-finance', $id, $event, null, ['version' => $version + 1], $tx);
        return ['id' => $id, 'status' => $status];
    }

    public static function path(string $id, string $key): string
    {
        return 'operations-finance/'.$id.'/'.$key;
    }

    /** R19Store holds the business lock across offer validation, routing and saving. */
    public static function submit(User $u, string $id, array $v, array $files, array &$writes, string $tx): array
    {
        $r = self::lockedRequest($id, (int) $v['version']);
        abort_unless(self::officer($u, $r), 403);
        $old = R19Store::get(self::PREFIX.$id) ?? ['_version' => 0];
        abort_if(($old['status'] ?? '') === 'purchased', 409, 'سبق تسجيل الشراء.');
        $policy = self::candidates(self::policy(), $r);
        abort_unless($policy['levels'], 422, 'يجب إعداد مستويات الموافقات المالية في الإدارة أولاً.');
        abort_unless($policy['_version'] === (int) $v['policyVersion'] && $policy['currency'] === $v['currency'],
            409, 'تغيّرت مستويات الموافقة أو العملة. أعد فتح الطلب.');
        abort_if($v['direct'] && count($v['quotes']) !== 1, 422, 'حدّد مورّداً واحداً للشراء المباشر.');
        $recommended = (int) $v['recommendation'];
        abort_unless(isset($v['quotes'][$recommended]), 422, 'حدّد العرض المقترح.');
        $currency = $v['currency'];
        $offers = [];
        $prices = [];
        $existing = [];
        foreach ($old['quotes'] ?? [] as $quote) if (isset($quote['file'])) $existing[$quote['file']['key']] = $quote['file'];
        foreach ($v['quotes'] as $i => $input) {
            $minor = Money::minor($input['amount'], $currency);
            abort_unless($minor > 0, 422, 'أدخل السعر النهائي لكل عرض.');
            $prices[] = $minor;
            $offer = ['supplier' => trim($input['supplier']), 'amount' => Money::digits($input['amount'])];
            abort_if($offer['supplier'] === '', 422, 'اسم المورد مطلوب.');
            if (isset($input['quotedAmount'])) {
                abort_unless(Money::minor($input['quotedAmount'], $currency) > 0, 422, 'أدخل قيمة عرض المورد قبل التفاوض.');
                $offer['quotedAmount'] = Money::digits($input['quotedAmount']);
            }
            if (!empty($input['existing']) && !isset($files[$i])) {
                $offer['file'] = $existing[$input['existing']] ?? abort(422, 'المرفق لا يخص هذا الطلب.');
            }
            $offers[] = $offer;
        }
        $tier = self::level($policy, min($prices));
        $recipient = self::recipient($policy, $tier, $v['approverId'] ?? null);
        foreach ($files as $i => $file) {
            abort_unless(isset($offers[$i]), 422);
            $key = bin2hex(random_bytes(16));
            $path = self::path($id, $key);
            $writes[] = $path;
            abort_unless(Storage::disk('local')->putFileAs(dirname($path), $file, $key), 500);
            $offers[$i]['file'] = ['key' => $key, 'mime' => $file->getMimeType(), 'name' => 'offer-'.($i + 1).'.'.$file->extension()];
        }
        $record = [
            'id' => $id, '_version' => $old['_version'], 'history' => $old['history'] ?? [],
            'status' => 'pending', 'currency' => $currency, 'quotes' => $offers,
            'direct' => (bool) $v['direct'], 'recommendation' => $recommended, 'reason' => trim($v['reason']),
            'officerId' => (string) $u->id, 'officerName' => $u->name,
            'tier' => $tier, 'assignedTo' => $recipient['id'], 'assignedName' => $recipient['name'],
            'policyVersion' => $policy['_version'],
        ];
        abort_if($record['reason'] === '', 422, 'اكتب سبب اقتراح العرض أو الشراء المباشر.');
        return self::save($u, $r, $record, 'submit', [$recipient['id']], $tx);
    }

    public static function decide(User $u, string $id, array $v, string $tx): array
    {
        $r = self::lockedRequest($id, (int) $v['version']);
        $record = R19Store::get(self::PREFIX.$id) ?? abort(404);
        $action = $v['action'];
        if ($action === 'purchased') {
            abort_unless(self::officer($u, $r), 403);
            abort_unless($record['status'] === 'approved' && $record['officerId'] === (string) $u->id, 409, 'يجب اعتماد العرض النهائي قبل تسجيل الشراء.');
            $record['status'] = 'purchased';
            $r['lastUpdate'] = self::STAGES['purchased'];
            return self::save($u, $r, $record, $action, [$r['creatorId']], $tx);
        }
        $policy = self::policy();
        abort_unless(self::reviewable($u, $r, $record, $policy), 403, 'هذا الطلب ليس ضمن صلاحيتك الحالية.');
        $record['reviewNote'] = trim($v['note'] ?? '');
        $notify = [$record['officerId']];
        if ($action === 'approve') {
            $chosen = (int) $v['chosen'];
            $offer = $record['quotes'][$chosen] ?? abort(422, 'حدّد أحد عروض هذا الطلب.');
            $record['chosen'] = $chosen;
            $needed = self::level($policy, Money::minor($offer['amount'], $record['currency']));
            if ($needed > $record['tier']) {
                $recipient = self::recipient(self::candidates($policy, $r), $needed, $v['approverId'] ?? null);
                $record['tier'] = $needed;
                $record['assignedTo'] = $recipient['id'];
                $record['assignedName'] = $recipient['name'];
                return self::save($u, $r, $record, 'escalate', [$recipient['id']], $tx);
            }
            $record['status'] = 'approved';
            $record['approvedBy'] = (string) $u->name;
            $record['approvedById'] = (string) $u->id;
            $record['approvedAt'] = now()->toIso8601String();
        } else {
            abort_if($record['reviewNote'] === '', 422, 'اكتب ملاحظة للمشتريات.');
            $record['status'] = $action === 'reject' ? 'rejected' : 'revision';
        }
        unset($record['assignedTo'], $record['assignedName']);
        return self::save($u, $r, $record, $action, $notify, $tx);
    }
}
