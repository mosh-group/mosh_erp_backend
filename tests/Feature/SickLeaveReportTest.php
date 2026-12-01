<?php

namespace Tests\Feature;

use App\Models\{Employee, HrRequest, Setting, StoredFile, User};
use App\Support\PrivateHrFiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class SickLeaveReportTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl2n2IAAAAASUVORK5CYII=';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed();
    }

    private function account(string $id, string $department, string $role): User
    {
        Employee::create([
            'id' => $id,
            'department' => $department,
            'status' => 'active',
            'version' => 1,
            'data' => ['name' => $id, 'department' => $department, 'active' => true, 'employmentStatus' => 'active'],
        ]);

        return User::create([
            'id' => 'U-'.$id,
            'employee_id' => $id,
            'department' => $department,
            'name' => $id,
            'username' => strtolower($id),
            'password' => 'Fixture-password-12!',
            'role_id' => $role,
            'active' => true,
            'must_change' => false,
            'auth_version' => 1,
            'version' => 1,
            'data' => [],
        ]);
    }

    private function signInAs(User $actor): void
    {
        $this->actingAs($actor)->withSession(['auth_version' => $actor->auth_version, 'last_activity' => time()]);
    }

    private function leave(User $employee, string $type, array $extras = []): array
    {
        $from = now(config('app.timezone'))->addDay()->toDateString();
        return [
            'id' => 'TEST-'.$type,
            'type' => $type,
            'employeeId' => $employee->employee_id,
            'reason' => 'Fixture leave',
            'data' => ['startDate' => $from, 'endDate' => $from] + $extras,
        ];
    }

    public function test_report_is_required_and_only_the_employee_and_authorized_hr_can_access_it(): void
    {
        $employee = $this->account('WORKER', 'التصميم', 'role_employee');
        $manager = $this->account('MANAGER', 'التصميم', 'role_manager');
        $hr = $this->account('REVIEWER', 'الموارد البشرية', 'role_manager');
        Setting::findOrFail('department-managers')->update(['value' => ['التصميم' => 'MANAGER']]);
        $this->assertTrue($manager->manages('التصميم'));
        $this->assertTrue($hr->allows('hr', 'approve'));

        $this->signInAs($employee);
        $this->postJson('/api/hr-requests', $this->leave($employee, 'sick_leave'))
            ->assertUnprocessable()->assertJsonValidationErrors('medicalReportKey');
        $this->postJson('/api/hr-requests', $this->leave($employee, 'sick_leave', ['medicalReportKey' => '0']))
            ->assertUnprocessable();
        $this->assertDatabaseCount('hr_requests', 0);

        $this->post('/api/files', [
            'key' => 'REPORT-WRONG-TYPE', 'kind' => PrivateHrFiles::MEDICAL_REPORT,
            'file' => UploadedFile::fake()->createWithContent('report.txt', 'Invalid fixture report'),
        ], ['Accept' => 'application/json'])->assertUnprocessable();

        $this->post('/api/files', [
            'key' => 'REPORT', 'kind' => PrivateHrFiles::MEDICAL_REPORT,
            'file' => UploadedFile::fake()->createWithContent('medical.png', base64_decode(self::PNG)),
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.key', 'REPORT');
        $this->assertFalse(StoredFile::where('logical_key', 'REPORT')->exists());

        $request = $this->postJson('/api/hr-requests', $this->leave($employee, 'sick_leave', [
            'medicalReportKey' => 'REPORT',
        ]) + ['route' => ['المدير المباشر'], 'status' => 'approved'])
            ->assertCreated()->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.route', ['الموارد البشرية'])->json('data');
        $id = $request['id'];
        $this->assertDatabaseHas('file_links', ['record_id' => $id, 'resource' => 'hr-requests']);
        $this->getJson('/api/files/REPORT')->assertOk();
        $this->get('/api/files/REPORT/content')->assertOk();

        $this->signInAs($manager);
        $this->getJson('/api/r34/approvals')->assertOk()->assertJsonCount(0, 'data.hr');
        $this->getJson('/api/hr-requests/'.$id)->assertNotFound();
        $this->getJson('/api/files/REPORT')->assertNotFound();
        $this->get('/api/files/REPORT/content')->assertNotFound();
        $this->postJson('/api/r34/approvals/hr', [
            'requestId' => 'fixture-approval', 'resource' => 'hr-requests', 'id' => $id, '_version' => $request['_version'], 'action' => 'approve',
        ])->assertForbidden();

        $this->signInAs($hr);
        $this->getJson('/api/r34/approvals')->assertOk()
            ->assertJsonPath('data.hr.0.id', $id)->assertJsonPath('data.hr.0.canDecide', true);
        $this->getJson('/api/files/REPORT')->assertOk()->assertJsonPath('data.name', 'medical.png');
        $this->get('/api/files/REPORT/content')->assertOk();
        $this->postJson('/api/r34/approvals/hr', [
            'requestId' => 'fixture-approval', 'resource' => 'hr-requests', 'id' => $id, '_version' => $request['_version'], 'action' => 'approve',
        ])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->get('/api/files/REPORT/content')->assertOk();
        $this->assertSame('approved', HrRequest::findOrFail($id)->status);
        $this->assertSame('مرضية', Employee::findOrFail('WORKER')->data['leaveRecords'][0]['type']);

        $this->signInAs($employee);
        $this->postJson('/api/hr-requests', $this->leave($employee, 'annual_leave'))
            ->assertCreated()->assertJsonPath('data.route', ['المدير المباشر', 'الموارد البشرية']);
    }
}
