<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Invoice, Task, User};
use App\Support\{CustomerPackages, R19Store};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PackageSalesOutlookTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $accountant;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertEmpty(config('database.connections.sqlite.url'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->admin = $this->account('admin-outlook', 'الإدارة', 'role_admin');
        $this->accountant = $this->account('accountant-outlook', 'المحاسبة');
        Customer::create(['id' => 'client', 'data' => ['name' => 'العميل', 'active' => true]]);
    }

    private function account(string $id, string $department, string $role = 'role_manager'): User
    {
        Employee::create(['id' => $id, 'department' => $department,
            'data' => ['name' => $id, 'department' => $department, 'active' => true]]);
        return User::create(['id' => $id, 'name' => $id, 'username' => $id, 'employee_id' => $id,
            'department' => $department, 'password' => 'Fixture-only12!', 'role_id' => $role,
            'auth_version' => 1, 'active' => true, 'must_change' => false, 'data' => []]);
    }

    private function agreement(string $key, bool $priced = true): string
    {
        return CustomerPackages::create($this->admin, [
            'name' => 'باقة العميل', 'customerId' => 'client', 'budget' => '1000', 'currency' => 'USD',
            'targets' => ['post' => 1, 'reel' => 1, 'story' => 0], 'notes' => 'private',
            'requestId' => $key, ...($priced ? ['serviceFee' => '500.25', 'adFee' => '1300'] : []),
        ])['id'];
    }

    private function work(string $package): void
    {
        foreach (['post', 'reel'] as $type) {
            Task::create(['id' => $type, 'status' => 'completed', 'customer_id' => 'client', 'data' => [
                'customerPackageId' => $package, 'packageItemType' => $type, 'customerId' => 'client',
                'status' => 'completed', 'title' => 'private', 'department' => 'المبيعات',
            ]]);
        }
        Task::create(['id' => '71', 'parent_id' => 'post', 'status' => 'in_progress',
            'data' => ['status' => 'in_progress', 'parentTaskId' => 'post']]);
    }

    public function test_one_agreed_amount_survives_spend_finished_work_and_invoice_stages(): void
    {
        $id = $this->agreement('sales-outlook-1');
        $key = '_mosh_private_customer_package_'.$id;
        R19Store::put($key, ['spentAmount' => '1700.80'] + R19Store::get($key), 1);
        $row = fn () => CustomerPackages::salesOutlook($this->accountant)[0];
        $initial = $row();
        $this->assertSame([
            'kind' => 'package', 'id' => $id, 'number' => 'PKG-000001', 'title' => 'باقة العميل',
            'customer' => 'العميل', 'currency' => 'USD', 'total' => '1800.25', 'stage' => 'waiting',
            'completed' => 0, 'count' => 2,
        ], $initial);
        $this->work($id);
        $this->assertSame(array_replace($initial, ['stage' => 'in_progress', 'completed' => 1]), $row());
        Task::whereKey('71')->update(['status' => 'completed', 'data->status' => 'completed']);
        CustomerPackages::finish($this->admin, $id, ['version' => 2, 'requestId' => 'finish-outlook']);
        $this->assertSame('ready', $row()['stage']);
        $this->assertSame(2, $row()['completed']);
        $this->assertDatabaseCount('invoices', 0);
        $draft = CustomerPackages::invoiceDraft($this->accountant, $id, ['version' => 3, 'requestId' => 'invoice-outlook']);
        $this->assertSame('draft', $row()['stage']);
        $this->assertSame($draft['invoice'], $row()['invoice']);
        $invoice = Invoice::findOrFail($draft['invoice']['id']);
        $this->assertSame(180025, $invoice->data['finance21']['total']);
        Invoice::whereKey($invoice->id)->update(['data->finance21->status' => 'posted']);
        $this->assertSame('invoiced', $row()['stage']);
        Invoice::whereKey($invoice->id)->update(['data->finance21->status' => 'cancelled']);
        $this->assertSame('ready', $row()['stage']);
        $this->assertCount(1, CustomerPackages::salesOutlook($this->accountant));
    }

    public function test_archived_and_unpriced_agreements_and_access_are_handled_without_leaking_terms(): void
    {
        $id = $this->agreement('package-no-price', false);
        $archived = $this->agreement('package-archived');
        $key = '_mosh_private_customer_package_'.$archived;
        R19Store::put($key, ['archive' => ['reason' => 'cancelled']] + R19Store::get($key), 1);
        $items = CustomerPackages::salesOutlook($this->accountant);
        $this->assertCount(1, $items);
        $this->assertSame($id, $items[0]['id']);
        $this->assertNull($items[0]['total']);
        $this->assertSame('review', $items[0]['stage']);
        $this->assertNotEmpty($items[0]['reason']);
        $this->assertSame([], CustomerPackages::salesOutlook($this->account('marketing', 'التسويق')));
        $this->accountant->data = ['moduleOverrides' => ['accounting' => ['list' => false]]];
        $this->assertSame([], CustomerPackages::salesOutlook($this->accountant));
    }

    public function test_legacy_task_invoice_and_an_inactive_customer_block_readiness(): void
    {
        $this->work($this->agreement('legacy-package'));
        Task::whereKey('71')->update(['status' => 'completed', 'data->status' => 'completed']);
        Invoice::create(['id' => 'legacy', 'data' => ['finance21' => ['taskIds' => [71]]]]);
        $stage = fn () => CustomerPackages::salesOutlook($this->accountant)[0]['stage'];
        $this->assertSame('review', $stage());
        Invoice::whereKey('legacy')->update(['data->finance21->status' => 'cancelled']);
        $this->assertSame('ready', $stage());
        Customer::whereKey('client')->update(['data->active' => false]);
        $this->assertSame('review', $stage());
    }
}
