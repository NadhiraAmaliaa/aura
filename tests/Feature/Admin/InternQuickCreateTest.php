<?php

namespace Tests\Feature\Admin;

use App\Models\Division;
use App\Models\StudyProgram;
use App\Models\University;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Quick-create from the participant form: an institution is added as a
 * Perguruan Tinggi or a Sekolah, a study program or major is unique within its
 * institution, and the division quick-create is unchanged.
 *
 * These are web routes, and bootstrap/app.php renders JSON errors for api/*
 * only, so a refused quick-create answers with the usual validation redirect
 * (errors in the session) rather than a 422; nothing is created either way.
 */
class InternQuickCreateTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    public function test_an_institution_is_quick_created_with_either_type(): void
    {
        foreach ([
            'SMK Cepat' => University::TYPE_SEKOLAH,
            'Politeknik Cepat' => University::TYPE_PERGURUAN_TINGGI,
        ] as $name => $type) {
            $response = $this->actingAs($this->admin)
                ->postJson(route('admin.lookup.universities.store'), ['name' => "  {$name} ", 'institution_type' => $type])
                ->assertCreated();

            $created = University::query()->where('name', $name)->sole();
            $response->assertExactJson(['id' => $created->id, 'name' => $name, 'institution_type' => $type]);
            $this->assertSame($type, $created->institution_type);
            $this->assertTrue($created->is_active);
            $this->assertNull($created->lldikti);
        }
    }

    public function test_an_institution_quick_create_needs_a_known_type_and_a_new_name(): void
    {
        University::factory()->school()->create(['name' => 'SMK Ada']);

        $this->actingAs($this->admin)
            ->postJson(route('admin.lookup.universities.store'), ['name' => 'SMK Baru'])
            ->assertSessionHasErrors(['institution_type' => 'Jenis institusi wajib dipilih.']);

        $this->actingAs($this->admin)
            ->postJson(route('admin.lookup.universities.store'), ['name' => 'SMK Baru', 'institution_type' => 'smk'])
            ->assertSessionHasErrors(['institution_type' => 'Jenis institusi tidak valid.']);

        $this->actingAs($this->admin)
            ->postJson(route('admin.lookup.universities.store'), ['name' => 'SMK Ada', 'institution_type' => University::TYPE_PERGURUAN_TINGGI])
            ->assertSessionHasErrors(['name' => 'Institusi pendidikan tersebut sudah terdaftar.']);

        $this->assertFalse(University::query()->where('name', 'SMK Baru')->exists());
        $this->assertSame(University::TYPE_SEKOLAH, University::query()->where('name', 'SMK Ada')->value('institution_type'));
    }

    public function test_a_study_program_quick_create_is_unique_within_its_institution(): void
    {
        $school = University::factory()->school()->create();
        $otherSchool = University::factory()->school()->create();
        // Inactive programs are not suggested, so the duplicate must be refused
        // by the server rather than hidden by the suggestion list.
        StudyProgram::factory()->create(['university_id' => $school->id, 'name' => 'Tata Boga', 'is_active' => false]);

        $this->actingAs($this->admin)
            ->postJson(route('admin.lookup.study-programs.store'), ['university_id' => $school->id, 'name' => 'Tata Boga'])
            ->assertSessionHasErrors(['name' => 'Program studi/jurusan tersebut sudah terdaftar pada institusi pendidikan ini.']);

        $response = $this->actingAs($this->admin)
            ->postJson(route('admin.lookup.study-programs.store'), ['university_id' => $otherSchool->id, 'name' => 'Tata Boga', 'level' => 'SMK'])
            ->assertCreated();

        $created = StudyProgram::query()->where('university_id', $otherSchool->id)->sole();
        $response->assertExactJson(['id' => $created->id, 'name' => 'Tata Boga', 'level' => 'SMK']);
        $this->assertSame(1, StudyProgram::query()->where('university_id', $school->id)->count());

        $this->actingAs($this->admin)
            ->postJson(route('admin.lookup.study-programs.store'), ['name' => 'Tata Busana'])
            ->assertSessionHasErrors(['university_id' => 'Institusi pendidikan wajib dipilih terlebih dahulu.']);

        $this->assertFalse(StudyProgram::query()->where('name', 'Tata Busana')->exists());
    }

    public function test_the_division_quick_create_is_unchanged(): void
    {
        $response = $this->actingAs($this->admin)
            ->postJson(route('admin.lookup.divisions.store'), ['name' => 'Divisi Cepat'])
            ->assertCreated();

        $division = Division::query()->where('name', 'Divisi Cepat')->sole();
        $response->assertExactJson(['id' => $division->id, 'name' => 'Divisi Cepat']);

        $this->actingAs($this->admin)
            ->postJson(route('admin.lookup.divisions.store'), ['name' => 'Divisi Cepat'])
            ->assertSessionHasErrors(['name' => 'Divisi tersebut sudah terdaftar.']);

        $this->assertSame(1, Division::query()->where('name', 'Divisi Cepat')->count());
    }

    public function test_mentors_cannot_quick_create_institutions(): void
    {
        $mentor = User::factory()->create(['role' => 'supervisor', 'division_id' => Division::factory()->create()->id]);

        $this->actingAs($mentor)
            ->postJson(route('admin.lookup.universities.store'), ['name' => 'SMK Mentor', 'institution_type' => University::TYPE_SEKOLAH])
            ->assertForbidden();

        $this->assertFalse(University::query()->where('name', 'SMK Mentor')->exists());
    }
}
