<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\LoginLockout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Sets a new password from a "Lupa password?" link.
 *
 * Like the link request, only an active administrator whose email belongs to
 * no other account can complete a reset.
 * The password policy is the one of the staff forms. A successful reset signs
 * the administrator out everywhere: "remember me" stops working and, with the
 * database session driver, every open web session ends. Any login lockout of
 * the NIK is lifted, and the administrator signs in with their NIK as usual.
 */
class NewPasswordController extends Controller
{
    /**
     * Display the reset page for the link's token and email.
     */
    public function create(Request $request): Response
    {
        return Inertia::render('Auth/ResetPassword', [
            'email' => (string) $request->query('email', ''),
            'token' => (string) $request->route('token'),
        ]);
    }

    /**
     * Set the new password when the link is valid for one active administrator.
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate(
            [
                'token' => ['required', 'string'],
                'email' => ['required', 'email'],
                'password' => ['required', 'confirmed', PasswordRule::min(3)],
            ],
            [
                'email.required' => 'Email wajib diisi.',
                'email.email' => 'Format email tidak valid.',
                'password.required' => 'Password baru wajib diisi.',
                'password.confirmed' => 'Konfirmasi password tidak cocok.',
                'password.min' => 'Password minimal :min karakter.',
            ],
        );

        $credentials = User::passwordResetCredentials((string) $request->input('email'));
        $status = Password::INVALID_USER;

        if (User::canRecoverPasswordByEmail((string) $request->input('email'))) {
            $status = Password::reset(
                $credentials + $request->only('password', 'password_confirmation', 'token'),
                function (User $user, string $password): void {
                    $user->forceFill([
                        'password' => $password,
                        'remember_token' => Str::random(60),
                    ])->save();

                    $this->endWebSessions($user);
                    LoginLockout::forStaff((string) $user->nik)->clear();

                    event(new PasswordReset($user));
                },
            );
        }

        if ($status === Password::PASSWORD_RESET) {
            return redirect()
                ->route('login')
                ->with('status', 'Password berhasil diubah. Silakan masuk dengan NIK dan password baru Anda.');
        }

        return back()
            ->withInput($request->only('email'))
            ->withErrors(['email' => 'Tautan atur ulang password tidak valid atau sudah kedaluwarsa. Silakan minta tautan baru.']);
    }

    /**
     * End every web session of the user.
     *
     * Only the database session driver can find a user's sessions; with any
     * other driver the open sessions stay until they expire, while the rotated
     * remember token already stops "remember me".
     */
    private function endWebSessions(User $user): void
    {
        if (config('session.driver') !== 'database') {
            return;
        }

        DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $user->getAuthIdentifier())
            ->delete();
    }
}
