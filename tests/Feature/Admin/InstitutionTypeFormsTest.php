<?php

namespace Tests\Feature\Admin;

use App\Models\InstitutionType;
use App\Models\Intern;
use App\Models\University;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The admin pages receive the institution types (Jenis Institusi) they name
 * their fields after: the Institusi Pendidikan list, form and filter, and the
 * participant form. The participant details carry the institution's type,
 * and the Program Studi/Jurusan form only suggests institutions whose type
 * uses study programs.
 */
class InstitutionTypeFormsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private InstitutionType $casual;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->casual = InstitutionType::factory()->create(['name' => 'Pekerja Casual', 'identifier_label' => 'Nomor Pekerja']);
        InstitutionType::factory()->inactive()->create(['name' => 'Peserta Kemitraan']);
    }

    private function assertTypeOptions(Assert $page): Assert
    {
        return $page
            ->has('institutionTypes', 4)
            ->where('institutionTypes.0.code', 'perguruan_tinggi')
            ->where('institutionTypes.0.identifier_label', 'NIM')
            ->where('institutionTypes.1.code', 'sekolah')
            ->where('institutionTypes.1.identifier_label', 'NISN')
            ->where('institutionTypes.2.code', $this->casual->code)
            ->where('institutionTypes.2.identifier_label', 'Nomor Pekerja')
            ->where('institutionTypes.2.uses_study_program', false)
            ->where('institutionTypes.3.name', 'Peserta Kemitraan')
            ->where('institutionTypes.3.is_active', false)
            ->has('institutionTypes.0', fn (Assert $type) => $type->hasAll([
                'id', 'code', 'name', 'identifier_label', 'uses_study_program', 'study_program_label', 'is_active', 'is_system',
            ]));
    }

    public function test_the_institution_pages_receive_every_type(): void
    {
        $university = University::factory()->create();

        $this->actingAs($this->admin)
            ->get(route('admin.universities.index'))
            ->assertInertia(fn (Assert $page) => $this->assertTypeOptions($page->component('admin/Universities/Index')));

        $this->actingAs($this->admin)
            ->get(route('admin.universities.create'))
            ->assertInertia(fn (Assert $page) => $this->assertTypeOptions($page->component('admin/Universities/Create')));

        $this->actingAs($this->admin)
            ->get(route('admin.universities.edit', $university))
            ->assertInertia(fn (Assert $page) => $this->assertTypeOptions($page->component('admin/Universities/Edit')));
    }

    public function test_the_participant_form_receives_every_type(): void
    {
        $intern = Intern::factory()->create([
            'university_id' => University::factory()->ofType($this->casual)->create()->id,
            'study_program_id' => null,
        ]);

        $this->actingAs($this->admin)
            ->get(route('admin.interns.create'))
            ->assertInertia(fn (Assert $page) => $this->assertTypeOptions($page->component('admin/Interns/Create')));

        $this->actingAs($this->admin)
            ->get(route('admin.interns.edit', $intern))
            ->assertInertia(fn (Assert $page) => $this->assertTypeOptions($page->component('admin/Interns/Edit'))
                ->where('intern.university_ref.institution_type', $this->casual->code));
    }

    public function test_the_participant_details_carry_the_institution_type(): void
    {
        $intern = Intern::factory()->create([
            'university_id' => University::factory()->ofType($this->casual)->create()->id,
            'study_program_id' => null,
        ]);

        $this->actingAs($this->admin)
            ->get(route('admin.interns.show', $intern))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/Interns/Show')
                ->where('intern.university_ref.institution_type', $this->casual->code)
                ->where('intern.university_ref.type.identifier_label', 'Nomor Pekerja')
                ->where('intern.university_ref.type.uses_study_program', false));

        $school = Intern::factory()->create(['university_id' => University::factory()->school()->create()->id]);

        $this->actingAs($this->admin)
            ->get(route('admin.interns.show', $school))
            ->assertInertia(fn (Assert $page) => $page
                ->where('intern.university_ref.institution_type', 'sekolah')
                ->where('intern.university_ref.type.identifier_label', 'NISN')
                ->where('intern.university_ref.type.study_program_label', 'Jurusan'));
    }

    public function test_the_study_program_form_only_suggests_institutions_that_use_them(): void
    {
        $university = University::factory()->create(['name' => 'Cari Universitas']);
        $school = University::factory()->school()->create(['name' => 'Cari Sekolah']);
        $region = University::factory()->ofType($this->casual)->create(['name' => 'Cari Casual']);
        $training = University::factory()
            ->ofType(InstitutionType::factory()->withStudyProgram()->create())
            ->create(['name' => 'Cari Pelatihan']);

        // The participant form still finds every institution.
        $this->actingAs($this->admin)
            ->getJson(route('lookup.universities', ['q' => 'Cari']))
            ->assertOk()
            ->assertJsonCount(4)
            ->assertJsonPath('0.id', $region->id)
            ->assertJsonPath('0.institution_type', $this->casual->code);

        $this->actingAs($this->admin)
            ->getJson(route('lookup.universities', ['q' => 'Cari', 'uses_study_program' => 1]))
            ->assertOk()
            ->assertExactJson([
                ['id' => $training->id, 'name' => 'Cari Pelatihan', 'institution_type' => $training->institution_type],
                ['id' => $school->id, 'name' => 'Cari Sekolah', 'institution_type' => 'sekolah'],
                ['id' => $university->id, 'name' => 'Cari Universitas', 'institution_type' => 'perguruan_tinggi'],
            ]);
    }
}
