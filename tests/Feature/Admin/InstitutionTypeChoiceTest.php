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
 * An institution's type comes from the Jenis Institusi master: any active
 * type, written exactly as its code. An institution may keep its type after
 * it is deactivated, can't move to a type without study programs while it
 * has study programs, and only stores an LLDikti as a Perguruan Tinggi. Study
 * programs only belong to institutions whose type uses them.
 */
class InstitutionTypeChoiceTest extends TestCase
{
    use RefreshDatabase;

    private const INVALID = 'Jenis institusi tidak valid.';

    private const INACTIVE = 'Jenis institusi yang dipilih sudah nonaktif.';

    private const HAS_STUDY_PROGRAMS = 'Jenis institusi ini tidak menggunakan Program Studi/Jurusan, sedangkan institusi pendidikan ini masih memiliki Program Studi/Jurusan.';

    private const TYPE_LOCKED = 'Jenis institusi tidak dapat diubah karena institusi pendidikan ini sudah digunakan oleh peserta, termasuk peserta yang diarsipkan.';

    private const NO_STUDY_PROGRAMS = 'Institusi pendidikan ini tidak menggunakan Program Studi/Jurusan.';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    private function store(array $overrides): TestResponse
    {
        return $this->actingAs($this->admin)->post(route('admin.universities.store'), [
            'name' => 'Institusi Uji',
            'lldikti' => '5',
            'is_active' => true,
            ...$overrides,
        ]);
    }

    private function update(University $university, array $overrides): TestResponse
    {
        return $this->actingAs($this->admin)->put(route('admin.universities.update', $university), [
            'name' => $university->name,
            'institution_type' => $university->institution_type,
            'lldikti' => $university->lldikti,
            'is_active' => $university->is_active,
            ...$overrides,
        ]);
    }

