<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = ['name', 'email', 'avatar_path', 'nik', 'password', 'role', 'is_active', 'division_id'];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = ['password', 'remember_token'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
            'division_id' => 'integer',
        ];
    }

    /**
     * The host-relative URL of the user's profile photo, or null when none is
     * set.
     *
     * Returns a path such as `/storage/avatars/xyz.jpg` rather than an
     * `APP_URL`-based absolute URL, so the mobile client can resolve it against
     * its own configured API host. This keeps avatars working across dev
     * machines/LAN IPs and in production without changing `APP_URL`.
     */
    public function avatarUrl(): ?string
    {
        if ($this->avatar_path === null) {
            return null;
        }

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('public');

        return parse_url($disk->url($this->avatar_path), PHP_URL_PATH) ?: null;
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isSupervisor(): bool
    {
        return $this->role === 'supervisor';
    }

    /**
     * Whether the user is an internal staff account (admin or supervisor)
     * managed through the User Management module.
     */
    public function isInternalStaff(): bool
    {
        return $this->role === 'admin' || $this->role === 'supervisor';
    }

    public function isIntern(): bool
    {
        return $this->role === 'intern';
    }

    /**
     * The credentials that identify an account for "Lupa password?".
     *
     * Password recovery by email is only for active administrators; Mentors
     * and interns ask an administrator instead. Both the reset link request and
     * the reset itself use these credentials, so the restriction holds
     * throughout.
     *
     * @return array{email: string, role: string, is_active: bool}
     */
    public static function passwordResetCredentials(string $email): array
    {
        return ['email' => $email, 'role' => 'admin', 'is_active' => true];
    }

    /**
     * Whether "Lupa password?" may be used for [$email]: the email must belong
     * to exactly one account of any role or status, and that account must be
     * an active administrator, so the recovery mailbox is the administrator's
     * alone. Checked when the link is requested and when it is used.
     */
    public static function canRecoverPasswordByEmail(string $email): bool
    {
        $accounts = static::query()->where('email', $email)->limit(2)->get(['role', 'is_active']);

        return $accounts->count() === 1
            && $accounts->first()->role === 'admin'
            && $accounts->first()->is_active;
    }

    /**
     * Get the web dashboard route name.
     *
     * The web app is for internal staff only (interns use AURA Mobile and are
     * signed out by EnsureStaffWebAccess). Supervisors reuse the administrator
     * dashboard and pages; their view is scoped to their division by the
     * controllers.
     */
    public function dashboardRoute(): string
    {
        return 'admin.dashboard';
    }

    /**
     * Get the division a supervisor is assigned to manage.
     *
     * @return BelongsTo<Division, $this>
     */
    public function division(): BelongsTo
    {
        return $this->belongsTo(Division::class);
    }

    /**
     * Get the intern profile associated with the user.
     *
     * @return HasOne<Intern, $this>
     */
    public function intern(): HasOne
    {
        return $this->hasOne(Intern::class);
    }

    /**
     * Get the attendance records for the user.
     *
     * @return HasMany<Attendance, $this>
     */
    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    /**
     * Get the leave requests submitted by the user.
     *
     * @return HasMany<LeaveRequest, $this>
     */
    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class);
    }

    /**
     * Get the Izin Datang Terlambat (IDT) notices submitted by the user.
     *
     * @return HasMany<LateArrivalNotice, $this>
     */
    public function lateArrivalNotices(): HasMany
    {
        return $this->hasMany(LateArrivalNotice::class);
    }

    /**
     * Get the FCM device tokens registered by the user's devices.
     *
     * @return HasMany<DeviceToken, $this>
     */
    public function deviceTokens(): HasMany
    {
        return $this->hasMany(DeviceToken::class);
    }
}
