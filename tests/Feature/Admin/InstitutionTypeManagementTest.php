<?php

namespace Tests\Feature\Admin;

use App\Models\InstitutionType;
use App\Models\Intern;
use App\Models\StudyProgram;
use App\Models\University;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The Jenis Institusi sub-page of Institusi Pendidikan and the "+" quick-create
 * of its dialog. Administrators add, change, deactivate and delete their own
 * types; the built-in Perguruan Tinggi and Sekolah are listed read-only; a
 * type in use is never deleted.
 */
class InstitutionTypeManagementTest extends TestCase
{
    use RefreshDatabase;

    private const SYSTEM_LOCKED = 'Jenis institusi bawaan (Perguruan Tinggi dan Sekolah) tidak dapat diubah.';

    private const STUDY_PROGRAM_LOCKED = 'Pengaturan Program Studi/Jurusan tidak dapat diubah karena jenis institusi ini sudah digunakan oleh peserta (termasuk yang diarsipkan) atau memiliki Program Studi/Jurusan.';

    private const IN_USE = 'Jenis institusi tidak dapat dihapus karena masih digunakan oleh institusi pendidikan. Nonaktifkan saja agar data lama tetap aman.';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    private function system(string $code): InstitutionType
    {
        return InstitutionType::query()->where('code', $code)->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'name' => 'Pekerja Casual',
            'identifier_label' => 'Nomor Pekerja',
            'uses_study_program' => false,
            'is_active' => true,
            ...$overrides,
        ];
    }

    private function store(array $overrides = []): TestResponse
    {
        return $this->actingAs($this->admin)->post(route('admin.universities.types.store'), $this->payload($overrides));
    }

    private function update(InstitutionType $type, array $overrides = []): TestResponse
    {
        return $this->actingAs($this->admin)->put(route('admin.universities.types.update', $type), [
            'name' => $type->name,
            'identifier_label' => $type->identifier_label,
            'uses_study_program' => $type->uses_study_program,
            'is_active' => $type->is_active,
            ...$overrides,
        ]);
    }

    public function test_the_page_lists_every_type_with_its_usage(): void
    {
        $casual = InstitutionType::factory()->create(['name' => 'Pekerja Casual', 'identifier_label' => 'Nomor Pekerja']);
        $region = University::factory()->ofType($casual)->create();
        Intern::factory()->count(2)->create(['university_id' => $region->id, 'study_program_id' => null]);
        Intern::factory()->create(['university_id' => $region->id, 'study_program_id' => null])->delete();

        $training = InstitutionType::factory()->withStudyProgram()->create(['name' => 'Lembaga Pelatihan']);
        StudyProgram::factory()->create(['university_id' => University::factory()->ofType($training)->create()->id]);

        $unused = InstitutionType::factory()->inactive()->create(['name' => 'Peserta Kemitraan']);

        $university = University::factory()->create();
        Intern::factory()->create(['university_id' => $university->id]);

        $this->actingAs($this->admin)
            ->get(route('admin.universities.types.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/InstitutionTypes/Index')
                ->has('institutionTypes', 5)
                // The built-in types first, read-only.
                ->where('institutionTypes.0.code', 'perguruan_tinggi')
                ->where('institutionTypes.0.is_system', true)
                ->where('institutionTypes.0.uses_study_program', true)
                ->where('institutionTypes.0.study_program_label', 'Program Studi')
                ->where('institutionTypes.0.universities_count', 1)
                ->where('institutionTypes.0.interns_count', 1)
                ->where('institutionTypes.0.study_program_locked', true)
                ->where('institutionTypes.0.deletable', false)
                ->where('institutionTypes.1.code', 'sekolah')
                ->where('institutionTypes.1.is_system', true)
                ->where('institutionTypes.1.universities_count', 0)
                ->where('institutionTypes.1.deletable', false)
                // Then the others by name.
                ->where('institutionTypes.2.name', 'Lembaga Pelatihan')
                ->where('institutionTypes.2.uses_study_program', true)
                ->where('institutionTypes.2.study_program_label', null)
                ->where('institutionTypes.2.study_programs_count', 1)
                ->where('institutionTypes.2.interns_count', 0)
                ->where('institutionTypes.2.study_program_locked', true)
                ->where('institutionTypes.2.deletable', false)
                ->where('institutionTypes.3.name', 'Pekerja Casual')
                ->where('institutionTypes.3.code', $casual->code)
                ->where('institutionTypes.3.identifier_label', 'Nomor Pekerja')
                ->where('institutionTypes.3.uses_study_program', false)
                ->where('institutionTypes.3.universities_count', 1)
                ->where('institutionTypes.3.interns_count', 2)
                ->where('institutionTypes.3.all_interns_count', 3)
                ->where('institutionTypes.3.study_program_locked', true)
                ->where('institutionTypes.3.deletable', false)
                ->where('institutionTypes.4.name', 'Peserta Kemitraan')
                ->where('institutionTypes.4.is_active', false)
                ->where('institutionTypes.4.universities_count', 0)
                ->where('institutionTypes.4.study_program_locked', false)
                ->where('institutionTypes.4.deletable', true));

        $this->assertSame($unused->code, InstitutionType::query()->where('name', 'Peserta Kemitraan')->value('code'));
    }

    public function test_an_administrator_adds_a_type(): void
    {
        $this->store()
            ->assertRedirect(route('admin.universities.types.index'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Jenis institusi berhasil ditambahkan.');

        $this->assertDatabaseHas('institution_types', [
            'code' => 'pekerja_casual',
            'name' => 'Pekerja Casual',
            'identifier_label' => 'Nomor Pekerja',
            'uses_study_program' => false,
            'study_program_label' => null,
            'is_active' => true,
            'is_system' => false,
        ]);

        // Only "Menggunakan Program Studi/Jurusan" is set; a study program
        // name sent along is never stored (the type calls it Prodi/Jurusan).
        $this->store([
            'name' => 'Lembaga Pelatihan',
            'identifier_label' => 'Nomor Registrasi',
            'uses_study_program' => '1',
            'study_program_label' => 'Bidang Pelatihan',
        ])->assertSessionHasNoErrors();
        $this->store([
            'name' => 'Peserta Kemitraan',
            'identifier_label' => 'Nomor Peserta',
            'uses_study_program' => '0',
            'is_active' => false,
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('institution_types', ['name' => 'Lembaga Pelatihan', 'uses_study_program' => true, 'study_program_label' => null]);
        $this->assertDatabaseHas('institution_types', ['name' => 'Peserta Kemitraan', 'uses_study_program' => false, 'study_program_label' => null, 'is_active' => false]);
    }

    public function test_a_new_type_is_validated(): void
    {
        $this->store(['name' => '', 'identifier_label' => ''])
            ->assertSessionHasErrors([
                'name' => 'Nama jenis institusi wajib diisi.',
                'identifier_label' => 'Label nomor identitas wajib diisi.',
            ]);

        $this->store([
            'name' => str_repeat('N', 101),
            'identifier_label' => str_repeat('L', 31),
        ])->assertSessionHasErrors([
            'name' => 'Nama jenis institusi maksimal 100 karakter.',
            'identifier_label' => 'Label nomor identitas maksimal 30 karakter.',
        ]);

        // A name is taken whatever its letter case, built-in names included.
        foreach (['Perguruan Tinggi', 'sekolah', 'PERGURUAN TINGGI'] as $name) {
            $this->store(['name' => $name])
                ->assertSessionHasErrors(['name' => 'Nama jenis institusi tersebut sudah terdaftar.']);
        }

        $this->assertSame(2, InstitutionType::query()->count());

        // The limits themselves are accepted.
        $this->store([
            'name' => str_repeat('N', 100),
            'identifier_label' => str_repeat('L', 30),
            'uses_study_program' => true,
        ])->assertSessionHasNoErrors();
        $this->assertSame(3, InstitutionType::query()->count());
    }

    public function test_an_administrator_changes_a_type_within_its_locks(): void
    {
        $type = InstitutionType::factory()->create(['name' => 'Pekerja Casual', 'identifier_label' => 'Nomor Pekerja']);
        $code = $type->code;

        // Unused: everything may change, study programs included.
        $this->update($type, ['uses_study_program' => true])
            ->assertRedirect(route('admin.universities.types.index'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Jenis institusi berhasil diperbarui.');
        $this->update($type->fresh(), ['uses_study_program' => false])
            ->assertSessionHasNoErrors();
        $this->assertFalse($type->fresh()->uses_study_program);
        $this->assertNull($type->fresh()->study_program_label);

        // A participant (here archived) locks the study program setting only.
        Intern::factory()->create([
            'university_id' => University::factory()->ofType($type)->create()->id,
            'study_program_id' => null,
        ])->delete();

        $this->update($type->fresh(), ['uses_study_program' => true])
            ->assertSessionHasErrors(['uses_study_program' => self::STUDY_PROGRAM_LOCKED]);
        $this->assertFalse($type->fresh()->uses_study_program);

        $this->update($type->fresh(), ['name' => 'Pekerja Harian Lepas', 'identifier_label' => 'Nomor Induk Pekerja', 'is_active' => false])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('institution_types', [
            'id' => $type->id,
            'code' => $code,
            'name' => 'Pekerja Harian Lepas',
            'identifier_label' => 'Nomor Induk Pekerja',
            'is_active' => false,
        ]);

        // Its own name is not a duplicate.
        $this->update($type->fresh(), ['name' => 'pekerja harian lepas'])
            ->assertSessionHasNoErrors();
    }

    public function test_the_built_in_types_cannot_be_changed_or_deleted(): void
    {
        foreach (['perguruan_tinggi', 'sekolah'] as $code) {
            $type = $this->system($code);
            $before = $type->only(['name', 'identifier_label', 'uses_study_program', 'study_program_label', 'is_active']);

            $this->update($type, ['name' => 'Nama Lain', 'identifier_label' => 'NPM'])
                ->assertSessionHasErrors(['name' => self::SYSTEM_LOCKED]);
            $this->update($type)
                ->assertSessionHasErrors(['name' => self::SYSTEM_LOCKED]);

            $this->actingAs($this->admin)
                ->delete(route('admin.universities.types.destroy', $type))
                ->assertRedirect(route('admin.universities.types.index'))
                ->assertSessionHas('error', 'Jenis institusi bawaan tidak dapat dihapus.');

            $this->assertSame($before, $this->system($code)->only(array_keys($before)));
        }
    }

    public function test_a_type_in_use_is_never_deleted(): void
    {
        $byInstitution = InstitutionType::factory()->create();
        University::factory()->ofType($byInstitution)->create(['is_active' => false]);

        $byArchivedParticipant = InstitutionType::factory()->create();
        Intern::factory()->create([
            'university_id' => University::factory()->ofType($byArchivedParticipant)->create()->id,
            'study_program_id' => null,
        ])->delete();

        $byStudyPrograms = InstitutionType::factory()->withStudyProgram()->create();
        StudyProgram::factory()->create(['university_id' => University::factory()->ofType($byStudyPrograms)->create()->id]);

        foreach ([$byInstitution, $byArchivedParticipant, $byStudyPrograms] as $type) {
            $this->actingAs($this->admin)
                ->delete(route('admin.universities.types.destroy', $type))
                ->assertRedirect(route('admin.universities.types.index'))
                ->assertSessionHas('error', self::IN_USE);

            $this->assertNotNull($type->fresh());
            $this->assertTrue(University::query()->where('institution_type', $type->code)->exists());
        }

        $unused = InstitutionType::factory()->create();
        $this->actingAs($this->admin)
            ->delete(route('admin.universities.types.destroy', $unused))
            ->assertRedirect(route('admin.universities.types.index'))
            ->assertSessionHas('status', 'Jenis institusi berhasil dihapus.');
        $this->assertNull($unused->fresh());
    }

    public function test_the_plus_button_adds_an_active_type_and_returns_it(): void
    {
        $this->actingAs($this->admin)
            ->postJson(route('admin.lookup.institution-types.store'), [
                'name' => 'Pekerja Casual',
                'identifier_label' => 'Nomor Pekerja',
                'uses_study_program' => false,
                'is_active' => false,
            ])
            ->assertCreated()
            ->assertJson([
                'code' => 'pekerja_casual',
                'name' => 'Pekerja Casual',
                'identifier_label' => 'Nomor Pekerja',
                'uses_study_program' => false,
                'study_program_label' => null,
                'is_active' => true,
                'is_system' => false,
            ]);

        // The new type can be chosen for an institution right away.
        $this->actingAs($this->admin)
            ->post(route('admin.universities.store'), [
                'name' => 'Pekerja Casual Regional I',
                'institution_type' => 'pekerja_casual',
                'is_active' => true,
            ])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('universities', ['name' => 'Pekerja Casual Regional I', 'institution_type' => 'pekerja_casual']);

        $this->actingAs($this->admin)
            ->postJson(route('admin.lookup.institution-types.store'), [
                'name' => 'pekerja casual',
                'identifier_label' => '',
                'uses_study_program' => true,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'name' => 'Nama jenis institusi tersebut sudah terdaftar.',
                'identifier_label' => 'Label nomor identitas wajib diisi.',
            ])
            ->assertJsonMissingValidationErrors('study_program_label');

        // With study programs, only the setting is stored.
        $this->actingAs($this->admin)
            ->postJson(route('admin.lookup.institution-types.store'), [
                'name' => 'Lembaga Pelatihan',
                'identifier_label' => 'Nomor Registrasi',
                'uses_study_program' => true,
                'study_program_label' => 'Bidang Pelatihan',
            ])
            ->assertCreated()
            ->assertJson(['uses_study_program' => true, 'study_program_label' => null]);

        $this->assertSame(4, InstitutionType::query()->count());
    }

    public function test_mentors_cannot_manage_types(): void
    {
        $mentor = User::factory()->create(['role' => 'supervisor']);
        $type = InstitutionType::factory()->create(['name' => 'Jenis Tetap']);

        $this->actingAs($mentor)->get(route('admin.universities.types.index'))->assertForbidden();
        $this->actingAs($mentor)->post(route('admin.universities.types.store'), $this->payload(['name' => 'Jenis Mentor']))->assertForbidden();
        $this->actingAs($mentor)->put(route('admin.universities.types.update', $type), $this->payload(['name' => 'Diubah Mentor']))->assertForbidden();
        $this->actingAs($mentor)->delete(route('admin.universities.types.destroy', $type))->assertForbidden();
        $this->actingAs($mentor)->postJson(route('admin.lookup.institution-types.store'), $this->payload(['name' => 'Jenis Mentor']))->assertForbidden();

        $this->assertDatabaseMissing('institution_types', ['name' => 'Jenis Mentor']);
        $this->assertSame('Jenis Tetap', $type->fresh()->name);
    }
}
