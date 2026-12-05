<?php

namespace Tests\Feature\Console;

use App\Models\Intern;
use App\Models\StudyProgram;
use App\Models\University;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

/**
 * data:import-education --fresh deletes the Perguruan Tinggi institutions and
 * study programs before importing, so it is refused while any intern exists
 * (archived interns included); without --fresh the import only adds missing
 * records. Schools (Sekolah) and their majors are managed by administrators:
 * the import never deletes, reclassifies or feeds them.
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

    public function test_fresh_import_keeps_schools_and_their_majors(): void
    {
        $school = University::factory()->school()->create(['name' => 'SMK Negeri Impor']);
        $major = StudyProgram::factory()->create(['university_id' => $school->id, 'name' => 'Akuntansi', 'level' => 'SMK']);
        $old = University::factory()->create(['name' => 'Universitas Lama']);
        $oldProgram = StudyProgram::factory()->create(['university_id' => $old->id, 'name' => 'Prodi Lama']);
        // Programs without an institution came from the dataset and are
        // replaced as before.
        $orphan = StudyProgram::factory()->create(['university_id' => null, 'name' => 'Prodi Tanpa Institusi']);

        $this->import(['--fresh' => true])->assertSuccessful();

        $this->assertModelExists($school);
        $this->assertModelExists($major);
        $this->assertSame(University::TYPE_SEKOLAH, $school->fresh()->institution_type);
        $this->assertSame($school->id, $major->fresh()->university_id);

        $this->assertModelMissing($old);
        $this->assertModelMissing($oldProgram);
        $this->assertModelMissing($orphan);

        $this->assertEqualsCanonicalizing(
            ['Universitas Fixture Satu', 'Politeknik Fixture Dua'],
            University::query()->where('institution_type', University::TYPE_PERGURUAN_TINGGI)->pluck('name')->all()
        );
        $this->assertSame(3, StudyProgram::query()->count());
    }

    public function test_fresh_import_is_still_refused_while_a_school_student_exists(): void
    {
        $school = University::factory()->school()->create();
        $student = Intern::factory()->create(['university_id' => $school->id, 'nim' => '0012345678']);
        $student->delete();
        $universities = University::query()->count();
        $studyPrograms = StudyProgram::query()->count();

        $this->import(['--fresh' => true])
            ->expectsOutputToContain('Refusing to run with --fresh: 1 intern record(s) exist, archived interns included.')
            ->assertFailed();

        $this->assertNothingChangedFor($student, $universities, $studyPrograms);
        $this->assertSame(University::TYPE_SEKOLAH, $school->fresh()->institution_type);
    }

    public function test_a_school_named_like_a_dataset_university_is_never_changed_or_fed(): void
    {
        // A school administrators created with the same name as a dataset
        // university: names are unique, so the dataset row is skipped.
        $school = University::factory()->school()->create(['name' => 'Universitas Fixture Satu']);
        $major = StudyProgram::factory()->create(['university_id' => $school->id, 'name' => 'Multimedia', 'level' => 'SMK']);

        foreach ([[], ['--fresh' => true]] as $options) {
            $this->import($options)->assertSuccessful();

            $kept = $school->fresh();
            $this->assertSame(University::TYPE_SEKOLAH, $kept->institution_type);
            $this->assertNull($kept->lldikti);
            $this->assertSame(['Multimedia'], StudyProgram::query()->where('university_id', $school->id)->pluck('name')->all());
            $this->assertModelExists($major);

            // The dataset program of that name is kept without an institution.
            $this->assertTrue(StudyProgram::query()->whereNull('university_id')->where('name', 'Teknik Informatika')->exists());

            // The other dataset university is imported and linked as usual.
            $politeknik = University::query()->where('name', 'Politeknik Fixture Dua')->sole();
            $this->assertSame(University::TYPE_PERGURUAN_TINGGI, $politeknik->institution_type);
            $this->assertSame(['Akuntansi'], StudyProgram::query()->where('university_id', $politeknik->id)->pluck('name')->all());
        }
    }
}
