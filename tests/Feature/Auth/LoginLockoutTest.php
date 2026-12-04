<?php

namespace Tests\Feature\Auth;

use App\Models\Division;
use App\Models\Intern;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Progressive login lockout, counted per login identity: every third failure
 * starts a cooldown (web 1, 5, then 15 minutes; mobile 30 seconds, 5, then 15
 * minutes), attempts during a cooldown are refused without being counted, the
 * count is forgotten 24 hours after the last failure, and a successful login
 * or a password reset clears it. The existing per-IP limit on the mobile login
 * route is unchanged.
 */
class LoginLockoutTest extends TestCase
{
    use RefreshDatabase;

    private const WRONG_WEB = 'NIK atau password yang Anda masukkan salah.';

    private const WRONG_MOBILE = 'Informasi login yang Anda masukkan tidak sesuai. Silakan periksa kembali.';

    private const GUIDE_WEB = ' Jika lupa password, Admin dapat menggunakan fitur Lupa password, sedangkan Mentor dapat menghubungi Admin.';

    private const GUIDE_MOBILE = ' Jika lupa password, silakan hubungi Admin.';

    /**
     * Freeze the clock so the time left in a cooldown message only changes
     * when a test travels ("1 menit" never turns into "59 detik" because a
     * second passed between two requests).
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeTime();
    }

    private static function wait(string $duration): string
    {
        return "Terlalu banyak percobaan login yang gagal. Silakan coba lagi dalam {$duration}.";
    }

    private function staff(array $attributes = []): User
    {
        return User::factory()->create(array_merge(['role' => 'admin', 'nik' => '3001'], $attributes));
    }

    private function intern(): Intern
    {
        return Intern::factory()->create([
            'start_date' => now()->subDays(10),
            'end_date' => now()->addMonth(),
        ]);
    }

    /**
     * Sign in on the web and check the outcome: an error message, or success.
     */
    private function web(string $nik, string $password, ?string $error): void
    {
        $response = $this->from('/login')->post('/login', ['nik' => $nik, 'password' => $password]);

        if ($error === null) {
            $response->assertSessionHasNoErrors();
            $this->assertAuthenticated();
            $this->post('/logout');

            return;
        }

        $response->assertRedirect('/login')->assertSessionHasErrors(['nik' => $error]);
        $this->assertGuest();
    }

    private function mobile(Intern $intern, string $password): TestResponse
    {
        return $this->postJson('/api/v1/auth/login', [
            'university_id' => $intern->university_id,
            'nim' => $intern->nim,
            'password' => $password,
        ]);
    }

    /**
     * Check a refused mobile login: unchanged 422 format, given message.
     */
    private function mobileRefused(Intern $intern, string $password, string $message): void
    {
        $this->mobile($intern, $password)
            ->assertUnprocessable()
            ->assertExactJson(['message' => $message, 'errors' => ['nim' => [$message]]]);
    }

    public function test_web_cooldowns_grow_every_three_failures_and_never_become_permanent(): void
    {
        $this->staff();

        $this->web('3001', 'salah', self::WRONG_WEB);
        $this->web('3001', 'salah', self::WRONG_WEB);
        $this->web('3001', 'salah', self::wait('1 menit'));
        // Even the right password is refused while the cooldown runs.
        $this->web('3001', 'password', self::wait('1 menit'));

        $this->travel(61)->seconds();
        $this->web('3001', 'salah', self::WRONG_WEB);
        $this->web('3001', 'salah', self::WRONG_WEB);
        $this->web('3001', 'salah', self::wait('5 menit').self::GUIDE_WEB);

        // Three minutes into the five-minute cooldown, two minutes remain.
        $this->travel(3)->minutes();
        $this->web('3001', 'password', self::wait('2 menit').self::GUIDE_WEB);

        $this->travel(2)->minutes();
        $this->travel(1)->seconds();
        $this->web('3001', 'salah', self::WRONG_WEB.self::GUIDE_WEB);
        $this->web('3001', 'salah', self::WRONG_WEB.self::GUIDE_WEB);
        $this->web('3001', 'salah', self::wait('15 menit').self::GUIDE_WEB);

        $this->travel(15)->minutes();
        $this->travel(1)->seconds();
        $this->web('3001', 'salah', self::WRONG_WEB.self::GUIDE_WEB);
        $this->web('3001', 'salah', self::WRONG_WEB.self::GUIDE_WEB);
        $this->web('3001', 'salah', self::wait('15 menit').self::GUIDE_WEB);

        // No permanent lockout: after the cooldown the right password works.
        $this->travel(15)->minutes();
        $this->travel(1)->seconds();
        $this->web('3001', 'password', null);
    }

