<?php

namespace Tests\Feature\Admin;

use App\Models\Intern;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Archiving an intern ends their AURA Mobile sessions, checked with real
 * Sanctum tokens (not Sanctum::actingAs, which skips token validation).
 */
class InternArchiveTokenRevocationTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    /**
     * A finished (Selesai) intern, the only kind that may be archived.
     */
    private function completedIntern(): Intern
    {
        return Intern::factory()->create([
            'start_date' => Carbon::today()->subDays(30),
            'end_date' => Carbon::today()->subDay(),
        ]);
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

    public function test_archiving_signs_the_intern_out_on_every_device(): void
    {
        $intern = $this->completedIntern();
        $phoneA = $intern->user->createToken('aura-mobile')->plainTextToken;
        $phoneB = $intern->user->createToken('aura-mobile')->plainTextToken;
        $this->asPhone($phoneA)
            ->postJson('/api/v1/auth/devices', ['token' => 'fcm-phone-a', 'platform' => 'android'])
            ->assertNoContent();
        $otherPhone = $this->completedIntern()->user->createToken('aura-mobile')->plainTextToken;

        $this->asPhone($phoneA)->getJson('/api/v1/auth/me')->assertOk();

        $this->actingAs($this->admin())
            ->delete(route('admin.interns.destroy', $intern->id))
            ->assertRedirect()
            ->assertSessionHas('status', 'Peserta magang berhasil diarsipkan.');

        $this->assertSoftDeleted('interns', ['id' => $intern->id]);
        $this->asPhone($phoneA)->getJson('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);
        $this->asPhone($phoneB)->getJson('/api/v1/attendance/dashboard')->assertUnauthorized();
        $this->assertSame(0, $intern->user->tokens()->count());

        // Other interns keep their session; the archived intern's account and
        // push registration are kept like the rest of their records.
        $this->asPhone($otherPhone)->getJson('/api/v1/auth/me')->assertOk();
        $this->assertDatabaseHas('users', ['id' => $intern->user_id]);
        $this->assertSame(1, $intern->user->deviceTokens()->count());
    }

    public function test_restoring_does_not_bring_the_old_sessions_back(): void
    {
        $intern = $this->completedIntern();
        $phone = $intern->user->createToken('aura-mobile')->plainTextToken;
        $admin = $this->admin();

        $this->actingAs($admin)->delete(route('admin.interns.destroy', $intern->id))->assertRedirect();
        $this->actingAs($admin)->patch(route('admin.interns.restore', $intern->id))->assertRedirect();

        $this->assertNotSoftDeleted('interns', ['id' => $intern->id]);
        $this->asPhone($phone)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_an_archived_intern_signing_in_gets_the_ended_answer_and_never_a_token(): void
    {
        $intern = $this->completedIntern();
        $admin = $this->admin();
        $login = fn (Intern $intern) => $this->postJson('/api/v1/auth/login', [
            'university_id' => $intern->university_id, 'nim' => $intern->nim, 'password' => 'password',
        ]);

        $this->actingAs($admin)->delete(route('admin.interns.destroy', $intern->id))->assertRedirect();
        $login($intern)->assertForbidden()->assertExactJson(['message' => 'Masa magang Anda telah berakhir.']);

        // Only finished interns can be archived, but even an archived record
        // whose dates would allow access is refused without a token.
        $current = Intern::factory()->create([
            'start_date' => Carbon::today()->subDays(10),
            'end_date' => Carbon::today()->addDays(10),
        ]);
        $current->delete();
        $login($current)->assertForbidden()->assertExactJson(['message' => 'Masa magang Anda telah berakhir.']);

        $this->assertSame(0, $intern->user->tokens()->count());
        $this->assertSame(0, $current->user->tokens()->count());

        // Restoring brings back the usual date rules.
        $this->actingAs($admin)->patch(route('admin.interns.restore', $intern->id))->assertRedirect();
        $this->actingAs($admin)->patch(route('admin.interns.restore', $current->id))->assertRedirect();
        $login($intern)->assertForbidden()->assertExactJson(['message' => 'Masa magang Anda telah berakhir.']);
        $login($current)->assertOk()->assertJsonStructure(['token', 'user']);
    }

    public function test_a_refused_archive_keeps_the_sessions(): void
    {
        $intern = Intern::factory()->create([
            'start_date' => Carbon::today()->subDays(10),
            'end_date' => Carbon::today()->addDays(10),
        ]);
        $phone = $intern->user->createToken('aura-mobile')->plainTextToken;

        $this->actingAs($this->admin())
            ->delete(route('admin.interns.destroy', $intern->id))
            ->assertRedirect()
            ->assertSessionHas('error', 'Hanya peserta dengan status Selesai yang dapat diarsipkan.');

        $this->assertNotSoftDeleted('interns', ['id' => $intern->id]);
        $this->asPhone($phone)->getJson('/api/v1/auth/me')->assertOk();
        $this->assertSame(1, $intern->user->tokens()->count());
    }
}
