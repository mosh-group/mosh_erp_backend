<?php

namespace App\Support;

use App\Models\{Customer, Setting, User};
use App\Services\R34\CommandContext;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\{Crypt, DB, Validator};
use Illuminate\Support\Str;

/** Contact details follow master permissions. Staff may add a separate internal opinion. */
final class CustomerContacts
{
    private const CONTACT = ['contact', 'jobTitle', 'phone', 'alternatePhone', 'whatsapp', 'email', 'preferredContact'];
    private const OTHER = ['name', 'jobTitle', 'phone', 'whatsapp', 'email'];
    public const PROFILE_FIELDS = [
        'name', 'type', 'nameAr', 'nameEn', 'legalName', 'industry', 'industryBranches', 'website',
        'country', 'city', 'address', 'billingAddress', 'deliveryAddress', 'taxNumber', 'commercialRegister',
        'paymentTerms', 'currency', 'salesperson', 'source', 'notes',
    ];
    private const SHARED = [
        'id', 'name', 'customerPrivate', 'marketingProfile', 'active', 'archiveHistory',
        'createdAt', 'createdBy', 'updatedAt', 'updatedBy',
    ];
    private const PRIVACY = 'customer-privacy';

    public static function allowed(User $user): bool
    {
        if (!$user->active || $user->must_change) return false;
        if (SalesCustomerAssignments::canManage($user)) return true;
        $employee = $user->employee;
        if (!DepartmentManagers::eligibleEmployee($employee) || !empty($employee->data['deletedAt'])) return false;
        $sales = ($employee->data['department'] ?? $employee->department) === 'المبيعات';
        $marketing = SocialDepartments::marketingStaff($employee, $user) && !$user->marketingTasksOnly();
        $managers = DepartmentManagers::coverage()['primary'];
        foreach (['sales' => 'المبيعات', 'marketing' => 'التسويق'] as $module => $department) {
            $member = $module === 'sales' ? $sales : $marketing;
            if (!$member && ($managers[$department] ?? '') !== (string) $employee->id) continue;
            if ($user->allows($module, 'view') && $user->allows($module, 'details')
                && data_get($user->data, 'moduleOverrides.'.$module.'.edit') !== false) return true;
        }
        return false;
    }

    public static function canManagePrivacy(User $user): bool
    {
        // Managing the public directory does not grant permission to reveal sealed data.
        if ($user->primaryAdmin()) return true;
        if (self::canViewPrivate($user)) {
            $override = data_get($user->data, 'globalOverrides.editCustomers');
            return is_bool($override) ? $override : data_get($user->role?->data, 'globals.editCustomers') === true;
        }
        return $user->active && !$user->must_change && $user->employee_id
            && (DepartmentManagers::coverage()['primary']['المبيعات'] ?? null) === $user->employee_id
            && DepartmentManagers::eligibleEmployee($user->employee) && empty($user->employee->data['deletedAt'])
            && self::allowed($user);
    }

    public static function canViewPrivate(User $user): bool
    {
        return $user->active && !$user->must_change
            && ($user->role_id === 'role_admin' || $user->primaryAdmin());
    }

    public static function isPrivate(Customer $customer): bool
    {
        return ($customer->data['customerPrivate'] ?? false) === true;
    }

    /** A private creation may include master-card details. Later privacy changes require the dedicated card. */
    public static function masterInput(User $user, ?array $old, array $input): array
    {
        if (!array_key_exists('customerPrivate', $input)) return $input;
        $private = $input['customerPrivate'];
        abort_unless(is_bool($private), 422, 'قيمة إخفاء معلومات العميل غير صالحة.');
        if ($old === null && $private) {
            abort_unless(self::canManagePrivacy($user), 403, 'لا تملك صلاحية إخفاء معلومات العميل.');
            // Keep the existing public name-only creation; the ordinary validation and write also receive the private fields.
            $privateFields = array_diff(Records::spec('customers')['fields'], self::SHARED);
            $input = Arr::only($input, ['id', 'name', 'customerPrivate', ...$privateFields]);
            $textFields = array_diff($privateFields, ['industryBranches', 'secondaryContacts', 'paymentDays']);
            Validator::make($input, array_fill_keys($textFields, 'nullable|string') + [
                'secondaryContacts' => 'sometimes|array|list|max:50',
                'secondaryContacts.*' => 'array:'.implode(',', self::OTHER),
                'secondaryContacts.*.jobTitle' => 'nullable|string|max:200',
                'secondaryContacts.*.phone' => 'nullable|string|max:60',
                'secondaryContacts.*.whatsapp' => 'nullable|string|max:60',
            ])->validate();
            return $input;
        }
        abort_if($private !== ($old['customerPrivate'] ?? false), 403, 'غيّر الخصوصية من خيار إخفاء المعلومات في بطاقة العميل.');
        unset($input['customerPrivate']);
        return $input;
    }

