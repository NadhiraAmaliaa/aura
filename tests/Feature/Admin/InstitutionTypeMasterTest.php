<?php

namespace Tests\Feature\Admin;

use App\Exceptions\InstitutionTypeLockedException;
use App\Models\InstitutionType;
use App\Models\Intern;
use App\Models\StudyProgram;
use App\Models\University;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Jenis Institusi as master data: the migration adds only the built-in
 * Perguruan Tinggi and Sekolah with the rules AURA had so far, existing
 * institutions keep working unchanged, and the model refuses every change
 * that would leave an institution, participant or study program with an
 * invalid type.
 */
class InstitutionTypeMasterTest extends TestCase
{
    use RefreshDatabase;

    private const SYSTEM_LOCKED = 'Jenis institusi bawaan (Perguruan Tinggi dan Sekolah) tidak dapat diubah.';

    private const SYSTEM_UNDELETABLE = 'Jenis institusi bawaan tidak dapat dihapus.';

    private const IN_USE = 'Jenis institusi tidak dapat dihapus karena masih digunakan oleh institusi pendidikan. Nonaktifkan saja agar data lama tetap aman.';

    private const STUDY_PROGRAM_LOCKED = 'Pengaturan Program Studi/Jurusan tidak dapat diubah karena jenis institusi ini sudah digunakan oleh peserta (termasuk yang diarsipkan) atau memiliki Program Studi/Jurusan.';

    /**
     * @return array<int, array<string, mixed>>
     */
    private function builtInTypes(): array
    {
        return InstitutionType::query()
            ->orderBy('id')
            ->get()
            ->map(fn (InstitutionType $type): array => $type->only([
                'code', 'name', 'identifier_label', 'uses_study_program', 'study_program_label', 'is_active', 'is_system',
            ]))
            ->all();
    }

    private function system(string $code): InstitutionType
    {
        return InstitutionType::query()->where('code', $code)->firstOrFail();
    }

    public function test_the_migration_adds_only_the_two_built_in_types(): void
    {
        $this->assertSame([
            [
                'code' => 'perguruan_tinggi',
                'name' => 'Perguruan Tinggi',
                'identifier_label' => 'NIM',
                'uses_study_program' => true,
                'study_program_label' => 'Program Studi',
                'is_active' => true,
                'is_system' => true,
            ],
            [
                'code' => 'sekolah',
                'name' => 'Sekolah',
                'identifier_label' => 'NISN',
                'uses_study_program' => true,
                'study_program_label' => 'Jurusan',
                'is_active' => true,
                'is_system' => true,
            ],
        ], $this->builtInTypes());
    }

    public function test_existing_institutions_keep_their_type_and_names(): void
    {
        $university = University::factory()->create();
        $school = University::factory()->school()->create();

        $this->assertSame('Perguruan Tinggi', $university->type->name);
        $this->assertSame('NIM', $university->identifierLabel());
        $this->assertSame('Program Studi', $university->studyProgramLabel());
        $this->assertTrue($university->usesStudyProgram());
        $this->assertFalse($university->isSchool());
        $this->assertTrue($university->isHigherEducation());

        $this->assertSame('Sekolah', $school->type->name);
        $this->assertSame('NISN', $school->identifierLabel());
        $this->assertSame('Jurusan', $school->studyProgramLabel());
        $this->assertTrue($school->usesStudyProgram());
        $this->assertTrue($school->isSchool());
        $this->assertFalse($school->isHigherEducation());
    }

    public function test_an_unknown_type_falls_back_to_the_generic_names_and_the_earlier_rules(): void
    {
        $university = University::factory()->create();
        DB::table('universities')->where('id', $university->id)->update(['institution_type' => 'hilang']);
        $university = $university->fresh();

        $this->assertNull($university->type);
        $this->assertSame('Nomor Identitas', $university->identifierLabel());
        $this->assertSame('Program Studi/Jurusan', $university->studyProgramLabel());
        $this->assertTrue($university->usesStudyProgram());
        $this->assertFalse($university->isSchool());
    }

    public function test_the_type_relation_does_not_replace_the_code_in_json(): void
    {
        $school = University::factory()->school()->create()->load('type');

        $json = $school->toArray();

        $this->assertSame('sekolah', $json['institution_type']);
        $this->assertSame('Sekolah', $json['type']['name']);
    }

