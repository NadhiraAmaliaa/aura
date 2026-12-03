<?php

namespace App\Models;

use App\Models\Concerns\SerializesDateOnlyAttributes;
use App\Services\AttendanceService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

class Intern extends Model
{
    /** @use HasFactory<\Database\Factories\InternFactory> */
    use HasFactory;
    use SerializesDateOnlyAttributes;
    use SoftDeletes;

    /**
     * Internship participation statuses: Akan Datang, Aktif and Selesai.
     *
     * The status is determined exclusively by the registered internship dates
     * (see effectiveStatus) at read time; extensions and early terminations
     * are made by updating those dates. There is no manual deactivation.
     *
     * The stored `status` column is only a snapshot written when the intern is
     * saved and is not kept up to date automatically, so no decision reads it.
     * Older rows may still hold `inactive` from the removed manual
     * deactivation; that value is ignored as well.
     */
    public const STATUS_UPCOMING = 'upcoming';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_COMPLETED = 'completed';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'intern_program_id',
        'university_id',
        'study_program_id',
        'division_id',
        'user_id',
        'nim',
        'phone',
        'university',
        'major',
        'division',
        'start_date',
        'end_date',
        'status',
    ];

    /**
     * The accessors to append to the model's array / JSON form.
     *
     * Exposing the date-derived status means the UI always reflects the
     * calendar (and the server clock) instead of the stored column, which is
     * only written when the intern is saved and therefore goes stale.
     *
     * @var array<int, string>
     */
    protected $appends = [
        'effective_status',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'division_id' => 'integer',
        ];
    }

    /**
     * The internship period is a pair of calendar dates, serialized as `Y-m-d`
     * so the edit form shows and re-submits them unchanged.
     *
     * @return array<int, string>
     */
    protected function dateOnlyAttributes(): array
    {
        return ['start_date', 'end_date'];
    }

    /**
     * The date-derived status surfaced to the UI.
     *
     * Always computed from the dates against the server clock so it stays
     * accurate even though the stored column is not updated automatically.
     */
    public function getEffectiveStatusAttribute(): string
    {
        return $this->effectiveStatus();
    }

    /**
     * Scope a query to interns that are currently active on the given date.
     *
     * Active means the date falls within the internship period. Expressed with
     * the query builder only (no raw SQL) so it stays portable across SQL
     * Server, MySQL and SQLite.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Intern>  $query
     * @return \Illuminate\Database\Eloquent\Builder<Intern>
     */
    public function scopeActiveOn(\Illuminate\Database\Eloquent\Builder $query, ?Carbon $date = null): \Illuminate\Database\Eloquent\Builder
    {
        $date = ($date ?? Carbon::today())->copy()->startOfDay();

        return $query
            ->where(function ($q) use ($date): void {
                $q->whereNull('start_date')->orWhereDate('start_date', '<=', $date);
            })
            ->where(function ($q) use ($date): void {
                $q->whereNull('end_date')->orWhereDate('end_date', '>=', $date);
            });
    }

    /**
     * Scope a query to interns whose period has ended before the given date
     * (i.e. completed).
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Intern>  $query
     * @return \Illuminate\Database\Eloquent\Builder<Intern>
     */
    public function scopeCompletedOn(\Illuminate\Database\Eloquent\Builder $query, ?Carbon $date = null): \Illuminate\Database\Eloquent\Builder
    {
        $date = ($date ?? Carbon::today())->copy()->startOfDay();

        return $query
            ->whereNotNull('end_date')
            ->whereDate('end_date', '<', $date);
    }

    /**
     * Scope a query to interns whose period has not started yet on the given
     * date (i.e. upcoming).
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Intern>  $query
     * @return \Illuminate\Database\Eloquent\Builder<Intern>
     */
    public function scopeUpcomingOn(\Illuminate\Database\Eloquent\Builder $query, ?Carbon $date = null): \Illuminate\Database\Eloquent\Builder
    {
        $date = ($date ?? Carbon::today())->copy()->startOfDay();

        return $query
            ->whereNotNull('start_date')
            ->whereDate('start_date', '>', $date);
    }

    /**
     * Scope a query to interns that may access the intern portal on the given
     * date: those whose period has not ended. This is the query-level mirror of
     * {@see canAccessPortal()} and therefore includes both upcoming and active
     * interns while excluding completed ones. Uses the query builder only (no
     * raw SQL) so it stays portable across SQL Server, MySQL and SQLite.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Intern>  $query
     * @return \Illuminate\Database\Eloquent\Builder<Intern>
     */
    public function scopeCanAccessPortalOn(\Illuminate\Database\Eloquent\Builder $query, ?Carbon $date = null): \Illuminate\Database\Eloquent\Builder
    {
        $date = ($date ?? Carbon::today())->copy()->startOfDay();

        return $query
            ->where(function ($q) use ($date): void {
                $q->whereNull('end_date')->orWhereDate('end_date', '>=', $date);
            });
    }

    /**
     * The effective status of the internship for the given date.
     *
     * Derived exclusively from the registered start and end dates, so
     * administrators never maintain it by hand. Because it is computed from the
     * dates against the server clock, the value cannot be manipulated from the
     * client. The stored column (including a legacy `inactive`) is ignored.
     */
    public function effectiveStatus(?Carbon $date = null): string
    {
        if (! $this->hasStarted($date)) {
            return self::STATUS_UPCOMING;
        }

        if ($this->hasEnded($date)) {
            return self::STATUS_COMPLETED;
        }

        return self::STATUS_ACTIVE;
    }

    /**
     * Whether the intern may be archived (soft deleted).
     *
     * Only finished (Selesai) interns can be archived; upcoming (Akan Datang)
     * and active (Aktif) participants must stay in the active list. To archive
     * someone who left early, update the registered end date first.
     */
    public function canBeArchived(?Carbon $date = null): bool
    {
        return $this->effectiveStatus($date) === self::STATUS_COMPLETED;
    }

    /**
     * Whether the internship is currently running (within the period).
     */
    public function isActive(?Carbon $date = null): bool
    {
        return $this->effectiveStatus($date) === self::STATUS_ACTIVE;
    }

    /**
     * Whether the internship has not started yet.
     */
    public function isUpcoming(?Carbon $date = null): bool
    {
        return $this->effectiveStatus($date) === self::STATUS_UPCOMING;
    }

    /**
     * Whether the internship has been completed (its end date has passed).
     */
    public function isCompleted(?Carbon $date = null): bool
    {
        return $this->effectiveStatus($date) === self::STATUS_COMPLETED;
    }

    /**
     * Whether the internship has begun on or before the given date.
     *
     * An intern without a start date is treated as already started.
     */
    public function hasStarted(?Carbon $date = null): bool
    {
        $date = ($date ?? Carbon::today())->copy()->startOfDay();

        return $this->start_date === null
            || $date->greaterThanOrEqualTo($this->start_date->copy()->startOfDay());
    }

    /**
     * Whether the internship period has ended before the given date.
     *
     * An intern without an end date is treated as never ending.
     */
    public function hasEnded(?Carbon $date = null): bool
    {
        $date = ($date ?? Carbon::today())->copy()->startOfDay();

        return $this->end_date !== null
            && $date->greaterThan($this->end_date->copy()->startOfDay());
    }

    /**
     * Whether the given date falls within the internship period (inclusive).
     */
    public function isWithinPeriod(?Carbon $date = null): bool
    {
        return $this->hasStarted($date) && ! $this->hasEnded($date);
    }

    /**
     * Whether the intern may access the intern portal at all.
     *
     * Access is denied once the internship period has ended. Interns whose
     * period has not started yet may still sign in (e.g. to view their
     * schedule) but cannot record attendance until the start date.
     */
    public function canAccessPortal(?Carbon $date = null): bool
    {
        return ! $this->hasEnded($date);
    }

    /**
     * Whether an existing AURA Mobile session (API token) may still be used.
     *
     * Signing in is refused once the internship has ended (see
     * canAccessPortal()), but a session that is already open stays usable for
     * the offline retention window after the end date, so attendance captured
     * on the last days can still be synchronised. The session therefore never
     * ends while the server would still accept such a capture; it ends on the
     * day after that window. The status and attendance rules are unaffected.
     */
    public function allowsMobileSession(?Carbon $date = null): bool
    {
        $date = ($date ?? Carbon::today())->copy()
            ->subDays(AttendanceService::OFFLINE_RETENTION_DAYS);

        return ! $this->hasEnded($date);
    }

    /**
     * Whether the intern may record attendance (check-in / check-out) on a date.
     */
    public function canRecordAttendanceOn(?Carbon $date = null): bool
    {
        return $this->isWithinPeriod($date);
    }

    /**
     * Whether the intern may submit a leave request now.
     */
    public function canSubmitLeave(?Carbon $date = null): bool
    {
        return ! $this->hasEnded($date);
    }

    /**
     * A human-readable (Indonesian) reason why attendance is blocked for the
     * given date, or null when attendance is allowed.
     */
    public function attendanceBlockReason(?Carbon $date = null): ?string
    {
        $date ??= Carbon::today();

        if (! $this->hasStarted($date)) {
            $when = $this->start_date ? ' (mulai '.$this->start_date->format('d-m-Y').')' : '';

            return 'Masa magang Anda belum dimulai'.$when.', sehingga belum dapat melakukan absensi.';
        }

        if ($this->hasEnded($date)) {
            $when = $this->end_date ? ' (berakhir '.$this->end_date->format('d-m-Y').')' : '';

            return 'Masa magang Anda telah berakhir'.$when.', sehingga tidak dapat melakukan absensi.';
        }

        return null;
    }

    /**
     * Get the program this intern belongs to.
     *
     * @return BelongsTo<InternProgram, $this>
     */
    public function internProgram(): BelongsTo
    {
        return $this->belongsTo(InternProgram::class);
    }

    /**
     * Get the university master-data record for this intern.
     *
     * Named with a "Ref" suffix to avoid colliding with the legacy free-text
     * `university` column that is retained on the model.
     *
     * @return BelongsTo<University, $this>
     */
    public function universityRef(): BelongsTo
    {
        return $this->belongsTo(University::class, 'university_id');
    }

    /**
     * Get the study program master-data record for this intern.
     *
     * @return BelongsTo<StudyProgram, $this>
     */
    public function studyProgram(): BelongsTo
    {
        return $this->belongsTo(StudyProgram::class, 'study_program_id');
    }

    /**
     * Get the division master-data record for this intern.
     *
     * Named with a "Ref" suffix to avoid colliding with the legacy free-text
     * `division` column that is retained on the model.
     *
     * @return BelongsTo<Division, $this>
     */
    public function divisionRef(): BelongsTo
    {
        return $this->belongsTo(Division::class, 'division_id');
    }

    /**
     * Get the user account associated with this intern.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
