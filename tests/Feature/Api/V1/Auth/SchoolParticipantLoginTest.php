<?php

namespace Tests\Feature\Api\V1\Auth;

use App\Models\Division;
use App\Models\Intern;
use App\Models\InternProgram;
use App\Models\StudyProgram;
use App\Models\University;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * AURA Mobile login for university interns and school students. The login
 * identity is still the institution plus the identifier in the `nim` field
 * (a NIM, or a NISN with its leading zeros), checked exactly as before: the
 * same generic answer for wrong credentials, the same progressive lockout per
 * identity, and the same refusal once the internship has ended or the
 * participant is archived.
 */
class SchoolParticipantLoginTest extends TestCase
{
    use RefreshDatabase;

    private const WRONG = 'Informasi login yang Anda masukkan tidak sesuai. Silakan periksa kembali.';

    private const ENDED = 'Masa magang Anda telah berakhir.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeTime();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function participant(University $institution, string $identifier, array $attributes = [], string $password = 'password'): Intern
    {
        return Intern::factory()->create([
            'university_id' => $institution->id,
            'study_program_id' => StudyProgram::factory()->create(['university_id' => $institution->id])->id,
            'user_id' => User::factory()->create(['role' => 'intern', 'nik' => null, 'password' => $password])->id,
            'nim' => $identifier,
            'start_date' => now()->subDays(10),
            'end_date' => now()->addMonth(),
            ...$attributes,
        ]);
    }

    private function login(University $institution, string $identifier, string $password): TestResponse
    {
        return $this->postJson('/api/v1/auth/login', [
            'university_id' => $institution->id,
            'nim' => $identifier,
            'password' => $password,
        ]);
    }

    private function refused(University $institution, string $identifier, string $password, string $message): void
    {
        $this->login($institution, $identifier, $password)
            ->assertUnprocessable()
            ->assertExactJson(['message' => $message, 'errors' => ['nim' => [$message]]]);
    }

    public function test_a_university_intern_still_signs_in_with_the_nim(): void
    {
        $university = University::factory()->create();
        $intern = $this->participant($university, '21/473857/PA/20504');

        $this->login($university, '21/473857/PA/20504', 'password')
            ->assertOk()
            ->assertJsonStructure(['token', 'token_type', 'user'])
            ->assertJsonPath('user.id', $intern->user_id)
            ->assertJsonPath('user.intern.nim', '21/473857/PA/20504');

        $this->refused($university, '21/473857/PA/20504', 'salah', self::WRONG);
    }

    public function test_a_school_student_signs_in_with_a_leading_zero_nisn(): void
    {
        $school = University::factory()->school()->create();
        $student = $this->participant($school, '0012345678');

        $this->login($school, '0012345678', 'password')
            ->assertOk()
            ->assertJsonPath('user.id', $student->user_id)
            ->assertJsonPath('user.intern.nim', '0012345678');

        // The leading zeros are part of the identifier.
        $this->refused($school, '12345678', 'password', self::WRONG);
    }

    public function test_the_same_nisn_at_two_schools_belongs_to_two_accounts(): void
    {
        $school = University::factory()->school()->create();
        $otherSchool = University::factory()->school()->create();
        $student = $this->participant($school, '0012345678', [], 'sandi-satu');
        $otherStudent = $this->participant($otherSchool, '0012345678', [], 'sandi-dua');

        $this->login($school, '0012345678', 'sandi-satu')->assertOk()->assertJsonPath('user.id', $student->user_id);
        $this->login($otherSchool, '0012345678', 'sandi-dua')->assertOk()->assertJsonPath('user.id', $otherStudent->user_id);
        $this->refused($school, '0012345678', 'sandi-dua', self::WRONG);
    }

    public function test_a_school_students_failures_lock_only_that_school_and_nisn(): void
    {
        $school = University::factory()->school()->create();
        $otherSchool = University::factory()->school()->create();
        $student = $this->participant($school, '0012345678');
        $this->participant($otherSchool, '0012345678');

        $cooldown = 'Terlalu banyak percobaan login yang gagal. Silakan coba lagi dalam 30 detik.';

        $this->refused($school, '0012345678', 'salah', self::WRONG);
        $this->refused($school, '0012345678', 'salah', self::WRONG);
        $this->refused($school, '0012345678', 'salah', $cooldown);
        $this->refused($school, '0012345678', 'password', $cooldown);

        // Another school's student with the same NISN is not locked.
        $this->login($otherSchool, '0012345678', 'password')->assertOk();

        $this->travel(31)->seconds();
        $this->login($school, '0012345678', 'password')->assertOk()->assertJsonPath('user.id', $student->user_id);
    }

    public function test_completed_and_archived_school_students_get_the_ended_answer(): void
    {
        $school = University::factory()->school()->create();
        $completed = $this->participant($school, '0011111111', ['start_date' => now()->subMonths(3), 'end_date' => now()->subDay()]);
        $archived = $this->participant($school, '0022222222', ['start_date' => now()->subMonths(3), 'end_date' => now()->subDay()]);
        $archived->delete();

        foreach ([$completed, $archived] as $student) {
            $this->login($school, $student->nim, 'password')
                ->assertForbidden()
                ->assertExactJson(['message' => self::ENDED]);
            $this->refused($school, $student->nim, 'salah', self::WRONG);
            $this->assertSame(0, $student->user->tokens()->count());
        }
    }

    public function test_an_unknown_nisn_gets_the_generic_answer(): void
    {
        $school = University::factory()->school()->create();
        $this->participant($school, '0012345678');

        $this->refused($school, '0099999999', 'password', self::WRONG);
    }

    public function test_a_student_registered_in_the_form_signs_in_with_the_nisn(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $school = University::factory()->school()->create();
        $major = StudyProgram::factory()->create(['university_id' => $school->id]);

        $this->actingAs($admin)->post(route('admin.interns.store'), [
            'name' => 'Siswa Baru',
            'password' => 'rahasia',
            'password_confirmation' => 'rahasia',
            'intern_program_id' => (string) InternProgram::factory()->create()->id,
            'university_id' => $school->id,
            'study_program_id' => $major->id,
            'division_id' => Division::factory()->create()->id,
            'nim' => '0001234567',
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->post('/logout');

        $this->login($school, '0001234567', 'rahasia')
            ->assertOk()
            ->assertJsonPath('user.name', 'Siswa Baru')
            ->assertJsonPath('user.intern.nim', '0001234567');
    }
}
