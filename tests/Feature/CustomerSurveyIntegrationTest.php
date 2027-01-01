<?php

namespace Tests\Feature;

use App\Models\{AuditEvent, Customer, Employee, Setting, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AssignsSalesCustomers;
use Tests\TestCase;

final class CustomerSurveyIntegrationTest extends TestCase
{
    use AssignsSalesCustomers, RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    private function login(string $key, string $department, bool $manager = false): User
    {
        Employee::create(['id'=>$key,'department'=>$department,
            'data'=>['name'=>$key,'department'=>$department,'active'=>true]]);
        $access=['view'=>true,'details'=>true,'list'=>true,'status'=>true,'create'=>true];
        $module=$department==='المبيعات'?'sales':'marketing';
        $actor=User::create(['id'=>'user-'.$key,'employee_id'=>$key,'username'=>$key,'name'=>$key,
            'department'=>$department,'role_id'=>$manager?'role_manager':'role_employee',
            'auth_version'=>1,'password'=>'Fixture-only-Strong1!','active'=>true,'must_change'=>false,
            'data'=>['globalOverrides'=>['createCustomers'=>$manager,'viewArchive'=>$manager],
                'moduleOverrides'=>[$module=>$access]]]);
        if ($manager && $department === 'المبيعات') {
            Setting::findOrFail('department-managers')->update(['value' => ['المبيعات' => $key]]);
        }
        $this->actingAs($actor)->withSession(['auth_version'=>1,'last_activity'=>time()]);
        return $actor;
    }

    public function test_primary_sales_manager_can_choose_a_sector_without_writing_the_marketing_profile(): void
    {
        $this->seed();
        $this->login('seller','المبيعات',true);
        $fields=['id'=>'new-client','name'=>'مصنع للتجربة','industry'=>'أغذية','industryBranches'=>['1-3','2-2']];
        $this->postJson('/api/customers',array_replace($fields,['industryBranches'=>['1-1','1-1']]))->assertUnprocessable();
        $this->postJson('/api/customers',array_replace($fields,['industryBranches'=>['عنوان خاص']]))->assertUnprocessable();
        $this->postJson('/api/customers',$fields)->assertCreated();
        $this->assertArrayNotHasKey('marketingProfile',Customer::findOrFail('new-client')->data);
        $this->login('staff','التسويق');
        $this->getJson('/api/marketing/surveys/assigned?customerId=new-client')
            ->assertOk()->assertJsonPath('data.marketingProfile.surveyBranches',['1-3','2-2']);
    }

    public function test_previously_readable_details_do_not_reappear_through_archive_or_retry(): void
    {
        $this->seed();
        $seller = $this->login('seller','المبيعات',true);
        $fields=['id'=>'new-client','name'=>'دار الألوان','phone'=>'private-phone','address'=>'private-address',
            'industry'=>'private-sector','industryBranches'=>['1-3','2-2']];
        $headers=['Idempotency-Key'=>'customer-create-001'];
        $this->postJson('/api/customers',$fields,$headers)->assertCreated()->assertJsonPath('data.phone','private-phone');
        $event=AuditEvent::where('resource','customers')->where('record_id','new-client')->firstOrFail();
        $this->getJson('/api/audit-events/'.$event->id)->assertOk()->assertJsonPath('data.after.phone','private-phone');

        // The original seller is now an assigned employee without the manager's privacy rights.
        Setting::findOrFail('department-managers')->update(['value' => []]);
        $this->assignSalesCustomer($seller, 'new-client');
        $this->assertFalse($seller->customerPermission('create'));
        // Model the committed, name-only record after the manager's privacy change.
        Customer::whereKey('new-client')->update(['version'=>2,'data'=>json_encode([
            'name'=>'دار الألوان','customerPrivate'=>true,'active'=>true,
        ],JSON_THROW_ON_ERROR)]);
        $this->postJson('/api/customers',$fields,$headers)->assertCreated()
            ->assertJsonPath('data.name','دار الألوان')->assertJsonMissingPath('data.phone')
            ->assertJsonMissingPath('data.industryBranches')->assertDontSee('private-');
        $this->getJson('/api/audit-events/'.$event->id)->assertOk()
            ->assertJsonPath('data.after.name','دار الألوان')->assertDontSee('private-');
        $this->getJson('/api/audit-events?resource=customers&q=private-phone')->assertOk()->assertJsonPath('data',[]);
    }
}
