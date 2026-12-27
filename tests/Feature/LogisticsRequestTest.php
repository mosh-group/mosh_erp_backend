<?php

namespace Tests\Feature;

use App\Models\{Employee, SupportRequest, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class LogisticsRequestTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    private function employee(string $id, string $department, array $permissions = []): User
    {
        Employee::create(['id'=>$id, 'department'=>$department,
            'data'=>['name'=>$id, 'active'=>true, 'department'=>$department]]);
        return User::create(['id'=>'account-'.$id, 'name'=>$id, 'employee_id'=>$id,
            'username'=>$id, 'department'=>$department, 'role_id'=>'role_employee',
            'active'=>true, 'must_change'=>false, 'auth_version'=>1, 'password'=>'Fixture-only-logistics!',
            'data'=>['moduleOverrides'=>['logistics'=>$permissions]]]);
    }

    private function login(User $user): void
    {
        $this->actingAs($user->fresh())->withSession(['auth_version'=>1, 'last_activity'=>time()]);
    }

    private function delivery(): array
    {
        return ['id'=>'LOG/123/driver', 'type'=>'logistics', 'requestNo'=>'LOG-00001',
            'title'=>'استلام شيك', 'details'=>'استلام مستند من العميل', 'customer'=>'عميل اختبار',
            'taskId'=>'', 'quantity'=>'', 'priority'=>'normal', 'status'=>'new',
            'sourceDepartment'=>'المحاسبة', 'destinationDepartment'=>'اللوجستيات',
            'logisticsType'=>'سائق + سيارة', 'neededDate'=>'2026-12-27', 'location'=>'موش غروب',
            'operation18'=>['phase'=>'new', 'version'=>1, 'kind'=>'driver_vehicle', 'destination'=>'مكتب العميل']];
    }

    public function test_draft_keeps_sender_and_destination_when_the_beneficiary_changes(): void
    {
        $this->seed();
        $sender = $this->employee('C', 'التسويق');
        $sender->update(['department'=>'السوشال ميديا']);
        $this->login($sender);
        $data = $this->delivery();
        $data['id'] = 'LOG-draft';
        $data['sourceDepartment'] = 'التصميم';
        $data['createdById'] = 'someone-else';
        $data['operation18']['beneficiaryDepartment'] = 'المحاسبة';
        $data['operation18']['phase'] = 'draft';
        $this->postJson('/api/support-requests', $data)->assertCreated()
            ->assertJsonPath('data.createdById','C')
            ->assertJsonPath('data.createdBy','C')
            ->assertJsonPath('data.sourceDepartment','التسويق')
            ->assertJsonPath('data.operation18.phase','draft')
            ->assertJsonPath('data.operation18.beneficiaryDepartment','المحاسبة');
        $url = '/api/support-requests/LOG-draft';
        $meta = $data['operation18'];
        $meta['beneficiaryDepartment'] = 'المبيعات';
        $this->patchJson($url, ['_version'=>1, 'operation18'=>$meta, 'createdById'=>'someone-else',
            'sourceDepartment'=>'التصميم', 'destinationDepartment'=>'المشتريات'])->assertOk()
            ->assertJsonPath('data.createdById','C')
            ->assertJsonPath('data.sourceDepartment','التسويق')
            ->assertJsonPath('data.destinationDepartment','اللوجستيات')
            ->assertJsonPath('data.operation18.beneficiaryDepartment','المبيعات');
        $meta['phase'] = 'new';
        $this->patchJson($url, ['_version'=>2, 'operation18'=>$meta])->assertOk()
            ->assertJsonPath('data.operation18.phase','new')
            ->assertJsonPath('data.operation18.beneficiaryDepartment','المبيعات');
        $this->login($this->employee('someone-else','المبيعات', ['view'=>false]));
        $this->getJson($url)->assertNotFound();
        $this->patchJson($url, ['_version'=>3,'title'=>'Other'])->assertForbidden();
    }

    public function test_invalid_beneficiary_is_rejected_and_purchase_access_is_unchanged(): void
    {
        $this->seed();
        $this->login($this->employee('C', 'التسويق'));
        $data = $this->delivery();
        $data['operation18']['beneficiaryDepartment'] = 'غير معروف';
        $this->postJson('/api/support-requests', $data)->assertUnprocessable()
            ->assertJsonPath('message','اختر قسماً مستفيداً من قائمة الأقسام.');
        $data['type'] = 'purchase';
        $this->postJson('/api/support-requests', $data)->assertForbidden();
        $this->assertSame(0, SupportRequest::count());
    }

    public function test_employee_can_send_old_form_for_another_department_and_keep_the_receipt(): void
    {
        $this->seed();
        $sender = $this->employee('C', 'التسويق', array_fill_keys(['view','list','details','create'], false));
        $this->login($sender);
        $data = $this->delivery();
        $payload = ['operations'=>[['resource'=>'support-requests','action'=>'create','id'=>$data['id'],'data'=>$data]]];
        $headers = ['Idempotency-Key'=>'logistics-first-send'];
        $this->postJson('/api/transactions', $payload, $headers)->assertOk()
            ->assertJsonPath('data.changes.0.data.createdById', 'C')
            ->assertJsonPath('data.changes.0.data.sourceDepartment', 'التسويق')
            ->assertJsonPath('data.changes.0.data.operation18.beneficiaryDepartment', 'المحاسبة')
            ->assertJsonPath('data.changes.0.data.operation18.kind', 'driver_vehicle')
            ->assertJsonPath('data.changes.0.data.destinationDepartment', 'اللوجستيات');
        $this->postJson('/api/transactions', $payload, $headers)->assertOk();
        $this->assertSame(1, SupportRequest::count());
        $this->getJson('/api/support-requests')->assertOk()->assertJsonCount(1,'data');
        $url = '/api/support-requests/'.rawurlencode($data['id']);
        $this->getJson($url)->assertOk();
        $this->login($this->employee('accountant','المحاسبة'));
        $this->getJson($url)->assertNotFound();
        $this->patchJson($url, ['_version'=>1,'title'=>'Other'])->assertForbidden();
        $this->login($this->employee('dispatch','اللوجستيات'));
        $this->getJson($url)->assertOk()->assertJsonPath('data.operation18.beneficiaryDepartment','المحاسبة');
    }
}
