<?php

namespace Tests\Feature\Auth;

use App\Models\Division;
use App\Models\Intern;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

/**
 * "Lupa password?" for administrators: only an active administrator whose
 * registered email matches exactly one such account can reset a password, at
 * both steps; everyone gets the same answer; a reset signs the administrator
 * out everywhere. No email leaves the test: notifications are faked, and the
 * mail-failure case uses a transport that always fails.
 */
class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private const SENT = 'Silakan periksa email Anda untuk tautan reset password. Tautan berlaku selama 60 menit.';

    private const INVALID_LINK = 'Tautan atur ulang password tidak valid atau sudah kedaluwarsa. Silakan minta tautan baru.';

    private function admin(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'role' => 'admin', 'nik' => '1001', 'email' => 'admin@example.test',
        ], $attributes));
    }

    private function requestLink(string $email): TestResponse
    {
        return $this->from(route('password.request'))
            ->post(route('password.email'), ['email' => $email]);
    }

    /**
     * Request a link for [$user] and return the token it carries.
     */
    private function tokenFor(User $user): string
    {
        Notification::fake();
        $this->requestLink($user->email)->assertSessionHas('status', self::SENT);

        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use (&$token) {
            $token = $notification->token;

            return true;
        });
        $this->assertIsString($token);

        return $token;
    }

    private function resetWith(string $token, string $email, string $password = 'baru', ?string $confirmation = null): TestResponse
    {
        return $this->from(route('password.reset', ['token' => $token, 'email' => $email]))
            ->post(route('password.store'), [
                'token' => $token,
                'email' => $email,
                'password' => $password,
                'password_confirmation' => $confirmation ?? $password,
            ]);
    }

    public function test_the_pages_are_for_guests(): void
    {
        $this->get(route('password.request'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Auth/ForgotPassword'));

        $this->get(route('password.reset', ['token' => 'abc', 'email' => 'admin@example.test']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/ResetPassword')
                ->where('token', 'abc')
                ->where('email', 'admin@example.test'));

        $this->actingAs($this->admin())->get(route('password.request'))->assertRedirect();
    }

    public function test_the_request_form_is_validated_in_indonesian(): void
    {
        Notification::fake();

        $this->requestLink('')->assertSessionHasErrors(['email' => 'Email wajib diisi.']);
        $this->requestLink('bukan-email')->assertSessionHasErrors(['email' => 'Format email tidak valid.']);

        Notification::assertNothingSent();
    }

    public function test_an_active_administrator_receives_an_indonesian_reset_link(): void
    {
        $admin = $this->admin(['name' => 'Admin Utama']);
        Notification::fake();

        $this->requestLink('admin@example.test')
            ->assertRedirect(route('password.request'))
            ->assertSessionHas('status', self::SENT);

        Notification::assertSentToTimes($admin, ResetPassword::class, 1);
        Notification::assertSentTo($admin, ResetPassword::class, function (ResetPassword $notification) use ($admin) {
            $mail = $notification->toMail($admin);
            $html = (string) $mail->render();
            $url = route('password.reset', ['token' => $notification->token, 'email' => 'admin@example.test']);

            return $mail->subject === 'Atur Ulang Password AURA'
                && $mail->viewData['url'] === $url
                && str_contains($html, 'Yth. Admin Utama')
                && str_contains($html, '60 menit')
                && str_contains($html, e($url));
        });
    }

    public function test_mentors_interns_inactive_and_unknown_accounts_get_the_same_answer_and_no_email(): void
    {
        $division = Division::factory()->create();
        User::factory()->create(['role' => 'supervisor', 'email' => 'mentor@example.test', 'division_id' => $division->id]);
        Intern::factory()->create()->user->update(['email' => 'peserta@example.test']);
        $this->admin(['email' => 'nonaktif@example.test', 'is_active' => false]);
        Notification::fake();

        foreach (['mentor@example.test', 'peserta@example.test', 'nonaktif@example.test', 'tidak.ada@example.test'] as $email) {
            $this->requestLink($email)
                ->assertRedirect(route('password.request'))
                ->assertSessionHas('status', self::SENT);
        }

        Notification::assertNothingSent();
    }

    public function test_no_link_when_the_email_also_belongs_to_any_other_account(): void
    {
        // Records created outside the validated forms; each other account
        // (any role, active or not) shares the active administrator's email.
        $others = [
            fn () => $this->admin(['nik' => '1002', 'email' => 'bersama@example.test']),
            fn () => $this->admin(['nik' => '1002', 'email' => 'bersama@example.test', 'is_active' => false]),
            fn () => User::factory()->create(['role' => 'supervisor', 'email' => 'bersama@example.test']),
            fn () => User::factory()->create(['role' => 'supervisor', 'email' => 'bersama@example.test', 'is_active' => false]),
            fn () => Intern::factory()->create()->user->forceFill(['email' => 'bersama@example.test'])->save(),
        ];

        foreach ($others as $makeOther) {
            Intern::query()->forceDelete();
            User::query()->delete();
            $admin = $this->admin(['email' => 'bersama@example.test']);
            $makeOther();
            Notification::fake();

            $this->requestLink('bersama@example.test')
                ->assertRedirect(route('password.request'))
                ->assertSessionHas('status', self::SENT);

            Notification::assertNothingSent();

            // A link made outside this flow is refused as well.
            $this->resetWith(Password::createToken($admin), 'bersama@example.test')
                ->assertSessionHasErrors(['email' => self::INVALID_LINK]);
            $this->assertTrue(Hash::check('password', $admin->fresh()->password));
        }
    }

    public function test_a_link_is_refused_once_another_account_gets_the_same_email(): void
    {
        $admin = $this->admin();
        $token = $this->tokenFor($admin);

        $intern = Intern::factory()->create(['start_date' => now()->subDay(), 'end_date' => now()->addMonth()]);
        $intern->user->forceFill(['email' => 'admin@example.test'])->save();

        $this->resetWith($token, 'admin@example.test')
            ->assertSessionHasErrors(['email' => self::INVALID_LINK]);
        $this->assertTrue(Hash::check('password', $admin->fresh()->password));

        // Once the email is the administrator's alone again, the link works.
        $intern->user->forceFill(['email' => 'peserta@example.test'])->save();
        $this->resetWith($token, 'admin@example.test')->assertRedirect(route('login'));
    }

    public function test_accounts_with_a_shared_email_still_sign_in_normally(): void
    {
        $this->admin(['nik' => '1001', 'email' => 'bersama@example.test']);
        User::factory()->create(['role' => 'supervisor', 'nik' => '2001', 'email' => 'bersama@example.test']);

        $this->post('/login', ['nik' => '1001', 'password' => 'password'])
            ->assertRedirect(route('admin.dashboard', absolute: false));
        $this->post('/logout');
        $this->post('/login', ['nik' => '2001', 'password' => 'password'])
            ->assertRedirect(route('admin.dashboard', absolute: false));
    }

    public function test_requests_are_throttled_per_account_and_per_visitor(): void
    {
        $admin = $this->admin();
        Notification::fake();

        $this->requestLink('admin@example.test')->assertSessionHas('status', self::SENT);
        $this->requestLink('admin@example.test')->assertSessionHas('status', self::SENT);
        Notification::assertSentToTimes($admin, ResetPassword::class, 1);

        for ($i = 0; $i < 4; $i++) {
            $this->requestLink('tidak.ada@example.test')->assertRedirect();
        }
        $this->requestLink('tidak.ada@example.test')->assertTooManyRequests();

        // The reset form has its own limit, so the link can still be used.
        $token = Password::createToken($admin);
        $this->resetWith($token, 'admin@example.test')->assertRedirect(route('login'));
    }

    public function test_a_failing_mail_server_is_logged_and_answered_the_same(): void
    {
        $this->admin();

        // A mail transport that always fails, like an unreachable SMTP server.
        Mail::extend('failing', fn () => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                throw new TransportException('SMTP tidak dapat dihubungi.');
            }

            public function __toString(): string
            {
                return 'failing://';
            }
        });
        config(['mail.default' => 'failing', 'mail.mailers.failing' => ['transport' => 'failing']]);
        Log::spy();

        $this->requestLink('admin@example.test')
            ->assertRedirect(route('password.request'))
            ->assertSessionHas('status', self::SENT);

        Log::shouldHaveReceived('error')->once();
    }

    public function test_a_valid_link_sets_the_new_password_and_signs_the_administrator_out_everywhere(): void
    {
        $admin = $this->admin();
        $rememberToken = $admin->remember_token;
        $mentor = User::factory()->create(['role' => 'supervisor', 'email' => 'mentor@example.test']);
        $internToken = Intern::factory()->create(['start_date' => now()->subDay(), 'end_date' => now()->addMonth()])
            ->user->createToken('aura-mobile')->plainTextToken;

        // Two open web sessions of the administrator and one of a Mentor.
        config(['session.driver' => 'database']);
        foreach ([['a1', $admin->id], ['a2', $admin->id], ['m1', $mentor->id]] as [$id, $userId]) {
            DB::table('sessions')->insert([
                'id' => $id, 'user_id' => $userId, 'ip_address' => '127.0.0.1',
                'user_agent' => 'test', 'payload' => base64_encode(serialize([])), 'last_activity' => time(),
            ]);
        }

        $token = $this->tokenFor($admin);

        $this->resetWith($token, 'admin@example.test')
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', 'Password berhasil diubah. Silakan masuk dengan NIK dan password baru Anda.');

        $admin->refresh();
        $this->assertTrue(Hash::check('baru', $admin->password));
        $this->assertNotSame($rememberToken, $admin->remember_token);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $admin->id)->count());
        $this->assertSame(1, DB::table('sessions')->where('user_id', $mentor->id)->count());

        // The link works once.
        $this->resetWith($token, 'admin@example.test', 'lagi')
            ->assertSessionHasErrors(['email' => self::INVALID_LINK]);

        // Signing in with the NIK: the old password fails, the new one works.
        $this->post('/login', ['nik' => '1001', 'password' => 'password']);
        $this->assertGuest();
        $this->post('/login', ['nik' => '1001', 'password' => 'baru'])
            ->assertRedirect(route('admin.dashboard', absolute: false));
        $this->assertAuthenticatedAs($admin);

        // Intern mobile sessions are not affected.
        $this->app['auth']->forgetGuards();
        $this->withToken($internToken)->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_an_expired_or_unknown_link_is_refused(): void
    {
        $admin = $this->admin();
        $token = $this->tokenFor($admin);

        $this->resetWith('token-palsu', 'admin@example.test')
            ->assertSessionHasErrors(['email' => self::INVALID_LINK]);

        $this->travel(61)->minutes();
        $this->resetWith($token, 'admin@example.test')
            ->assertSessionHasErrors(['email' => self::INVALID_LINK]);

        $this->assertTrue(Hash::check('password', $admin->fresh()->password));
    }

    public function test_the_reset_is_refused_once_the_account_is_no_longer_an_active_administrator(): void
    {
        $admin = $this->admin();
        $token = $this->tokenFor($admin);

        $admin->update(['is_active' => false]);
        $this->resetWith($token, 'admin@example.test')
            ->assertSessionHasErrors(['email' => self::INVALID_LINK]);

        $admin->update(['is_active' => true, 'role' => 'supervisor']);
        $this->resetWith($token, 'admin@example.test')
            ->assertSessionHasErrors(['email' => self::INVALID_LINK]);

        $this->assertTrue(Hash::check('password', $admin->fresh()->password));
    }

    public function test_a_link_made_for_a_mentor_outside_this_flow_is_refused(): void
    {
        $mentor = User::factory()->create(['role' => 'supervisor', 'email' => 'mentor@example.test']);
        $token = Password::createToken($mentor);

        $this->resetWith($token, 'mentor@example.test')
            ->assertSessionHasErrors(['email' => self::INVALID_LINK]);

        $this->assertTrue(Hash::check('password', $mentor->fresh()->password));
    }

    public function test_the_new_password_follows_the_staff_password_policy(): void
    {
        $admin = $this->admin();
        $token = $this->tokenFor($admin);

        $this->resetWith($token, 'admin@example.test', 'ab')
            ->assertSessionHasErrors(['password' => 'Password minimal 3 karakter.']);
        $this->resetWith($token, 'admin@example.test', 'abc', 'abd')
            ->assertSessionHasErrors(['password' => 'Konfirmasi password tidak cocok.']);

        // Three characters are enough, as in the staff forms.
        $this->resetWith($token, 'admin@example.test', 'abc')->assertRedirect(route('login'));
        $this->assertTrue(Hash::check('abc', $admin->fresh()->password));
    }
}