    /** Called under the record transaction, after validation and before any public projection. */
    public static function sealCreation(Customer $customer, array $validated): array
    {
        self::store($customer, true, Arr::except($validated, self::SHARED), '', 0);
        return Arr::only($validated, self::SHARED);
    }

    /** Applies also to generic transactions, undo, and other model writers. */
    public static function guard(Customer $customer): void
    {
        if (!$customer->isDirty('data')) return;
        $wasPrivate = (bool) ($customer->getOriginal('data')['customerPrivate'] ?? false);
        $private = self::isPrivate($customer);
        abort_if($private !== $wasPrivate && !CommandContext::permits(self::PRIVACY, (string) spl_object_id($customer)),
            403, 'غيّر الخصوصية من خيار إخفاء المعلومات في بطاقة العميل.');
        abort_if($private && Arr::except($customer->data, self::SHARED), 403, 'لا يمكن تعديل معلومات عميل خاص من هنا.');
    }

    private static function customers()
    {
        return Customer::whereNull('data->deletedAt')
            ->where(fn ($query) => $query->whereNull('data->active')->orWhere('data->active', true));
    }

    private static function key(Customer $customer): string
    {
        return '_customer_contacts:'.hash('sha256', (string) $customer->id);
    }

    public static function forget(Customer $customer): void
    {
        Setting::whereKey(self::key($customer))->delete();
    }

    // Nothing private is copied to the general customer JSON, audit logs, generic sync or undo.
    private static function secret(Customer $customer): array
    {
        $record = R19Store::get(self::key($customer));
        if (!$record) return ['details' => [], 'salesOpinion' => '', '_version' => 0];
        $secret = json_decode(Crypt::decryptString($record['sealed']), true, 512, JSON_THROW_ON_ERROR);
        abort_unless($secret['id'] === $customer->id && $secret['private'] === self::isPrivate($customer),
            409, 'تغيّرت بيانات العميل. حدّث الصفحة قبل المتابعة.');
        return $secret + ['_version' => $record['_version']];
    }

