<?php

namespace Tests\Feature\Api\V1\Auth;

use App\Models\Attendance;
use App\Models\Intern;
use App\Models\User;
use App\Models\WorkingHour;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * An AURA Mobile session (real Sanctum token) lasts until five days after the
 * internship's end date, the offline retention window, and ends on the day
 * after. Signing in, the Completed status and the attendance rules do not
 * change, and no capture the server would still accept is refused because of
 * the session.
 *
 * The internship below ends on Monday 6 Jul 2026; the session's last day is
 * Saturday 11 Jul and it is refused from Sunday 12 Jul 00:00. The timezone is
 * pinned to the app's Asia/Jakarta so the boundaries do not depend on .env.
 */
class MobileSessionGraceTest extends TestCase
{
    use RefreshDatabase;

    private const EVENT_A = '11111111-1111-4111-8111-111111111111';

    private const EVENT_B = '22222222-2222-4222-8222-222222222222';

    private string $previousTimezone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousTimezone = date_default_timezone_get();
        config(['app.timezone' => 'Asia/Jakarta']);
        date_default_timezone_set('Asia/Jakarta');

        // The last internship day, at the start of work.
        $this->at('2026-07-06 08:00:00');

        WorkingHour::ensureSeeded();
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        date_default_timezone_set($this->previousTimezone);

