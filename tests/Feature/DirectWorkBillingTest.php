<?php

namespace Tests\Feature;

use App\Models\{AuditEvent, Customer, Employee, Invoice, Setting, Task, User};
use App\Services\R34\Hierarchy;
use App\Support\{DirectWorkBilling, R19Store, WorkDelegations};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class DirectWorkBillingTest extends TestCase
{
    use RefreshDatabase;

    private const DESIGN = 'التصميم';
    private const MARKETING = 'التسويق';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Customer::create(['id' => 'client', 'data' => ['name' => 'Client', 'active' => true]]);
        foreach (['worker' => self::DESIGN, 'manager' => self::DESIGN, 'substitute' => self::DESIGN,
            'other' => self::MARKETING, 'ceo' => 'الإدارة', 'billing' => 'المحاسبة', 'root' => 'الإدارة'] as $id => $dept) {
            Employee::create(['id' => $id, 'department' => $dept, 'status' => 'active',
                'data' => ['name' => $id, 'department' => $dept, 'active' => true, 'employmentStatus' => 'active']]);
            $role = in_array($id, ['worker', 'substitute']) ? 'role_employee' : 'role_manager';
            User::create(['id' => 'u-'.$id, 'name' => $id, 'username' => 'test_'.$id, 'department' => $dept,
                'role_id' => $id === 'root' ? 'app_programmer' : $role, 'employee_id' => $id,
                'password' => 'Direct-Work-Test-2026!', 'active' => true, 'must_change' => false, 'is_root' => $id === 'root',
                'version' => 1, 'auth_version' => 1, 'data' => ['moduleOverrides' => [User::departmentApp($dept) => [
                    'view' => true, 'details' => true, 'create' => $id === 'billing',
                ]]]]);
        }
        Setting::updateOrCreate(['id' => 'department-managers'], ['value' => [self::DESIGN => 'manager', self::MARKETING => 'other']]);
    }

    private function actor(string $name): User
    {
        return User::findOrFail('u-'.$name);
    }

    private function loginAs(string $name): void
    {
        $this->actingAs($this->actor($name))->withSession(['auth_version'=>1,'last_activity'=>now()->getTimestamp()]);
    }

    public function test_one_side_item_from_clock_stop_to_accounting_without_any_task_or_automatic_invoice(): void
    {
        Setting::create(['id'=>'_direct_work_settings','value'=>['enabled'=>[self::DESIGN=>true]],'version'=>1]);
        Setting::updateOrCreate(['id'=>Hierarchy::KEY], ['value'=>['executiveId'=>'ceo','enabled'=>true],'version'=>1]);
        $this->loginAs('worker');
        $this->postJson('/api/work-presence',['id'=>'id:worker','mode'=>'active'])->assertCreated();
        $this->patchJson('/api/work-presence/id:worker',['_version'=>1,'directWork'=>true])->assertOk();
        $this->travel(3)->minutes();
        $ops = ['operations'=>[['resource'=>'work-presence','id'=>'id:worker','action'=>'update','version'=>2,
            'data'=>['directWork'=>false,'directWorkDetails'=>['description'=>'تعديل المقاسات','assignedBy'=>'وليد','billable'=>true]]]]];
        foreach ([1,2] as $attempt) {
            $this->postJson('/api/transactions',$ops,['Idempotency-Key'=>'submit-review-once'])->assertOk();
        }
        $inbox = '/api/direct-work-reviews';
        $charges = '/api/direct-work-charges';
        $this->getJson($inbox.'/customers?q=Cli')->assertForbidden();
        $this->getJson($charges.'?stage=pricing')->assertForbidden();
        $this->getJson($charges.'?stage=accounting')->assertForbidden();
        $this->loginAs('manager');
        $id = $this->getJson($inbox)->assertOk()->assertJsonCount(1,'data.reviews')
            ->assertJsonPath('data.reviews.0.description','تعديل المقاسات')->json('data.reviews.0.id');
        $approve = compact('id')+['decision'=>'approve','customerId'=>'client','requestId'=>'approve-review'];
        $this->loginAs('other');
        $this->getJson($inbox)->assertOk()->assertJsonCount(0,'data.reviews');
        $this->getJson($inbox.'/customers?q=Cli')->assertForbidden();
        $this->postJson($inbox.'/resolve',$approve)->assertForbidden();
        $this->loginAs('manager');
        Customer::create(['id'=>'inactive','data'=>['name'=>'Client B','active'=>false]]);
        Customer::create(['id'=>'missing','data'=>['name'=>'Client C','deletedAt'=>'2026-01-01']]);
        Customer::create(['id'=>'other','data'=>['name'=>'Client D','archivedAt'=>'2026-01-01']]);
        Customer::create(['id'=>'percent','data'=>['name'=>'100% work','phone'=>'private']]);
        $this->getJson($inbox.'/customers?q=cl')->assertOk()
            ->assertJsonPath('data.customers',[['id'=>'client','name'=>'Client']]);
        $this->getJson($inbox.'/customers?q=0%25')->assertOk()
            ->assertJsonPath('data.customers',[['id'=>'percent','name'=>'100% work']]);
        $this->postJson($inbox.'/resolve',['customerId'=>'']+$approve)->assertUnprocessable();
        $this->postJson($inbox.'/resolve',$approve)->assertOk()->assertJsonMissingPath('data.taskId');
        $this->postJson($inbox.'/resolve',$approve)->assertOk();
        $this->postJson($inbox.'/resolve',['requestId'=>'duplicate-approval']+$approve)->assertConflict();
        $this->getJson($inbox.'/customers?q=cl')->assertForbidden();
        $price = compact('id')+['amount'=>'25.135','currency'=>'JOD','requestId'=>'price-side-item'];
        $receipt = compact('id')+['requestId'=>'receive-item'];
        $this->postJson($charges.'/price',$price)->assertForbidden();
        $this->loginAs('billing');
        $this->getJson($charges.'?stage=accounting')->assertOk()->assertJsonPath('data.total',0);
        $this->postJson($charges.'/receive',$receipt)->assertConflict();
        $this->loginAs('ceo');
        $this->getJson($charges.'?stage=pricing')->assertOk()->assertJsonPath('data.total',1)
            ->assertJsonPath('data.items.0.customer','Client')->assertJsonMissingPath('data.items.0.taskNo');
        $this->postJson($charges.'/price',['amount'=>'0']+$price)->assertUnprocessable();
        $this->postJson($charges.'/price',['currency'=>'USD']+$price)->assertUnprocessable();
        $this->postJson($charges.'/price',$price)->assertOk()->assertJsonPath('data.status','priced');
        $this->postJson($charges.'/price',$price)->assertOk();
        $this->postJson($charges.'/price',['requestId'=>'changed-price']+$price)->assertConflict();
        $this->postJson($charges.'/receive',$receipt)->assertForbidden();
        $this->loginAs('billing');
        $this->getJson($charges.'?stage=accounting')->assertOk()->assertJsonPath('data.total',1)
            ->assertJsonPath('data.items.0.amount','25.135')->assertJsonPath('data.items.0.currency','JOD');
        $this->postJson($charges.'/receive',$receipt)->assertOk()->assertJsonPath('data.status','received');
        $this->postJson($charges.'/receive',$receipt)->assertOk();
        $this->postJson($charges.'/receive',['requestId'=>'duplicate-receipt']+$receipt)->assertConflict();
        $this->getJson($charges.'?stage=accounting')->assertOk()->assertJsonPath('data.total',0);
        $this->getJson($charges.'?stage=received')->assertOk()->assertJsonPath('data.total',1)
            ->assertJsonPath('data.items.0.receivedBy','billing');
        $this->loginAs('worker');
        $this->getJson('/api/workday')->assertOk()->assertJsonCount(1,'data.workday.activities')
            ->assertJsonPath('data.workday.activities.0.billable',true)->assertJsonMissingPath('data.workday.activities.0.amount');
        $this->getJson($charges.'?stage=received')->assertForbidden();
        $this->assertSame(0,Task::count());
        $this->assertSame(0,Invoice::count());
    }

    public function test_a_waived_charge_does_not_enter_the_accounting_queue(): void
    {
        Setting::updateOrCreate(['id'=>Hierarchy::KEY], ['value'=>['executiveId'=>'ceo','enabled'=>true],'version'=>1]);
        $this->submit();
        $id = DirectWorkBilling::inbox($this->actor('manager'))['reviews'][0]['id'];
        $this->resolve('manager',compact('id')+['decision'=>'approve','customerId'=>'client']);
        $this->loginAs('ceo');
        $this->postJson('/api/direct-work-charges/price',compact('id')+['amount'=>'0','currency'=>'USD',
            'reason'=>'ضمن الاتفاق','requestId'=>'waive-charge'])->assertOk()->assertJsonPath('data.status','free');
        $this->getJson('/api/direct-work-charges?stage=pricing')->assertOk()->assertJsonPath('data.total',0);
        $this->loginAs('billing');
        $this->getJson('/api/direct-work-charges?stage=accounting')->assertOk()->assertJsonPath('data.total',0);
        $this->assertSame(0,Task::count());
        $this->assertSame(0,Invoice::count());
    }

    private function submit(array $details = [], int $offset = 0): void
    {
        $worker = $this->actor('worker');
        $start = 1800000000000 + $offset;
        $old = ['id' => 'id:worker', 'employeeId' => 'worker', 'directWork' => true, 'directWorkAt' => $start];
        $after = ['id' => 'id:worker', 'employeeId' => 'worker', 'directWork' => false, 'updatedAt' => $start + 60000,
            'name' => 'Someone else', 'department' => self::MARKETING];
        $details += ['description' => 'تصميم بروشور', 'assignedBy' => 'المدير', 'billable' => true];
        R19Store::commit($worker, 'submit-direct', ['requestId' => (string) Str::uuid()],
            function ($tx) use ($worker, $old, $after, $details) {
                DirectWorkBilling::submit($worker, $old, $after, $details, $tx);
                return [];
            });
    }

    private function resolve(string $name, array $input): array
    {
        $input += ['requestId' => (string) Str::uuid()];
        $actor = $this->actor($name);
        return R19Store::commit($actor, 'review-direct', $input, fn ($tx) => DirectWorkBilling::resolve($actor, $input, $tx));
    }

    private function denied(int $status, callable $attempt): void
    {
        try {
            $attempt();
            $this->fail('Unexpected success');
        } catch (HttpExceptionInterface $error) {
            $this->assertSame($status, $error->getStatusCode(), $error->getMessage());
        } catch (ValidationException $error) {
            $this->assertSame($status, $error->status);
        }
    }

    public function test_private_reviews_use_server_department_and_do_not_create_tasks_on_submission_or_rejection(): void
    {
        $manager = $this->actor('manager');
        $this->submit(['billable' => false]);
        $this->assertSame(0, DirectWorkBilling::count($manager));
        $this->submit();
        $this->denied(409, fn () => $this->submit());
        $inbox = DirectWorkBilling::inbox($manager);
        $this->assertSame(1, $inbox['count']);
        $item = $inbox['reviews'][0];
        $this->assertSame('worker', $item['employeeName']);
        $this->assertSame(self::DESIGN, $item['department']);
        $this->assertSame(60000, $item['endedAt'] - $item['startedAt']);
        $this->assertArrayNotHasKey('customerName', $item);
        $this->assertSame(1, DirectWorkBilling::count($this->actor('root')));
        $reject = ['id' => $item['id'], 'decision' => 'reject'];
        foreach (['worker', 'other', 'ceo', 'billing'] as $name) {
            $actor = $this->actor($name);
            $this->assertSame(0, DirectWorkBilling::count($actor));
            $this->assertSame([], DirectWorkBilling::inbox($actor)['reviews']);
            $this->denied(403, fn () => $this->resolve($name, $reject + ['reason' => 'غير مسموح']));
        }
        foreach (['  ', str_repeat('أ', 501)] as $reason) {
            $this->denied(422, fn () => $this->resolve('manager', $reject + ['reason' => $reason]));
        }
        $result = $this->resolve('manager', $reject + ['reason' => '  شغل داخلي  ']);
        $this->assertSame($reject, $result);
        $this->assertSame(0, DirectWorkBilling::count($manager));
        $event = AuditEvent::where('resource', 'direct-work-reviews')->where('action', 'reject')->sole();
        $this->assertSame('شغل داخلي', $event->after_data['reason']);
        $this->assertSame('u-manager', $event->actor_id);
        $this->denied(409, fn () => $this->resolve('root', ['id' => $item['id'], 'decision' => 'approve', 'customerId' => 'client']));
        $this->assertSame(0, Task::count());
        $this->assertSame(0, Invoice::count());
    }

    public function test_approval_records_verified_customer_without_creating_a_task_or_invoice(): void
    {
        $this->submit();
        $review = DirectWorkBilling::inbox($this->actor('manager'))['reviews'][0];
        $input = ['id' => $review['id'], 'decision' => 'approve'];
        $this->denied(422, fn () => $this->resolve('manager', $input));
        $this->denied(422, fn () => $this->resolve('manager', $input + ['customerId' => 'unknown']));
        foreach (['inactive' => ['active' => false], 'archived' => ['archivedAt' => '2025-01-01'],
            'deleted' => ['deletedAt' => '2025-01-01']] as $id => $data) {
            Customer::create(['id' => $id, 'data' => $data + ['name' => 'wrong']]);
            $this->denied(422, fn () => $this->resolve('manager', $input + ['customerId' => $id]));
        }
        $this->assertSame(0, Task::count());
        $this->assertSame(1, DirectWorkBilling::count($this->actor('manager')));
        $input += ['customerId' => 'client', 'requestId' => (string) Str::uuid(), 'amount' => '999', 'customer' => 'wrong'];
        $approved = $this->resolve('manager', $input);
        $this->assertSame($approved, $this->resolve('manager', $input));
        unset($input['requestId']);
        $this->denied(409, fn () => $this->resolve('manager', $input));
        $this->assertSame(0, DirectWorkBilling::count($this->actor('manager')));
        $this->assertSame(['id' => $review['id'], 'decision' => 'approve'], $approved);
        $event = AuditEvent::where('resource', 'direct-work-reviews')->where('action', 'approve')->sole();
        $this->assertSame('u-manager', $event->actor_id);
        $this->assertSame('client', $event->after_data['customerId']);
        $this->assertSame('Client', $event->after_data['customer']);
        $this->assertArrayNotHasKey('amount', $event->after_data);
        $this->assertSame(0, Task::count());
        $this->assertSame(0, Invoice::count());
    }

    public function test_manager_delegation_is_scoped_in_time_and_department_and_records_the_actual_reviewer(): void
    {
        $this->submit();
        $this->submit([], 120000);
        $manager = $this->actor('manager');
        $substitute = $this->actor('substitute');
        Setting::create(['id' => '_work_delegations', 'version' => 1, 'value' => ['enabled' => [self::DESIGN => true]]]);
        WorkDelegations::change($manager, ['department' => self::DESIGN, 'action' => 'start', 'reason' => 'meeting',
            'hours' => 2, 'delegateId' => 'substitute', 'requestId' => (string) Str::uuid()]);
        $this->assertSame(0, DirectWorkBilling::count($manager));
        $reviews = DirectWorkBilling::inbox($substitute)['reviews'];
        $this->assertCount(2, $reviews);
        $input = ['id' => $reviews[0]['id'], 'decision' => 'approve', 'customerId' => 'client'];
        $this->denied(403, fn () => $this->resolve('manager', $input));
        $this->resolve('substitute', $input);
        $log = AuditEvent::where('resource', WorkDelegations::ACTIONS)->sole()->after_data;
        $this->assertSame($input['id'], $log['reviewId']);
        $this->assertSame('substitute', $log['actorName']);
        $this->assertSame('manager', $log['managerName']);
        $this->travel(3)->hours();
        $this->assertSame(0, DirectWorkBilling::count($substitute));
        $this->assertSame(1, DirectWorkBilling::count($manager));
        $input['id'] = $reviews[1]['id'];
        $this->denied(403, fn () => $this->resolve('substitute', $input));
        $this->resolve('root', $input);
        $this->assertSame(0, DirectWorkBilling::count($manager));
        $this->assertSame(0, Task::count());
        $this->assertSame(0, Invoice::count());
    }
}
