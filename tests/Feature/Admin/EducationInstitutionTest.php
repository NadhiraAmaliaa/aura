<?php

namespace Tests\Feature\Admin;

use App\Models\Intern;
use App\Models\StudyProgram;
use App\Models\University;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Institusi Pendidikan: the universities table holds higher education
 * (Perguruan Tinggi) and schools (Sekolah). Existing rows are Perguruan
 * Tinggi; LLDikti only applies to Perguruan Tinggi; the type can't change once
 * any intern (archived included) uses the institution.
 */
class EducationInstitutionTest extends TestCase
{
    use RefreshDatabase;

    private const TYPE_LOCKED = 'Jenis institusi tidak dapat diubah karena institusi pendidikan ini sudah digunakan oleh peserta, termasuk peserta yang diarsipkan.';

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
    private function payload(array $overrides = []): array
    {
        return [
            'name' => 'Institusi Uji',
            'institution_type' => University::TYPE_PERGURUAN_TINGGI,
            'lldikti' => '3',
            'is_active' => true,
            ...$overrides,
        ];
    }

    private function update(University $university, array $overrides = []): TestResponse
    {
        return $this->actingAs($this->admin)->put(
            route('admin.universities.update', $university),
            $this->payload([
                'name' => $university->name,
                'institution_type' => $university->institution_type,
                'lldikti' => $university->lldikti,
                'is_active' => $university->is_active,
                ...$overrides,
            ])
        );
    }

