<?php
namespace App\Http\Middleware;
use App\Models\User;
use App\Support\SessionIdle;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
class ApiSession
{
    public static function bindAccount(Request $request, User $user): void
    {
        $request->session()->forget('remembered_account');
        $request->session()->put([
            'auth_version' => $user->auth_version,
            'last_activity' => now()->getTimestamp(),
        ]);
    }

    public static function valid(Request $request): bool
    {
        return self::idleSeconds($request) > 0;
    }

    public static function idleSeconds(Request $request): int
    {
        $user = $request->user();
        if (!$user || !$user->active || Auth::viaRemember()) return 0;
        if ((int) $request->session()->get('auth_version', 0) !== (int) $user->auth_version) return 0;

        return max(0, SessionIdle::expiresAt($request->session()) - now()->getTimestamp());
    }
    public function handle(Request $request, Closure $next)
    {
        $user=$request->user();
        if (!self::valid($request)) {
            Auth::logoutCurrentDevice(); $request->session()->invalidate(); $request->session()->regenerateToken();
            if ($user && !$user->active) {
                return response()->json([
                    'success' => false,
                    'message' => 'تم تجميد حسابك. تواصل مع الموارد البشرية.',
                    'errors' => (object) [],
                    'reason' => 'frozen',
                ], 401)->header('Cache-Control', 'private, no-store');
            }
            abort(401,'يلزم تسجيل الدخول.');
        }
        $expectedAccount = $request->header('X-Mosh-Account');
        $activity = $request->is('api/auth/activity');
        if (($activity || $expectedAccount !== null) && rawurldecode((string) $expectedAccount) !== (string) $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'تغيّر الحساب المسجّل دخوله في هذا المتصفح.',
                'reason' => 'account_changed',
                'errors' => (object) [],
            ], 409)->header('Cache-Control', 'private, no-store');
        }
        // The activity endpoint only renews a live session. It also works while
        // the employee is choosing a replacement for a temporary password.
        if ($activity) return $next($request);
        if ($user->must_change && !in_array($request->path(),['api/auth/me','api/auth/password','api/auth/welcome','api/auth/logout','api/bootstrap'])) {
            abort(403,'يجب تغيير كلمة السر قبل متابعة استخدام التطبيق.');
        }
        if(!$user->must_change) \App\Services\R29\HrWorkflow::applyDue();
        return $next($request);
    }
}
