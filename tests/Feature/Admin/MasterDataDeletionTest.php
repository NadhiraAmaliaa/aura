<?php

namespace Tests\Feature\Admin;

use App\Models\Division;
use App\Models\Intern;
use App\Models\InternProgram;
use App\Models\StudyProgram;
use App\Models\University;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Master data still used by an intern can't be deleted, including when every
 * intern using it is archived. Archived interns are kept for reporting and
 * can be restored, so their program, division, university and study program
 * must stay intact.
 */
class MasterDataDeletionTest extends TestCase
{
    use RefreshDatabase;

    private const REFUSED = [
        'intern-programs' => 'Program magang tidak dapat dihapus karena masih memiliki peserta.',
        'divisions' => 'Divisi tidak dapat dihapus karena masih memiliki peserta. Nonaktifkan divisi jika tidak digunakan lagi.',
        'universities' => 'Institusi pendidikan tidak dapat dihapus karena masih digunakan. Nonaktifkan saja agar data lama tetap aman.',
        'study-programs' => 'Program studi/jurusan tidak dapat dihapus karena masih digunakan oleh peserta. Nonaktifkan saja agar data lama tetap aman.',
    ];

    private const DELETED = [
        'intern-programs' => 'Program magang berhasil dihapus.',
        'divisions' => 'Divisi berhasil dihapus.',
        'universities' => 'Institusi pendidikan berhasil dihapus.',
        'study-programs' => 'Program studi/jurusan berhasil dihapus.',
    ];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    /**
     * One record of each master data type, used by nothing yet. The
     * university has no study program, so only interns can keep it in use.
     *
     * @return array<string, array{0: Model, 1: string}>
     */
    private function masterData(): array
    {
        $university = University::factory()->create();

        return [
            'intern-programs' => [InternProgram::factory()->create(), 'intern_program_id'],
            'divisions' => [Division::factory()->create(), 'division_id'],
            'universities' => [$university, 'university_id'],
            'study-programs' => [StudyProgram::factory()->create(), 'study_program_id'],
        ];
    }

    /**
     * An intern that uses [$record] through [$column] and nothing else of the
     * other master records, so only that reference keeps it in use.
     */
    private function internUsing(Model $record, string $column): Intern
    {
        $attributes = [$column => $record->getKey()];

        if ($column !== 'study_program_id') {
            $attributes['study_program_id'] = null;
        }

        return Intern::factory()->create($attributes);
    }

    private function deleteRoute(string $type, Model $record): string
    {
        return route("admin.{$type}.destroy", $record->getKey());
    }

    public function test_master_data_used_only_by_archived_interns_cannot_be_deleted(): void
    {
        foreach ($this->masterData() as $type => [$record, $column]) {
            $intern = $this->internUsing($record, $column);
            $intern->delete();

            $this->actingAs($this->admin)
                ->delete($this->deleteRoute($type, $record))
                ->assertRedirect(route("admin.{$type}.index"))
                ->assertSessionHas('error', self::REFUSED[$type]);

            $this->assertModelExists($record);
            $archived = Intern::withTrashed()->find($intern->id);
            $this->assertNotNull($archived, "The archived intern was removed with the {$type} record.");
            $this->assertTrue($archived->trashed());
            $this->assertSame($record->getKey(), $archived->{$column}, "The archived intern lost its {$type} reference.");
        }
    }

    public function test_master_data_used_by_current_interns_still_cannot_be_deleted(): void
    {
        foreach ($this->masterData() as $type => [$record, $column]) {
            $intern = $this->internUsing($record, $column);

            $this->actingAs($this->admin)
                ->delete($this->deleteRoute($type, $record))
                ->assertRedirect(route("admin.{$type}.index"))
                ->assertSessionHas('error', self::REFUSED[$type]);

            $this->assertModelExists($record);
            $this->assertSame($record->getKey(), $intern->fresh()->{$column});
        }
    }

    public function test_unused_master_data_can_still_be_deleted(): void
    {
        foreach ($this->masterData() as $type => [$record]) {
            $this->actingAs($this->admin)
                ->delete($this->deleteRoute($type, $record))
                ->assertRedirect(route("admin.{$type}.index"))
                ->assertSessionHas('status', self::DELETED[$type]);

            $this->assertModelMissing($record);
        }
    }

    public function test_a_university_with_study_programs_still_cannot_be_deleted(): void
    {
        $university = University::factory()->create();
        StudyProgram::factory()->create(['university_id' => $university->id]);

        $this->actingAs($this->admin)
            ->delete($this->deleteRoute('universities', $university))
            ->assertSessionHas('error', self::REFUSED['universities']);

        $this->assertModelExists($university);
    }

    /**
     * The visible participant count still leaves archived interns out; the
     * count including them only decides whether the delete button is enabled.
     */
    public function test_listings_keep_the_visible_count_and_add_the_count_including_archived(): void
    {
        $program = InternProgram::factory()->create(['name' => 'A Program']);
        $archivedOnlyProgram = InternProgram::factory()->create(['name' => 'B Program']);
        $division = Division::factory()->create(['name' => 'A Divisi']);
        $archivedOnlyDivision = Division::factory()->create(['name' => 'B Divisi']);
        $university = University::factory()->create(['name' => 'Universitas Uji Hitung']);
        $studyProgram = StudyProgram::factory()->create([
            'university_id' => $university->id,
            'name' => 'Prodi Uji Hitung',
        ]);

        $current = [
            'intern_program_id' => $program->id,
            'division_id' => $division->id,
            'university_id' => $university->id,
            'study_program_id' => $studyProgram->id,
        ];
        Intern::factory()->create($current);
        Intern::factory()->create($current)->delete();
        Intern::factory()->create([
            ...$current,
            'intern_program_id' => $archivedOnlyProgram->id,
            'division_id' => $archivedOnlyDivision->id,
        ])->delete();

        $this->actingAs($this->admin)->get(route('admin.intern-programs.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('programs.0.name', 'A Program')
                ->where('programs.0.interns_count', 1)
                ->where('programs.0.all_interns_count', 2)
                ->where('programs.1.name', 'B Program')
                ->where('programs.1.interns_count', 0)
                ->where('programs.1.all_interns_count', 1));

        $this->actingAs($this->admin)->get(route('admin.divisions.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('divisions.0.name', 'A Divisi')
                ->where('divisions.0.interns_count', 1)
                ->where('divisions.0.all_interns_count', 2)
                ->where('divisions.1.name', 'B Divisi')
                ->where('divisions.1.interns_count', 0)
                ->where('divisions.1.all_interns_count', 1));

        $this->actingAs($this->admin)->get(route('admin.universities.index', ['search' => 'Uji Hitung']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('universities.data', 1)
                ->where('universities.data.0.interns_count', 1)
                ->where('universities.data.0.all_interns_count', 3)
                ->where('universities.data.0.study_programs_count', 1));

        $this->actingAs($this->admin)->get(route('admin.study-programs.index', ['search' => 'Uji Hitung']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('studyPrograms.data', 1)
                ->where('studyPrograms.data.0.interns_count', 1)
                ->where('studyPrograms.data.0.all_interns_count', 3));
    }
}