    public function test_existing_institutions_are_perguruan_tinggi(): void
    {
        // A row written without a type, as every row was before the column.
        DB::table('universities')->insert([
            'name' => 'Universitas Lama',
            'lldikti' => '1',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(
            University::TYPE_PERGURUAN_TINGGI,
            DB::table('universities')->where('name', 'Universitas Lama')->value('institution_type')
        );

        $created = University::create(['name' => 'Universitas Tanpa Jenis']);
        $this->assertSame(University::TYPE_PERGURUAN_TINGGI, $created->institution_type);
        $this->assertSame(University::TYPE_PERGURUAN_TINGGI, $created->fresh()->institution_type);
    }

    public function test_admin_can_add_a_perguruan_tinggi_with_lldikti(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.universities.store'), $this->payload(['name' => 'Politeknik Uji']))
            ->assertRedirect(route('admin.universities.index'))
            ->assertSessionHas('status', 'Institusi pendidikan berhasil ditambahkan.');

        $this->assertDatabaseHas('universities', [
            'name' => 'Politeknik Uji',
            'institution_type' => University::TYPE_PERGURUAN_TINGGI,
            'lldikti' => '3',
            'is_active' => true,
        ]);
    }

    public function test_admin_can_add_a_school_which_stores_no_lldikti(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.universities.store'), $this->payload([
                'name' => 'SMK Negeri 1 Uji',
                'institution_type' => University::TYPE_SEKOLAH,
                'lldikti' => '5',
            ]))
            ->assertRedirect(route('admin.universities.index'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('universities', [
            'name' => 'SMK Negeri 1 Uji',
            'institution_type' => University::TYPE_SEKOLAH,
            'lldikti' => null,
        ]);
    }

    public function test_the_institution_type_is_required_and_must_be_known(): void
    {
        $before = University::query()->count();

        $this->actingAs($this->admin)
            ->post(route('admin.universities.store'), $this->payload(['institution_type' => '']))
            ->assertSessionHasErrors(['institution_type' => 'Jenis institusi wajib dipilih.']);

        $this->actingAs($this->admin)
            ->post(route('admin.universities.store'), $this->payload(['institution_type' => 'universitas']))
            ->assertSessionHasErrors(['institution_type' => 'Jenis institusi tidak valid.']);

        $this->assertSame($before, University::query()->count());

        $university = University::factory()->create();

        $this->update($university, ['institution_type' => null])
            ->assertSessionHasErrors(['institution_type' => 'Jenis institusi wajib dipilih.']);
        $this->update($university, ['institution_type' => 'smk'])
            ->assertSessionHasErrors(['institution_type' => 'Jenis institusi tidak valid.']);

        $this->assertSame(University::TYPE_PERGURUAN_TINGGI, $university->fresh()->institution_type);
    }

    public function test_the_name_stays_unique_across_both_types(): void
    {
        University::factory()->school()->create(['name' => 'Nama Kembar']);

        $this->actingAs($this->admin)
            ->post(route('admin.universities.store'), $this->payload(['name' => 'Nama Kembar']))
            ->assertSessionHasErrors(['name' => 'Nama institusi pendidikan tersebut sudah terdaftar.']);

        $this->assertSame(1, University::query()->where('name', 'Nama Kembar')->count());
    }

    public function test_the_listing_shows_the_type_and_filters_by_it(): void
    {
        University::factory()->create(['name' => 'Universitas Saring']);
        University::factory()->school()->create(['name' => 'SMK Saring']);
        University::factory()->school()->create(['name' => 'SMK Saring Nonaktif', 'is_active' => false]);

        $this->actingAs($this->admin)
            ->get(route('admin.universities.index', ['search' => 'Saring', 'type' => University::TYPE_SEKOLAH]))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/Universities/Index')
                ->where('filters.type', University::TYPE_SEKOLAH)
                ->has('universities.data', 2)
                ->where('universities.data.0.name', 'SMK Saring')
                ->where('universities.data.0.institution_type', University::TYPE_SEKOLAH)
                ->where('universities.data.1.name', 'SMK Saring Nonaktif'));

        $this->actingAs($this->admin)
            ->get(route('admin.universities.index', ['search' => 'Saring', 'type' => University::TYPE_PERGURUAN_TINGGI]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('universities.data', 1)
                ->where('universities.data.0.name', 'Universitas Saring')
                ->where('universities.data.0.institution_type', University::TYPE_PERGURUAN_TINGGI));

        // The type filter combines with the status filter.
        $this->actingAs($this->admin)
            ->get(route('admin.universities.index', [
                'search' => 'Saring',
                'type' => University::TYPE_SEKOLAH,
                'status' => 'inactive',
            ]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('universities.data', 1)
                ->where('universities.data.0.name', 'SMK Saring Nonaktif'));

        // An unknown type is ignored rather than hiding everything.
        $this->actingAs($this->admin)
            ->get(route('admin.universities.index', ['search' => 'Saring', 'type' => 'kampus']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.type', '')
                ->has('universities.data', 3));
    }

    public function test_the_type_cannot_change_while_a_current_intern_uses_the_institution(): void
    {
        $university = University::factory()->create(['lldikti' => '4']);
        Intern::factory()->create(['university_id' => $university->id]);

        $this->update($university, ['institution_type' => University::TYPE_SEKOLAH])
            ->assertSessionHasErrors(['institution_type' => self::TYPE_LOCKED]);

        $fresh = $university->fresh();
        $this->assertSame(University::TYPE_PERGURUAN_TINGGI, $fresh->institution_type);
        $this->assertSame('4', $fresh->lldikti);
    }

    public function test_the_type_cannot_change_while_only_an_archived_intern_uses_the_institution(): void
    {
        $school = University::factory()->school()->create();
        Intern::factory()->create(['university_id' => $school->id])->delete();

        $this->update($school, ['institution_type' => University::TYPE_PERGURUAN_TINGGI])
            ->assertSessionHasErrors(['institution_type' => self::TYPE_LOCKED]);

        $this->assertSame(University::TYPE_SEKOLAH, $school->fresh()->institution_type);
    }

    public function test_a_locked_institution_can_still_be_renamed_and_deactivated(): void
    {
        $university = University::factory()->create(['name' => 'Universitas Terkunci', 'lldikti' => '4']);
        Intern::factory()->create(['university_id' => $university->id])->delete();

        $this->update($university, ['name' => 'Universitas Terkunci Baru', 'lldikti' => '7', 'is_active' => false])
            ->assertRedirect(route('admin.universities.index'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Institusi pendidikan berhasil diperbarui.');

        $this->assertDatabaseHas('universities', [
            'id' => $university->id,
            'name' => 'Universitas Terkunci Baru',
            'institution_type' => University::TYPE_PERGURUAN_TINGGI,
            'lldikti' => '7',
            'is_active' => false,
        ]);
    }

    public function test_the_type_can_change_while_no_intern_uses_the_institution(): void
    {
        // Study programs alone do not lock the type.
        $university = University::factory()->create(['lldikti' => '4']);
        StudyProgram::factory()->create(['university_id' => $university->id]);

        $this->update($university, ['institution_type' => University::TYPE_SEKOLAH])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('universities', [
            'id' => $university->id,
            'institution_type' => University::TYPE_SEKOLAH,
            'lldikti' => null,
        ]);

        $this->update($university->fresh(), ['institution_type' => University::TYPE_PERGURUAN_TINGGI, 'lldikti' => '9'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('universities', [
            'id' => $university->id,
            'institution_type' => University::TYPE_PERGURUAN_TINGGI,
            'lldikti' => '9',
        ]);
    }

    public function test_the_edit_page_counts_interns_including_archived(): void
    {
        $used = University::factory()->school()->create();
        Intern::factory()->create(['university_id' => $used->id])->delete();
        $unused = University::factory()->create();

        $this->actingAs($this->admin)
            ->get(route('admin.universities.edit', $used))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/Universities/Edit')
                ->where('university.institution_type', University::TYPE_SEKOLAH)
                ->where('university.all_interns_count', 1));

        $this->actingAs($this->admin)
            ->get(route('admin.universities.edit', $unused))
            ->assertInertia(fn (Assert $page) => $page
                ->where('university.all_interns_count', 0));
    }

    public function test_mentors_still_cannot_manage_institutions(): void
    {
        $mentor = User::factory()->create(['role' => 'supervisor']);
        $university = University::factory()->create();

        $this->actingAs($mentor)
            ->post(route('admin.universities.store'), $this->payload(['name' => 'Institusi Mentor']))
            ->assertForbidden();

        $this->actingAs($mentor)
            ->put(route('admin.universities.update', $university), $this->payload(['institution_type' => University::TYPE_SEKOLAH]))
            ->assertForbidden();

        $this->assertDatabaseMissing('universities', ['name' => 'Institusi Mentor']);
        $this->assertSame(University::TYPE_PERGURUAN_TINGGI, $university->fresh()->institution_type);
    }
}
