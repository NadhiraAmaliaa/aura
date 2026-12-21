<?php

namespace App\Models;

use App\Models\Concerns\SerializesDateOnlyAttributes;
use App\Services\AttendanceService;
use Database\Factories\LateArrivalNoticeFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Izin Datang Terlambat (IDT): an intern's same-day notice that they will
 * arrive late.
 *
 * It has no approval workflow and never touches the attendance record. While
 * a notice exists for a day, check-in and check-out stay locked until the work
 * start time (Master Absensi) has passed; see
 * {@see AttendanceService}. Reports show it as {@see self::CODE}
 * in the Keterangan column.
 *
 * @property int $id
 * @property int $user_id
 * @property Carbon $notice_date
 * @property string $reason
 * @property string|null $attachment_path
 * @property string|null $attachment_name
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class LateArrivalNotice extends Model
{
    /** @use HasFactory<LateArrivalNoticeFactory> */
    use HasFactory, SerializesDateOnlyAttributes;

    /**
     * The code shown in the report's Keterangan column.
     */
    public const CODE = 'IDT';

    /**
     * Attachments live on the private disk (never publicly reachable by URL)
     * and are only streamed through authorized endpoints.
     */
    public const ATTACHMENT_DISK = 'local';

    public const ATTACHMENT_DIRECTORY = 'late-arrival-notices';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'notice_date',
        'reason',
        'attachment_path',
        'attachment_name',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'notice_date' => 'date',
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function dateOnlyAttributes(): array
    {
        return ['notice_date'];
    }

    /**
     * The intern (user) who submitted the notice.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Scope to a user's notice on a given calendar date.
     *
     * `whereDate` is used (not a range) so the lookup also matches in SQLite,
     * where date casts are stored with a time part.
     *
     * @param  Builder<LateArrivalNotice>  $query
     * @param  \DateTimeInterface|string  $date
     * @return Builder<LateArrivalNotice>
     */
    public function scopeForUserOn(Builder $query, int $userId, $date): Builder
    {
        $day = $date instanceof \DateTimeInterface
            ? $date->format('Y-m-d')
            : Carbon::parse($date)->toDateString();

        return $query->where('user_id', $userId)->whereDate('notice_date', $day);
    }

    /**
     * Whether an attachment was uploaded with the notice.
     */
    public function hasAttachment(): bool
    {
        return $this->attachment_path !== null && $this->attachment_path !== '';
    }
}
