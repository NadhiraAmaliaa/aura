<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use App\Support\LoginLockout;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Web login for internal staff (administrators and supervisors) only.
 *
 * Interns use AURA Mobile, which authenticates through the API; the web has
 * no intern login mode, so intern credentials never create a web session.
 */
class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request: NIK + password.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'nik' => ['required', 'string', 'max:50'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Custom attribute names for clearer validation messages.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'nik' => 'NIK',
            'password' => 'kata sandi',
        ];
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * Failures are counted per NIK with progressive cooldowns (LoginLockout);
     * while a cooldown runs every attempt is refused without being counted.
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $lockout = LoginLockout::forStaff((string) $this->input('nik'));

        $this->ensureIsNotRateLimited($lockout);

        if (! $this->authenticateStaff()) {
            throw ValidationException::withMessages([
                'nik' => $lockout->recordFailure(),
            ]);
        }

        $lockout->clear();
    }

    /**
     * Authenticate an internal staff member (admin or supervisor) using
     * NIK + password.
     *
     * The NIK doubles as the username. Only active admin and supervisor
     * accounts can sign in; any other account (including interns) is rejected
     * like unknown credentials. Uses the query builder and hasher only (no raw
     * SQL) so it stays portable.
     */
    protected function authenticateStaff(): bool
    {
        $user = User::query()
            ->where('nik', (string) $this->input('nik'))
            ->whereIn('role', ['admin', 'supervisor'])
            ->first();

        if ($user === null || ! $user->is_active) {
            // Run a dummy hash check to reduce user-enumeration timing leaks.
            Hash::check((string) $this->input('password'), '$2y$12$'.str_repeat('0', 53));

            return false;
        }

        if (! Hash::check((string) $this->input('password'), $user->password)) {
            return false;
        }

        Auth::login($user, $this->boolean('remember'));

        return true;
    }

    /**
     * Refuse the attempt while the NIK's cooldown runs (not counted).
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(LoginLockout $lockout): void
    {
        $message = $lockout->lockedMessage();

        if ($message === null) {
            return;
        }

        event(new Lockout($this));

        throw ValidationException::withMessages([
            'nik' => $message,
        ]);
    }
}
