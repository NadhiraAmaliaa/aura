<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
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
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        if (! $this->authenticateStaff()) {
            RateLimiter::hit($this->throttleKey());

            throw ValidationException::withMessages([
                'nik' => trans('auth.failed'),
            ]);
        }

        RateLimiter::clear($this->throttleKey());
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
     * Ensure the login request is not rate limited.
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'nik' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower((string) $this->input('nik')).'|'.$this->ip());
    }
}
