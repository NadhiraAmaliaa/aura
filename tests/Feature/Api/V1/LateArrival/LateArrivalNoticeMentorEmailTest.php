<?php

namespace Tests\Feature\Api\V1\LateArrival;

use App\Models\Division;
use App\Models\Intern;
use App\Models\LateArrivalNotice;
use App\Models\User;
use App\Models\WorkingHour;
use App\Notifications\LateArrivalNoticeSubmittedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Decision B9: the division Mentor is e-mailed about a new Izin Datang
 * Terlambat notice, through the same mechanism as leave requests. Sending is
 * best effort: a mail failure never fails the submission.
 */
class LateArrivalNoticeMentorEmailTest extends TestCase
{
    use RefreshDatabase;

    private Division $division;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-07-06 07:45:00')); // Monday

        WorkingHour::ensureSeeded();
        Storage::fake('local');

        $this->division = Division::factory()->create(['name' => 'Divisi Uji']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function internUser(?Division $division = null): User
    {
        $user = User::factory()->create(['role' => 'intern', 'name' => 'Andi Pratama']);

        Intern::factory()->create([
            'user_id' => $user->id,
            'division_id' => ($division ?? $this->division)->id,
            'nim' => '2026001',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'status' => Intern::STATUS_ACTIVE,
        ]);

        return $user->fresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function mentor(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'role' => 'supervisor',
            'division_id' => $this->division->id,
            'email' => 'mentor@example.test',
            'is_active' => true,
        ], $attributes));
    }

    private function submit(User $intern): void
    {
        Sanctum::actingAs($intern);

        $this->postJson('/api/v1/late-arrival-notices', ['reason' => 'Ban motor bocor di jalan.'])
            ->assertCreated();
    }

    public function test_the_active_mentor_of_the_division_is_emailed(): void
    {
        Notification::fake();
        $mentor = $this->mentor();
        $otherDivisionMentor = $this->mentor([
            'division_id' => Division::factory()->create(['name' => 'Divisi Lain'])->id,
            'email' => 'lain@example.test',
        ]);

        $this->submit($this->internUser());

        Notification::assertSentTo(
            $mentor,
            LateArrivalNoticeSubmittedNotification::class,
            fn (LateArrivalNoticeSubmittedNotification $n, array $channels): bool => $channels === ['mail']
                && $n->notice->reason === 'Ban motor bocor di jalan.'
                && $n->startTime === '08:00'
        );
        Notification::assertNotSentTo($otherDivisionMentor, LateArrivalNoticeSubmittedNotification::class);
    }

    public function test_no_email_without_an_active_mentor_that_has_an_email(): void
    {
        Notification::fake();
        $this->mentor(['is_active' => false, 'email' => 'nonaktif@example.test']);
        $this->mentor(['email' => null]);

        $this->submit($this->internUser());

        Notification::assertNothingSent();
        $this->assertDatabaseCount('late_arrival_notices', 1);
    }

    public function test_a_mail_failure_does_not_fail_the_submission(): void
    {
        // A real SMTP attempt against a closed local port.
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => '127.0.0.1',
            'mail.mailers.smtp.port' => 1,
            'mail.mailers.smtp.timeout' => 2,
        ]);
        Log::spy();
        $this->mentor();
        $intern = $this->internUser();

        $this->submit($intern);

        $this->assertSame(1, LateArrivalNotice::where('user_id', $intern->id)->count());
        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message): bool => $message === 'Gagal mengirim email Izin Datang Terlambat ke Mentor.')
            ->once();
    }

    public function test_the_email_names_the_intern_reason_lock_time_and_report_link(): void
    {
        $intern = $this->internUser();
        $notice = LateArrivalNotice::factory()->create([
            'user_id' => $intern->id,
            'notice_date' => '2026-07-06',
            'reason' => 'Mengantar orang tua ke rumah sakit.',
        ]);

        $mail = (new LateArrivalNoticeSubmittedNotification($notice->fresh(), '08:00'))->toMail($this->mentor());
        $html = (string) $mail->render();

        $this->assertSame('[Izin Datang Terlambat] Andi Pratama – 06-07-2026', $mail->subject);
        $this->assertStringContainsString('Yth. Mentor', $html);
        $this->assertStringContainsString('Andi Pratama', $html);
        $this->assertStringContainsString('2026001', $html);
        $this->assertStringContainsString('Divisi Uji', $html);
        $this->assertStringContainsString('Mengantar orang tua ke rumah sakit.', $html);
        $this->assertStringContainsString('08:00', $html);
        $this->assertStringContainsString('07:45:00 WIB', $html);
        $this->assertStringContainsString('Tidak ada', $html);
        $this->assertStringContainsString('tidak memerlukan persetujuan', $html);
        $this->assertStringContainsString(
            e(route('admin.attendances.index', ['start_date' => '2026-07-06', 'end_date' => '2026-07-06'])),
            $html
        );
    }
}