    public function test_attempts_during_a_cooldown_are_not_counted_and_do_not_extend_it(): void
    {
        $this->staff();
        for ($i = 0; $i < 3; $i++) {
            $this->from('/login')->post('/login', ['nik' => '3001', 'password' => 'salah']);
        }

        $this->travel(30)->seconds();
        foreach (['salah', 'password', 'salah', 'salah', 'salah'] as $password) {
            $this->web('3001', $password, self::wait('30 detik'));
        }

        // The cooldown still ends on time, and only failures after it count.
        $this->travel(31)->seconds();
        $this->web('3001', 'salah', self::WRONG_WEB);
        $this->web('3001', 'salah', self::WRONG_WEB);
        $this->web('3001', 'salah', self::wait('5 menit').self::GUIDE_WEB);
    }

    public function test_a_successful_login_resets_the_count(): void
    {
        $this->staff();

        $this->web('3001', 'salah', self::WRONG_WEB);
        $this->web('3001', 'salah', self::WRONG_WEB);
        $this->web('3001', 'password', null);

        // Counting starts again: the third failure in a row is needed again.
        $this->web('3001', 'salah', self::WRONG_WEB);
        $this->web('3001', 'salah', self::WRONG_WEB);
        $this->web('3001', 'salah', self::wait('1 menit'));
    }

    public function test_unknown_and_ineligible_identities_get_the_same_answers(): void
    {
        $this->staff(['nik' => '3002', 'is_active' => false]);

        foreach (['9999', '3002'] as $nik) {
            $this->web($nik, 'password', self::WRONG_WEB);
            $this->web($nik, 'password', self::WRONG_WEB);
            $this->web($nik, 'password', self::wait('1 menit'));
        }
    }

    public function test_failures_are_counted_per_nik_whatever_the_network(): void
    {
        $this->staff();
        $this->staff(['nik' => '3002']);
        for ($i = 0; $i < 3; $i++) {
            $this->from('/login')->post('/login', ['nik' => '3001', 'password' => 'salah']);
        }

        // Another account on the same network is not affected...
        $this->web('3002', 'password', null);

        // ...and another network does not lift the cooldown.
        $this->withServerVariables(['REMOTE_ADDR' => '10.20.30.40']);
        $this->web('3001', 'password', self::wait('1 menit'));
    }

    public function test_the_count_is_forgotten_24_hours_after_the_last_failure(): void
    {
        $this->staff();

        $this->web('3001', 'salah', self::WRONG_WEB);
        $this->travel(23)->hours();
        $this->web('3001', 'salah', self::WRONG_WEB);

        // 24 hours after the first failure, but only one after the last one.
        $this->travel(1)->hours();
        $this->travel(1)->seconds();
        $this->web('3001', 'salah', self::wait('1 menit'));

        // 24 hours without a new failure: counting starts from zero.
        $this->travel(24)->hours();
        $this->travel(1)->seconds();
        $this->web('3001', 'salah', self::WRONG_WEB);
        $this->web('3001', 'salah', self::WRONG_WEB);
    }

    public function test_an_administrators_password_reset_lifts_a_mentors_lockout_but_other_edits_do_not(): void
    {
        $admin = $this->staff(['nik' => '1001', 'email' => 'admin@example.test']);
        $division = Division::factory()->create();
        $mentor = $this->staff(['nik' => '2001', 'role' => 'supervisor', 'email' => 'mentor@example.test', 'division_id' => $division->id]);
        for ($i = 0; $i < 3; $i++) {
            $this->from('/login')->post('/login', ['nik' => '2001', 'password' => 'salah']);
        }
        $form = [
            'name' => $mentor->name, 'email' => 'mentor@example.test', 'nik' => '2001',
            'role' => 'supervisor', 'division_id' => $division->id, 'is_active' => true,
            'password' => '', 'password_confirmation' => '',
        ];

        $this->actingAs($admin)->put(route('admin.users.update', $mentor), array_merge($form, ['name' => 'Nama Baru']))
            ->assertSessionHasNoErrors();
        $this->post('/logout');
        $this->web('2001', 'password', self::wait('1 menit'));

        $this->actingAs($admin)->put(route('admin.users.update', $mentor), array_merge($form, [
            'password' => 'baru', 'password_confirmation' => 'baru',
        ]))->assertSessionHasNoErrors();
        $this->post('/logout');
        $this->web('2001', 'baru', null);
    }

