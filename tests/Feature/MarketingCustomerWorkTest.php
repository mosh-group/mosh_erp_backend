<?php

namespace Tests\Feature;

use App\Models\{Customer, Employee, Task, User};
use App\Services\R29\CustomerWork;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class MarketingCustomerWorkTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    private function login(bool $details): User
    {
        $this->seed();
        Employee::create(['id'=>'staff', 'department'=>'التسويق',
            'data'=>['name'=>'Staff', 'department'=>'التسويق', 'active'=>true]]);
        $user = User::create(['id'=>'marketing-staff', 'employee_id'=>'staff', 'department'=>'التسويق',
            'name'=>'Staff', 'username'=>'marketing-staff', 'password'=>'Fixture-only-employee!',
            'active'=>true, 'must_change'=>false, 'auth_version'=>1, 'role_id'=>'role_employee',
            'data'=>['moduleOverrides'=>['marketing'=>['view'=>true, 'details'=>$details]]]]);
        Customer::create(['id'=>'customer', 'version'=>1, 'data'=>['name'=>'Customer']]);
        $this->actingAs($user)->withSession(['auth_version'=>1, 'last_activity'=>time()]);
        return $user;
    }

    private function task(string $id, array $changes): Task
    {
        $data = $changes + ['title'=>$id, 'customerId'=>'customer', 'department'=>'التصميم', 'status'=>'in_progress'];
        return Task::create(['id'=>$id, 'department'=>$data['department'], 'version'=>1, 'customer_id'=>$data['customerId'],
            'status'=>$data['status'], 'data'=>$data]);
    }

    public function test_tracking_and_attachment_access_exclude_current_publication_receipts_only(): void
    {
        $user = $this->login(true);
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.canTrackMarketingCustomers', true);
        $receipt = ['publishedAt'=>'2026-01-12T10:00:00Z'];
        foreach ([
            'marketing'=>['followUp'=>['stage'=>'published']],
            'package'=>['socialFlow'=>['stage'=>'published'] + $receipt],
            'confirmed'=>['status'=>'completed', 'followUp'=>['stage'=>'completed'] + $receipt],
            'social-confirmed'=>['status'=>'completed', 'socialFlow'=>['stage'=>'completed'] + $receipt],
            'additional-work'=>['pendingPublication'=>$receipt, 'followUp'=>['stage'=>'routed']],
            'cancelled'=>['status'=>'cancelled'],
        ] as $id=>$fields) {
            $this->assertFalse(CustomerWork::canReadTaskFile($user, $this->task($id, $fields)), $id);
        }

        $visible = [
            'draft'=>[],
            'publishing'=>['department'=>'النشر', 'socialFlow'=>['stage'=>'publishing']],
            'reopened'=>['history'=>[['type'=>'package_task_reopened','previousPublication'=>$receipt]]],
            'unpublished'=>['status'=>'completed','followUp'=>['stage'=>'completed']],
        ];
        foreach ($visible as $id=>$fields) {
            $this->assertTrue(CustomerWork::canReadTaskFile($user, $this->task($id, $fields)), $id);
        }
        Customer::create(['id'=>'second', 'version'=>1, 'data'=>['name'=>'Second']]);
        $this->task('unrelated', ['customerId'=>'second']);
        $response = $this->getJson('/api/r29/customers/customer/work')->assertOk()->assertJsonPath('data.readOnly', true);
        $this->assertEqualsCanonicalizing(array_keys($visible), array_column($response->json('data.tasks'), 'id'));
    }

    public function test_tracker_shortcut_capability_does_not_change_restricted_access(): void
    {
        $user = $this->login(false);
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.canTrackMarketingCustomers', false);
        $this->getJson('/api/r29/customers/customer/work')->assertNotFound();
        $this->assertFalse(CustomerWork::canReadTaskFile($user, $this->task('restricted', [])));
    }
}
