<?php

namespace Tests\Feature;

use App\Models\{Employee, Setting, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProfilePhotoApprovalTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a9ZkAAAAASUVORK5CYII=';
    private const PHOTO_KIND = 'hr-profile-photo';
    private const DECISION = '/api/r34/approvals/hr';

    protected function beforeRefreshingDatabase(): void
    {
        if (!$this->app->environment('testing') || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:') {
            throw new \RuntimeException('Profile photo tests require in-memory SQLite.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Storage::fake('local');
    }

    private function account(string $id, string $department, string $role): User
    {
        Employee::create([
            'id' => $id,
            'department' => $department,
            'version' => 1,
            'data' => [
                'id' => $id, 'name' => $id, 'department' => $department,
                'jobTitle' => 'Tester', 'hireDate' => '2025-01-01',
                'attendanceMode' => 'daily', 'active' => true, 'employmentStatus' => 'active',
            ],
        ]);
        return User::create([
            'id' => 'USER-'.$id, 'employee_id' => $id, 'department' => $department,
            'name' => $id, 'username' => strtolower($id), 'password' => 'Test-Only-PhotoPassword!',
            'role_id' => $role, 'active' => true, 'is_root' => false, 'must_change' => false,
            'auth_version' => 1, 'version' => 1, 'data' => [],
        ]);
    }

    private function asAccount(User $user): void
    {
        $this->actingAs($user)->withSession(['auth_version' => $user->auth_version, 'last_activity' => time()]);
    }

    private function upload(string $key, string $kind = self::PHOTO_KIND): string
    {
        $file = UploadedFile::fake()->createWithContent('avatar.png', base64_decode(self::PNG, true));

        return $this->post('/api/files', ['file' => $file, 'key' => $key, 'kind' => $kind], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.key', $key)->json('data.key');
    }

    private function uploadInParts(string $key): string
    {
        $image = base64_decode(self::PNG, true);
        $id = $this->postJson('/api/files-upload/start', [
            'key' => $key, 'name' => 'avatar.png', 'kind' => self::PHOTO_KIND,
            'size' => strlen($image), 'sha256' => hash('sha256', $image),
        ])->assertOk()->json('data.id');
        $this->putJson('/api/files-upload/'.$id.'/parts/0', ['base64' => self::PNG])->assertOk();

        return $this->postJson('/api/files-upload/'.$id.'/complete')->assertOk()
            ->assertJsonPath('data.kind', self::PHOTO_KIND)->assertJsonPath('data.key', $key)->json('data.key');
    }

    private function submission(User $owner, string $key): array
    {
        return [
            'employeeId' => $owner->employee_id, 'type' => 'profile_photo_change',
            'reason' => '', 'data' => ['profilePhotoKey' => $key],
        ];
    }

    private function decision(array $request, string $action, string $id): array
    {
        return [
            'resource' => 'hr-requests', 'id' => $request['id'], '_version' => $request['_version'],
            'action' => $action, 'reason' => 'Reviewed the submitted portrait', 'requestId' => $id,
        ];
    }

    private function assertCurrentPhoto(User $owner, string $key): void
    {
        $this->getJson('/api/employees/'.$owner->employee_id)->assertOk()->assertJsonPath('data.photoKey', $key);
    }

    private function assertPhotoReadable(string $key): void
    {
        $response = $this->get('/api/files/'.$key.'/content')->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame(base64_decode(self::PNG, true), $response->streamedContent());
    }

    public function test_employee_photo_changes_only_after_authorized_hr_approval(): void
    {
        $employee = $this->account('PHOTO-STAFF', 'التصميم', 'role_employee');
        $manager = $this->account('PHOTO-LEAD', 'التصميم', 'role_manager');
        $reviewer = $this->account('PHOTO-HR', 'الموارد البشرية', 'role_manager');
        Setting::whereKey('department-managers')->update([
            'value' => json_encode(['التصميم' => $manager->employee_id], JSON_UNESCAPED_UNICODE),
        ]);

        $this->asAccount($reviewer);
        $original = $this->upload('PHOTO-ORIGINAL', 'staff_photo');
        $profileUrl = '/api/employees/'.$employee->employee_id;
        $version = $this->getJson($profileUrl)->assertOk()->json('data._version');
        $this->patchJson($profileUrl, [
            '_version' => $version, 'photoKey' => $original, 'photoName' => 'avatar.png',
            'photoUpdatedAt' => now()->toIso8601String(),
        ])->assertOk()->assertJsonPath('data.photoKey', $original);

        $this->asAccount($employee);
        $firstPhoto = $this->upload('PHOTO-PENDING');
        $version = $this->getJson($profileUrl)->assertOk()->json('data._version');
        $this->patchJson($profileUrl, ['_version' => $version, 'photoKey' => $firstPhoto])->assertForbidden();
        $pending = $this->postJson('/api/hr-requests', $this->submission($employee, $firstPhoto))
            ->assertCreated()->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.route.0', 'الموارد البشرية')->json('data');
        $this->assertCurrentPhoto($employee, $original);
        $this->assertPhotoReadable($original);
        $this->assertPhotoReadable($firstPhoto);

        $this->asAccount($manager);
        $this->getJson('/api/hr-requests/'.$pending['id'])->assertNotFound();
        $this->get('/api/files/'.$firstPhoto.'/content')->assertNotFound();
        $this->postJson(self::DECISION, $this->decision($pending, 'approve', 'outside-hr-photo-decision'))->assertForbidden();

        $this->asAccount($reviewer);
        $inbox = $this->getJson('/api/r34/approvals')->assertOk()->json('data.hr');
        $item = collect($inbox)->firstWhere('id', $pending['id']);
        $this->assertTrue($item['canDecide'] ?? false);
        $this->assertPhotoReadable($firstPhoto);
        $this->assertCurrentPhoto($employee, $original);
        $this->postJson(self::DECISION, $this->decision($pending, 'reject', 'hr-reject-photo'))
            ->assertOk()->assertJsonPath('data.status', 'rejected');

        $this->asAccount($employee);
        $this->assertCurrentPhoto($employee, $original);
        $this->getJson('/api/hr-requests/'.$pending['id'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $replacement = $this->uploadInParts('PHOTO-REPLACEMENT');
        $pending = $this->postJson('/api/hr-requests', $this->submission($employee, $replacement))
            ->assertCreated()->assertJsonPath('data.status', 'pending')->json('data');
        $this->assertCurrentPhoto($employee, $original);

        $this->asAccount($reviewer);
        $decision = $this->decision($pending, 'approve', 'hr-approve-photo');
        $this->postJson(self::DECISION, $decision)->assertOk()->assertJsonPath('data.status', 'approved');
        $this->postJson(self::DECISION, $decision)->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertCurrentPhoto($employee, $replacement);
        $version = $this->getJson($profileUrl)->assertOk()->json('data._version');
        $this->patchJson($profileUrl, ['_version' => $version, 'jobTitle' => 'Updated title'])
            ->assertOk()->assertJsonPath('data.photoKey', $replacement)->assertJsonPath('data.jobTitle', 'Updated title');

        $this->asAccount($employee);
        $this->assertCurrentPhoto($employee, $replacement);
        $this->assertPhotoReadable($replacement);
        $extra = $this->upload('PHOTO-AFTER-APPROVAL');
        $this->postJson('/api/hr-requests', $this->submission($employee, $extra))->assertConflict();
        $this->assertCurrentPhoto($employee, $replacement);
    }

    public function test_hr_member_cannot_submit_for_another_employee_or_approve_their_own_photo(): void
    {
        $reviewer = $this->account('PHOTO-HR-SELF', 'الموارد البشرية', 'role_manager');
        $employee = $this->account('PHOTO-OTHER', 'التصميم', 'role_employee');
        $this->asAccount($reviewer);
        $key = $this->upload('PHOTO-HR-SELF-PENDING');
        $this->postJson('/api/hr-requests', $this->submission($employee, $key))->assertForbidden();

        $pending = $this->postJson('/api/hr-requests', $this->submission($reviewer, $key))
            ->assertCreated()->assertJsonPath('data.status', 'pending')->json('data');
        $this->postJson(self::DECISION, $this->decision($pending, 'approve', 'hr-cannot-self-approve'))->assertForbidden();
        $this->postJson(self::DECISION, $this->decision($pending, 'reject', 'hr-cannot-self-reject'))->assertForbidden();
        $this->getJson('/api/hr-requests/'.$pending['id'])->assertOk()->assertJsonPath('data.status', 'pending');
        $this->assertEmpty(Employee::findOrFail($reviewer->employee_id)->data['photoKey'] ?? null);
    }
}
