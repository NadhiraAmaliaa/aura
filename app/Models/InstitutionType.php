<?php

namespace App\Models;

use App\Exceptions\InstitutionTypeLockedException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Jenis Institusi: the kind of an education institution (Institusi
 * Pendidikan).
 *
 * A type names its participants' identifier (NIM, NISN, Nomor Pekerja, ...)
 * and says whether they have a study program. The study program keeps the
 * built-in names, Program Studi at a Perguruan Tinggi and Jurusan at a
 * Sekolah; any other type that uses study programs calls it "Prodi/Jurusan"
 * (only the identifier's name is set by administrators). An institution
 * refers to its type by the type's code, in universities.institution_type.
 *
 * Perguruan Tinggi and Sekolah are built in (is_system) and never change: the
 * NISN rule (exactly ten digits) belongs to Sekolah, and the education data
 * import relies on Perguruan Tinggi. Administrators add, change, deactivate
 * and delete the other types, within these rules:
 *
 * - the code is generated from the name on creation and never changes;
 * - whether a type uses study programs can't change once it has related data
 *   (participants, archived ones included, or study programs);
 * - a type that any institution uses can't be deleted. Participants and study
 *   programs always belong to an institution, so this covers them too.
 *
 * The model enforces these rules itself (InstitutionTypeLockedException), so
 * no caller can leave an institution, participant or study program with an
 * invalid type.
 */
class InstitutionType extends Model
{
    /** @use HasFactory<\Database\Factories\InstitutionTypeFactory> */
    use HasFactory;

    public const CODE_PERGURUAN_TINGGI = 'perguruan_tinggi';

    public const CODE_SEKOLAH = 'sekolah';

    /**
     * The identifier's name where the institution is unknown or participants
     * of several types are shown together.
     */
    public const GENERIC_IDENTIFIER_LABEL = 'Nomor Identitas';

    /**
     * The study program's name where the institution is unknown or
     * participants of several types are shown together.
     */
    public const GENERIC_STUDY_PROGRAM_LABEL = 'Program Studi/Jurusan';

    /**
     * The study program's name at an administrator-made type that uses
     * study programs. Only the built-in types store a name of their own.
     */
    public const CUSTOM_STUDY_PROGRAM_LABEL = 'Prodi/Jurusan';

    /**
     * universities.institution_type is nvarchar(20).
     */
    public const CODE_MAX_LENGTH = 20;

    /**
     * Fields of a built-in type that never change.
     *
     * @var array<int, string>
     */
    private const SYSTEM_FIELDS = [
        'name',
        'identifier_label',
        'uses_study_program',
        'study_program_label',
        'is_active',
    ];

    /**
     * The attributes that are mass assignable. The code is generated and
     * is_system is only ever set by the migration.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'identifier_label',
        'uses_study_program',
        'study_program_label',
        'is_active',
    ];

    /**
     * The model's default attribute values, matching the column defaults.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'uses_study_program' => true,
        'is_active' => true,
        'is_system' => false,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'uses_study_program' => 'boolean',
            'is_active' => 'boolean',
            'is_system' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (InstitutionType $type): void {
            $type->code = static::generateCode((string) $type->name);
        });

        // Only the built-in types name their study programs (Program Studi,
        // Jurusan); every other type uses the generic name, so stores none.
        static::saving(function (InstitutionType $type): void {
            if (! $type->is_system) {
                $type->study_program_label = null;
            }
        });

        static::updating(function (InstitutionType $type): void {
            $type->guardUpdate();
        });

        static::deleting(function (InstitutionType $type): void {
            $reason = $type->deletionBlocker();

            if ($reason !== null) {
                throw new InstitutionTypeLockedException($reason);
            }
        });
    }

    /**
     * Scope a query to active types (offered for new institutions).
     *
     * @param  Builder<InstitutionType>  $query
     * @return Builder<InstitutionType>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope a query to the display order: the built-in types first, then by
     * name.
     *
     * @param  Builder<InstitutionType>  $query
     * @return Builder<InstitutionType>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderByDesc('is_system')->orderBy('name');
    }

    /**
     * Every type, in display order, with what the admin forms need: the
     * institution forms offer the active ones (and keep an institution's
     * current one), the participant form names its fields after them.
     *
     * @return Collection<int, InstitutionType>
     */
    public static function formOptions(): Collection
    {
        return static::query()
            ->ordered()
            ->get(['id', 'code', 'name', 'identifier_label', 'uses_study_program', 'study_program_label', 'is_active', 'is_system']);
    }

    /**
     * The institutions of this type.
     *
     * @return HasMany<University, $this>
     */
    public function universities(): HasMany
    {
        return $this->hasMany(University::class, 'institution_type', 'code');
    }

    /**
     * Whether this is the built-in Sekolah type, whose identifier is a NISN of
     * exactly ten digits.
     */
    public function isSchool(): bool
    {
        return $this->code === self::CODE_SEKOLAH;
    }

    /**
     * The name of this type's study programs: Program Studi or Jurusan for
     * the built-in types, "Prodi/Jurusan" for any other. A name stored for
     * another type (made before study program names were fixed) is ignored.
     */
    public function studyProgramLabel(): string
    {
        return $this->is_system && $this->study_program_label !== null
            ? $this->study_program_label
            : self::CUSTOM_STUDY_PROGRAM_LABEL;
    }

    /**
     * Whether any institution uses this type, inactive institutions included.
     */
    public function isUsedByInstitutions(): bool
    {
        return $this->universities()->exists();
    }

    /**
     * Whether any participant, archived ones included, belongs to an
     * institution of this type.
     */
    public function hasParticipants(): bool
    {
        return Intern::withTrashed()
            ->whereHas('universityRef', fn (Builder $query) => $query->where('institution_type', $this->code))
            ->exists();
    }

    /**
     * Whether any study program belongs to an institution of this type.
     */
    public function hasStudyPrograms(): bool
    {
        return StudyProgram::query()
            ->whereHas('university', fn (Builder $query) => $query->where('institution_type', $this->code))
            ->exists();
    }

    /**
     * Whether "Menggunakan Program Studi/Jurusan" can no longer change: always
     * for a built-in type, otherwise once the type has participants (archived
     * included) or study programs.
     */
    public function studyProgramSettingLocked(): bool
    {
        return $this->is_system || $this->hasParticipants() || $this->hasStudyPrograms();
    }

    /**
     * Why this type can't be deleted, or null when it can.
     */
    public function deletionBlocker(): ?string
    {
        if ($this->is_system) {
            return 'Jenis institusi bawaan tidak dapat dihapus.';
        }

        if ($this->isUsedByInstitutions()) {
            return 'Jenis institusi tidak dapat dihapus karena masih digunakan oleh institusi pendidikan. Nonaktifkan saja agar data lama tetap aman.';
        }

        return null;
    }

    /**
     * Generate a unique code from a type's name: a lower-case ASCII slug with
     * underscores, at most CODE_MAX_LENGTH characters, with a numeric suffix
     * when taken.
     */
    public static function generateCode(string $name): string
    {
        $base = self::fitCode(Str::slug($name, '_'), self::CODE_MAX_LENGTH);

        if ($base === '') {
            $base = 'jenis';
        }

        $code = $base;

        for ($number = 2; static::query()->where('code', $code)->exists(); $number++) {
            $suffix = '_'.$number;
            $code = self::fitCode($base, self::CODE_MAX_LENGTH - strlen($suffix)).$suffix;
        }

        return $code;
    }

    /**
     * Cut a code to the given length without leaving a trailing underscore.
     */
    private static function fitCode(string $code, int $length): string
    {
        return rtrim(substr($code, 0, $length), '_');
    }

    /**
     * Refuse an update that would leave data invalid.
     *
     * @throws InstitutionTypeLockedException
     */
    private function guardUpdate(): void
    {
        if ($this->isDirty('code')) {
            throw new InstitutionTypeLockedException('Kode jenis institusi tidak dapat diubah.');
        }

        if ($this->isDirty('is_system') || ($this->getOriginal('is_system') && $this->isDirty(self::SYSTEM_FIELDS))) {
            throw new InstitutionTypeLockedException('Jenis institusi bawaan (Perguruan Tinggi dan Sekolah) tidak dapat diubah.');
        }

        if ($this->isDirty('uses_study_program') && ($this->hasParticipants() || $this->hasStudyPrograms())) {
            throw new InstitutionTypeLockedException('Pengaturan Program Studi/Jurusan tidak dapat diubah karena jenis institusi ini sudah digunakan oleh peserta (termasuk yang diarsipkan) atau memiliki Program Studi/Jurusan.');
        }
    }
}
