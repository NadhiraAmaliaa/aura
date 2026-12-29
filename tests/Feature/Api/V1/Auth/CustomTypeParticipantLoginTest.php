<?php

namespace Tests\Feature\Api\V1\Auth;

use App\Models\Division;
use App\Models\InstitutionType;
use App\Models\Intern;
use App\Models\InternProgram;
use App\Models\University;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * AURA Mobile login for participants at institutions of an
 * administrator-made type (Jenis Institusi). Signing in is unchanged: the
 * institution plus the identifier in the `nim` field, as registered (letters
 * and leading zeros included), the same generic answer for wrong
 * credentials, the same lockout per institution + identifier and the same
 * refusal once the internship has ended. Only the field's name in the
 * validation messages is generic: "Nomor Identitas".
 */
class CustomTypeParticipantLoginTest extends TestCase
{
    use RefreshDatabase;

    private const WRONG = 'Informasi login yang Anda masukkan tidak sesuai. Silakan periksa kembali.';

    private const ENDED = 'Masa magang Anda telah berakhir.';

    private InstitutionType $type;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeTime();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->type = InstitutionType::factory()->create(['name' => 'Pekerja Casual', 'identifier_label' => 'Nomor Pekerja']);
    }

    private function institution(): University
    {
        return University::factory()->ofType($this->type)->create();
    }

    private function participant(University $institution, string $identifier, array $attributes = [], string $password = 'password'): Intern
    {
        return Intern::factory()->create([
            'university_id' => $institution->id,
            'study_program_id' => null,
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

    public function test_a_participant_signs_in_with_the_identifier_as_registered(): void
    {
        $institution = $this->institution();
        $participant = $this->participant($institution, '00123A');

        $this->login($institution, '00123A', 'password')
            ->assertOk()
            ->assertJsonStructure(['token', 'token_type', 'user'])
            ->assertJsonPath('user.id', $participant->user_id)
            ->assertJsonPath('user.intern.nim', '00123A')
            ->assertJsonPath('user.intern.institution_type', 'pekerja_casual')
            ->assertJsonPath('user.intern.major', null);

        // The leading zeros are part of the identifier.
        $this->refused($institution, '123A', 'password', self::WRONG);
        $this->refused($institution, '00123A', 'salah', self::WRONG);
    }

    public function test_failures_lock_only_that_institution_and_identifier(): void
    {
        $institution = $this->institution();
        $otherInstitution = $this->institution();
        $participant = $this->participant($institution, '00123A');
        $this->participant($otherInstitution, '00123A');

        $cooldown = 'Terlalu banyak percobaan login yang gagal. Silakan coba lagi dalam 30 detik.';

        $this->refused($institution, '00123A', 'salah', self::WRONG);
        $this->refused($institution, '00123A', 'salah', self::WRONG);
        $this->refused($institution, '00123A', 'salah', $cooldown);
        $this->refused($institution, '00123A', 'password', $cooldown);

        $this->login($otherInstitution, '00123A', 'password')->assertOk();

        $this->travel(31)->seconds();
        $this->login($institution, '00123A', 'password')->assertOk()->assertJsonPath('user.id', $participant->user_id);
    }

    public function test_completed_and_archived_participants_get_the_ended_answer(): void
    {
        $institution = $this->institution();
        $completed = $this->participant($institution, 'SELESAI-1', ['start_date' => now()->subMonths(3), 'end_date' => now()->subDay()]);
        $archived = $this->participant($institution, 'ARSIP-1', ['start_date' => now()->subMonths(3), 'end_date' => now()->subDay()]);
        $archived->delete();

        foreach ([$completed, $archived] as $participant) {
            $this->login($institution, $participant->nim, 'password')
                ->assertForbidden()
                ->assertExactJson(['message' => self::ENDED]);
            $this->refused($institution, $participant->nim, 'salah', self::WRONG);
            $this->assertSame(0, $participant->user->tokens()->count());
        }
    }

    public function test_a_participant_registered_in_the_form_signs_in(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $institution = $this->institution();

        $this->actingAs($admin)->post(route('admin.interns.store'), [
            'name' => 'Pekerja Baru',
            'password' => 'rahasia',
            'password_confirmation' => 'rahasia',
            'intern_program_id' => (string) InternProgram::factory()->create()->id,
            'university_id' => $institution->id,
            'division_id' => Division::factory()->create()->id,
            'nim' => '000777',
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->post('/logout');

        $this->login($institution, '000777', 'rahasia')
            ->assertOk()
            ->assertJsonPath('user.name', 'Pekerja Baru')
            ->assertJsonPath('user.intern.nim', '000777');
    }

    public function test_the_validation_messages_name_the_identifier_generically(): void
    {
        $this->postJson('/api/v1/auth/login', ['university_id' => $this->institution()->id, 'password' => 'password'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['nim' => 'The Nomor Identitas field is required.']);

        $this->postJson('/api/v1/auth/login', ['university_id' => $this->institution()->id, 'nim' => str_repeat('9', 51), 'password' => 'password'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['nim' => 'The Nomor Identitas field must not be greater than 50 characters.']);
    }
}