    public function test_the_code_is_generated_from_the_name_and_never_changes(): void
    {
        $casual = InstitutionType::factory()->create(['name' => 'Pekerja Casual']);
        $this->assertSame('pekerja_casual', $casual->code);

        // Same slug: a numeric suffix.
        $this->assertSame('pekerja_casual_2', InstitutionType::factory()->create(['name' => 'Pekerja  Casual!'])->code);

        // Cut to the 20 characters of universities.institution_type, suffix included.
        $long = InstitutionType::factory()->create(['name' => 'Lembaga Pendidikan dan Pelatihan Kerja']);
        $this->assertSame('lembaga_pendidikan_d', $long->code);
        $longer = InstitutionType::factory()->create(['name' => 'Lembaga Pendidikan dan Pelatihan Kerja Daerah']);
        $this->assertSame('lembaga_pendidikan_2', $longer->code);

        // Nothing usable in the name.
        $this->assertSame('jenis', InstitutionType::factory()->create(['name' => '***'])->code);

        // The code is not mass assignable: a given one is ignored.
        $forced = InstitutionType::query()->create(['name' => 'Kode Paksa', 'code' => 'sekolah', 'identifier_label' => 'Nomor']);
        $this->assertSame('kode_paksa', $forced->code);

        // Renaming keeps the code; changing it directly is refused.
        $casual->update(['name' => 'Pekerja Harian']);
        $this->assertSame('pekerja_casual', $casual->fresh()->code);

        $casual->code = 'pekerja_harian';
        $this->assertThrows(fn () => $casual->save(), InstitutionTypeLockedException::class, 'Kode jenis institusi tidak dapat diubah.');
        $this->assertSame('pekerja_casual', $casual->fresh()->code);
    }

    public function test_only_the_built_in_types_name_their_study_programs(): void
    {
        // A given name is never stored for an administrator-made type.
        $without = InstitutionType::factory()->create(['uses_study_program' => false, 'study_program_label' => 'Bidang']);
        $with = InstitutionType::factory()->create(['uses_study_program' => true, 'study_program_label' => 'Bidang Pelatihan']);
        $this->assertNull($without->fresh()->study_program_label);
        $this->assertNull($with->fresh()->study_program_label);

        // Such a type calls them "Prodi/Jurusan"; the built-in names stay.
        $this->assertSame('Prodi/Jurusan', $with->studyProgramLabel());
        $this->assertSame('Prodi/Jurusan', University::factory()->ofType($with)->create()->studyProgramLabel());
        $this->assertSame('Program Studi', $this->system('perguruan_tinggi')->studyProgramLabel());
        $this->assertSame('Jurusan', $this->system('sekolah')->studyProgramLabel());
        $this->assertSame('Program Studi', University::factory()->create()->studyProgramLabel());
        $this->assertSame('Jurusan', University::factory()->school()->create()->studyProgramLabel());

        // A name stored earlier for such a type (written directly here) is
        // ignored, and cleared on its next save.
        DB::table('institution_types')->where('id', $with->id)->update(['study_program_label' => 'bidang']);
        $this->assertSame('Prodi/Jurusan', $with->fresh()->studyProgramLabel());
        $this->assertSame('Prodi/Jurusan', University::factory()->ofType($with->fresh())->create()->fresh()->studyProgramLabel());
        $with->fresh()->update(['name' => 'Lembaga Pelatihan']);
        $this->assertNull($with->fresh()->study_program_label);
    }

    public function test_the_built_in_types_never_change(): void
    {
        $before = $this->builtInTypes();

        foreach ([InstitutionType::CODE_PERGURUAN_TINGGI, InstitutionType::CODE_SEKOLAH] as $code) {
            $changes = [
                'name' => 'Nama Lain',
                'identifier_label' => 'NPM',
                'uses_study_program' => false,
                'study_program_label' => 'Lain',
                'is_active' => false,
            ];

            foreach ($changes as $field => $value) {
                $this->assertThrows(
                    fn () => $this->system($code)->update([$field => $value]),
                    InstitutionTypeLockedException::class,
                    self::SYSTEM_LOCKED,
                );
            }

            $type = $this->system($code);
            $type->is_system = false;
            $this->assertThrows(fn () => $type->save(), InstitutionTypeLockedException::class, self::SYSTEM_LOCKED);

            $this->assertThrows(fn () => $this->system($code)->delete(), InstitutionTypeLockedException::class, self::SYSTEM_UNDELETABLE);
        }

        $this->assertSame($before, $this->builtInTypes());

        // No other type can become built-in.
        $custom = InstitutionType::factory()->create();
        $custom->is_system = true;
        $this->assertThrows(fn () => $custom->save(), InstitutionTypeLockedException::class, self::SYSTEM_LOCKED);
        $this->assertFalse($custom->fresh()->is_system);
    }

