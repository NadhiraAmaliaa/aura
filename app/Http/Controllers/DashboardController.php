<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    /**
     * Send the root URL straight to where the visitor belongs: guests to the
     * login page, signed-in staff to their dashboard. Non-staff and
     * deactivated sessions never reach this point; EnsureStaffWebAccess signs
     * them out to the login page first.
     */
    public function welcome(Request $request): RedirectResponse
    {
        $user = $request->user();

        return $user === null
            ? redirect()->route('login')
            : redirect()->route($user->dashboardRoute());
    }

    /**
     * Redirect an authenticated user to their role-specific dashboard.
     */
    public function index(Request $request): RedirectResponse
    {
        return redirect()->route($request->user()->dashboardRoute());
    }
}
