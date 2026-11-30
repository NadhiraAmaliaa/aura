<?php

namespace App\Models;

use App\Models\Concerns\SerializesDateOnlyAttributes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class NonWorkingDay extends Model
{
    /** @use HasFactory<\Database\Factories\NonWorkingDayFactory> */
    use HasFactory;

    use SerializesDateOnlyAttributes;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'date',
        'name',
        'type',
    ];

    /**
     * Supported non-working day types.
     */
    public const TYPE_NATIONAL_HOLIDAY = 'national_holiday';

    public const TYPE_COLLECTIVE_LEAVE = 'collective_leave';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date',
        ];
    }

    /**
     * The holiday is a calendar date, serialized as `Y-m-d` so the edit dialog
     * shows and re-submits it unchanged.
     *
     * @return array<int, string>
     */
    protected function dateOnlyAttributes(): array
    {
        return ['date'];
    }

    /**
     * Scope the query to a single calendar date.
     *
     * @param  Builder<NonWorkingDay>  $query
     * @param  \DateTimeInterface|string  $date
     * @return Builder<NonWorkingDay>
     */
    public function scopeOnDate(Builder $query, $date): Builder
    {
        return $query->whereDate('date', Carbon::parse($date)->toDateString());
    }

    /**
     * Whether a registered non-working day exists for the given date.
     *
     * Reusable by attendance handling and future recap/reporting features.
     *
     * @param  \DateTimeInterface|string  $date
     */
    public static function existsOn($date): bool
    {
        return static::query()->onDate($date)->exists();
    }

    /**
     * Indonesian labels for each non-working day type.
     *
     * @return array<string, string>
     */
    public static function typeLabels(): array
    {
        return [
            self::TYPE_NATIONAL_HOLIDAY => 'Hari Libur Nasional',
            self::TYPE_COLLECTIVE_LEAVE => 'Cuti Bersama',
        ];
    }

    /**
     * Indonesian label for this record's type.
     */
    public function typeLabel(): string
    {
        return static::typeLabels()[$this->type] ?? ucfirst((string) $this->type);
    }
}
