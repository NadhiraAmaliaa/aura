<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restrict the web application to active internal staff (administrators and
 * supervisors).
 *
 * Interns use AURA Mobile. Any other authenticated web session — for example
 * one left over from the removed intern web portal, including a "remember me"
 * session — is signed out and sent back to the login page with an explanation.
 * A staff account that has been deactivated is signed out the same way on its
 * next request, so deactivation does not wait for the session to expire.
 * Guests are untouched, so public pages and the login screen keep working.
 *
 * Registered on the `web` middleware group only. Mobile API requests use the
 * `api` group with Sanctum tokens and never pass through here, so personal
 * access tokens are not affected.
 */
class EnsureStaffWebAccess
{
    public const MESSAGE = 'Akun peserta magang hanya dapat digunakan melalui aplikasi AURA Mobile.';

    public const DEACTIVATED_MESSAGE = 'Akun Anda telah dinonaktifkan. Silakan hubungi administrator.';

    public function handle(Request $request, Closure $next): Response
    {
        // Resolving the user also restores a remembered session, so it is
        // caught here as well. The guard loads the account from the database
        // on every request, so is_active reflects the current state.
        $user = Auth::guard('web')->user();

        if ($user === null) {
            return $next($request);
        }

        if (! ($user instanceof User && $user->isInternalStaff())) {
            return $this->signOut($request, self::MESSAGE);
        }

        // Only an explicit false counts: the column is NOT NULL with a default
        // of true, so a missing value never means "deactivated".
        if ($user->is_active === false) {
            return $this->signOut($request, self::DEACTIVATED_MESSAGE);
        }

        return $next($request);
    }

    /**
     * End the web session and send the user to the login page with a message.
     */
    private function signOut(Request $request, string $message): Response
    {
        // Logging out clears the session user and the remember-me cookie and
        // cycles the remember token, so the remembered session cannot return.
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // Like unauthenticated web requests in this app (JSON errors are only
        // rendered for api/*), every request is redirected to the login page.
        return redirect()->route('login')->with('status', $message);
    }
}
