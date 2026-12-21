<?php

namespace Tests\Feature\Admin;

use App\Models\Division;
use App\Models\InstitutionType;
use App\Models\Intern;
use App\Models\InternProgram;
use App\Models\StudyProgram;
use App\Models\University;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Participants at institutions of an administrator-made type (Jenis
 * Institusi). Their identifier is named by the type and, like a NIM, is any
 * text of at most 50 characters, kept as typed (leading zeros included) and
 * unique within the institution, archived participants included. Only the
 * built-in Sekolah requires ten digits. Without study programs the field is
 * left out and none is stored; with them, the type's name for them is used.
 */
class InternCustomTypeIdentifierTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private InternProgram $program;

    private Division $division;

    private University $casual;

    private University $training;

    private StudyProgram $trainingProgram;

    private University $university;

    private StudyProgram $universityProgram;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->program = InternProgram::factory()->create();
        $this->division = Division::factory()->create();

        $casualType = InstitutionType::factory()->create(['name' => 'Pekerja Casual', 'identifier_label' => 'Nomor Pekerja']);
        $this->casual = University::factory()->ofType($casualType)->create(['name' => 'Pekerja Casual Regional I']);

        $trainingType = InstitutionType::factory()
            ->withStudyProgram('Bidang Pelatihan')
            ->create(['name' => 'Lembaga Pelatihan', 'identifier_label' => 'Nomor Registrasi']);
        $this->training = University::factory()->ofType($trainingType)->create(['name' => 'Balai Latihan Kerja']);
        $this->trainingProgram = StudyProgram::factory()->create(['university_id' => $this->training->id, 'name' => 'Mekanisasi Pertanian']);

        $this->university = University::factory()->create(['name' => 'Universitas Pindah']);
        $this->universityProgram = StudyProgram::factory()->create(['university_id' => $this->university->id, 'name' => 'Agroteknologi']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(University $institution, array $overrides = []): array
    {
        return [
            'name' => 'Peserta Uji',
            'password' => 'rahasia',
            'password_confirmation' => 'rahasia',
            'intern_program_id' => (string) $this->program->id,
            'university_id' => $institution->id,
            'division_id' => $this->division->id,
            'nim' => '00123A',
            'start_date' => '2027-01-05',
            'end_date' => '2027-06-30',
            ...$overrides,
        ];
    }

    private function store(array $payload): TestResponse
    {
        return $this->actingAs($this->admin)->post(route('admin.interns.store'), $payload);
    }

    private function update(Intern $intern, array $payload): TestResponse
    {
        return $this->actingAs($this->admin)->put(route('admin.interns.update', $intern), $payload);
    }

    public function test_the_identifier_is_text_of_at_most_fifty_characters_kept_as_typed(): void
    {
        $identifiers = ['00123A', '0007', 'CAS/2027/001', 'reg-01_b', str_repeat('9', 50)];

        foreach ($identifiers as $identifier) {
            $this->store($this->payload($this->casual, ['nim' => $identifier]))
                ->assertRedirect(route('admin.interns.index'))
                ->assertSessionHasNoErrors();

            $this->assertSame($identifier, Intern::query()->where('university_id', $this->casual->id)->where('nim', $identifier)->value('nim'));
        }

        $this->store($this->payload($this->casual, ['nim' => str_repeat('9', 51)]))
            ->assertSessionHasErrors(['nim' => 'The Nomor Pekerja field must not be greater than 50 characters.']);
        $this->store($this->payload($this->casual, ['nim' => '']))
            ->assertSessionHasErrors(['nim' => 'The Nomor Pekerja field is required.']);

        $this->assertSame(count($identifiers), Intern::query()->count());
    }

    public function test_only_the_built_in_school_type_requires_ten_digits(): void
    {
        // A type that merely has "Sekolah" in its name is not the built-in one.
        $privateSchools = University::factory()
            ->ofType(InstitutionType::factory()->create(['name' => 'Sekolah Swasta', 'identifier_label' => 'Nomor Induk']))
            ->create();

        $this->store($this->payload($privateSchools, ['nim' => '12A']))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('interns', ['university_id' => $privateSchools->id, 'nim' => '12A']);
    }

    public function test_the_identifier_is_unique_within_the_institution_archived_participants_included(): void
    {
        $archived = Intern::factory()->create([
            'university_id' => $this->casual->id,
            'study_program_id' => null,
            'nim' => '00123A',
        ]);
        $archived->delete();

        $this->store($this->payload($this->casual, ['nim' => '00123A']))
            ->assertSessionHasErrors(['nim' => 'Nomor Pekerja tersebut sudah terdaftar pada institusi pendidikan yang dipilih.']);

        // The same identifier at another institution of the same type is another person.
        $otherRegion = University::factory()->ofType($this->casual->type)->create(['name' => 'Pekerja Casual Regional II']);
        $this->store($this->payload($otherRegion, ['nim' => '00123A']))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Intern::query()->where('nim', '00123A')->count());
        $this->assertSame(2, Intern::withTrashed()->where('nim', '00123A')->count());
    }

    public function test_a_type_without_study_programs_stores_none_even_when_one_is_sent(): void
    {
        $this->store($this->payload($this->casual, ['nim' => 'TANPA-PRODI']))
            ->assertSessionHasNoErrors();
        $this->store($this->payload($this->casual, ['nim' => 'PRODI-TERKIRIM', 'study_program_id' => $this->universityProgram->id]))
            ->assertSessionHasNoErrors();

        foreach (['TANPA-PRODI', 'PRODI-TERKIRIM'] as $identifier) {
            $intern = Intern::query()->where('nim', $identifier)->firstOrFail();
            $this->assertNull($intern->study_program_id);
            $this->assertNull($intern->major);
            $this->assertSame('Pekerja Casual Regional I', $intern->university);
        }
    }

    public function test_moving_a_participant_to_a_type_without_study_programs_clears_the_study_program(): void
    {
        $intern = Intern::factory()->create([
            'university_id' => $this->university->id,
            'study_program_id' => $this->universityProgram->id,
            'major' => 'Agroteknologi',
            'nim' => 'A11.2020.12345',
        ]);

        $this->update($intern, $this->payload($this->casual, [
            'name' => $intern->user->name,
            'password' => '',
            'password_confirmation' => '',
            'nim' => '00999',
            'study_program_id' => $this->universityProgram->id,
        ]))->assertSessionHasNoErrors();

        $intern->refresh();
        $this->assertSame($this->casual->id, $intern->university_id);
        $this->assertSame('00999', $intern->nim);
        $this->assertNull($intern->study_program_id);
        $this->assertNull($intern->major);
    }

    public function test_a_custom_type_with_study_programs_requires_one_of_its_own(): void
    {
        $this->store($this->payload($this->training, ['nim' => 'REG-1']))
            ->assertSessionHasErrors(['study_program_id' => 'The bidang pelatihan field is required.']);

        $this->store($this->payload($this->training, ['nim' => 'REG-1', 'study_program_id' => $this->universityProgram->id]))
            ->assertSessionHasErrors(['study_program_id' => 'Bidang pelatihan tidak valid untuk institusi pendidikan yang dipilih.']);

        $this->store($this->payload($this->training, ['nim' => '', 'study_program_id' => $this->trainingProgram->id]))
            ->assertSessionHasErrors(['nim' => 'The Nomor Registrasi field is required.']);

        $this->assertSame(0, Intern::query()->count());

        $this->store($this->payload($this->training, ['nim' => 'REG-1', 'study_program_id' => $this->trainingProgram->id]))
            ->assertSessionHasNoErrors();

        $intern = Intern::query()->where('nim', 'REG-1')->firstOrFail();
        $this->assertSame($this->trainingProgram->id, $intern->study_program_id);
        $this->assertSame('Mekanisasi Pertanian', $intern->major);
    }
}
