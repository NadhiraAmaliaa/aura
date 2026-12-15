<?php

namespace Tests\Feature\Api\V1\Attendance;

use App\Models\Attendance;
use App\Models\AttendanceLocation;
use App\Models\Intern;
use App\Models\LateArrivalNotice;
use App\Models\NonWorkingDay;
use App\Models\User;
use App\Models\WorkingHour;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The Izin Datang Terlambat (IDT) check-in / check-out lock.
 *
 * After an IDT, captures stay locked until the Master Absensi start time has
 * passed (08:00:00 blocked, 08:00:01 allowed and late). The status rules are
 * unchanged (Dinas stays present). Decision B4: a capture made before the
 * notice (same second included), e.g. an offline check-in synced later, stays
 * valid and is never lost.
 *
 * Times are naive Asia/Jakarta wall-clock values unless an offset is given.
 */
class AttendanceLateArrivalLockTest extends TestCase
{
    use RefreshDatabase;

    private const NEAR_LAT = 3.5952000;

    private const NEAR_LNG = 98.6722000;

    private const LOCKED_CHECK_IN = 'Anda telah mengajukan Izin Datang Terlambat. Check In dapat dilakukan setelah pukul 08:00.';

    private int $officeId;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-07-06 07:00:00')); // Monday

        WorkingHour::ensureSeeded();

        $this->officeId = AttendanceLocation::create([
            'name' => 'Kantor Pusat',
            'latitude' => self::NEAR_LAT,
            'longitude' => self::NEAR_LNG,
            'radius' => 200,
            'is_active' => true,
        ])->id;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function activeInternUser(): User
    {
        $user = User::factory()->create(['role' => 'intern']);

        Intern::factory()->create([
            'user_id' => $user->id,
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'status' => Intern::STATUS_ACTIVE,
        ]);

        return $user->fresh();
    }

