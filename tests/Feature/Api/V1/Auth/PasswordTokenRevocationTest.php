<?php

namespace Tests\Feature\Api\V1\Auth;

use App\Models\Intern;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * A password change ends AURA Mobile sessions, checked with real Sanctum
 * tokens (not Sanctum::actingAs, which skips token validation):
 *
 * - changing your own password keeps the phone you are using signed in and
 *   signs out every other device;
 * - an administrator's password reset signs the intern out on every device
 *   and removes their push registrations;
 * - saving an intern without a new password changes nothing.
 */
class PasswordTokenRevocationTest extends TestCase
{
    use RefreshDatabase;

    private function intern(): Intern
    {
        return Intern::factory()->create([
            'start_date' => Carbon::today()->subDays(10),
            'end_date' => Carbon::today()->addDays(10),
        ]);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    /**
     * Call the API as a phone holding [$token]. Guards are reset first so the
     * user resolved for a previous request is never reused.
     */
    private function asPhone(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    private function registerPush(string $token, string $deviceToken): void
    {
        $this->asPhone($token)
            ->postJson('/api/v1/auth/devices', ['token' => $deviceToken, 'platform' => 'android'])
            ->assertNoContent();
    }

    /**
     * The payload the admin intern form submits, built from the edit page.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function internForm(User $admin, Intern $intern, array $overrides = []): array
    {
        $props = $this->actingAs($admin)
            ->get(route('admin.interns.edit', $intern))
            ->assertOk()
            ->viewData('page')['props']['intern'];

        return array_merge([
            'name' => $props['user']['name'],
            'password' => '',
            'password_confirmation' => '',
            'intern_program_id' => (string) $props['intern_program_id'],
            'university_id' => $props['university_id'],
            'study_program_id' => $props['study_program_id'],
            'division_id' => $props['division_id'],
            'nim' => $props['nim'],
            'start_date' => $props['start_date'],
            'end_date' => $props['end_date'],
        ], $overrides);
    }

    public function test_changing_own_password_keeps_this_phone_and_signs_out_other_devices(): void
    {
        $intern = $this->intern();
        $user = $intern->user;
        $thisPhone = $user->createToken('aura-mobile')->plainTextToken;
        $otherPhone = $user->createToken('aura-mobile')->plainTextToken;
        $someoneElse = $this->intern()->user->createToken('aura-mobile')->plainTextToken;
        $this->registerPush($thisPhone, 'fcm-this-phone');
        $this->registerPush($otherPhone, 'fcm-other-phone');

        $this->asPhone($thisPhone)->putJson('/api/v1/auth/password', [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertOk()->assertExactJson(['message' => 'Kata sandi berhasil diperbarui.']);

        $this->asPhone($thisPhone)->getJson('/api/v1/auth/me')->assertOk();
        $this->asPhone($thisPhone)->getJson('/api/v1/attendance/dashboard')->assertOk();
        $this->asPhone($otherPhone)->getJson('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);
        $this->asPhone($someoneElse)->getJson('/api/v1/auth/me')->assertOk();

        $this->assertSame(1, $user->tokens()->count());
        // Push registrations are left alone by a self-service change.
        $this->assertSame(2, $user->deviceTokens()->count());
    }

    public function test_a_refused_password_change_signs_nobody_out(): void
    {
        $user = $this->intern()->user;
        $thisPhone = $user->createToken('aura-mobile')->plainTextToken;
        $otherPhone = $user->createToken('aura-mobile')->plainTextToken;

        $this->asPhone($thisPhone)->putJson('/api/v1/auth/password', [
            'current_password' => 'wrong-password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertUnprocessable();

        $this->asPhone($thisPhone)->getJson('/api/v1/auth/me')->assertOk();
        $this->asPhone($otherPhone)->getJson('/api/v1/auth/me')->assertOk();
        $this->assertSame(2, $user->tokens()->count());
    }

    public function test_administrator_password_reset_signs_out_every_device_and_removes_push(): void
    {
        $intern = $this->intern();
        $user = $intern->user;
        $phoneA = $user->createToken('aura-mobile')->plainTextToken;
        $phoneB = $user->createToken('aura-mobile')->plainTextToken;
        $this->registerPush($phoneA, 'fcm-phone-a');
        $this->registerPush($phoneB, 'fcm-phone-b');

        $other = $this->intern();
        $otherPhone = $other->user->createToken('aura-mobile')->plainTextToken;
        $this->registerPush($otherPhone, 'fcm-other-intern');

        $admin = $this->admin();
        $this->actingAs($admin)
            ->put(route('admin.interns.update', $intern), $this->internForm($admin, $intern, [
                'password' => 'baru',
                'password_confirmation' => 'baru',
            ]))
            ->assertRedirect(route('admin.interns.index'))
            ->assertSessionHasNoErrors();

        $this->asPhone($phoneA)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->asPhone($phoneB)->getJson('/api/v1/attendance/dashboard')->assertUnauthorized();
        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame(0, $user->deviceTokens()->count());

        // Other interns keep their session and push registration.
        $this->asPhone($otherPhone)->getJson('/api/v1/auth/me')->assertOk();
        $this->assertSame(1, $other->user->deviceTokens()->count());

        // The intern signs in again with the new password only.
        $this->app['auth']->forgetGuards();
        $login = ['university_id' => $intern->university_id, 'nim' => $intern->nim];
        $this->postJson('/api/v1/auth/login', $login + ['password' => 'password'])->assertUnprocessable();
        $newToken = $this->postJson('/api/v1/auth/login', $login + ['password' => 'baru'])
            ->assertOk()
            ->json('token');
        $this->asPhone($newToken)->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_saving_an_intern_without_a_new_password_keeps_mobile_sessions(): void
    {
        $intern = $this->intern();
        $user = $intern->user;
        $phone = $user->createToken('aura-mobile')->plainTextToken;
        $this->registerPush($phone, 'fcm-phone');

        $admin = $this->admin();
        $this->actingAs($admin)
            ->put(route('admin.interns.update', $intern), $this->internForm($admin, $intern, [
                'name' => 'Nama Baru',
            ]))
            ->assertRedirect(route('admin.interns.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame('Nama Baru', $user->fresh()->name);
        $this->asPhone($phone)->getJson('/api/v1/auth/me')->assertOk();
        $this->assertSame(1, $user->tokens()->count());
        $this->assertSame(1, $user->deviceTokens()->count());
    }
}
