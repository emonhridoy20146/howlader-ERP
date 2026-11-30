<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\UserSessionService;
use App\Support\UserImpersonation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class LoginController extends Controller
{
    /** Logout scopes posted by the logout menu / idle timer. Missing scope keeps the legacy behaviour. */
    private const SCOPE_IDLE = 'idle';

    private const SCOPE_DEVICE = 'device';

    private const SCOPE_ALL = 'all';

    public function show(Request $request, UserSessionService $sessions): View
    {
        $notice = $sessions->pullRemoteLogoutNotice($request->session()->getId())
            ? 'You were signed out from another device. Please sign in again.'
            : null;

        return view('auth.login', ['signedOutNotice' => $notice]);
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $remember = $request->boolean('remember');

        if (!Auth::attempt([...$credentials, 'is_active' => true], $remember)) {
            app(\App\Services\AuditLogger::class)->record('auth.login_failed', 'User', null, ['email' => $credentials['email']]);

            return back()
                ->withErrors(['email' => 'The provided credentials do not match our records.'])
                ->onlyInput('email');
        }

        $request->session()->regenerate();

        $request->user()?->forceFill(['last_login_at' => now()])->save();
        if ($request->user()) {
            app(\App\Services\AuditLogger::class)->record('auth.login', $request->user(), null, ['remember' => $remember]);
        }

        return redirect()->intended(route('dashboard'));
    }

    /**
     * Devices the signed-in user is currently signed in on (logout menu).
     */
    public function sessions(Request $request, UserSessionService $sessions): JsonResponse
    {
        $user = $request->user();
        $impersonating = UserImpersonation::isImpersonating();

        return response()->json([
            'supported' => $sessions->supported() && ! $impersonating,
            'logs_out_everywhere' => (bool) $user?->isAdmin() && ! $impersonating,
            'sessions' => $impersonating ? [] : $sessions->activeSessions($user, $request->session()->getId()),
        ]);
    }

    public function logout(Request $request, UserSessionService $sessions): RedirectResponse
    {
        $user = $request->user();
        $scope = (string) $request->input('scope', '');

        if ($user !== null) {
            app(\App\Services\AuditLogger::class)->record('auth.logout', $user, null, ['scope' => $scope !== '' ? $scope : 'default']);
        }

        if ($user !== null && $this->endsAllSessions($user->isAdmin(), $scope)) {
            $sessions->endAllSessions($user, $request->session()->getId());
        }

        // Auth::logout() also cycles the user's remember_token, which invalidates
        // "Keep me signed in" cookies on every device.
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $redirect = redirect()->route('login');

        if ($scope === self::SCOPE_IDLE) {
            $redirect->with('status', 'You were signed out after '.(int) config('session.lifetime').' minutes of inactivity.');
        }

        return $redirect;
    }

    /**
     * - idle timer / "this device": current device only, for every role.
     * - "all": every device, for every role.
     * - no scope (plain logout button): administrators everywhere, others this device.
     * While impersonating, only the current device ends so the real user's devices are untouched.
     */
    private function endsAllSessions(bool $isAdmin, string $scope): bool
    {
        if (UserImpersonation::isImpersonating()) {
            return false;
        }

        return match ($scope) {
            self::SCOPE_IDLE, self::SCOPE_DEVICE => false,
            self::SCOPE_ALL => true,
            default => $isAdmin,
        };
    }
}