    public function test_forgot_password_recovery_lifts_the_administrators_lockout(): void
    {
        $admin = $this->staff(['email' => 'admin@example.test']);
        foreach ([0, 61] as $pause) {
            $this->travel($pause)->seconds();
            for ($i = 0; $i < 3; $i++) {
                $this->from('/login')->post('/login', ['nik' => '3001', 'password' => 'salah']);
            }
        }
        $this->web('3001', 'password', self::wait('5 menit').self::GUIDE_WEB);

        Notification::fake();
        $this->post(route('password.email'), ['email' => 'admin@example.test']);
        $token = null;
        Notification::assertSentTo($admin, ResetPassword::class, function (ResetPassword $notification) use (&$token) {
            $token = $notification->token;

            return true;
        });
        $this->post(route('password.store'), [
            'token' => $token, 'email' => 'admin@example.test',
            'password' => 'baru', 'password_confirmation' => 'baru',
        ])->assertRedirect(route('login'));

        $this->web('3001', 'baru', null);
    }

    public function test_mobile_cooldowns_keep_the_response_format(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $intern = $this->intern();

        $this->mobileRefused($intern, 'salah', self::WRONG_MOBILE);
        $this->mobileRefused($intern, 'salah', self::WRONG_MOBILE);
        $this->mobileRefused($intern, 'salah', self::wait('30 detik'));
        $this->mobileRefused($intern, 'password', self::wait('30 detik'));

        $this->travel(31)->seconds();
        $this->mobileRefused($intern, 'salah', self::WRONG_MOBILE);
        $this->mobileRefused($intern, 'salah', self::WRONG_MOBILE);
        $this->mobileRefused($intern, 'salah', self::wait('5 menit').self::GUIDE_MOBILE);

        $this->travel(5)->minutes();
        $this->travel(1)->seconds();
        $this->mobileRefused($intern, 'salah', self::WRONG_MOBILE.self::GUIDE_MOBILE);
        $this->mobileRefused($intern, 'salah', self::WRONG_MOBILE.self::GUIDE_MOBILE);
        $this->mobileRefused($intern, 'salah', self::wait('15 menit').self::GUIDE_MOBILE);

        $this->travel(15)->minutes();
        $this->travel(1)->seconds();
        $this->mobile($intern, 'password')->assertOk()->assertJsonStructure(['token', 'user']);
    }

    public function test_completed_and_archived_interns_right_password_is_not_counted(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $completed = Intern::factory()->create(['start_date' => now()->subMonth(), 'end_date' => now()->subDay()]);
        $archived = Intern::factory()->create(['start_date' => now()->subMonth(), 'end_date' => now()->subDay()]);
        $archived->delete();

        foreach ([$completed, $archived] as $intern) {
            for ($i = 0; $i < 4; $i++) {
                $this->mobile($intern, 'password')
                    ->assertForbidden()
                    ->assertExactJson(['message' => 'Masa magang Anda telah berakhir.']);
            }

            // Wrong passwords are still counted, and a cooldown is enforced
            // before the password is checked.
            $this->mobileRefused($intern, 'salah', self::WRONG_MOBILE);
            $this->mobileRefused($intern, 'salah', self::WRONG_MOBILE);
            $this->mobileRefused($intern, 'salah', self::wait('30 detik'));
            $this->mobileRefused($intern, 'password', self::wait('30 detik'));

            $this->assertSame(0, $intern->user->tokens()->count());
        }
    }

    public function test_an_administrators_password_reset_lifts_an_interns_lockout(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $intern = $this->intern();
        for ($i = 0; $i < 3; $i++) {
            $this->mobile($intern, 'salah');
        }
        $this->mobileRefused($intern, 'password', self::wait('30 detik'));

        $admin = $this->staff(['nik' => '1001']);
        $props = $this->actingAs($admin)->get(route('admin.interns.edit', $intern))->viewData('page')['props']['intern'];
        $this->actingAs($admin)->put(route('admin.interns.update', $intern), [
            'name' => $props['user']['name'],
            'password' => 'baru',
            'password_confirmation' => 'baru',
            'intern_program_id' => (string) $props['intern_program_id'],
            'university_id' => $props['university_id'],
            'study_program_id' => $props['study_program_id'],
            'division_id' => $props['division_id'],
            'nim' => $props['nim'],
            'start_date' => $props['start_date'],
            'end_date' => $props['end_date'],
        ])->assertSessionHasNoErrors();
        $this->post('/logout');

        $this->mobile($intern, 'baru')->assertOk();
    }

    public function test_the_existing_per_ip_limit_on_the_mobile_login_is_kept(): void
    {
        $intern = $this->intern();

        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/v1/auth/login', [
                'university_id' => $intern->university_id, 'nim' => "tidak-ada-{$i}", 'password' => 'salah',
            ])->assertUnprocessable();
        }

        // The eleventh request within a minute from this IP is refused, even
        // for an account without failures.
        $this->mobile($intern, 'password')->assertTooManyRequests();
    }
}