    public function test_the_study_program_setting_is_free_until_the_type_has_related_data(): void
    {
        $type = InstitutionType::factory()->create();
        $institution = University::factory()->ofType($type)->create();

        // An institution alone does not lock it.
        $this->assertFalse($type->studyProgramSettingLocked());
        $type->update(['uses_study_program' => true, 'study_program_label' => 'Bidang Pelatihan']);
        $type->update(['uses_study_program' => false]);
        $this->assertFalse($type->fresh()->uses_study_program);

        // A participant locks it, and keeps locking it once archived.
        $intern = Intern::factory()->create(['university_id' => $institution->id, 'study_program_id' => null]);
        $this->assertTrue($type->fresh()->studyProgramSettingLocked());
        $this->assertThrows(
            fn () => $type->fresh()->update(['uses_study_program' => true, 'study_program_label' => 'Bidang Pelatihan']),
            InstitutionTypeLockedException::class,
            self::STUDY_PROGRAM_LOCKED,
        );

        $intern->delete();
        $this->assertTrue($intern->fresh()->trashed());
        $this->assertTrue($type->fresh()->studyProgramSettingLocked());
        $this->assertThrows(
            fn () => $type->fresh()->update(['uses_study_program' => true, 'study_program_label' => 'Bidang Pelatihan']),
            InstitutionTypeLockedException::class,
            self::STUDY_PROGRAM_LOCKED,
        );
        $this->assertFalse($type->fresh()->uses_study_program);

        // The name, the identifier's name and the status still change.
        $type->fresh()->update(['name' => 'Nama Baru', 'identifier_label' => 'Nomor Baru', 'is_active' => false]);
        $this->assertSame('Nomor Baru', $type->fresh()->identifier_label);
        $this->assertFalse($type->fresh()->is_active);
    }

    public function test_study_programs_alone_lock_the_setting(): void
    {
        $type = InstitutionType::factory()->withStudyProgram()->create();
        $institution = University::factory()->ofType($type)->create();
        StudyProgram::factory()->create(['university_id' => $institution->id]);

        $this->assertTrue($type->studyProgramSettingLocked());
        $this->assertThrows(
            fn () => $type->update(['uses_study_program' => false]),
            InstitutionTypeLockedException::class,
            self::STUDY_PROGRAM_LOCKED,
        );
        $this->assertTrue($type->fresh()->uses_study_program);

        // Its name and identifier's name still change.
        $type->fresh()->update(['name' => 'Lembaga Pelatihan', 'identifier_label' => 'Nomor Registrasi']);
        $this->assertSame('Nomor Registrasi', $type->fresh()->identifier_label);
    }

    public function test_a_type_in_use_cannot_be_deleted_but_can_be_deactivated(): void
    {
        // Used by an inactive institution only.
        $byInstitution = InstitutionType::factory()->create();
        University::factory()->ofType($byInstitution)->create(['is_active' => false]);

        // Used by an institution whose only participant is archived.
        $byArchivedParticipant = InstitutionType::factory()->create();
        $archived = Intern::factory()->create([
            'university_id' => University::factory()->ofType($byArchivedParticipant)->create()->id,
            'study_program_id' => null,
        ]);
        $archived->delete();

        // Used by an institution that only has study programs.
        $byStudyPrograms = InstitutionType::factory()->withStudyProgram()->create();
        StudyProgram::factory()->create(['university_id' => University::factory()->ofType($byStudyPrograms)->create()->id]);

        foreach ([$byInstitution, $byArchivedParticipant, $byStudyPrograms] as $type) {
            $this->assertSame(self::IN_USE, $type->deletionBlocker());
            $this->assertThrows(fn () => $type->delete(), InstitutionTypeLockedException::class, self::IN_USE);
            $this->assertNotNull($type->fresh());

            // Deactivating is the safe way out; institutions keep the type.
            $type->update(['is_active' => false]);
            $this->assertFalse($type->fresh()->is_active);
            $this->assertTrue(University::query()->where('institution_type', $type->code)->exists());
        }

        $unused = InstitutionType::factory()->create();
        $this->assertNull($unused->deletionBlocker());
        $unused->delete();
        $this->assertNull($unused->fresh());
    }

    public function test_rolling_back_drops_only_the_type_table(): void
    {
        $school = University::factory()->school()->create();
        $migration = require database_path('migrations/2026_12_21_000001_create_institution_types_table.php');

        $migration->down();

        $this->assertFalse(Schema::hasTable('institution_types'));
        $this->assertSame('sekolah', DB::table('universities')->where('id', $school->id)->value('institution_type'));

        $migration->up();

        $this->assertSame(['perguruan_tinggi', 'sekolah'], DB::table('institution_types')->orderBy('id')->pluck('code')->all());
    }
}