    private static function store(Customer $customer, bool $private, array $details, string $opinion, int $version): void
    {
        if (!$details && $opinion === '') {
            if ($version) self::forget($customer);
            return;
        }
        $sealed = Crypt::encryptString(json_encode([
            'id' => $customer->id, 'private' => $private, 'details' => $details, 'salesOpinion' => $opinion,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        R19Store::put(self::key($customer), ['sealed' => $sealed], $version);
    }

    private static function fields(array $row, array $keys): array
    {
        $projected = [];
        foreach ($keys as $key) $projected[$key] = is_scalar($row[$key] ?? null) ? (string) $row[$key] : '';
        return $projected;
    }

    private static function card(User $user, Customer $customer, bool $managesPrivacy, ?array $secret = null): array
    {
        $private = self::isPrivate($customer);
        $canView = self::canViewPrivate($user);
        $canChangePrivacy = $managesPrivacy && (!$private || $canView);
        $editable = (!$private || $canChangePrivacy) && SalesCustomerAssignments::canManage($user);
        $base = [
            'customerId' => $customer->id, 'name' => $customer->data['name'] ?? $customer->data['nameAr'] ?? '',
            '_version' => $customer->version, 'canEdit' => $editable, 'canEditOpinion' => !$private || $canChangePrivacy,
            'customerPrivate' => $private, 'canViewPrivate' => $canView,
            'canManageCustomerPrivacy' => $canChangePrivacy,
        ];
        if ($private) $base['canEditPrivateProfile'] = $canChangePrivacy;
        if ($private && !$canView) return $base;
        $secret ??= self::secret($customer);
        $data = $private ? $secret['details'] : $customer->data;
        if ($private) $base['privateDetails'] = Arr::except($data, [...self::CONTACT, 'secondaryContacts']);
        return $base + [
            'secondaryContacts' => array_values(array_map(fn ($row) => self::fields((array) $row, self::OTHER),
                (array) ($data['secondaryContacts'] ?? []))),
            'salesOpinion' => $secret['salesOpinion'],
        ] + self::fields($data, self::CONTACT);
    }

    public static function read(User $user, ?string $id): array
    {
        abort_unless(self::allowed($user), 403);
        $query = self::customers();
        if (SalesCustomerAssignments::restricted($user)) $query->whereKey(SalesCustomerAssignments::ids($user));
        if ($id !== null) return self::card($user, $query->findOrFail($id), self::canManagePrivacy($user));
        $customers = $query->orderBy('data->name')->orderBy('id')
            ->get(['id', 'data->name as name', 'data->nameAr as nameAr', 'data->customerPrivate as privateFlag'])
            ->map(fn (Customer $customer) => ['id' => $customer->id, 'name' => $customer->name ?? $customer->nameAr ?? '',
                'customerPrivate' => in_array($customer->privateFlag, [true, 1, '1', 'true'], true)]);
        return ['customers' => $customers->all()];
    }

    public static function save(User $user, array $input): array
    {
        abort_unless(self::allowed($user), 403);
        return DB::transaction(function () use ($user, $input) {
            abort_unless(DB::table('app_locks')->where('id', 'business')->increment('revision') === 1, 503);
            $editor = $user->fresh();
            abort_unless($editor && $editor->auth_version === $user->auth_version
                && $editor->employee_id === $user->employee_id && self::allowed($editor), 403);
            $customer = self::customers()->lockForUpdate()->findOrFail($input['customerId']);
            abort_unless(SalesCustomerScope::assigned($editor, $customer->id), 403);
            $managesPrivacy = self::canManagePrivacy($editor);
            $wasPrivate = self::isPrivate($customer);
            $private = $input['customerPrivate'] ?? $wasPrivate;
            abort_if($wasPrivate && (!self::canViewPrivate($editor) || !$managesPrivacy), 403, 'تعديل بيانات العميل الخاص أو إظهاره يتطلب صلاحية أدمن مخوّل.');
            abort_if($private !== $wasPrivate && !$managesPrivacy, 403, 'لا تملك صلاحية إخفاء معلومات العميل.');
            if (isset($input['privateDetails'])) {
                abort_unless($wasPrivate && $private,
                    403, 'لا تملك صلاحية تعديل بيانات العميل الخاصة.');
            }
            abort_unless($customer->version === (int) $input['_version'], 409, 'تغيّر ملف العميل. حدّث البيانات قبل الحفظ.');
            $secret = self::secret($customer);
            $old = self::card($editor, $customer, $managesPrivacy, $secret);
            $data = $customer->data + $secret['details'];
            $changed = $private !== $wasPrivate ? ['customerPrivate'] : [];
            foreach ($input['privateDetails'] ?? [] as $field => $value) {
                if ($field === 'name') $value = trim($value);
                if (($data[$field] ?? '') === $value) continue;
                $data[$field] = $value;
                $changed[] = $field;
            }
            foreach (Arr::only($input, self::CONTACT) as $field => $value) {
                if ($value === $old[$field]) continue;
                $data[$field] = $value;
                $changed[] = $field;
            }
            if (isset($input['secondaryContacts'])) {
                $secondary = array_map(fn ($row) => self::fields($row, self::OTHER), $input['secondaryContacts']);
                if ($secondary !== $old['secondaryContacts']) {
                    $data['secondaryContacts'] = $secondary;
                    $changed[] = 'secondaryContacts';
                }
            }
            abort_if($changed && !$old['canEdit'], 403, 'تعديل بيانات العميل متاح للإدارة ومدير المبيعات فقط.');
            $opinion = $input['salesOpinion'] ?? $old['salesOpinion'];
            if ($opinion !== $old['salesOpinion']) $changed[] = 'salesOpinion';
            if (!$changed) return $old;
            unset($data['customerPrivate']);
            if ($private) $data['customerPrivate'] = true;
            $data['updatedAt'] = now()->toIso8601String();
            $data['updatedBy'] = $editor->name;
            abort_if(strlen(json_encode($data, JSON_THROW_ON_ERROR)) > 2 * 1024 * 1024, 413, 'حجم السجل كبير جداً.');
            $details = $private ? Arr::except($data, self::SHARED) : [];
            self::store($customer, $private, $details, $opinion, $secret['_version']);
            $tx = null;
            if (in_array('name', $changed, true)) {
                // The public label uses the same duplicate checks and related-record updates as a normal rename.
                $tx = (string) Str::ulid();
                $changes = [Records::change($editor, ['resource' => 'customers', 'action' => 'update',
                    'id' => $customer->id, 'version' => $customer->version, 'data' => ['name' => $data['name']]], $tx)];
                BusinessRules::afterTransaction($editor, $changes, $tx);
                $customer->refresh();
            } else {
                CommandContext::run(self::PRIVACY, (string) spl_object_id($customer), fn () => $customer->update([
                    'data' => $private ? Arr::only($data, self::SHARED) : $data, 'version' => $customer->version + 1,
                ]));
            }
            Audit::record($editor, 'sales', 'customer-contacts', $customer->id, 'edit', null,
                ['fields' => $changed, 'version' => $customer->version], $tx);
            return self::card($editor, $customer, $managesPrivacy);
        }, 3);
    }
}
