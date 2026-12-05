<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class University extends Model
{
    /** @use HasFactory<\Database\Factories\UniversityFactory> */
    use HasFactory;

    /**
     * Institution types (Jenis Institusi). The table holds every education
     * institution: higher education and schools (for example SMK and MAK).
     */
    public const TYPE_PERGURUAN_TINGGI = 'perguruan_tinggi';

    public const TYPE_SEKOLAH = 'sekolah';

    /**
     * @var array<int, string>
     */
    public const TYPES = [
        self::TYPE_PERGURUAN_TINGGI,
        self::TYPE_SEKOLAH,
    ];

    /**
     * The model's default attribute values, matching the column default.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'institution_type' => self::TYPE_PERGURUAN_TINGGI,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'institution_type',
        'lldikti',
        'is_active',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /**
     * Scope a query to only active universities.
     *
     * @param  Builder<University>  $query
     * @return Builder<University>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Whether this institution is a school (Sekolah).
     */
    public function isSchool(): bool
    {
        return $this->institution_type === self::TYPE_SEKOLAH;
    }

    /**
     * The name of an intern's identifier at this institution: the NISN at a
     * school, the NIM in higher education.
     */
    public function identifierLabel(): string
    {
        return $this->isSchool() ? 'NISN' : 'NIM';
    }

    /**
     * The name of a study program at this institution: Jurusan at a school,
     * Program Studi in higher education.
     */
    public function studyProgramLabel(): string
    {
        return $this->isSchool() ? 'Jurusan' : 'Program Studi';
    }

    /**
     * Whether any intern uses this institution, archived interns included.
     *
     * Its type then can't change: the intern's identifier (NIM or NISN) and
     * its validation depend on it.
     */
    public function isUsedByInterns(): bool
    {
        return $this->interns()->withTrashed()->exists();
    }

    /**
     * Get the study programs offered by this university.
     *
     * @return HasMany<StudyProgram, $this>
     */
    public function studyPrograms(): HasMany
    {
        return $this->hasMany(StudyProgram::class);
    }

    /**
     * Get the interns enrolled from this university.
     *
     * @return HasMany<Intern, $this>
     */
    public function interns(): HasMany
    {
        return $this->hasMany(Intern::class);
    }

    /**
     * Scope a query to universities whose name contains the given term.
     *
     * Uses a database-agnostic LIKE filter (no raw SQL) so it works on SQL
     * Server, MySQL and SQLite alike.
     *
     * @param  Builder<University>  $query
     * @return Builder<University>
     */
    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $term = trim((string) $term);

        if ($term === '') {
            return $query;
        }

        return $query->where('name', 'like', '%'.$term.'%');
    }
}
