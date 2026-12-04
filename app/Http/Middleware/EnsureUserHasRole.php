<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserHasRole
{
    public const SUPERVISOR_WITHOUT_DIVISION_MESSAGE = 'Akun Mentor Anda belum ditetapkan ke divisi. Silakan hubungi administrator.';

    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (! $user || ! in_array($user->role, $roles, true)) {
            abort(403, 'Unauthorized.');
        }

        // A supervisor's view is scoped to their division by the controllers,
        // which only filter when a division is set. Without one (for example
        // after their division was deleted, which clears users.division_id) the
        // pages would show every division, so the account is refused until an
        // administrator assigns a division. Administrators have no division by
        // design and are not affected.
        if ($user instanceof User && $user->isSupervisor() && $user->division_id === null) {
            abort(403, self::SUPERVISOR_WITHOUT_DIVISION_MESSAGE);
        }

        return $next($request);
    }
}
