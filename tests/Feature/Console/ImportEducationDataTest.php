<?php

namespace Tests\Feature\Console;

use App\Models\Intern;
use App\Models\StudyProgram;
use App\Models\University;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

/**
 * data:import-education --fresh deletes every university and study program
 * before importing, so it is refused while any intern exists (archived
 * interns included); without --fresh the import only adds missing records.
 */
class ImportEducationDataTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, bool>  $options
     */
    private function import(array $options = []): PendingCommand
    {
        return $this->artisan('data:import-education', [
            '--universities' => 'tests/Fixtures/education/perguruan-tinggi.csv',
            '--study-programs' => 'tests/Fixtures/education/program-studi.csv',
            ...$options,
        ]);
    }

    private function assertNothingChangedFor(Intern $intern, int $universities, int $studyPrograms): void
    {
        $this->assertSame($universities, University::query()->count());
        $this->assertSame($studyPrograms, StudyProgram::query()->count());
        $this->assertFalse(University::query()->where('name', 'Universitas Fixture Satu')->exists());

        $kept = Intern::withTrashed()->find($intern->id);
        $this->assertNotNull($kept);
        $this->assertSame($intern->university_id, $kept->university_id);
        $this->assertSame($intern->study_program_id, $kept->study_program_id);
        $this->assertModelExists(University::find($intern->university_id));
        $this->assertModelExists(StudyProgram::find($intern->study_program_id));
    }

    public function test_fresh_import_is_refused_while_an_archived_intern_exists(): void
    {
        $intern = Intern::factory()->create();
        $intern->delete();
        $universities = University::query()->count();
        $studyPrograms = StudyProgram::query()->count();

        $this->import(['--fresh' => true])
            ->expectsOutputToContain('Refusing to run with --fresh: 1 intern record(s) exist, archived interns included.')
            ->assertFailed();

        $this->assertNothingChangedFor($intern, $universities, $studyPrograms);
    }

    public function test_fresh_import_is_refused_while_a_current_intern_exists(): void
    {
        $intern = Intern::factory()->create();
        $universities = University::query()->count();
        $studyPrograms = StudyProgram::query()->count();

        $this->import(['--fresh' => true])
            ->expectsOutputToContain('Refusing to run with --fresh')
            ->assertFailed();

        $this->assertNothingChangedFor($intern, $universities, $studyPrograms);
    }

    public function test_fresh_import_still_replaces_the_master_data_when_there_are_no_interns(): void
    {
        $old = University::factory()->create(['name' => 'Universitas Lama']);
        StudyProgram::factory()->create(['university_id' => $old->id, 'name' => 'Prodi Lama']);

        $this->import(['--fresh' => true])->assertSuccessful();

        $this->assertModelMissing($old);
        $this->assertFalse(StudyProgram::query()->where('name', 'Prodi Lama')->exists());
        $this->assertEqualsCanonicalizing(
            ['Universitas Fixture Satu', 'Politeknik Fixture Dua'],
            University::query()->pluck('name')->all()
        );
        $this->assertSame(2, StudyProgram::query()->count());
    }

    public function test_import_without_fresh_still_adds_missing_records_while_interns_exist(): void
    {
        $intern = Intern::factory()->create();
        $intern->delete();
        $universities = University::query()->count();

        $this->import()->assertSuccessful();

        $this->assertSame($universities + 2, University::query()->count());
        $this->assertTrue(StudyProgram::query()->where('name', 'Teknik Informatika')->exists());
        $this->assertModelExists(University::find($intern->university_id));
    }
}
