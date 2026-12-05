<?php

namespace Tests\Feature\Admin;

use App\Models\Division;
use App\Models\StudyProgram;
use App\Models\University;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Program Studi/Jurusan: study programs of a Perguruan Tinggi and majors of a
 * Sekolah share one master page. Each belongs to one institution, its name is
 * unique within that institution only, and Jenjang stays free text. The
 * institution lookup tells the forms each institution's type.
 */
class EducationStudyProgramTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(University $institution, array $overrides = []): array
    {
        return [
            'university_id' => $institution->id,
            'name' => 'Teknik Komputer dan Jaringan',
            'level' => 'SMK',
            'is_active' => true,
            ...$overrides,
        ];
    }

    public function test_the_institution_lookup_includes_the_type(): void
    {
        $university = University::factory()->create(['name' => 'Universitas Cari']);
        $school = University::factory()->school()->create(['name' => 'SMK Cari']);
        University::factory()->school()->create(['name' => 'SMK Cari Nonaktif', 'is_active' => false]);

        $this->actingAs($this->admin)
            ->getJson(route('lookup.universities', ['q' => 'Cari']))
            ->assertOk()
            ->assertExactJson([
                ['id' => $school->id, 'name' => 'SMK Cari', 'institution_type' => University::TYPE_SEKOLAH],
                ['id' => $university->id, 'name' => 'Universitas Cari', 'institution_type' => University::TYPE_PERGURUAN_TINGGI],
            ]);

        // Mentors keep their access to the lookup.
        $mentor = User::factory()->create(['role' => 'supervisor', 'division_id' => Division::factory()->create()->id]);
        $this->actingAs($mentor)
            ->getJson(route('lookup.universities', ['q' => 'SMK Cari']))
            ->assertOk()
            ->assertJsonPath('0.institution_type', University::TYPE_SEKOLAH);
    }

    public function test_a_school_major_keeps_a_free_text_level(): void
    {
        $school = University::factory()->school()->create();

        foreach (['SMK', 'MAK', 'Kelas Industri'] as $index => $level) {
            $this->actingAs($this->admin)
                ->post(route('admin.study-programs.store'), $this->payload($school, [
                    'name' => "Jurusan {$index}",
                    'level' => $level,
                ]))
                ->assertRedirect(route('admin.study-programs.index', ['university_id' => $school->id]))
                ->assertSessionHas('status', 'Program studi/jurusan berhasil ditambahkan.');

            $this->assertDatabaseHas('study_programs', [
                'university_id' => $school->id,
                'name' => "Jurusan {$index}",
                'level' => $level,
            ]);
        }

        $university = University::factory()->create();

        $this->actingAs($this->admin)
            ->post(route('admin.study-programs.store'), $this->payload($university, ['name' => 'Akuntansi', 'level' => 'D-III']))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('study_programs', [
            'university_id' => $university->id,
            'name' => 'Akuntansi',
            'level' => 'D-III',
        ]);
    }

    public function test_a_name_is_unique_within_its_institution_only(): void
    {
        $school = University::factory()->school()->create();
        $otherSchool = University::factory()->school()->create();
        $university = University::factory()->create();
        StudyProgram::factory()->create(['university_id' => $school->id, 'name' => 'Akuntansi']);

        $this->actingAs($this->admin)
            ->post(route('admin.study-programs.store'), $this->payload($school, ['name' => 'Akuntansi']))
            ->assertSessionHasErrors(['name' => 'Program studi/jurusan tersebut sudah terdaftar pada institusi pendidikan ini.']);

        $this->assertSame(1, StudyProgram::query()->where('university_id', $school->id)->count());

        foreach ([$otherSchool, $university] as $institution) {
            $this->actingAs($this->admin)
                ->post(route('admin.study-programs.store'), $this->payload($institution, ['name' => 'Akuntansi']))
                ->assertSessionHasNoErrors();
        }

        $this->assertSame(3, StudyProgram::query()->where('name', 'Akuntansi')->count());
    }

    public function test_an_institution_is_required(): void
    {
        $school = University::factory()->school()->create();
        $major = StudyProgram::factory()->create(['university_id' => $school->id]);

        $this->actingAs($this->admin)
            ->post(route('admin.study-programs.store'), $this->payload($school, ['university_id' => null]))
            ->assertSessionHasErrors(['university_id' => 'Institusi pendidikan wajib dipilih.']);

        $this->actingAs($this->admin)
            ->put(route('admin.study-programs.update', $major), $this->payload($school, ['university_id' => 999999]))
            ->assertSessionHasErrors(['university_id' => 'Institusi pendidikan tidak valid.']);

        $this->assertSame($school->id, $major->fresh()->university_id);
    }

    public function test_the_pages_carry_the_institution_type_for_the_level_hint(): void
    {
        $school = University::factory()->school()->create(['name' => 'SMK Halaman']);
        $major = StudyProgram::factory()->create(['university_id' => $school->id, 'name' => 'Tata Boga']);

        $this->actingAs($this->admin)
            ->get(route('admin.study-programs.index', ['university_id' => $school->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/StudyPrograms/Index')
                ->where('selectedUniversity.institution_type', University::TYPE_SEKOLAH)
                ->where('studyPrograms.data.0.name', 'Tata Boga')
                ->where('studyPrograms.data.0.university.name', 'SMK Halaman')
                ->where('studyPrograms.data.0.university.institution_type', University::TYPE_SEKOLAH));

        $this->actingAs($this->admin)
            ->get(route('admin.study-programs.create', ['university_id' => $school->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/StudyPrograms/Create')
                ->where('university.institution_type', University::TYPE_SEKOLAH));

        $this->actingAs($this->admin)
            ->get(route('admin.study-programs.edit', $major))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/StudyPrograms/Edit')
                ->where('studyProgram.university.institution_type', University::TYPE_SEKOLAH));
    }
}