    public function test_an_institution_can_have_an_active_custom_type_without_an_lldikti(): void
    {
        $casual = InstitutionType::factory()->create(['name' => 'Pekerja Casual']);

        $this->store(['name' => 'Pekerja Casual Regional I', 'institution_type' => $casual->code])
            ->assertRedirect(route('admin.universities.index'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('universities', [
            'name' => 'Pekerja Casual Regional I',
            'institution_type' => 'pekerja_casual',
            'lldikti' => null,
        ]);

        // A Perguruan Tinggi still stores its LLDikti.
        $this->store(['name' => 'Universitas Uji', 'institution_type' => University::TYPE_PERGURUAN_TINGGI])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('universities', ['name' => 'Universitas Uji', 'lldikti' => '5']);
    }

    public function test_an_inactive_or_differently_written_type_is_refused(): void
    {
        $inactive = InstitutionType::factory()->inactive()->create();
        $before = University::query()->count();

        $this->store(['institution_type' => $inactive->code])
            ->assertSessionHasErrors(['institution_type' => self::INACTIVE]);

        foreach (['Sekolah', 'PERGURUAN_TINGGI', 'pekerja_casual'] as $code) {
            $this->store(['institution_type' => $code])
                ->assertSessionHasErrors(['institution_type' => self::INVALID]);
        }

        $this->assertSame($before, University::query()->count());
    }

    public function test_an_institution_keeps_its_deactivated_type_but_cannot_move_to_one(): void
    {
        $type = InstitutionType::factory()->create();
        $institution = University::factory()->ofType($type)->create(['name' => 'Nama Lama']);
        $type->update(['is_active' => false]);

        $this->update($institution, ['name' => 'Nama Baru'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Nama Baru', $institution->fresh()->name);
        $this->assertSame($type->code, $institution->fresh()->institution_type);

        $otherInactive = InstitutionType::factory()->inactive()->create();
        $this->update($institution->fresh(), ['institution_type' => $otherInactive->code])
            ->assertSessionHasErrors(['institution_type' => self::INACTIVE]);
        $this->assertSame($type->code, $institution->fresh()->institution_type);
    }

    public function test_the_type_stays_locked_by_participants_whatever_the_types_involved(): void
    {
        $casual = InstitutionType::factory()->create(['name' => 'Pekerja Casual']);
        $inactive = InstitutionType::factory()->inactive()->create();

        // A Perguruan Tinggi with a current participant can't become a custom type.
        $university = University::factory()->create(['lldikti' => '4']);
        Intern::factory()->create(['university_id' => $university->id]);

        $this->update($university, ['institution_type' => $casual->code])
            ->assertSessionHasErrors(['institution_type' => self::TYPE_LOCKED]);
        $this->update($university, ['institution_type' => $inactive->code])
            ->assertSessionHasErrors('institution_type');

        $this->assertSame(University::TYPE_PERGURUAN_TINGGI, $university->fresh()->institution_type);
        $this->assertSame('4', $university->fresh()->lldikti);

        // A custom-type institution whose only participant is archived can't
        // become a Perguruan Tinggi, a Sekolah or another custom type.
        $region = University::factory()->ofType($casual)->create(['name' => 'Pekerja Casual Regional I']);
        Intern::factory()->create(['university_id' => $region->id, 'study_program_id' => null])->delete();

        foreach ([University::TYPE_PERGURUAN_TINGGI, University::TYPE_SEKOLAH, InstitutionType::factory()->create()->code] as $code) {
            $this->update($region, ['institution_type' => $code])
                ->assertSessionHasErrors(['institution_type' => self::TYPE_LOCKED]);
        }

        $this->assertSame($casual->code, $region->fresh()->institution_type);

        // Renaming and deactivating such an institution still work.
        $this->update($region, ['name' => 'Pekerja Casual Regional Satu', 'is_active' => false])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('universities', [
            'id' => $region->id,
            'name' => 'Pekerja Casual Regional Satu',
            'institution_type' => $casual->code,
            'is_active' => false,
        ]);
    }

    public function test_an_institution_with_study_programs_cannot_move_to_a_type_without_them(): void
    {
        $withoutStudyPrograms = InstitutionType::factory()->create();
        $withStudyPrograms = InstitutionType::factory()->withStudyProgram()->create();

        $university = University::factory()->create();
        StudyProgram::factory()->create(['university_id' => $university->id]);

        $this->update($university, ['institution_type' => $withoutStudyPrograms->code])
            ->assertSessionHasErrors(['institution_type' => self::HAS_STUDY_PROGRAMS]);
        $this->assertSame(University::TYPE_PERGURUAN_TINGGI, $university->fresh()->institution_type);

        // A type that uses study programs is fine (no participant uses it yet).
        $this->update($university, ['institution_type' => $withStudyPrograms->code])
            ->assertSessionHasNoErrors();
        $this->assertSame($withStudyPrograms->code, $university->fresh()->institution_type);
        $this->assertNull($university->fresh()->lldikti);

        // Without study programs the move is allowed.
        $empty = University::factory()->create();
        $this->update($empty, ['institution_type' => $withoutStudyPrograms->code])
            ->assertSessionHasNoErrors();
        $this->assertSame($withoutStudyPrograms->code, $empty->fresh()->institution_type);
    }

    public function test_the_institution_quick_create_accepts_active_types_only(): void
    {
        $casual = InstitutionType::factory()->create(['name' => 'Pekerja Casual']);
        $inactive = InstitutionType::factory()->inactive()->create();

        $this->actingAs($this->admin)
            ->postJson(route('admin.lookup.universities.store'), ['name' => 'Pekerja Casual Regional II', 'institution_type' => $casual->code])
            ->assertCreated()
            ->assertJsonPath('name', 'Pekerja Casual Regional II')
            ->assertJsonPath('institution_type', 'pekerja_casual');

        $this->actingAs($this->admin)
            ->postJson(route('admin.lookup.universities.store'), ['name' => 'Institusi Nonaktif', 'institution_type' => $inactive->code])
            ->assertUnprocessable()
            ->assertExactJson([
                'message' => self::INACTIVE,
                'errors' => ['institution_type' => [self::INACTIVE]],
            ]);

        $this->actingAs($this->admin)
            ->postJson(route('admin.lookup.universities.store'), ['name' => 'Institusi Salah Tulis', 'institution_type' => 'Sekolah'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['institution_type' => self::INVALID]);

        $this->assertFalse(University::query()->whereIn('name', ['Institusi Nonaktif', 'Institusi Salah Tulis'])->exists());
    }

    public function test_the_listing_filters_by_a_custom_type(): void
    {
        $casual = InstitutionType::factory()->create(['name' => 'Pekerja Casual']);
        University::factory()->ofType($casual)->create(['name' => 'Saring Casual']);
        University::factory()->create(['name' => 'Saring Universitas']);

        $this->actingAs($this->admin)
            ->get(route('admin.universities.index', ['search' => 'Saring', 'type' => $casual->code]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.type', 'pekerja_casual')
                ->has('universities.data', 1)
                ->where('universities.data.0.name', 'Saring Casual')
                ->where('universities.data.0.institution_type', 'pekerja_casual'));

        // A code written differently is ignored rather than hiding everything.
        $this->actingAs($this->admin)
            ->get(route('admin.universities.index', ['search' => 'Saring', 'type' => 'Pekerja_Casual']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.type', '')
                ->has('universities.data', 2));
    }

    public function test_study_programs_only_belong_to_institutions_that_use_them(): void
    {
        $withoutStudyPrograms = University::factory()->ofType(InstitutionType::factory()->create())->create();
        $withStudyPrograms = University::factory()->ofType(InstitutionType::factory()->withStudyProgram()->create())->create();
        $payload = ['name' => 'Umum', 'level' => null, 'is_active' => true];

        $this->actingAs($this->admin)
            ->post(route('admin.study-programs.store'), ['university_id' => $withoutStudyPrograms->id, ...$payload])
            ->assertSessionHasErrors(['university_id' => self::NO_STUDY_PROGRAMS]);

        $this->actingAs($this->admin)
            ->post(route('admin.study-programs.store'), ['university_id' => $withStudyPrograms->id, ...$payload])
            ->assertSessionHasNoErrors();

        // An existing study program can't move to such an institution either.
        $program = StudyProgram::factory()->create(['university_id' => University::factory()->create()->id]);
        $this->actingAs($this->admin)
            ->put(route('admin.study-programs.update', $program), ['university_id' => $withoutStudyPrograms->id, ...$payload])
            ->assertSessionHasErrors(['university_id' => self::NO_STUDY_PROGRAMS]);
        $this->assertNotSame($withoutStudyPrograms->id, $program->fresh()->university_id);

        // Nor can the participant form's quick-create add one.
        $this->actingAs($this->admin)
            ->postJson(route('admin.lookup.study-programs.store'), ['university_id' => $withoutStudyPrograms->id, 'name' => 'Umum'])
            ->assertUnprocessable()
            ->assertExactJson([
                'message' => self::NO_STUDY_PROGRAMS,
                'errors' => ['university_id' => [self::NO_STUDY_PROGRAMS]],
            ]);

        $this->actingAs($this->admin)
            ->postJson(route('admin.lookup.study-programs.store'), ['university_id' => $withStudyPrograms->id, 'name' => 'Kejuruan Mesin'])
            ->assertCreated();

        $this->assertFalse(StudyProgram::query()->where('university_id', $withoutStudyPrograms->id)->exists());
    }
}