    /**
     * Submit today's notice through the API at the given server time.
     */
    private function submitNoticeAt(User $user, string $serverTime): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-06 '.$serverTime));
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/late-arrival-notices', ['reason' => 'Ban motor bocor di jalan.'])
            ->assertCreated();
    }

    /**
     * Sync a queued check-in captured at [$capturedAt] while the server clock
     * reads [$syncedAt] (defaults to the capture time: an online capture).
     */
    private function checkIn(
        string $capturedAt,
        string $workMode = Attendance::WORK_MODE_WFH,
        ?string $syncedAt = null,
        ?string $eventId = null,
    ): TestResponse {
        Carbon::setTestNow(Carbon::parse($syncedAt ?? $capturedAt));

        $payload = [
            'work_mode' => $workMode,
            'captured_at' => $capturedAt,
            'client_event_id' => $eventId ?? (string) Str::uuid(),
            'auto_time_enabled' => true,
        ];

        if ($workMode === Attendance::WORK_MODE_WFO) {
            $payload += $this->officeSnapshot();
        }

        return $this->postJson('/api/v1/attendance/check-in', $payload);
    }

    /**
     * Sync a queued check-out; [$atOffice] adds the WFO geofence snapshot.
     */
    private function checkOut(string $capturedAt, ?string $syncedAt = null, bool $atOffice = false): TestResponse
    {
        Carbon::setTestNow(Carbon::parse($syncedAt ?? $capturedAt));

        $payload = [
            'captured_at' => $capturedAt,
            'client_event_id' => (string) Str::uuid(),
            'auto_time_enabled' => true,
        ];

        if ($atOffice) {
            $payload += $this->officeSnapshot();
        }

        return $this->postJson('/api/v1/attendance/check-out', $payload);
    }

    /**
     * Coordinates inside the office radius plus its frozen geofence snapshot.
     *
     * @return array<string, mixed>
     */
    private function officeSnapshot(): array
    {
        return [
            'latitude' => self::NEAR_LAT,
            'longitude' => self::NEAR_LNG,
            'office_id' => $this->officeId,
            'office_latitude' => self::NEAR_LAT,
            'office_longitude' => self::NEAR_LNG,
            'office_radius' => 200,
            'office_name' => 'Kantor Pusat',
        ];
    }

    public function test_without_a_notice_check_in_is_unchanged(): void
    {
        Sanctum::actingAs($this->activeInternUser());
        $this->checkIn('2026-07-06T07:59:59')->assertCreated()->assertJsonPath('data.status', 'present');

        Sanctum::actingAs($this->activeInternUser());
        $this->checkIn('2026-07-06T08:00:01')->assertCreated()->assertJsonPath('data.status', 'late');
    }

    public function test_captures_after_the_notice_are_locked_up_to_and_including_the_start(): void
    {
        $user = $this->activeInternUser();
        $this->submitNoticeAt($user, '07:30:00');

        foreach (['07:31:00', '07:59:59', '08:00:00'] as $time) {
            $this->checkIn('2026-07-06T'.$time)
                ->assertStatus(422)
                ->assertJsonPath('message', self::LOCKED_CHECK_IN);
        }

        $this->assertDatabaseCount('attendances', 0);

        $this->checkIn('2026-07-06T08:00:01')
            ->assertCreated()
            ->assertJsonPath('data.status', 'late')
            ->assertJsonPath('data.check_in_time', '08:00');
    }

    public function test_after_the_lock_wfo_and_wfh_are_late_and_dinas_stays_present(): void
    {
        $expected = [
            Attendance::WORK_MODE_WFO => 'late',
            Attendance::WORK_MODE_WFH => 'late',
            Attendance::WORK_MODE_DINAS => 'present',
        ];

        foreach ($expected as $mode => $status) {
            $user = $this->activeInternUser();
            $this->submitNoticeAt($user, '07:30:00');

            $this->checkIn('2026-07-06T08:00:01', $mode)
                ->assertCreated()
                ->assertJsonPath('data.work_mode', $mode)
                ->assertJsonPath('data.status', $status);
        }
    }

    public function test_dinas_is_locked_before_the_start_like_the_other_modes(): void
    {
        $user = $this->activeInternUser();
        $this->submitNoticeAt($user, '07:30:00');

        $this->checkIn('2026-07-06T07:45:00', Attendance::WORK_MODE_DINAS)
            ->assertStatus(422)
            ->assertJsonPath('message', self::LOCKED_CHECK_IN);
    }

    public function test_the_lock_follows_the_master_absensi_start_time(): void
    {
        WorkingHour::where('day_of_week', 1)->firstOrFail()->update(['start_time' => '07:40']);

        $user = $this->activeInternUser();
        $this->submitNoticeAt($user, '07:35:00');

        $this->checkIn('2026-07-06T07:40:00')
            ->assertStatus(422)
            ->assertJsonPath(
                'message',
                'Anda telah mengajukan Izin Datang Terlambat. Check In dapat dilakukan setelah pukul 07:40.'
            );

        $this->checkIn('2026-07-06T07:40:01')
            ->assertCreated()
            ->assertJsonPath('data.status', 'late');
    }

    public function test_offline_check_in_captured_before_the_notice_syncs_and_stays_valid(): void
    {
        // 07:50 check-in queued offline on the device; the notice is submitted
        // at 07:55 (e.g. from another device); the queue syncs at 09:00.
        $user = $this->activeInternUser();
        $this->submitNoticeAt($user, '07:55:00');

        $this->checkIn('2026-07-06T07:50:00', Attendance::WORK_MODE_WFO, '2026-07-06 09:00:00')
            ->assertCreated()
            ->assertJsonPath('data.status', 'present')
            ->assertJsonPath('data.check_in_time', '07:50');

        $this->checkOut('2026-07-06T17:00:00', '2026-07-06 17:05:00', atOffice: true)
            ->assertOk()
            ->assertJsonPath('data.check_out_time', '17:00');

        $this->assertDatabaseHas('attendances', [
            'user_id' => $user->id,
            'status' => 'present',
            'check_in_captured_at' => '2026-07-06 07:50:00',
            'check_out_captured_at' => '2026-07-06 17:00:00',
        ]);
        $this->assertSame(1, LateArrivalNotice::where('user_id', $user->id)->count());
    }

    public function test_a_capture_in_the_same_second_as_the_notice_counts_as_before_it(): void
    {
        $user = $this->activeInternUser();
        $this->submitNoticeAt($user, '07:55:00');

        $this->checkIn('2026-07-06T07:55:00', Attendance::WORK_MODE_WFH, '2026-07-06 09:00:00')
            ->assertCreated()
            ->assertJsonPath('data.status', 'present');
    }

    public function test_a_capture_one_second_after_the_notice_is_locked_even_when_synced_late(): void
    {
        $user = $this->activeInternUser();
        $this->submitNoticeAt($user, '07:55:00');

        $this->checkIn('2026-07-06T07:55:01', Attendance::WORK_MODE_WFH, '2026-07-06 09:00:00')
            ->assertStatus(422)
            ->assertJsonPath('message', self::LOCKED_CHECK_IN);

        $this->assertDatabaseCount('attendances', 0);
    }

    public function test_a_replayed_accepted_check_in_is_returned_unchanged(): void
    {
        $user = $this->activeInternUser();
        Sanctum::actingAs($user);
        $eventId = (string) Str::uuid();

        $first = $this->checkIn('2026-07-06T07:50:00', Attendance::WORK_MODE_WFH, null, $eventId)
            ->assertCreated()
            ->json('data.id');

        // Two-device race: the notice lands after the check-in was accepted.
        $notice = LateArrivalNotice::factory()->create(['user_id' => $user->id]);
        $notice->forceFill(['created_at' => Carbon::parse('2026-07-06 07:55:00')])->save();

        $this->checkIn('2026-07-06T07:50:00', Attendance::WORK_MODE_WFH, '2026-07-06 09:00:00', $eventId)
            ->assertOk()
            ->assertJsonPath('data.id', $first)
            ->assertJsonPath('data.status', 'present');

        $this->assertDatabaseCount('attendances', 1);
    }

    public function test_check_out_is_locked_until_the_start_too(): void
    {
        $user = $this->activeInternUser();
        Sanctum::actingAs($user);

        $this->checkIn('2026-07-06T07:50:00')->assertCreated();

        $notice = LateArrivalNotice::factory()->create(['user_id' => $user->id]);
        $notice->forceFill(['created_at' => Carbon::parse('2026-07-06 07:55:00')])->save();

        $this->checkOut('2026-07-06T07:58:00')
            ->assertStatus(422)
            ->assertJsonPath(
                'message',
                'Anda telah mengajukan Izin Datang Terlambat. Check Out dapat dilakukan setelah pukul 08:00.'
            );

        $this->checkOut('2026-07-06T17:00:00')
            ->assertOk()
            ->assertJsonPath('data.check_out_time', '17:00');
    }

    public function test_a_holiday_registered_after_the_notice_lifts_the_lock(): void
    {
        $user = $this->activeInternUser();
        $this->submitNoticeAt($user, '07:30:00');

        NonWorkingDay::create([
            'date' => '2026-07-06',
            'name' => 'Libur Nasional',
            'type' => 'national_holiday',
        ]);

        $this->checkIn('2026-07-06T07:45:00')
            ->assertCreated()
            ->assertJsonPath('data.status', 'present');
    }

    public function test_a_device_in_another_timezone_uses_its_own_wall_clock_like_the_status(): void
    {
        // Notice at 06:30 WIB (07:30 WITA). The device is on WITA (+08:00).
        $user = $this->activeInternUser();
        $this->submitNoticeAt($user, '06:30:00');

        $this->checkIn('2026-07-06T07:59:59+08:00', Attendance::WORK_MODE_WFH, '2026-07-06 07:00:00')
            ->assertStatus(422)
            ->assertJsonPath('message', self::LOCKED_CHECK_IN);

        $this->checkIn('2026-07-06T08:00:01+08:00', Attendance::WORK_MODE_WFH, '2026-07-06 07:01:00')
            ->assertCreated()
            ->assertJsonPath('data.status', 'late')
            ->assertJsonPath('data.attendance_date', '2026-07-06');
    }

    public function test_notices_of_other_users_or_other_days_do_not_lock(): void
    {
        $user = $this->activeInternUser();
        $other = $this->activeInternUser();

        LateArrivalNotice::factory()->create(['user_id' => $user->id, 'notice_date' => '2026-07-03']);
        $this->submitNoticeAt($other, '07:30:00');

        Sanctum::actingAs($user);

        $this->checkIn('2026-07-06T07:45:00')
            ->assertCreated()
            ->assertJsonPath('data.status', 'present');
    }

    public function test_the_kill_switch_does_not_lift_an_existing_lock(): void
    {
        $user = $this->activeInternUser();
        $this->submitNoticeAt($user, '07:30:00');

        config(['features.late_arrival_notice' => false]);

        $this->checkIn('2026-07-06T07:45:00')
            ->assertStatus(422)
            ->assertJsonPath('message', self::LOCKED_CHECK_IN);
    }

    public function test_the_lock_is_the_exact_complement_of_the_late_status(): void
    {
        $captures = ['07:59:58', '07:59:59', '08:00:00', '08:00:01', '08:00:02', '08:30:00'];

        foreach ($captures as $time) {
            $user = $this->activeInternUser();
            $this->submitNoticeAt($user, '07:00:00');

            $moment = Carbon::parse('2026-07-06 '.$time);
            $wouldBeLate = Attendance::determineStatus($moment, Attendance::WORK_MODE_WFH) === 'late';

            $response = $this->checkIn('2026-07-06T'.$time);

            if ($wouldBeLate) {
                $response->assertCreated()->assertJsonPath('data.status', 'late');
            } else {
                $response->assertStatus(422)->assertJsonPath('message', self::LOCKED_CHECK_IN);
            }
        }
    }
}
