<?php

namespace Tests\Feature\Admin;

use App\Models\Division;
use App\Models\Intern;
use App\Models\InternProgram;
use App\Models\StudyProgram;
use App\Models\University;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * One participant form for university interns and school students: the
 * selected institution's type decides whether the identifier is a NIM (any
 * characters, at most 50) or a NISN (exactly 10 digits, leading zeros kept).
 * The identifier is unique within the institution, archived interns included,
 * and the study program must belong to the selected institution.
 */
class InternIdentifierTest extends TestCase
{
    use RefreshDatabase;

    private const NISN_DIGITS = 'NISN harus terdiri dari tepat 10 digit angka.';

    private User $admin;

    private InternProgram $program;

    private Division $division;

    private University $university;

    private StudyProgram $studyProgram;

    private University $school;

    private StudyProgram $major;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->program = InternProgram::factory()->create();
        $this->division = Division::factory()->create();
        $this->university = University::factory()->create(['name' => 'Universitas Identitas']);
        $this->studyProgram = StudyProgram::factory()->create(['university_id' => $this->university->id, 'name' => 'Agroteknologi']);
        $this->school = University::factory()->school()->create(['name' => 'SMK Identitas']);
        $this->major = StudyProgram::factory()->create(['university_id' => $this->school->id, 'name' => 'Akuntansi', 'level' => 'SMK']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(University $institution, StudyProgram $program, array $overrides = []): array
    {
        return [
            'name' => 'Peserta Uji',
            'password' => 'rahasia',
            'password_confirmation' => 'rahasia',
            'intern_program_id' => (string) $this->program->id,
            'university_id' => $institution->id,
            'study_program_id' => $program->id,
            'division_id' => $this->division->id,
            'nim' => $institution->isSchool() ? '0012345678' : 'A11.2020.12345',
            'start_date' => '2026-12-01',
            'end_date' => '2027-02-26',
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

    private function internAt(University $institution, StudyProgram $program, string $identifier): Intern
    {
        return Intern::factory()->create([
            'university_id' => $institution->id,
            'study_program_id' => $program->id,
            'nim' => $identifier,
        ]);
    }

    public function test_a_university_intern_keeps_the_nim_rules(): void
    {
        $nims = ['21/473857/PA/20504', 'A11.2020.12345', 'nim-dengan_simbol#1', '12345', str_repeat('N', 50)];

        foreach ($nims as $nim) {
            $this->store($this->payload($this->university, $this->studyProgram, ['nim' => $nim]))
                ->assertRedirect(route('admin.interns.index'))
                ->assertSessionHasNoErrors();

            $this->assertDatabaseHas('interns', ['university_id' => $this->university->id, 'nim' => $nim]);
        }

        $this->store($this->payload($this->university, $this->studyProgram, ['nim' => str_repeat('N', 51)]))
            ->assertSessionHasErrors('nim');
        $this->store($this->payload($this->university, $this->studyProgram, ['nim' => '']))
            ->assertSessionHasErrors(['nim' => 'The NIM field is required.']);

        $this->assertSame(count($nims), Intern::query()->count());
    }

    public function test_a_school_student_needs_a_ten_digit_nisn_and_keeps_its_leading_zeros(): void
    {
        $this->store($this->payload($this->school, $this->major, ['nim' => '0012345678']))
            ->assertRedirect(route('admin.interns.index'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Peserta magang berhasil ditambahkan.');

        $student = Intern::query()->where('university_id', $this->school->id)->sole();
        $this->assertSame('0012345678', $student->nim);
        $this->assertSame('0012345678', $student->fresh()->nim);
        $this->assertSame('intern', $student->user->role);

        foreach (['123456789', '12345678901', '12345abcde', '12345 6789', '12345-6789', '１２３４５６７８９０'] as $invalid) {
            $this->store($this->payload($this->school, $this->major, ['nim' => $invalid]))
                ->assertSessionHasErrors(['nim' => self::NISN_DIGITS]);
        }

        $this->store($this->payload($this->school, $this->major, ['nim' => '']))
            ->assertSessionHasErrors(['nim' => 'The NISN field is required.']);

        $this->assertSame(1, Intern::query()->count());
    }

    public function test_the_identifier_is_unique_within_the_institution_archived_interns_included(): void
    {
        $this->internAt($this->university, $this->studyProgram, '21/473857/PA/20504')->delete();
        $this->internAt($this->school, $this->major, '0012345678')->delete();

        $this->store($this->payload($this->university, $this->studyProgram, ['nim' => '21/473857/PA/20504']))
            ->assertSessionHasErrors(['nim' => 'NIM tersebut sudah terdaftar pada institusi pendidikan yang dipilih.']);
        $this->store($this->payload($this->school, $this->major, ['nim' => '0012345678']))
            ->assertSessionHasErrors(['nim' => 'NISN tersebut sudah terdaftar pada institusi pendidikan yang dipilih.']);

        // The same identifier at another institution is a different person.
        $otherUniversity = University::factory()->create();
        $otherProgram = StudyProgram::factory()->create(['university_id' => $otherUniversity->id]);
        $otherSchool = University::factory()->school()->create();
        $otherMajor = StudyProgram::factory()->create(['university_id' => $otherSchool->id]);

        $this->store($this->payload($otherUniversity, $otherProgram, ['nim' => '21/473857/PA/20504']))
            ->assertSessionHasNoErrors();
        $this->store($this->payload($otherSchool, $otherMajor, ['nim' => '0012345678']))
            ->assertSessionHasNoErrors();

        $this->assertSame(2, Intern::query()->count());
        $this->assertSame(4, Intern::withTrashed()->count());
    }

    public function test_an_update_follows_the_selected_institution(): void
    {
        $student = $this->internAt($this->school, $this->major, '0012345678');
        $intern = $this->internAt($this->university, $this->studyProgram, 'A11.2020.12345');

        // Saving without changes keeps the student's own NISN valid.
        $this->update($student, $this->payload($this->school, $this->major, ['password' => '', 'password_confirmation' => '']))
            ->assertSessionHasNoErrors();
        $this->assertSame('0012345678', $student->fresh()->nim);

        // Moving a university intern to a school needs a NISN.
        $this->update($intern, $this->payload($this->school, $this->major, ['nim' => 'A11.2020.12345']))
            ->assertSessionHasErrors(['nim' => self::NISN_DIGITS]);
        $this->update($intern, $this->payload($this->school, $this->major, ['nim' => '0012345678']))
            ->assertSessionHasErrors(['nim' => 'NISN tersebut sudah terdaftar pada institusi pendidikan yang dipilih.']);
        $this->update($intern, $this->payload($this->school, $this->major, ['nim' => '0098765432']))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('interns', [
            'id' => $intern->id,
            'university_id' => $this->school->id,
            'study_program_id' => $this->major->id,
            'nim' => '0098765432',
        ]);

        // And back to a university, where any NIM is accepted again.
        $this->update($intern, $this->payload($this->university, $this->studyProgram, ['nim' => '21/473857/PA/20504']))
            ->assertSessionHasNoErrors();
        $this->assertSame('21/473857/PA/20504', $intern->fresh()->nim);
    }

    public function test_the_study_program_must_belong_to_the_selected_institution(): void
    {
        $this->store($this->payload($this->school, $this->studyProgram))
            ->assertSessionHasErrors(['study_program_id' => 'Jurusan tidak valid untuk institusi pendidikan yang dipilih.']);
        $this->store($this->payload($this->university, $this->major))
            ->assertSessionHasErrors(['study_program_id' => 'Program studi tidak valid untuk institusi pendidikan yang dipilih.']);

        $this->assertSame(0, Intern::query()->count());

        $intern = $this->internAt($this->university, $this->studyProgram, 'A11.2020.12345');

        $this->update($intern, $this->payload($this->university, $this->major))
            ->assertSessionHasErrors(['study_program_id' => 'Program studi tidak valid untuk institusi pendidikan yang dipilih.']);
        $this->update($intern, $this->payload($this->school, $this->studyProgram, ['nim' => '0012345678']))
            ->assertSessionHasErrors(['study_program_id' => 'Jurusan tidak valid untuk institusi pendidikan yang dipilih.']);

        $this->assertSame($this->studyProgram->id, $intern->fresh()->study_program_id);
        $this->assertSame($this->university->id, $intern->fresh()->university_id);
    }

    public function test_without_an_institution_the_messages_use_the_generic_identifier_name(): void
    {
        $this->store($this->payload($this->school, $this->major, ['university_id' => '', 'nim' => '', 'study_program_id' => '']))
            ->assertSessionHasErrors([
                'university_id' => 'The institusi pendidikan field is required.',
                'nim' => 'The Nomor Identitas field is required.',
                'study_program_id' => 'The program studi/jurusan field is required.',
            ]);

        $this->assertSame(0, Intern::query()->count());
    }

    public function test_the_edit_page_carries_the_institution_type(): void
    {
        $student = $this->internAt($this->school, $this->major, '0012345678');

        $this->actingAs($this->admin)
            ->get(route('admin.interns.edit', $student))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/Interns/Edit')
                ->where('intern.nim', '0012345678')
                ->where('intern.university_ref.institution_type', University::TYPE_SEKOLAH));
    }
}