        parent::tearDown();
    }

    private function at(string $moment): void
    {
        $this->travelTo(Carbon::parse($moment));
    }

    private function internEndingMonday(): Intern
    {
        return Intern::factory()->create([
            'start_date' => '2026-06-01',
            'end_date' => '2026-07-06',
        ]);
    }

    private function tokenFor(Intern $intern): string
    {
        return $intern->user->createToken('aura-mobile')->plainTextToken;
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

    /**
     * @param  array<string, mixed>  $fields
     */
    private function checkIn(string $token, array $fields = []): TestResponse
    {
        return $this->asPhone($token)->postJson('/api/v1/attendance/check-in', array_merge([
            'work_mode' => Attendance::WORK_MODE_WFH,
            'auto_time_enabled' => true,
        ], $fields));
    }

    /**
     * A check-out captured offline at [$capturedAt] and synced now.
     */
    private function syncCheckOut(string $token, string $capturedAt): TestResponse
    {
        return $this->asPhone($token)->postJson('/api/v1/attendance/check-out', [
            'captured_at' => $capturedAt,
            'client_event_id' => self::EVENT_B,
            'auto_time_enabled' => true,
        ]);
    }

    public function test_the_session_lasts_until_five_days_after_the_end_date(): void
    {
        $intern = $this->internEndingMonday();
        $token = $this->tokenFor($intern);

        $this->asPhone($token)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.intern.status', Intern::STATUS_ACTIVE);

        // Completed from the first day after the end date, session still open.
        $this->at('2026-07-07 00:00:00');
        $this->asPhone($token)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.intern.status', Intern::STATUS_COMPLETED);

        // The last second of the fifth day after the end date.
        $this->at('2026-07-11 23:59:59');
        $this->asPhone($token)->getJson('/api/v1/auth/me')->assertOk();
        $this->asPhone($token)->getJson('/api/v1/attendance/dashboard')->assertOk();

        // The next day the token is refused with the standard 401.
        $this->at('2026-07-12 00:00:00');
        $this->asPhone($token)->getJson('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);
        $this->asPhone($token)->getJson('/api/v1/attendance/dashboard')->assertUnauthorized();

        // Refused, not deleted: the rule is evaluated on every request.
        $this->assertSame(1, $intern->user->tokens()->count());
    }

    public function test_signing_in_is_still_refused_from_the_day_after_the_end_date(): void
    {
        $intern = $this->internEndingMonday();

        $this->at('2026-07-07 08:00:00');
        $this->postJson('/api/v1/auth/login', [
            'university_id' => $intern->university_id,
            'nim' => $intern->nim,
            'password' => 'password',
        ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Masa magang Anda telah berakhir (berakhir 06-07-2026).');

        $this->assertSame(0, $intern->user->tokens()->count());
    }

    public function test_upcoming_and_active_interns_keep_their_session(): void
    {
        $upcoming = Intern::factory()->create(['start_date' => '2026-08-01', 'end_date' => '2026-12-31']);
        $active = Intern::factory()->create(['start_date' => '2026-06-01', 'end_date' => '2026-12-31']);

        $this->asPhone($this->tokenFor($upcoming))->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.intern.status', Intern::STATUS_UPCOMING);
        $this->asPhone($this->tokenFor($active))->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.intern.status', Intern::STATUS_ACTIVE);
    }

    public function test_an_extended_internship_reopens_the_session(): void
    {
        $intern = $this->internEndingMonday();
        $token = $this->tokenFor($intern);

        $this->at('2026-07-12 09:00:00');
        $this->asPhone($token)->getJson('/api/v1/auth/me')->assertUnauthorized();

        // An official extension moves the end date; the dates decide again.
        $intern->update(['end_date' => '2026-07-31']);

        $this->asPhone($token)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.intern.status', Intern::STATUS_ACTIVE);
    }

    public function test_archived_interns_and_accounts_without_an_intern_profile_are_refused(): void
    {
        $archived = $this->internEndingMonday();
        $archivedToken = $this->tokenFor($archived);
        $archived->delete();

        $staffToken = User::factory()->create(['role' => 'admin'])
            ->createToken('aura-mobile')->plainTextToken;

        $this->asPhone($archivedToken)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->asPhone($staffToken)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_attendance_captured_offline_on_the_last_day_syncs_during_the_grace_period(): void
    {
        $intern = $this->internEndingMonday();
        $token = $this->tokenFor($intern);

        // Captured offline on Monday, synced on Saturday morning.
        $this->at('2026-07-11 07:30:00');

        $this->checkIn($token, [
            'captured_at' => '2026-07-06T07:55:00+07:00',
            'client_event_id' => self::EVENT_A,
        ])
            ->assertCreated()
            ->assertJsonPath('data.attendance_date', '2026-07-06')
            ->assertJsonPath('data.check_in_time', '07:55');

        $this->syncCheckOut($token, '2026-07-06T17:00:00+07:00')
            ->assertOk()
            ->assertJsonPath('data.check_out_time', '17:00');

        $this->assertDatabaseCount('attendances', 1);
    }

    public function test_the_latest_possible_last_day_capture_still_syncs_at_the_end_of_the_window(): void
    {
        $intern = $this->internEndingMonday();
        $token = $this->tokenFor($intern);
        $this->checkIn($token)->assertCreated();

        // Checked out offline one minute before midnight on the last day (WIB),
        // synced 30 seconds before its five-day retention runs out.
        $this->at('2026-07-11 23:58:30');

        $this->syncCheckOut($token, '2026-07-06T23:59:00+07:00')
            ->assertOk()
            ->assertJsonPath('data.check_out_time', '23:59');
    }

    public function test_phones_in_wita_and_wit_capture_earlier_and_are_covered_too(): void
    {
        $intern = $this->internEndingMonday();
        $token = $this->tokenFor($intern);
        $this->checkIn($token)->assertCreated();

        // 23:59 WIT on the last day is 21:59 WIB, well inside the session.
        $this->at('2026-07-11 21:58:30');

        $this->syncCheckOut($token, '2026-07-06T23:59:00+09:00')
            ->assertOk()
            ->assertJsonPath('data.attendance_date', '2026-07-06');
    }

    public function test_the_retention_limit_not_the_session_decides_when_a_capture_expires(): void
    {
        $intern = $this->internEndingMonday();
        $token = $this->tokenFor($intern);
        $this->checkIn($token)->assertCreated();

        // Saturday 18:00: the session is still open, but the 17:00 Monday
        // capture is past its five-day retention and is rejected as before.
        $this->at('2026-07-11 18:00:00');
        $this->asPhone($token)->getJson('/api/v1/attendance/dashboard')->assertOk();
        $this->syncCheckOut($token, '2026-07-06T17:00:00+07:00')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Absensi ini sudah kedaluwarsa (lebih dari 5 hari) dan tidak dapat disinkronkan.');

        // Sunday: the session has ended. The 401 makes the app keep the record
        // queued (a 4xx such as 422 would discard it); nothing is recorded.
        $this->at('2026-07-12 00:00:00');
        $this->syncCheckOut($token, '2026-07-06T17:00:00+07:00')->assertUnauthorized();

        $this->assertNull(Attendance::where('user_id', $intern->user_id)->value('check_out_time'));
    }

    public function test_no_new_attendance_is_accepted_after_the_end_date(): void
    {
        $intern = $this->internEndingMonday();
        $token = $this->tokenFor($intern);
        $message = 'Masa magang Anda telah berakhir (berakhir 06-07-2026), sehingga tidak dapat melakukan absensi.';

        $this->at('2026-07-07 08:00:00');

        $this->checkIn($token)
            ->assertUnprocessable()
            ->assertJsonPath('message', $message);
        $this->checkIn($token, [
            'captured_at' => '2026-07-07T07:55:00+07:00',
            'client_event_id' => self::EVENT_A,
        ])
            ->assertUnprocessable()
            ->assertJsonPath('message', $message);

        $this->assertDatabaseCount('attendances', 0);
    }
}
