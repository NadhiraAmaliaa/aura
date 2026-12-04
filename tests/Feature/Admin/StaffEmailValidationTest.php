<?php

namespace Tests\Feature\Admin;

use App\Models\Division;
use App\Models\Intern;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Every staff account (administrator or Mentor) needs a valid email that no
 * other AURA account uses (staff or intern), so password recovery is never
 * ambiguous; an intern's email stays optional and is unique the same way in
 * AURA Mobile. Existing
 * accounts without an email keep signing in with their NIK; the email is only
 * asked for the next time the account is saved in User Management.
 */
class StaffEmailValidationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Division $division;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'email' => 'admin.utama@example.test']);
        $this->division = Division::factory()->create();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function newAccount(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Akun Baru',
            'email' => 'akun.baru@example.test',
            'nik' => '5001',
            'password' => 'abc',
            'password_confirmation' => 'abc',
            'role' => 'admin',
            'division_id' => null,
            'is_active' => true,
        ], $overrides);
    }

    /**
     * The payload the edit form submits for [$user].
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function editForm(User $user, array $overrides = []): array
    {
        return array_merge([
            'name' => $user->name,
            'email' => $user->email ?? '',
            'nik' => $user->nik,
            'password' => '',
            'password_confirmation' => '',
            'role' => $user->role,
            'division_id' => $user->division_id,
            'is_active' => true,
        ], $overrides);
    }

    public function test_an_administrator_now_needs_an_email_like_a_mentor(): void
    {
        foreach (['admin' => null, 'supervisor' => $this->division->id] as $role => $divisionId) {
            $this->actingAs($this->admin)
                ->post(route('admin.users.store'), $this->newAccount([
                    'email' => '', 'role' => $role, 'division_id' => $divisionId,
                ]))
                ->assertSessionHasErrors(['email' => 'Email wajib diisi.']);

            $this->actingAs($this->admin)
                ->post(route('admin.users.store'), $this->newAccount([
                    'email' => 'bukan-email', 'role' => $role, 'division_id' => $divisionId,
                ]))
                ->assertSessionHasErrors(['email' => 'Format email tidak valid.']);
        }

        $this->assertDatabaseMissing('users', ['nik' => '5001']);
    }

    public function test_staff_accounts_with_a_unique_email_are_created(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.users.store'), $this->newAccount())
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasNoErrors();

        $this->actingAs($this->admin)
            ->post(route('admin.users.store'), $this->newAccount([
                'email' => 'mentor.baru@example.test', 'nik' => '5002',
                'role' => 'supervisor', 'division_id' => $this->division->id,
            ]))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('users', ['nik' => '5001', 'role' => 'admin', 'email' => 'akun.baru@example.test']);
        $this->assertDatabaseHas('users', ['nik' => '5002', 'role' => 'supervisor', 'email' => 'mentor.baru@example.test']);
    }

    public function test_an_email_used_by_another_staff_account_is_refused(): void
    {
        User::factory()->create([
            'role' => 'supervisor', 'email' => 'mentor@example.test', 'division_id' => $this->division->id,
        ]);
        $message = 'Email tersebut sudah digunakan oleh akun lain.';

        $this->actingAs($this->admin)
            ->post(route('admin.users.store'), $this->newAccount(['email' => 'admin.utama@example.test']))
            ->assertSessionHasErrors(['email' => $message]);
        $this->actingAs($this->admin)
            ->post(route('admin.users.store'), $this->newAccount(['email' => 'mentor@example.test']))
            ->assertSessionHasErrors(['email' => $message]);

        $this->assertDatabaseMissing('users', ['nik' => '5001']);
    }

    public function test_an_interns_email_cannot_be_used_for_a_staff_account(): void
    {
        $intern = Intern::factory()->create();
        $intern->user->update(['email' => 'peserta@example.test']);
        $mentor = User::factory()->create([
            'role' => 'supervisor', 'email' => 'mentor@example.test', 'division_id' => $this->division->id,
        ]);
        $message = 'Email tersebut sudah digunakan oleh akun lain.';

        $this->actingAs($this->admin)
            ->post(route('admin.users.store'), $this->newAccount(['email' => 'peserta@example.test']))
            ->assertSessionHasErrors(['email' => $message]);
        $this->actingAs($this->admin)
            ->put(route('admin.users.update', $mentor), $this->editForm($mentor, ['email' => 'peserta@example.test']))
            ->assertSessionHasErrors(['email' => $message]);

        $this->assertDatabaseMissing('users', ['nik' => '5001']);
        $this->assertSame('mentor@example.test', $mentor->fresh()->email);
    }

    public function test_an_intern_cannot_take_a_staff_email_in_aura_mobile_and_may_leave_it_empty(): void
    {
        $user = Intern::factory()->create([
            'start_date' => now()->subDay(), 'end_date' => now()->addMonth(),
        ])->user;
        $token = $user->createToken('aura-mobile')->plainTextToken;

        // Same 422 format as before; only the text is Indonesian.
        $this->withToken($token)
            ->patchJson('/api/v1/auth/profile/contact', ['email' => 'admin.utama@example.test', 'phone' => '0812'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email'])
            ->assertJsonPath('errors.email.0', 'Email tersebut sudah digunakan oleh akun lain.')
            ->assertJsonPath('message', 'Email tersebut sudah digunakan oleh akun lain.');
        $this->assertNull($user->fresh()->email);

        // The email stays optional for interns.
        $this->app['auth']->forgetGuards();
        $this->withToken($token)
            ->patchJson('/api/v1/auth/profile/contact', ['email' => null, 'phone' => '0812'])
            ->assertOk();
    }

    public function test_an_existing_administrator_without_an_email_still_signs_in_and_is_asked_for_one_on_edit(): void
    {
        $legacy = User::factory()->create(['role' => 'admin', 'nik' => '1002', 'email' => null]);

        // Signing in with the NIK is unchanged.
        $this->post('/login', ['nik' => '1002', 'password' => 'password'])
            ->assertRedirect(route('admin.dashboard', absolute: false));
        $this->assertAuthenticatedAs($legacy);
        auth()->logout();

        $this->actingAs($this->admin)
            ->put(route('admin.users.update', $legacy), $this->editForm($legacy))
            ->assertSessionHasErrors(['email' => 'Email wajib diisi.']);
        $this->assertNull($legacy->fresh()->email);

        $this->actingAs($this->admin)
            ->put(route('admin.users.update', $legacy), $this->editForm($legacy, ['email' => 'admin.lama@example.test']))
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasNoErrors();
        $this->assertSame('admin.lama@example.test', $legacy->fresh()->email);
    }

    public function test_editing_keeps_the_own_email_but_refuses_another_staff_email(): void
    {
        $mentor = User::factory()->create([
            'role' => 'supervisor', 'email' => 'mentor@example.test', 'division_id' => $this->division->id,
        ]);

        $this->actingAs($this->admin)
            ->put(route('admin.users.update', $mentor), $this->editForm($mentor, ['name' => 'Nama Baru']))
            ->assertSessionHasNoErrors();
        $this->assertSame('Nama Baru', $mentor->fresh()->name);

        $this->actingAs($this->admin)
            ->put(route('admin.users.update', $mentor), $this->editForm($mentor, ['email' => 'admin.utama@example.test']))
            ->assertSessionHasErrors(['email' => 'Email tersebut sudah digunakan oleh akun lain.']);
        $this->assertSame('mentor@example.test', $mentor->fresh()->email);
    }
}
