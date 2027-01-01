<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Setting, Task, User};
use App\Services\R34\Hierarchy;
use App\Support\TaskPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class IndependentSubtaskPricingTest extends TestCase
{
    use RefreshDatabase;

    private const QUEUE = '/api/r34/task-pricing';
    private const ROOT = '410';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Customer::create(['id'=>'next', 'data'=>['name'=>'NEXT']]);
        foreach (['ceo'=>'الإدارة', 'root'=>'الإدارة', 'lead'=>'التصميم', 'artist'=>'التصميم'] as $id => $department) {
            Employee::create(['id'=>$id, 'department'=>$department, 'version'=>1,
                'data'=>['name'=>$id, 'active'=>true, 'department'=>$department]]);
            User::create(['id'=>'u-'.$id, 'name'=>$id, 'username'=>'test_'.$id, 'department'=>$department,
                'role_id'=>$id === 'root' ? 'app_programmer' : 'role_manager', 'employee_id'=>$id,
                'password'=>'Fixture-Price-2026!', 'active'=>true, 'must_change'=>false, 'is_root'=>$id === 'root',
                'version'=>1, 'auth_version'=>1, 'data'=>['moduleOverrides'=>[User::departmentApp($department)=>[
                    'view'=>true, 'list'=>true, 'details'=>true, 'create'=>true, 'edit'=>true, 'approve'=>true, 'status'=>true,
                ]]]]);
        }
        Setting::updateOrCreate(['id'=>Hierarchy::KEY], ['value'=>['executiveId'=>'ceo', 'enabled'=>true], 'version'=>1]);
        Setting::updateOrCreate(['id'=>'department-managers'], ['value'=>['التصميم'=>'lead'], 'version'=>1]);
        $this->asUser('root')->postJson('/api/tasks', [
            'id'=>self::ROOT, 'taskNo'=>'TASK/00410', 'title'=>'NEXT Expo', 'customerId'=>'next', 'customer'=>'NEXT',
            'department'=>'التصميم', 'status'=>'in_progress', 'employeeState'=>'new', 'assigneeId'=>'artist',
        ])->assertCreated()->assertJsonPath('data.pricingStatus', 'open');
    }

    private function asUser(string $id): static
    {
        return $this->actingAs(User::findOrFail('u-'.$id))->withSession(['auth_version'=>1, 'last_activity'=>time()]);
    }

    private function createChild(string $id, string $parent = self::ROOT): void
    {
        // The subtask editor sends the customer name without its ID.
        $this->asUser('root')->postJson('/api/tasks', [
            'id'=>$id, 'taskNo'=>'TASK/00'.$id, 'title'=>'Design '.$id, 'customer'=>'NEXT', 'parentTaskId'=>$parent,
            'department'=>'التصميم', 'status'=>'in_progress', 'employeeState'=>'new', 'assigneeId'=>'artist',
        ])->assertCreated();
    }

    private function finish(string $id): void
    {
        foreach (['working', 'submitted', 'finished'] as $state) {
            $patch = ['_version'=>Task::findOrFail($id)->version, 'employeeState'=>$state];
            if ($state === 'finished') $patch['status'] = 'completed';
            $this->asUser($state === 'finished' ? 'lead' : 'artist')->patchJson('/api/tasks/'.$id, $patch)->assertOk();
        }
    }

    private function assertParentOpen(): void
    {
        $root = Task::findOrFail(self::ROOT);
        $this->assertSame('in_progress', $root->status);
        $this->assertSame('التصميم', $root->department);
        $this->assertSame('open', $root->data['pricingStatus']);
        $this->assertSame('new', $root->data['employeeState']);
        $this->assertEmpty($root->data['packageReady'] ?? null);
    }

    public function test_each_direct_subtask_reaches_pricing_independently_and_the_last_one_does_not_close_the_parent(): void
    {
        $this->createChild('411');
        $this->createChild('412');
        $this->finish('411');
        $this->assertSame('in_progress', Task::findOrFail('412')->status);
        $this->assertParentOpen();

        foreach (['411'=>'approved', '412'=>'free'] as $number => $decision) {
            $id = (string) $number;
            if ($decision === 'free') $this->finish($id);
            $this->assertParentOpen();
            $item = $this->asUser('ceo')->getJson(self::QUEUE)->assertOk()->assertJsonCount(1, 'data.items')
                ->assertJsonPath('data.items.0.id', $id)
                ->assertJsonPath('data.items.0.parentTaskNo', 'TASK/00410')
                ->assertJsonPath('data.items.0.parentTaskTitle', 'NEXT Expo')
                ->json('data.items.0');
            $url = '/api/r34/tasks/'.$id.'/approve-pricing';
            $input = ['requestId'=>(string) Str::uuid(), 'version'=>$item['version'], 'currency'=>'USD',
                'amount'=>$decision === 'free' ? '0' : '170.25', 'purchaseRevision'=>$item['purchaseRevision']];
            if ($decision === 'free') $input['reason'] = 'Complimentary revision';
            $this->postJson($url, $input)->assertOk()->assertJsonPath('data.pricingStatus', $decision);
            $this->postJson($url, $input)->assertOk();
            $this->postJson($url, ['requestId'=>(string) Str::uuid()] + $input)->assertConflict();
            $this->getJson(self::QUEUE)->assertOk()->assertJsonCount(0, 'data.items');
            $child = Task::findOrFail($id);
            $this->assertSame('next', $child->customer_id);
            $this->assertSame('next', $child->data['customerId']);
            $this->assertSame(self::ROOT, $child->parent_id);
            $this->assertSame('المحاسبة', $child->department);
            $this->assertSame('awaiting_invoice', $child->status);
            $this->assertSame($decision === 'free' ? '0.00' : '170.25', TaskPricing::decision($id)['final']['amount']);
            $this->assertParentOpen();
        }
        $this->createChild('413');
    }

    public function test_explicit_parent_close_shows_separate_charges_and_refreshes_after_a_child_decision(): void
    {
        $this->createChild('411');
        $this->finish('411');
        $this->finish(self::ROOT);
        $items = $this->asUser('ceo')->getJson(self::QUEUE)->assertOk()->assertJsonCount(2,'data.items')->json('data.items');
        $parent = collect($items)->firstWhere('id', self::ROOT);
        $this->assertSame('pending', $parent['separateSubtasks'][0]['state']);
        $this->assertSame('TASK/00411', $parent['separateSubtasks'][0]['taskNo']);
        $child = collect($items)->firstWhere('id', '411');
        $this->postJson('/api/r34/tasks/411/approve-pricing', ['amount'=>'40','currency'=>'USD',
            'version'=>$child['version'],'requestId'=>(string) Str::uuid()])->assertOk();
        $url = '/api/r34/tasks/'.self::ROOT.'/approve-pricing';
        $input = ['amount'=>'0','reason'=>'Work billed separately','currency'=>'USD','version'=>$parent['version']];
        $this->postJson($url, $input + ['requestId'=>(string) Str::uuid(),
            'purchaseRevision'=>$parent['purchaseRevision']])->assertConflict();
        $updated = $this->getJson(self::QUEUE)->assertOk()->assertJsonCount(1,'data.items')
            ->assertJsonPath('data.items.0.separateSubtasks.0.state','approved')->json('data.items.0');
        $this->postJson($url, $input + ['requestId'=>(string) Str::uuid(),
            'purchaseRevision'=>$updated['purchaseRevision']])->assertOk()->assertJsonPath('data.pricingStatus','free');
        $this->assertSame('approved', Task::findOrFail('411')->data['pricingStatus']);
    }

    public function test_cannot_charge_a_different_client_or_move_a_child_to_another_parent(): void
    {
        Customer::create(['id'=>'same-name', 'data'=>['name'=>'NEXT']]);
        $this->asUser('root')->postJson('/api/tasks', [
            'id'=>'other','title'=>'Mismatch','parentTaskId'=>self::ROOT,'customerId'=>'same-name','customer'=>'NEXT',
            'department'=>'التصميم','status'=>'in_progress','employeeState'=>'new',
        ])->assertUnprocessable();
        $this->createChild('411');
        $this->patchJson('/api/tasks/411', ['_version'=>1, 'parentTaskId'=>''])->assertConflict();
        $this->assertSame(self::ROOT,Task::findOrFail('411')->parent_id);
    }

    public function test_existing_unpriced_child_of_open_root_enters_pricing_on_completion_only(): void
    {
        $this->createChild('411');
        $child = Task::findOrFail('411');
        $before = $child->data;
        unset($before['pricingStatus'], $before['customerId']);
        $child->update(['data'=>$before]);
        $this->finish('411');
        $this->assertParentOpen();
        $this->asUser('ceo')->getJson(self::QUEUE)->assertOk()->assertJsonCount(1,'data.items')
            ->assertJsonPath('data.items.0.id','411');
        $this->assertSame('next', $child->fresh()->data['customerId']);
    }

    public function test_nested_execution_is_not_a_separate_charge_and_child_costs_stay_private(): void
    {
        $this->createChild('411');
        $this->createChild('412', '411');
        $this->finish('412');
        $this->asUser('ceo')->getJson(self::QUEUE)->assertOk()->assertJsonCount(0, 'data.items');
        $this->assertSame('in_progress', Task::findOrFail('411')->status);
        $this->finish('411');
        $this->assertParentOpen();
        foreach (['410'=>'999.99', '411'=>'37.62'] as $number => $amount) {
            $purchase = (string) Str::ulid();
            Setting::create(['id'=>'_ops_request:'.$purchase, 'value'=>[
                'id'=>$purchase, 'taskId'=>(string) $number, 'ownerId'=>'buyer', 'orderNo'=>'PO-'.$number,
                'type'=>'purchase', 'status'=>'done', 'financeStatus'=>'purchased',
            ]]);
            Setting::create(['id'=>'_ops_finance:'.$purchase, 'value'=>[
                'id'=>$purchase, 'officerId'=>'buyer', 'status'=>'purchased', 'currency'=>'USD',
                'chosen'=>0, 'quotes'=>[['supplier'=>'private-supplier', 'amount'=>$amount]],
            ]]);
        }
        $this->asUser('lead')->getJson(self::QUEUE)->assertForbidden();
        $this->getJson('/api/tasks/411')->assertOk()->assertDontSee('37.62')->assertDontSee('private-supplier')
            ->assertJsonMissingPath('data.purchaseCosts')->assertJsonMissingPath('data.purchaseRevision');
        $this->asUser('ceo')->getJson(self::QUEUE)->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', '411')->assertJsonPath('data.items.0.purchaseCosts.references', ['PO-411'])
            ->assertJsonPath('data.items.0.purchaseCosts.totals', [['currency'=>'USD', 'amount'=>'37.62']])
            ->assertDontSee('private-supplier')->assertDontSee('999.99');
    }
}
