<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class University extends Model
{
    /** @use HasFactory<\Database\Factories\UniversityFactory> */
    use HasFactory;

    /**
     * The codes of the built-in institution types (Jenis Institusi). Every
     * type, built-in or added by an administrator, is a row of
     * institution_types; institution_type holds its code.
     */
    public const TYPE_PERGURUAN_TINGGI = InstitutionType::CODE_PERGURUAN_TINGGI;

    public const TYPE_SEKOLAH = InstitutionType::CODE_SEKOLAH;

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
     * The institution's type (Jenis Institusi), by its code.
     *
     * Deliberately not named institutionType: Eloquent serializes relations
     * in snake case, so that name would replace the institution_type code in
     * every JSON payload with the related model.
     *
     * @return BelongsTo<InstitutionType, $this>
     */
    public function type(): BelongsTo
    {
        return $this->belongsTo(InstitutionType::class, 'institution_type', 'code');
    }

    /**
     * Whether this institution is a school (the built-in Sekolah type), whose
     * participants have a NISN of exactly ten digits.
     */
    public function isSchool(): bool
    {
        return $this->institution_type === self::TYPE_SEKOLAH;
    }

    /**
     * Whether this institution is higher education (the built-in Perguruan
     * Tinggi type), the only type with an LLDikti.
     */
    public function isHigherEducation(): bool
    {
        return $this->institution_type === self::TYPE_PERGURUAN_TINGGI;
    }

    /**
     * The name of an intern's identifier at this institution, as its type
     * sets it (NIM, NISN, Nomor Pekerja, ...); "Nomor Identitas" for an
     * unknown type.
     */
    public function identifierLabel(): string
    {
        return $this->type?->identifier_label ?? InstitutionType::GENERIC_IDENTIFIER_LABEL;
    }

    /**
     * The name of a study program at this institution: Program Studi at a
     * Perguruan Tinggi, Jurusan at a Sekolah, "Prodi/Jurusan" at any other
     * type; "Program Studi/Jurusan" for an unknown type.
     */
    public function studyProgramLabel(): string
    {
        return $this->type?->studyProgramLabel() ?? InstitutionType::GENERIC_STUDY_PROGRAM_LABEL;
    }

    /**
     * Whether this institution's interns have a study program. An unknown
     * type keeps the earlier behaviour: they do.
     */
    public function usesStudyProgram(): bool
    {
        return $this->type?->uses_study_program ?? true;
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
