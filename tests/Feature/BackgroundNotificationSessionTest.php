<?php

namespace Tests\Feature;

use App\Models\{Employee, Setting, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class BackgroundNotificationSessionTest extends TestCase
{
    use RefreshDatabase;

    private const NOTIFICATION_ROUTES = ['/api/r19/notifications', '/api/communication/counts'];

    private User $employeeAccount;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        $employee = Employee::create([
            'id' => 'EMP-NOTIFICATION-SESSION', 'department' => 'التصميم',
            'data' => ['name' => 'Test employee', 'department' => 'التصميم', 'active' => true],
        ]);
        $this->employeeAccount = User::create([
            'id' => 'USR-NOTIFICATION-SESSION', 'name' => 'Test employee', 'username' => 'notification-user',
            'password' => 'Notification-Test-Password123!', 'role_id' => 'role_employee',
            'employee_id' => $employee->id, 'department' => 'التصميم', 'active' => true,
            'is_root' => false, 'must_change' => false, 'auth_version' => 1, 'version' => 1, 'data' => [],
        ]);
    }

    private function signInWithActivityAt(int $lastActivity): void
    {
        $this->actingAs($this->employeeAccount)->withSession([
            'auth_version' => $this->employeeAccount->auth_version,
            'last_activity' => $lastActivity,
        ]);
    }

    public function test_background_notification_polls_do_not_extend_an_idle_session(): void
    {
        $lastActivity = time() - 60;
        $this->signInWithActivityAt($lastActivity);

        foreach (self::NOTIFICATION_ROUTES as $route) {
            $this->getJson($route.'?background=1')->assertOk()->assertSessionHas('last_activity', $lastActivity);
        }
    }

    public function test_foreground_and_other_requests_still_update_session_activity(): void
    {
        $lastActivity = time() - 60;
        $routes = [...self::NOTIFICATION_ROUTES, '/api/communication/directory?background=1'];

        foreach ($routes as $route) {
            $this->signInWithActivityAt($lastActivity);
            $this->getJson($route)->assertOk()->assertSessionHas('last_activity',
                fn ($timestamp) => is_int($timestamp) && $timestamp > $lastActivity);
        }
    }

    public function test_background_notification_polls_do_not_bypass_session_expiration(): void
    {
        $sessionMinutes = max(5, (int) (Setting::valueOf('security')['sessionMinutes'] ?? 480));
        $expiredActivity = time() - ($sessionMinutes * 60) - 1;

        foreach (self::NOTIFICATION_ROUTES as $route) {
            $this->signInWithActivityAt($expiredActivity);
            $this->getJson($route.'?background=1')->assertUnauthorized()->assertSessionMissing('last_activity');
        }
    }
}
