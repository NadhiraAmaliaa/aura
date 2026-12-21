<?php

namespace Tests\Feature\Api\V1\Auth;

use App\Models\Division;
use App\Models\Intern;
use App\Models\InternProgram;
use App\Models\StudyProgram;
use App\Models\University;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Create an active intern user wired to named master-data records and
     * return both the user and its intern profile.
     *
     * @return array{0: User, 1: Intern}
     */
    private function activeInternUser(array $userAttributes = []): array
    {
        $university = University::factory()->create(['name' => 'Universitas Negeri Yogyakarta']);
        $studyProgram = StudyProgram::factory()->create([
            'university_id' => $university->id,
            'name' => 'Pendidikan Teknik Informatika',
        ]);
        $division = Division::factory()->create(['name' => 'Pengembangan Aplikasi']);
        $program = InternProgram::factory()->create(['name' => 'Magang Merdeka Berbasis Kampus']);

        $user = User::factory()->create(array_merge([
            'role' => 'intern',
            'nik' => null,
            'name' => 'Nadhira Amalia',
            'email' => 'nadhira.amalia@student.uny.ac.id',
        ], $userAttributes));

        $intern = Intern::factory()->create([
            'user_id' => $user->id,
            'university_id' => $university->id,
            'study_program_id' => $studyProgram->id,
            'division_id' => $division->id,
            'intern_program_id' => $program->id,
            'nim' => '203040044',
            'phone' => '0812-3456-7890',
            'start_date' => '2025-02-12',
            'end_date' => '2025-08-15',
            'status' => Intern::STATUS_ACTIVE,
        ]);

        return [$user->fresh(), $intern];
    }

    public function test_me_returns_expanded_intern_profile(): void
    {
        [$user] = $this->activeInternUser();
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.name', 'Nadhira Amalia')
            ->assertJsonPath('data.email', 'nadhira.amalia@student.uny.ac.id')
            ->assertJsonPath('data.intern.nim', '203040044')
            ->assertJsonPath('data.intern.phone', '0812-3456-7890')
            ->assertJsonPath('data.intern.university', 'Universitas Negeri Yogyakarta')
            ->assertJsonPath('data.intern.major', 'Pendidikan Teknik Informatika')
            ->assertJsonPath('data.intern.program', 'Magang Merdeka Berbasis Kampus')
            ->assertJsonPath('data.intern.division', 'Pengembangan Aplikasi')
            ->assertJsonPath('data.intern.start_date', '2025-02-12')
            ->assertJsonPath('data.intern.end_date', '2025-08-15');
    }

    public function test_me_adds_the_institution_type_and_keeps_every_other_field(): void
    {
        [$user] = $this->activeInternUser();
        Sanctum::actingAs($user);

        $data = $this->getJson('/api/v1/auth/me')->assertOk()->json('data');

        $this->assertSame(['id', 'name', 'email', 'avatar_url', 'role', 'is_active', 'intern'], array_keys($data));
        // The institution's labels come last, after every earlier field.
        $this->assertSame([
            'id', 'nim', 'phone', 'status', 'university', 'institution_type', 'major',
            'program', 'division', 'start_date', 'end_date', 'division_id',
            'identifier_label', 'uses_study_program', 'study_program_label',
        ], array_keys($data['intern']));
        $this->assertSame(University::TYPE_PERGURUAN_TINGGI, $data['intern']['institution_type']);
        $this->assertSame('NIM', $data['intern']['identifier_label']);
        $this->assertTrue($data['intern']['uses_study_program']);
        $this->assertSame('Program Studi', $data['intern']['study_program_label']);
    }

    public function test_a_school_students_profile_and_login_report_the_institution_type(): void
    {
        $school = University::factory()->school()->create(['name' => 'SMK Negeri Profil']);
        $user = User::factory()->create(['role' => 'intern', 'nik' => null]);
        Intern::factory()->create([
            'user_id' => $user->id,
            'university_id' => $school->id,
            'study_program_id' => StudyProgram::factory()->create(['university_id' => $school->id, 'name' => 'Akuntansi'])->id,
            'nim' => '0012345678',
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
        ]);

        $this->postJson('/api/v1/auth/login', ['university_id' => $school->id, 'nim' => '0012345678', 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('user.intern.nim', '0012345678')
            ->assertJsonPath('user.intern.university', 'SMK Negeri Profil')
            ->assertJsonPath('user.intern.institution_type', University::TYPE_SEKOLAH)
            ->assertJsonPath('user.intern.major', 'Akuntansi');

        Sanctum::actingAs($user->fresh());

        $this->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.intern.institution_type', University::TYPE_SEKOLAH);
    }

    public function test_me_falls_back_to_legacy_free_text_columns(): void
    {
        $user = User::factory()->create(['role' => 'intern', 'nik' => null]);
        Intern::factory()->create([
            'user_id' => $user->id,
            'university_id' => null,
            'study_program_id' => null,
            'division_id' => null,
            'university' => 'Kampus Lama',
            'major' => 'Teknik Lama',
            'division' => 'Divisi Lama',
        ]);
        Sanctum::actingAs($user->fresh());

        $this->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.intern.university', 'Kampus Lama')
            ->assertJsonPath('data.intern.institution_type', null)
            ->assertJsonPath('data.intern.major', 'Teknik Lama')
            ->assertJsonPath('data.intern.division', 'Divisi Lama');
    }

    public function test_update_contact_requires_authentication(): void
    {
        $this->patchJson('/api/v1/auth/profile/contact', [
            'email' => 'x@example.com',
        ])->assertUnauthorized();
    }

    public function test_update_contact_updates_email_and_phone(): void
    {
        [$user, $intern] = $this->activeInternUser();
        Sanctum::actingAs($user);

        $this->patchJson('/api/v1/auth/profile/contact', [
            'email' => 'baru@student.uny.ac.id',
            'phone' => '0899-0000-1111',
        ])
            ->assertOk()
            ->assertJsonPath('data.email', 'baru@student.uny.ac.id')
            ->assertJsonPath('data.intern.phone', '0899-0000-1111');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'email' => 'baru@student.uny.ac.id',
        ]);
        $this->assertDatabaseHas('interns', [
            'id' => $intern->id,
            'phone' => '0899-0000-1111',
        ]);
    }

    public function test_update_contact_rejects_duplicate_email(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);
        [$user] = $this->activeInternUser();
        Sanctum::actingAs($user);

        $this->patchJson('/api/v1/auth/profile/contact', [
            'email' => 'taken@example.com',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    public function test_update_contact_allows_keeping_own_email(): void
    {
        [$user] = $this->activeInternUser();
        Sanctum::actingAs($user);

        $this->patchJson('/api/v1/auth/profile/contact', [
            'email' => 'nadhira.amalia@student.uny.ac.id',
            'phone' => '0812-0000-0000',
        ])->assertOk();
    }

    public function test_update_password_requires_authentication(): void
    {
        $this->putJson('/api/v1/auth/password', [
            'current_password' => 'secret',
            'password' => 'newsecret',
            'password_confirmation' => 'newsecret',
        ])->assertUnauthorized();
    }

    public function test_update_password_changes_the_password(): void
    {
        [$user] = $this->activeInternUser(['password' => Hash::make('old-password')]);
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/auth/password', [
            'current_password' => 'old-password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertOk();

        $this->assertTrue(Hash::check('new-password', $user->fresh()->password));
    }

    public function test_update_password_rejects_wrong_current_password(): void
    {
        [$user] = $this->activeInternUser(['password' => Hash::make('old-password')]);
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/auth/password', [
            'current_password' => 'wrong-password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');

        $this->assertTrue(Hash::check('old-password', $user->fresh()->password));
    }

    public function test_update_password_requires_confirmation(): void
    {
        [$user] = $this->activeInternUser(['password' => Hash::make('old-password')]);
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/auth/password', [
            'current_password' => 'old-password',
            'password' => 'new-password',
            'password_confirmation' => 'mismatch',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');
    }

    public function test_update_avatar_requires_authentication(): void
    {
        Storage::fake('public');

        $this->postJson('/api/v1/auth/profile/photo', [
            'photo' => UploadedFile::fake()->image('avatar.jpg'),
        ])->assertUnauthorized();
    }

    public function test_update_avatar_stores_the_photo_and_returns_its_url(): void
    {
        $disk = Storage::fake('public');
        [$user] = $this->activeInternUser();
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v1/auth/profile/photo', [
            'photo' => UploadedFile::fake()->image('avatar.jpg'),
        ])->assertOk();

        $avatarUrl = $response->json('data.avatar_url');
        $this->assertNotNull($avatarUrl);
        // The API returns a host-relative path so the mobile client can resolve
        // it against its own configured host; it must not embed an absolute URL.
        $this->assertStringStartsWith('/', $avatarUrl);
        $this->assertStringContainsString('/storage/', $avatarUrl);

        $path = $user->fresh()->avatar_path;
        $this->assertNotNull($path);
        $disk->assertExists($path);
    }

    public function test_update_avatar_replaces_the_previous_photo(): void
    {
        $disk = Storage::fake('public');
        [$user] = $this->activeInternUser();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/auth/profile/photo', [
            'photo' => UploadedFile::fake()->image('first.jpg'),
        ])->assertOk();
        $firstPath = $user->fresh()->avatar_path;

        $this->postJson('/api/v1/auth/profile/photo', [
            'photo' => UploadedFile::fake()->image('second.jpg'),
        ])->assertOk();
        $secondPath = $user->fresh()->avatar_path;

        $this->assertNotSame($firstPath, $secondPath);
        $disk->assertMissing($firstPath);
        $disk->assertExists($secondPath);
    }

    public function test_update_avatar_rejects_non_image_files(): void
    {
        Storage::fake('public');
        [$user] = $this->activeInternUser();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/auth/profile/photo', [
            'photo' => UploadedFile::fake()->create('document.pdf', 100, 'application/pdf'),
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('photo');
    }

    public function test_update_avatar_rejects_files_over_five_megabytes(): void
    {
        Storage::fake('public');
        [$user] = $this->activeInternUser();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/auth/profile/photo', [
            'photo' => UploadedFile::fake()->image('big.jpg')->size(5121),
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('photo');
    }

    public function test_delete_avatar_removes_the_photo(): void
    {
        $disk = Storage::fake('public');
        [$user] = $this->activeInternUser();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/auth/profile/photo', [
            'photo' => UploadedFile::fake()->image('avatar.jpg'),
        ])->assertOk();
        $path = $user->fresh()->avatar_path;

        $this->deleteJson('/api/v1/auth/profile/photo')
            ->assertOk()
            ->assertJsonPath('data.avatar_url', null);

        $this->assertNull($user->fresh()->avatar_path);
        $disk->assertMissing($path);
    }
}
