<?php

namespace Tests\Feature;

use App\Models\{AuditEvent, Customer, Employee, Quotation, Setting, User};
use App\Support\{CustomerContacts, MarketingSurveyLock};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CustomerContactsTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/customer-contacts';
    private const CARD = self::API.'?customerId=client';
    private const PROFILE = ['surveyName' => 'Survey', 'plans' => [], 'guide' => ['tone' => 'Friendly'],
        'discoveryQuestions' => [['id' => 'q1', 'question' => 'How?', 'answer' => 'Like this']]];
    private const ORIGINAL = ['name' => 'Customer', 'phone' => 'original-phone', 'industry' => 'original-industry',
        'industryBranches' => ['1-4'], 'address' => 'original-address', 'taxNumber' => 'original-tax',
        'secondaryContacts' => [['name' => 'original-name', 'phone' => 'original-mobile']],
        'marketingProfile' => self::PROFILE];
    private User $sales;
    private User $marketing;
    private User $manager;
    private User $admin;
    private Customer $customer;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->sales = $this->account('sales', 'المبيعات');
        $this->marketing = $this->account('marketing', 'التسويق');
        $this->manager = $this->account('manager', 'المبيعات', 'role_manager');
        $this->admin = $this->account('admin_editor', 'الإدارة', 'role_admin');
        $this->admin->update(['data' => ['globalOverrides' => ['editCustomers' => true]]]);
        Setting::findOrFail('department-managers')->update(['value' => ['المبيعات' => 'manager']]);
        $this->customer = Customer::create(['id' => 'client', 'version' => 1, 'data' => self::ORIGINAL]);
        \App\Support\SalesCustomerAssignments::save($this->manager, [
            'customerId' => 'client', 'employeeIds' => ['sales'], 'version' => 0,
        ]);
        $this->login($this->sales);
    }

    private function account(string $id, string $department, string $role = 'role_employee'): User
    {
        Employee::create(['id' => $id, 'department' => $department, 'data' => [
            'name' => $id, 'department' => $department, 'active' => true,
        ]]);
        return User::create([
            'id' => $id, 'employee_id' => $id, 'username' => $id, 'name' => 'Test '.$id,
            'password' => 'Fixture-123!', 'is_root' => $role === 'app_programmer',
            'role_id' => $role, 'department' => $department, 'active' => true,
            'must_change' => false, 'auth_version' => 1, 'version' => 1, 'data' => [],
        ]);
    }

    private function login(User $user): void
    {
        $this->actingAs($user)->withSession(['auth_version' => 1, 'last_activity' => now()->timestamp]);
    }

    private function change(array $input, int $version = 1)
    {
        return $this->postJson(self::API, $input + ['customerId' => 'client', '_version' => $version]);
    }

    public function test_only_management_edits_contacts_while_staff_can_still_share_an_opinion_on_a_locked_survey(): void
    {
        MarketingSurveyLock::completeSubmission($this->customer);
        $this->assertFalse($this->sales->customerPermission('edit'));
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.customers.0.name', 'Customer')
            ->assertJsonMissingPath('data.customers.0.phone');
        $revision = DB::table('app_locks')->where('id', 'business')->value('revision');
        $this->getJson(self::CARD)->assertOk()->assertJsonPath('data.canEdit', false);
        $this->change(['phone' => 'not-authorized'])->assertForbidden();
        $this->login($this->manager);
        $this->change(['contact' => 'Contact', 'phone' => '12345', 'email' => 'contact@example.net',
            'secondaryContacts' => [['name' => 'Deputy', 'whatsapp' => '65432']],
            'salesOpinion' => 'Private sales opinion'])->assertOk()->assertJsonPath('data._version', 2);
        $this->assertGreaterThan($revision, DB::table('app_locks')->where('id', 'business')->value('revision'));
        $this->login($this->marketing);
        $this->getJson(self::CARD)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.salesOpinion', 'Private sales opinion')->assertJsonPath('data.phone', '12345')
            ->assertJsonPath('data.secondaryContacts.0.name', 'Deputy')
            ->assertJsonMissingPath('data.marketingProfile')->assertJsonMissingPath('data.taxNumber');
        $this->change(['phone' => 'stale'])->assertConflict();
        $this->change(['salesOpinion' => 'Second opinion', 'email' => ''], 2)->assertForbidden();
        $this->change(['salesOpinion' => 'Second opinion'], 2)->assertOk()->assertJsonPath('data._version', 3);
        $this->login($this->sales);
        $this->getJson(self::CARD)->assertOk()->assertJsonPath('data.salesOpinion', 'Second opinion')
            ->assertJsonPath('data.email', 'contact@example.net')->assertJsonPath('data.contact', 'Contact');
        $row = $this->customer->fresh();
        $this->assertTrue(MarketingSurveyLock::locked($row));
        $this->assertSame(self::PROFILE, $row->data['marketingProfile']);
        $this->assertSame('original-address', $row->data['address']);
        $this->assertArrayNotHasKey('salesOpinion', $row->data);
        $this->assertStringNotContainsString('Second opinion', json_encode(Setting::all()));
        $this->assertStringNotContainsString('Second opinion', json_encode(AuditEvent::all()));
        $this->change(['salesOpinion' => 'Second opinion'], 3)->assertOk()->assertJsonPath('data._version', 3);
        $this->change(['salesOpinion' => ''], 3)->assertOk()->assertJsonPath('data.salesOpinion', '');
    }

    public function test_narrow_route_rejects_unrelated_fields_inactive_people_and_other_departments(): void
    {
        foreach ([
            ['marketingProfile' => []], ['name' => 'Rename'], ['industryBranches' => ['2-1']],
            ['secondaryContacts' => [['name' => 'X', 'extra' => 'bad']]], ['email' => 'not-email'],
            ['customerPrivate' => 'yes'], ['customerPrivate' => ''], ['secondaryContacts' => ''],
            ['salesOpinion' => str_repeat('x', 5001)],
        ] as $payload) {
            $this->change($payload)->assertUnprocessable();
        }
        $this->patchJson('/api/customers/client', ['_version' => 1, 'address' => 'changed'])->assertForbidden();
        $this->login($this->account('viewer', 'المحاسبة', 'role_manager'));
        $this->getJson(self::CARD)->assertForbidden();
        $this->change(['phone' => '555'])->assertForbidden();
        $this->marketing->employee->update(['data' => ['department' => 'التسويق', 'active' => false]]);
        $this->login($this->marketing->fresh());
        $this->getJson(self::API)->assertForbidden();
        $this->assertSame(1, $this->customer->fresh()->version);
    }

    public function test_private_creation_keeps_the_existing_permissions_and_seals_initial_details(): void
    {
        $create = ['id' => 'private', 'name' => 'Private client', 'customerPrivate' => true,
            'industry' => 'sealed-industry', 'industryBranches' => ['1-4'], 'phone' => 'sealed-phone',
            'address' => 'sealed-address', 'notes' => 'sealed-notes', 'taxNumber' => 'sealed-tax',
            'secondaryContacts' => [['name' => 'sealed-contact', 'phone' => 'sealed-mobile']],
            'marketingProfile' => ['surveyName' => 'sealed-survey'], 'archiveHistory' => [['note' => 'sealed-note']]];
        foreach ([$this->sales, $this->marketing, $this->account('other', 'المبيعات', 'role_manager'),
            $this->account('root', 'الإدارة', 'app_programmer'), $this->account('admin', 'الإدارة', 'role_admin')] as $user) {
            $this->login($user);
            $this->change(['customerPrivate' => true])->assertForbidden();
            $this->postJson('/api/customers', $create)->assertForbidden();
        }
        $this->login($this->manager);
        $this->getJson('/api/bootstrap?section=sales')->assertOk()->assertJsonPath('data.user.canManageCustomerPrivacy', true)
            ->assertJsonPath('data.user.canUseCustomerContacts', true)
            ->assertJsonPath('data.user.canViewPrivateCustomerDetails', false);
        $key = ['Idempotency-Key' => 'private-create-key'];
        $result = $this->postJson('/api/customers', $create, $key)->assertCreated()->assertJsonPath('data.customerPrivate', true)
            ->assertJsonMissingPath('data.phone')->assertJsonMissingPath('data.industryBranches');
        $this->assertSame($result->json('data'), $this->postJson('/api/customers', $create, $key)->assertCreated()->json('data'));
        $this->postJson('/api/customers', array_replace($create, ['phone' => 'changed']), $key)->assertConflict();
        $customer = Customer::findOrFail('private');
        $this->assertTrue(CustomerContacts::isPrivate($customer));
        $this->assertArrayNotHasKey('industry', $customer->data);
        $this->getJson(self::API.'?customerId=private')->assertOk()->assertJsonMissingPath('data.phone')
            ->assertJsonMissingPath('data.privateDetails');
        $this->login($this->admin);
        $this->getJson(self::API.'?customerId=private')->assertOk()->assertJsonPath('data.phone', 'sealed-phone')
            ->assertJsonPath('data.secondaryContacts.0.phone', 'sealed-mobile')
            ->assertJsonPath('data.privateDetails.industry', 'sealed-industry')
            ->assertJsonPath('data.privateDetails.industryBranches.0', '1-4')
            ->assertJsonPath('data.privateDetails.taxNumber', 'sealed-tax')
            ->assertJsonMissingPath('data.privateDetails.marketingProfile')
            ->assertJsonMissingPath('data.privateDetails.archiveHistory');
        $created = DB::table('transactions')->where('idempotency_key', 'private-create-key')->sole();
        $this->assertSame(1, $customer->version);
        $this->login($this->marketing);
        foreach ([
            $result->getContent(), $created->changes, $created->response,
            json_encode($customer->fresh()->data), json_encode(Setting::all()), json_encode(AuditEvent::all()),
            $this->getJson('/api/bootstrap?section=marketing')->assertOk()->getContent(),
            $this->getJson(self::API.'?customerId=private')->assertOk()->assertJsonMissingPath('data.phone')->getContent(),
        ] as $projection) $this->assertStringNotContainsString('sealed-', $projection);
        $this->manager->update(['data' => ['globalOverrides' => ['editCustomers' => true]]]);
        $this->login($this->manager->fresh());
        $this->postJson('/api/transactions/'.$created->id.'/undo', [], ['Idempotency-Key' => 'private-undo'])
            ->assertConflict();
        $this->assertTrue(CustomerContacts::isPrivate($customer->fresh()));
    }

    public function test_private_name_only_creation_retains_its_defaults_and_private_details_are_validated(): void
    {
        $this->login($this->manager);
        $input = ['id' => 'name-only', 'name' => 'Name only', 'customerPrivate' => true];
        foreach ([['email' => 'invalid'], ['industryBranches' => ['not-a-code']],
            ['secondaryContacts' => [['phone' => 'without name']]], ['phone' => ['invalid']]] as $invalid) {
            $this->postJson('/api/customers', $input + $invalid)->assertUnprocessable();
        }
        $this->assertFalse(Customer::whereKey('name-only')->exists());
        $this->postJson('/api/customers', $input + ['active' => false])->assertCreated()->assertJsonMissingPath('data.active');
        $this->login($this->admin);
        $this->getJson(self::API.'?customerId=name-only')->assertOk()
            ->assertJsonPath('data.canManageCustomerPrivacy', true)->assertJsonPath('data.phone', '')
            ->assertJsonPath('data.privateDetails', []);
        $this->assertNull(Setting::find('_customer_contacts:'.hash('sha256','name-only')));
    }

    public function test_private_batched_creation_rolls_back_the_protected_record_and_retries_safely(): void
    {
        $this->login($this->manager);
        $input = ['name' => 'Batch customer', 'customerPrivate' => true, 'address' => 'sealed-batch-address'];
        $create = ['resource' => 'customers', 'action' => 'create', 'id' => 'batch-client', 'data' => $input];
        $key = ['Idempotency-Key' => 'private-create-batch'];
        $setting = '_customer_contacts:'.hash('sha256','batch-client');
        $this->postJson('/api/transactions', ['operations' => [$create, $create]], $key)->assertConflict();
        $this->assertFalse(Customer::whereKey('batch-client')->exists());
        $this->assertFalse(Setting::whereKey($setting)->exists());
        $this->assertFalse(DB::table('transactions')->where('idempotency_key', 'private-create-batch')->exists());
        $batch = ['operations' => [$create]];
        $receipt = $this->postJson('/api/transactions', $batch, $key)->assertOk()->json('data');
        $this->assertSame($receipt, $this->postJson('/api/transactions', $batch, $key)->assertOk()->json('data'));
        $this->assertStringNotContainsString('sealed-batch-address', json_encode($receipt));
        $this->assertSame(1, Setting::findOrFail($setting)->version);
        $this->login($this->admin);
        $this->getJson(self::API.'?customerId=batch-client')->assertOk()->assertJsonPath('data.privateDetails.address', 'sealed-batch-address');
        $this->postJson(self::API, ['customerId' => 'batch-client', '_version' => 1, 'customerPrivate' => false])
            ->assertOk()->assertJsonPath('data.customerPrivate', false);
        $this->assertSame('sealed-batch-address', Customer::findOrFail('batch-client')->data['address']);
    }

    public function test_hiding_moves_all_personal_data_out_of_bootstrap_and_restores_it_without_changing_marketing(): void
    {
        $original = self::ORIGINAL;
        foreach (config('mosh.spec.resources.customers.fields') as $field) {
            if (!in_array($field, ['active', 'archiveHistory', 'customerPrivate'], true)) {
                $original[$field] ??= 'original-'.$field;
            }
        }
        $this->customer->update(['data' => $original]);
        $this->login($this->manager);
        $this->change(['customerPrivate' => true, 'salesOpinion' => 'hidden-opinion'])->assertOk()
            ->assertJsonPath('data.customerPrivate', true)->assertJsonPath('data.canManageCustomerPrivacy', false)
            ->assertJsonMissingPath('data.privateDetails')->assertJsonMissingPath('data.salesOpinion')
            ->assertJsonMissingPath('data.phone')->assertJsonMissingPath('data.secondaryContacts');
        $this->login($this->marketing);
        $this->getJson(self::CARD)->assertOk()->assertJsonPath('data.name', 'Customer')
            ->assertJsonPath('data.canEdit', false)->assertJsonPath('data.canEditOpinion', false)
            ->assertJsonPath('data.canViewPrivate', false)->assertJsonMissingPath('data.phone')
            ->assertJsonMissingPath('data.privateDetails')->assertJsonMissingPath('data.salesOpinion');
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.customers.0.customerPrivate', true);
        $bootstrap = $this->getJson('/api/bootstrap?section=marketing')->assertOk()
            ->assertJsonPath('data.user.canManageCustomerPrivacy', false)->getContent();
        foreach ([$bootstrap, json_encode($this->customer->fresh()->data), json_encode(Setting::all()), json_encode(AuditEvent::all())] as $text) {
            $this->assertStringNotContainsString('original-', $text);
            $this->assertStringNotContainsString('hidden-opinion', $text);
        }
        $this->change(['customerPrivate' => false], 2)->assertForbidden();
        $this->change(['phone' => 'unauthorized'], 2)->assertForbidden();
        $public = $this->customer->fresh()->data;
        $this->assertSame(self::PROFILE, $public['marketingProfile']);
        $this->assertSame([], array_diff_key($public, array_flip(['name', 'customerPrivate', 'marketingProfile', 'updatedBy', 'updatedAt'])));
        foreach ([$this->manager, $this->account('root', 'الإدارة', 'app_programmer')] as $user) {
            $this->login($user);
            $this->getJson(self::CARD)->assertOk()->assertJsonPath('data.canViewPrivate', false)
                ->assertJsonPath('data.canEdit', false)->assertJsonPath('data.canEditOpinion', false)
                ->assertJsonMissingPath('data.phone')->assertJsonMissingPath('data.salesOpinion')
                ->assertJsonMissingPath('data.privateDetails');
            $this->change(['customerPrivate' => false], 2)->assertForbidden();
            $this->change(['phone' => 'unauthorized'], 2)->assertForbidden();
        }
        $this->login($this->account('mosh_admin', 'الإدارة', 'app_programmer'));
        $this->getJson(self::CARD)->assertOk()->assertJsonPath('data.canManageCustomerPrivacy', true)
            ->assertJsonPath('data.privateDetails.address', 'original-address')
            ->assertJsonPath('data.privateDetails.industryBranches.0', '1-4')
            ->assertJsonPath('data.salesOpinion', 'hidden-opinion');
        $this->change(['phone' => 'private-update'], 2)->assertOk()->assertJsonPath('data.phone', 'private-update');
        $this->assertArrayNotHasKey('phone', $this->customer->fresh()->data);
        $this->change(['customerPrivate' => false], 2)->assertConflict();
        $this->change(['customerPrivate' => false], 3)->assertOk()->assertJsonPath('data.customerPrivate', false);
        $this->login($this->sales);
        $this->getJson(self::CARD)->assertOk()->assertJsonPath('data.phone', 'private-update')
            ->assertJsonPath('data.secondaryContacts.0.name', 'original-name')->assertJsonPath('data.salesOpinion', 'hidden-opinion');
        $data = $this->customer->fresh()->data;
        foreach ($original as $key => $value) if ($key !== 'phone') $this->assertSame($value, $data[$key]);
    }

    public function test_private_master_card_cannot_be_overwritten_or_deleted_and_marketing_can_still_save_work(): void
    {
        $this->login($this->manager);
        $this->change(['customerPrivate' => true])->assertOk();
        $this->login($this->account('root', 'الإدارة', 'app_programmer'));
        foreach (['phone' => 'fake', 'address' => 'fake', 'industryBranches' => ['2-1'], 'customerPrivate' => false] as $key => $value) {
            $this->patchJson('/api/customers/client', ['_version' => 2, $key => $value])->assertForbidden();
        }
        $this->deleteJson('/api/customers/client', ['_version' => 2])->assertConflict();
        $this->login($this->account('marketingManager', 'التسويق', 'role_manager'));
        $profile = self::PROFILE;
        $profile['surveyName'] = 'Revised';
        $this->patchJson('/api/customers/client', ['_version' => 2, 'marketingProfile' => $profile])->assertOk();
        $this->login($this->admin);
        $this->change(['customerPrivate' => false], 3)->assertOk();
        $this->assertSame('Revised', $this->customer->fresh()->data['marketingProfile']['surveyName']);
        $this->assertSame('original-phone', $this->customer->fresh()->data['phone']);
    }

    public function test_private_profile_editor_changes_only_submitted_fields_and_propagates_the_public_name(): void
    {
        $this->login($this->admin);
        $this->getJson('/api/bootstrap?section=sales')->assertOk()->assertJsonPath('data.user.canManageCustomerPrivacy', true)
            ->assertJsonPath('data.user.canViewPrivateCustomerDetails', true);
        $this->change(['customerPrivate' => true])->assertOk()->assertJsonPath('data.canEditPrivateProfile', true);
        $quotation = Quotation::create(['id' => 'quote', 'version' => 1, 'data' => ['customer' => 'Customer']]);
        $patch = ['privateDetails' => ['name' => 'New display', 'address' => 'changed private address',
            'industryBranches' => ['2-1'], 'deliveryAddress' => 'secret delivery'], 'phone' => 'private-phone'];
        $this->change($patch, 2)->assertOk()->assertJsonPath('data._version', 3)
            ->assertJsonPath('data.name', 'New display')->assertJsonPath('data.privateDetails.address', 'changed private address')
            ->assertJsonPath('data.privateDetails.taxNumber', 'original-tax')->assertJsonPath('data.phone', 'private-phone');
        $this->assertSame('New display', $quotation->fresh()->data['customer']);
        $this->change($patch, 2)->assertConflict();
        $this->change($patch, 3)->assertOk()->assertJsonPath('data._version', 3);
        $this->getJson(self::CARD)->assertOk()->assertJsonPath('data.privateDetails.industryBranches', ['2-1'])
            ->assertJsonPath('data.secondaryContacts.0.phone', 'original-mobile');
        foreach ([$this->customer->fresh()->data, Setting::all(), AuditEvent::all()] as $projection) {
            $this->assertStringNotContainsString('secret delivery', json_encode($projection));
            $this->assertStringNotContainsString('private-phone', json_encode($projection));
        }
        Customer::create(['id' => 'second', 'version' => 1, 'data' => ['name' => 'Taken']]);
        $this->change(['privateDetails' => ['name' => ' Taken ', 'address' => 'discarded']], 3)->assertUnprocessable();
        $this->getJson(self::CARD)->assertOk()->assertJsonPath('data._version', 3)
            ->assertJsonPath('data.privateDetails.address', 'changed private address');
        $this->change(['customerPrivate' => false], 3)->assertOk();
        $restored = $this->customer->fresh()->data;
        $this->assertSame('secret delivery', $restored['deliveryAddress']);
        $this->assertSame('original-tax', $restored['taxNumber']);
        $this->assertSame('New display', $restored['name']);
    }

    public function test_private_profile_updates_require_a_private_master_editor_and_reject_unrelated_fields(): void
    {
        $this->manager->update(['data' => ['globalOverrides' => ['editCustomers' => false]]]);
        $this->login($this->manager->fresh());
        $master = ['privateDetails' => ['address' => 'not-authorized']];
        $this->change($master)->assertForbidden();
        $this->change(['customerPrivate' => true])->assertOk()->assertJsonPath('data.canEditPrivateProfile', false);
        $this->change($master, 2)->assertForbidden();
        $this->change(['phone' => 'changed contact'], 2)->assertForbidden();
        $reader = $this->account('admin_reader', 'الإدارة', 'role_admin');
        $reader->update(['data' => ['globalOverrides' => ['editCustomers' => false]]]);
        $this->login($reader);
        $this->getJson(self::CARD)->assertOk()->assertJsonPath('data.canViewPrivate', true)
            ->assertJsonPath('data.canEditPrivateProfile', false)->assertJsonPath('data.canManageCustomerPrivacy', false)
            ->assertJsonPath('data.phone', 'original-phone');
        $this->change($master, 2)->assertForbidden();
        $this->change(['customerPrivate' => false], 2)->assertForbidden();
        $this->login($this->marketing);
        $this->getJson(self::CARD)->assertOk()->assertJsonPath('data.canViewPrivate', false)->assertJsonMissingPath('data.privateDetails');
        $this->change($master, 2)->assertForbidden();
        $this->manager->update(['data' => ['globalOverrides' => ['editCustomers' => true]]]);
        $this->login($this->manager->fresh());
        $this->change($master, 2)->assertForbidden();
        $this->change(['customerPrivate' => false], 2)->assertForbidden();
        $this->login($this->admin);
        $this->change($master + ['customerPrivate' => false], 2)->assertForbidden();
        foreach ([['name' => '  '], ['active' => false], ['customerPrivate' => false], ['marketingProfile' => []],
            ['industryBranches' => ['invalid']], ['address' => ['unexpected']]] as $invalid) {
            $this->change(['privateDetails' => $invalid], 2)->assertUnprocessable();
        }
        $this->getJson(self::CARD)->assertOk()->assertJsonPath('data._version', 2)
            ->assertJsonPath('data.privateDetails.address', 'original-address');
    }

    public function test_old_receipts_and_audit_events_do_not_reveal_contact_data_once_hidden(): void
    {
        $this->manager->update(['data' => ['moduleOverrides' => ['sales' => ['list' => true]],
            'globalOverrides' => ['editCustomers' => true, 'viewArchive' => true]]]);
        $this->login($this->manager->fresh());
        $key = ['Idempotency-Key' => 'before-privacy-changed'];
        $input = ['_version' => 1, 'phone' => 'previously-open'];
        $path = '/api/customers/client';
        $this->patchJson($path, $input, $key)->assertOk()->assertJsonPath('data.phone', 'previously-open');
        $audit = AuditEvent::where('resource', 'customers')->firstOrFail();
        $this->change(['customerPrivate' => true], 2)->assertOk();
        $receipt = $this->patchJson($path, $input, $key)->assertOk()->getContent();
        $history = $this->getJson('/api/audit-events/'.$audit->id)->assertOk()->getContent();
        foreach ([$receipt, $history] as $text) {
            $this->assertStringNotContainsString('original-', $text);
            $this->assertStringNotContainsString('previously-open', $text);
        }
    }
}
