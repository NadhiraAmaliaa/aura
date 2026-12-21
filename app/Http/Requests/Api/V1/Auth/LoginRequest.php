<?php

namespace App\Http\Requests\Api\V1\Auth;

use App\Models\InstitutionType;
use App\Models\Intern;
use App\Models\User;
use App\Support\LoginLockout;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Mobile intern login request.
 *
 * The mobile app is intern-only, so it mirrors the intern branch of the web
 * {@see \App\Http\Requests\Auth\LoginRequest}: an intern is identified by the
 * (university, NIM) pair plus a password. Uses the query builder and hasher
 * only (no raw SQL) so it stays portable across SQL Server, MySQL and SQLite.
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
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'university_id' => ['required', 'integer', 'exists:universities,id'],
            'nim' => ['required', 'string', 'max:50'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * Custom attribute names for clearer validation messages.
     *
     * The identifier's name depends on the institution's type (NIM, NISN,
     * ...), so the login, which serves every type, uses the generic name.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'university_id' => 'institusi pendidikan',
            'nim' => InstitutionType::GENERIC_IDENTIFIER_LABEL,
            'password' => 'kata sandi',
        ];
    }

    /**
     * Attempt to authenticate the intern credentials and return the user.
     *
     * The intern is resolved by the (university, NIM) pair, then the linked
     * user account's password is verified. This performs authentication only;
     * authorization to use the portal (active internship period) is enforced
     * separately by the controller so it can return a distinct 403 response.
     *
     * An archived intern is found too, so that the right password gets the
     * same "ended" refusal as a completed intern instead of being counted as
     * a failure. The intern found is attached to the returned user, and the
     * controller refuses an archived intern before any token is issued.
     *
     * Failures are counted per institution + NIM with progressive cooldowns
     * (LoginLockout); while a cooldown runs every attempt is refused without
     * being counted. The 422 response format is unchanged.
     *
     * @throws ValidationException
     */
    public function authenticate(): User
    {
        $lockout = LoginLockout::forIntern($this->integer('university_id'), (string) $this->input('nim'));

        $this->ensureIsNotRateLimited($lockout);

        $intern = $this->findIntern(Intern::query())
            ?? $this->findIntern(Intern::onlyTrashed()->latest('deleted_at'));

        $user = $intern?->user;

        if ($user === null || $user->role !== 'intern') {
            // Run a dummy hash check to reduce user-enumeration timing leaks.
            Hash::check((string) $this->input('password'), '$2y$12$'.str_repeat('0', 53));

            $this->failAuthentication($lockout);
        }

        if (! Hash::check((string) $this->input('password'), $user->password)) {
            $this->failAuthentication($lockout);
        }

        $lockout->clear();

        return $user->setRelation('intern', $intern);
    }

    /**
     * Find the intern with the request's institution + NIM in the given query.
     *
     * @param  Builder<Intern>  $query
     */
    protected function findIntern(Builder $query): ?Intern
    {
        return $query
            ->with('user')
            ->where('university_id', $this->integer('university_id'))
            ->where('nim', (string) $this->input('nim'))
            ->first();
    }

    /**
     * Count the failed attempt and throw the invalid-credentials error.
     *
     * @throws ValidationException
     */
    protected function failAuthentication(LoginLockout $lockout): never
    {
        throw ValidationException::withMessages([
            'nim' => $lockout->recordFailure(),
        ]);
    }

    /**
     * Refuse the attempt while the identity's cooldown runs (not counted).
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
            'nim' => $message,
        ]);
    }
}
