<?php

namespace Tests\Feature;

use App\Models\{AuditEvent, Customer, Invoice, Setting, Task, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class TaskCustomerCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/task-customer-correction';
    private const PKG = '_mosh_private_customer_package_';
    private const ROOT = 'TASK/00031';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        foreach (['old' => 'العميل الأول', 'new' => 'العميل الصحيح', 'inactive' => 'مؤرشف'] as $id => $name) {
            Customer::create(['id' => $id, 'data' => ['name' => $name, 'active' => $id !== 'inactive']]);
        }
        $this->login('mosh_admin');
    }

    private function login(string $name, string $role = 'app_programmer'): void
    {
        $user = User::create(['id' => 'u-'.$name, 'name' => $name, 'username' => $name, 'role_id' => $role,
            'is_root' => $role === 'app_programmer', 'department' => 'الإدارة', 'active' => true, 'must_change' => false,
            'auth_version' => 1, 'password' => 'Test-only-password-123!', 'data' => []]);
        $this->actingAs($user)->withSession(['auth_version' => 1, 'last_activity' => time()]);
    }

    private function task(string $id, array $changes = []): Task
    {
        $data = $changes + ['id' => $id, 'title' => 'تصميم '.$id, 'department' => 'التصميم',
            'status' => 'in_progress', 'employeeState' => 'new', 'assignmentMode' => 'manager',
            'customerId' => 'old', 'customer' => 'العميل الأول', 'history' => [['text' => 'الإنشاء']],
            'workChat' => [['id' => 'm1', 'text' => 'النص الأصلي']], 'workTiming' => ['totalMs' => 25000]];
        return Task::create(['id' => $id, 'data' => $data, 'status' => $data['status'], 'version' => 1,
            'department' => $data['department'], 'customer_id' => 'old', 'parent_id' => $data['parentTaskId'] ?? null]);
    }

    private function package(): string
    {
        $id = $this->postJson('/api/customer-packages', ['name' => 'حملة تجريبية', 'customerId' => 'old',
            'targets' => ['reel' => 2, 'post' => 0, 'story' => 0], 'currency' => 'USD', 'budget' => '250.00',
            'requestId' => (string) Str::uuid()])->assertCreated()->json('data.id');
        foreach ([self::ROOT, 'sibling'] as $root) {
            $this->task($root, ['customerPackageId' => $id, 'packageItemType' => 'reel']);
        }
        return $id;
    }

    private function preview(string $taskId = self::ROOT): array
    {
        return $this->getJson(self::API.'?taskId='.rawurlencode($taskId))->assertOk()
            ->assertJsonPath('data.taskId', $taskId)->assertJsonPath('data.customerId', 'old')
            ->assertJsonPath('data.customer', 'العميل الأول')->json('data');
    }

    private function command(array $preview): array
    {
        return ['taskId' => $preview['taskId'], 'customerId' => 'new', 'customerName' => 'العميل الصحيح',
            'previewKey' => $preview['previewKey'],
            'requestId' => (string) Str::uuid()];
    }

    public function test_package_and_all_live_branches_move_once_with_no_loss_of_work(): void
    {
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.canCorrectTaskCustomer', true);
        $id = $this->package();
        $this->task('child', ['parentTaskId' => 'sibling', 'employeeState' => 'working']);
        $this->task('leaf', ['parentTaskId' => 'child']);
        $untouched = [$this->task('other'), $this->task('cancelled', ['parentTaskId' => 'child', 'status' => 'cancelled']),
            $this->task('deleted', ['parentTaskId' => 'sibling', 'deletedAt' => now()->toIso8601String()])];
        $preview = $this->preview();
        $this->assertSame([$id, 'حملة تجريبية', 2, 2, 1], [$preview['packageId'], $preview['packageName'],
            $preview['roots'], $preview['branches'], $preview['version']]);
        $command = $this->command($preview);
        $this->postJson(self::API, $command)->assertOk()->assertJsonPath('data.customerId', 'new')
            ->assertJsonPath('data.packageId', $id)->assertJsonPath('data.customer', 'العميل الصحيح');
        $audit = AuditEvent::where('action', 'correct-customer')->where('actor_id', 'u-mosh_admin');
        $count = $audit->count();
        $this->assertGreaterThan(0, $count);
        $this->assertCount(1, $audit->pluck('transaction_id')->filter()->unique());
        $this->postJson(self::API, $command)->assertOk();
        $this->assertSame($count, $audit->count());
        $package = Setting::findOrFail(self::PKG.$id);
        $this->assertSame('new', $package->value['customerId']);
        $this->assertSame('250.00', $package->value['budget']);
        $this->assertSame(2, $package->version);
        $this->getJson('/api/customer-packages/'.$id)->assertOk()->assertJsonPath('data.customer', 'العميل الصحيح')
            ->assertJsonPath('data.counts.reel.created', 2);
        foreach ([self::ROOT, 'sibling', 'child', 'leaf'] as $key) {
            $row = Task::findOrFail($key);
            $this->assertSame([2, 'new', 'new', 'العميل الصحيح'],
                [$row->version, $row->customer_id, $row->data['customerId'], $row->data['customer']]);
            $this->assertSame('الإنشاء', $row->data['history'][0]['text']);
            $this->assertSame('النص الأصلي', $row->data['workChat'][0]['text']);
            $this->assertSame(25000, $row->data['workTiming']['totalMs']);
        }
        $this->assertSame('working', Task::findOrFail('child')->data['employeeState']);
        foreach ($untouched as $row) $this->assertSame($row->document(), $row->fresh()->document());
        $this->assertSame('العميل الأول', Customer::findOrFail('old')->data['name']);
    }

    public function test_standalone_moves_only_its_family_and_refuses_bad_targets_or_direct_child_entry(): void
    {
        $this->task(self::ROOT, ['pricingStatus' => 'open']);
        $this->task('child', ['parentTaskId' => self::ROOT]);
        $other = $this->task('unrelated');
        $this->getJson(self::API.'?taskId=child')->assertConflict();
        $preview = $this->preview();
        $this->assertSame([null, 1, 1], [$preview['packageId'], $preview['roots'], $preview['branches']]);
        foreach (['old', 'inactive', 'missing'] as $target) {
            $this->postJson(self::API, ['customerId' => $target] + $this->command($preview))->assertUnprocessable();
        }
        $this->postJson(self::API, $this->command($preview))->assertOk();
        $this->assertSame(2, Task::where('customer_id', 'new')->count());
        $this->assertSame($other->document(), $other->fresh()->document());
    }

    public function test_other_accounts_cannot_preview_or_apply_and_generic_task_writes_cannot_bypass_permission(): void
    {
        $this->task('ordinary', ['pricingStatus' => 'open']);
        $command = $this->command($this->preview('ordinary'));
        $change = ['customerId' => 'new', 'customer' => 'العميل الصحيح'];
        $this->patchJson('/api/tasks/ordinary', ['_version' => 1] + $change)->assertForbidden();
        $this->postJson('/api/transactions', ['operations' => [['resource' => 'tasks', 'id' => 'ordinary',
            'action' => 'update', 'version' => 1, 'data' => $change]]], ['Idempotency-Key' => 'bulk-correction'])->assertForbidden();
        foreach (['other-root' => 'app_programmer', 'admin' => 'role_admin', 'manager' => 'role_manager'] as $user => $role) {
            $this->login($user, $role);
            $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.canCorrectTaskCustomer', false);
            $this->getJson(self::API.'?taskId=ordinary')->assertForbidden();
            $this->postJson(self::API, $command)->assertForbidden();
        }
        $this->assertSame('old', Task::findOrFail('ordinary')->customer_id);
    }

    public function test_stale_approval_or_new_invoice_on_sibling_branch_rejects_entire_move(): void
    {
        $id = $this->package();
        $before = $this->command($this->preview());
        $this->task('child', ['parentTaskId' => 'sibling']);
        $this->postJson(self::API, $before)->assertConflict();
        $latest = $this->command($this->preview());
        Invoice::create(['id' => 'draft', 'data' => ['finance21' => ['status' => 'draft', 'taskIds' => ['child']]]]);
        $this->postJson(self::API, $latest)->assertConflict();
        $this->assertSame('old', Setting::findOrFail(self::PKG.$id)->value['customerId']);
        $this->assertSame(3, Task::where('customer_id', 'old')->where('version', 1)->count());
        $this->assertFalse(AuditEvent::where('action', 'correct-customer')->exists());
    }

    public function test_invoices_published_funding_and_sales_orders_prevent_customer_changes(): void
    {
        foreach ([
            'invoiced' => ['status' => 'invoiced', 'finance21InvoiceId' => 'INV:1'],
            'funded' => ['followUp' => ['stage' => 'published', 'spentAmount' => '15.00', 'currency' => 'USD']],
            'order' => ['salesOrderId' => 'order-1', 'salesOrderNo' => 'S00001'],
        ] as $id => $data) {
            $this->task($id, $data);
            $this->getJson(self::API.'?taskId='.$id)->assertConflict();
        }
        $package = $this->package();
        $row = Setting::findOrFail(self::PKG.$package);
        $row->update(['value' => ['spentAmount' => '18.00'] + $row->value]);
        $this->getJson(self::API.'?taskId=sibling')->assertConflict();
    }

    public function test_existing_customer_and_funding_are_rechecked_before_confirmation(): void
    {
        $id = $this->package();
        $command = $this->command($this->preview());
        $this->postJson(self::API, ['customerName' => 'اسم سابق'] + $command)->assertConflict();
        Setting::create(['id' => '_mosh_private_publishing_payment_entry_fixture',
            'value' => ['taskId' => 'sibling', 'kind' => 'funding', 'imported' => true], 'version' => 1]);
        $this->postJson(self::API, $command)->assertConflict();
        $this->assertSame('old', Setting::findOrFail(self::PKG.$id)->value['customerId']);
        $this->assertSame(2, Task::where('customer_id', 'old')->where('version', 1)->count());
    }

    public function test_package_draft_or_changed_terms_invalidates_the_preview_even_without_task_edits(): void
    {
        $id = $this->package();
        $command = $this->command($this->preview());
        Setting::whereKey(self::PKG.$id)->increment('version');
        $this->postJson(self::API, $command)->assertConflict();
        $next = $this->command($this->preview());
        Invoice::create(['id' => 'inv', 'data' => ['finance21' => ['status' => 'draft', 'customerPackageId' => $id]]]);
        $this->postJson(self::API, $next)->assertConflict();
        $this->assertSame('old', Setting::findOrFail(self::PKG.$id)->value['customerId']);
        $this->assertFalse(AuditEvent::where('action', 'correct-customer')->exists());
    }
}
