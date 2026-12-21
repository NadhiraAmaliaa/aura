<?php

namespace Tests\Feature\Api\V1\LateArrival;

use App\Models\Attendance;
use App\Models\Intern;
use App\Models\LateArrivalNotice;
use App\Models\LeaveRequest;
use App\Models\NonWorkingDay;
use App\Models\User;
use App\Models\WorkingHour;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * POST /api/v1/late-arrival-notices: same-day, online-only Izin Datang
 * Terlambat submission rules (decisions B1, B2, B5, B6, B7, T1, T3).
 *
 * Times are naive Asia/Jakarta wall-clock values, like the attendance tests.
 */
class LateArrivalNoticeStoreTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/v1/late-arrival-notices';

    protected function setUp(): void
    {
        parent::setUp();

        // Monday, before the 08:00 start.
        Carbon::setTestNow(Carbon::parse('2026-07-06 07:45:00'));

        WorkingHour::ensureSeeded();
        Storage::fake('local');
        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function activeInternUser(array $internAttributes = []): User
    {
        $user = User::factory()->create(['role' => 'intern']);

        Intern::factory()->create(array_merge([
            'user_id' => $user->id,
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'status' => Intern::STATUS_ACTIVE,
        ], $internAttributes));

        return $user->fresh();
    }

    public function test_requires_authentication(): void
    {
        $this->postJson(self::ENDPOINT, ['reason' => 'Ban motor bocor di jalan.'])
            ->assertUnauthorized();
    }

    public function test_staff_cannot_submit(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        $this->postJson(self::ENDPOINT, ['reason' => 'Ban motor bocor di jalan.'])
            ->assertForbidden();

        $this->assertDatabaseCount('late_arrival_notices', 0);
    }

    public function test_submits_todays_notice_without_attachment(): void
    {
        $user = $this->activeInternUser();
        Sanctum::actingAs($user);

        $this->postJson(self::ENDPOINT, ['reason' => '  Ban motor bocor di jalan.  '])
            ->assertCreated()
            ->assertJsonPath('message', 'Izin Datang Terlambat berhasil dikirim.')
            ->assertJsonPath('data.code', 'IDT')
            ->assertJsonPath('data.date', '2026-07-06')
            ->assertJsonPath('data.reason', 'Ban motor bocor di jalan.')
            ->assertJsonPath('data.has_attachment', false)
            ->assertJsonPath('data.attachment_name', null)
            ->assertJsonPath('data.submitted_at', '2026-07-06T07:45:00+07:00');

        $notice = LateArrivalNotice::where('user_id', $user->id)->sole();
        $this->assertSame('2026-07-06', $notice->notice_date->toDateString());
        $this->assertNull($notice->attachment_path);

        // A notice never creates or edits an attendance record.
        $this->assertDatabaseCount('attendances', 0);
    }

    public function test_attachment_is_stored_on_the_private_disk_only(): void
    {
        $user = $this->activeInternUser();
        Sanctum::actingAs($user);

        $this->post(self::ENDPOINT, [
            'reason' => 'Mengantar orang tua ke rumah sakit.',
            'attachment' => UploadedFile::fake()->create('surat dokter.pdf', 120, 'application/pdf'),
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.has_attachment', true)
            ->assertJsonPath('data.attachment_name', 'surat dokter.pdf')
            ->assertJsonMissingPath('data.attachment_path')
            ->assertJsonMissingPath('data.attachment_url');

        $notice = LateArrivalNotice::where('user_id', $user->id)->sole();
        $this->assertStringStartsWith('late-arrival-notices/', $notice->attachment_path);
        Storage::disk('local')->assertExists($notice->attachment_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_reason_is_required_and_between_5_and_500_characters(): void
    {
        Sanctum::actingAs($this->activeInternUser());

        foreach ([null, '   ', 'abcd', str_repeat('a', 501)] as $reason) {
            $this->postJson(self::ENDPOINT, ['reason' => $reason])
                ->assertStatus(422)
                ->assertJsonValidationErrorFor('reason');
        }

        $this->postJson(self::ENDPOINT, ['reason' => str_repeat('a', 500)])
            ->assertCreated();
    }

    public function test_attachment_type_and_size_are_validated(): void
    {
        Sanctum::actingAs($this->activeInternUser());

        $this->post(self::ENDPOINT, [
            'reason' => 'Ban motor bocor di jalan.',
            'attachment' => UploadedFile::fake()->create('catatan.txt', 10, 'text/plain'),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrorFor('attachment');

        $this->post(self::ENDPOINT, [
            'reason' => 'Ban motor bocor di jalan.',
            'attachment' => UploadedFile::fake()->create('besar.pdf', 5121, 'application/pdf'),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrorFor('attachment');

        $this->assertDatabaseCount('late_arrival_notices', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_client_supplied_date_is_ignored(): void
    {
        $user = $this->activeInternUser();
        Sanctum::actingAs($user);

        $this->postJson(self::ENDPOINT, [
            'reason' => 'Ban motor bocor di jalan.',
            'notice_date' => '2026-07-07',
            'date' => '2026-07-07',
        ])->assertCreated()->assertJsonPath('data.date', '2026-07-06');
    }

    public function test_exactly_at_the_start_time_is_still_accepted(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-06 08:00:00'));
        Sanctum::actingAs($this->activeInternUser());

        $this->postJson(self::ENDPOINT, ['reason' => 'Ban motor bocor di jalan.'])
            ->assertCreated();
    }

    public function test_after_the_start_time_is_rejected(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-06 08:00:01'));
        Sanctum::actingAs($this->activeInternUser());

        $this->postJson(self::ENDPOINT, ['reason' => 'Ban motor bocor di jalan.'])
            ->assertStatus(422)
            ->assertJsonPath(
                'message',
                'Batas pengajuan Izin Datang Terlambat adalah pukul 08:00. Silakan lakukan Check In.'
            );

        $this->assertDatabaseCount('late_arrival_notices', 0);
    }

    public function test_the_start_time_follows_master_absensi(): void
    {
        // Monday start moved to 07:30: 07:45 is already past it.
        WorkingHour::where('day_of_week', 1)->firstOrFail()->update(['start_time' => '07:30']);
        Sanctum::actingAs($this->activeInternUser());

        $this->postJson(self::ENDPOINT, ['reason' => 'Ban motor bocor di jalan.'])
            ->assertStatus(422)
            ->assertJsonPath(
                'message',
                'Batas pengajuan Izin Datang Terlambat adalah pukul 07:30. Silakan lakukan Check In.'
            );
    }

    public function test_weekend_is_rejected(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-11 07:45:00')); // Saturday
        Sanctum::actingAs($this->activeInternUser());

        $this->postJson(self::ENDPOINT, ['reason' => 'Ban motor bocor di jalan.'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Hari ini bukan hari kerja, sehingga Izin Datang Terlambat tidak diperlukan.');
    }

    public function test_registered_holiday_is_rejected(): void
    {
        NonWorkingDay::create([
            'date' => '2026-07-06',
            'name' => 'Libur Nasional',
            'type' => 'national_holiday',
        ]);
        Sanctum::actingAs($this->activeInternUser());

        $this->postJson(self::ENDPOINT, ['reason' => 'Ban motor bocor di jalan.'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Hari ini bukan hari kerja, sehingga Izin Datang Terlambat tidak diperlukan.');
    }

    public function test_intern_outside_the_internship_period_is_rejected(): void
    {
        Sanctum::actingAs($this->activeInternUser([
            'start_date' => '2026-07-07',
            'end_date' => '2026-12-31',
        ]));

        $this->postJson(self::ENDPOINT, ['reason' => 'Ban motor bocor di jalan.'])
            ->assertStatus(422)
            ->assertJsonPath(
                'message',
                'Masa magang Anda tidak aktif hari ini, sehingga tidak dapat mengajukan Izin Datang Terlambat.'
            );
    }

    public function test_intern_without_profile_is_rejected(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'intern']));

        $this->postJson(self::ENDPOINT, ['reason' => 'Ban motor bocor di jalan.'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Profil magang Anda belum lengkap. Silakan hubungi administrator.');
    }

    public function test_approved_or_pending_leave_today_is_rejected_but_rejected_leave_is_not(): void
    {
        $message = 'Anda memiliki pengajuan izin/sakit untuk hari ini, sehingga tidak dapat mengajukan Izin Datang Terlambat.';

        foreach (['approved', 'pending'] as $status) {
            $user = $this->activeInternUser();
            LeaveRequest::factory()->sakit()->create([
                'user_id' => $user->id,
                'start_date' => '2026-07-06',
                'end_date' => '2026-07-06',
                'status' => $status,
            ]);
            Sanctum::actingAs($user);

            $this->postJson(self::ENDPOINT, ['reason' => 'Ban motor bocor di jalan.'])
                ->assertStatus(422)
                ->assertJsonPath('message', $message);
        }

        $user = $this->activeInternUser();
        LeaveRequest::factory()->izin()->create([
            'user_id' => $user->id,
            'start_date' => '2026-07-06',
            'end_date' => '2026-07-06',
            'status' => 'rejected',
        ]);
        Sanctum::actingAs($user);

        $this->postJson(self::ENDPOINT, ['reason' => 'Ban motor bocor di jalan.'])
            ->assertCreated();
    }

    public function test_existing_attendance_today_conflicts(): void
    {
        $user = $this->activeInternUser();
        Attendance::factory()->create([
            'user_id' => $user->id,
            'attendance_date' => '2026-07-06',
            'check_in_time' => '07:40',
            'status' => 'present',
            'work_mode' => Attendance::WORK_MODE_WFO,
        ]);
        Sanctum::actingAs($user);

        $this->postJson(self::ENDPOINT, ['reason' => 'Ban motor bocor di jalan.'])
            ->assertStatus(409)
            ->assertJsonPath(
                'message',
                'Anda sudah melakukan Check In hari ini, sehingga tidak dapat mengajukan Izin Datang Terlambat.'
            );

        $this->assertDatabaseCount('late_arrival_notices', 0);
    }

    public function test_second_notice_the_same_day_conflicts_and_keeps_the_first(): void
    {
        $user = $this->activeInternUser();
        Sanctum::actingAs($user);

        $this->postJson(self::ENDPOINT, ['reason' => 'Ban motor bocor di jalan.'])->assertCreated();

        Carbon::setTestNow(Carbon::parse('2026-07-06 07:50:00'));

        $this->post(self::ENDPOINT, [
            'reason' => 'Alasan kedua yang berbeda.',
            'attachment' => UploadedFile::fake()->create('kedua.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Anda sudah mengajukan Izin Datang Terlambat hari ini.');

        $notice = LateArrivalNotice::where('user_id', $user->id)->sole();
        $this->assertSame('Ban motor bocor di jalan.', $notice->reason);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_yesterdays_notice_does_not_block_today(): void
    {
        $user = $this->activeInternUser();
        LateArrivalNotice::factory()->create([
            'user_id' => $user->id,
            'notice_date' => '2026-07-03',
        ]);
        Sanctum::actingAs($user);

        $this->postJson(self::ENDPOINT, ['reason' => 'Ban motor bocor di jalan.'])
            ->assertCreated();
    }

    public function test_kill_switch_closes_new_submissions(): void
    {
        config(['features.late_arrival_notice' => false]);
        Sanctum::actingAs($this->activeInternUser());

        $this->postJson(self::ENDPOINT, ['reason' => 'Ban motor bocor di jalan.'])
            ->assertForbidden()
            ->assertJsonPath('message', 'Fitur Izin Datang Terlambat sedang tidak tersedia.');

        $this->assertDatabaseCount('late_arrival_notices', 0);
    }
}
