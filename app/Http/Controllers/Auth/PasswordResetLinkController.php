<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * "Lupa password?": sends a password reset link to an administrator.
 *
 * Only an active administrator whose email belongs to no other account (any
 * role or status) receives a link; Mentors and interns ask an administrator
 * instead.
 * Every request gets the same answer, so the page never reveals whether an
 * email is registered.
 */
class PasswordResetLinkController extends Controller
{
    /**
     * Display the reset link request page.
     */
    public function create(): Response
    {
        return Inertia::render('Auth/ForgotPassword', [
            'status' => session('status'),
        ]);
    }

    /**
     * Send a reset link when the email belongs only to an active administrator.
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate(
            ['email' => ['required', 'email']],
            [
                'email.required' => 'Email wajib diisi.',
                'email.email' => 'Format email tidak valid.',
            ],
        );

        $email = (string) $request->input('email');

        if (User::canRecoverPasswordByEmail($email)) {
            try {
                // Within the broker's throttle window this sends nothing.
                Password::sendResetLink(User::passwordResetCredentials($email));
            } catch (Throwable $e) {
                Log::error('Gagal mengirim email atur ulang password.', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return back()->with('status', sprintf(
            'Silakan periksa email Anda untuk tautan reset password. Tautan berlaku selama %d menit.',
            config('auth.passwords.users.expire'),
        ));
    }
}
