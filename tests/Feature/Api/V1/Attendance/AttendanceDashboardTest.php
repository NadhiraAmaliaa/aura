<?php

namespace Tests\Feature\Api\V1\Attendance;

use App\Models\Attendance;
use App\Models\Intern;
use App\Models\LeaveRequest;
use App\Models\NonWorkingDay;
use App\Models\User;
use App\Models\WorkingHour;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttendanceDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Freeze "today" to a known Monday so the recap and today snapshot are
        // deterministic.
        Carbon::setTestNow(Carbon::parse('2026-07-06 09:00:00'));

        WorkingHour::ensureSeeded();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Create an active intern user for July 2026 and return the user.
     */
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

    public function test_dashboard_requires_authentication(): void
    {
        $this->getJson('/api/v1/attendance/dashboard')->assertUnauthorized();
    }

    public function test_dashboard_returns_today_snapshot_and_monthly_recap(): void
    {
        $user = $this->activeInternUser();

        // July 2026 working days: 1 Wed, 2 Thu, 3 Fri, 6 Mon.
        Attendance::factory()->create([
            'user_id' => $user->id,
            'attendance_date' => '2026-07-01',
            'check_in_time' => '07:50',
            'check_out_time' => '17:00',
            'status' => 'present',
            'work_mode' => Attendance::WORK_MODE_WFO,
        ]);
        Attendance::factory()->create([
            'user_id' => $user->id,
            'attendance_date' => '2026-07-02',
            'check_in_time' => '08:30',
            'check_out_time' => '17:00',
            'status' => 'late',
            'work_mode' => Attendance::WORK_MODE_WFO,
        ]);
        Attendance::factory()->create([
            'user_id' => $user->id,
            'attendance_date' => '2026-07-03',
            'check_in_time' => '09:00',
            'check_out_time' => '15:00',
            'status' => 'present',
            'work_mode' => Attendance::WORK_MODE_DINAS,
        ]);
        Attendance::factory()->create([
            'user_id' => $user->id,
            'attendance_date' => '2026-07-06',
            'check_in_time' => '07:45',
            'check_out_time' => null,
            'status' => 'present',
            'work_mode' => Attendance::WORK_MODE_WFO,
        ]);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/attendance/dashboard');

        $response->assertOk()
            ->assertJsonPath('data.today.date', '2026-07-06')
            ->assertJsonPath('data.today.is_working_day', true)
            ->assertJsonPath('data.today.work_hours.start', '08:00')
            ->assertJsonPath('data.today.work_hours.end', '17:00')
            ->assertJsonPath('data.today.attendance.check_in_time', '07:45')
            ->assertJsonPath('data.today.attendance.status', 'present')
            ->assertJsonPath('data.today.leave', null)
            ->assertJsonPath('data.summary.month', '2026-07')
            ->assertJsonPath('data.summary.hadir', 4)
            ->assertJsonPath('data.summary.terlambat', 1)
            ->assertJsonPath('data.summary.dinas', 1)
            ->assertJsonPath('data.summary.izin', 0)
            ->assertJsonPath('data.summary.sakit', 0)
            ->assertJsonPath('data.summary.tidak_absen', 0);
    }

    public function test_dashboard_counts_elapsed_working_days_without_record_as_absent(): void
    {
        $user = $this->activeInternUser();

        // Only one of the four elapsed July working days has a record.
        Attendance::factory()->create([
            'user_id' => $user->id,
            'attendance_date' => '2026-07-01',
            'check_in_time' => '07:50',
            'status' => 'present',
            'work_mode' => Attendance::WORK_MODE_WFO,
        ]);

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/attendance/dashboard')
            ->assertOk()
            ->assertJsonPath('data.summary.hadir', 1)
            // 2, 3 and 6 July are elapsed working days with no record.
            ->assertJsonPath('data.summary.tidak_absen', 3);
    }

    public function test_dashboard_month_does_not_overflow_on_late_days_of_the_month(): void
    {
        Sanctum::actingAs($this->activeInternUser());

        // On 31 Oct, "2026-09" used to resolve to October.
        Carbon::setTestNow(Carbon::parse('2026-10-31 09:00:00'));
        $this->getJson('/api/v1/attendance/dashboard?month=2026-09')
            ->assertOk()
            ->assertJsonPath('data.summary.month', '2026-09');

        // On 30 Jan, "2026-02" used to resolve to March.
        Carbon::setTestNow(Carbon::parse('2026-01-30 09:00:00'));
        $this->getJson('/api/v1/attendance/dashboard?month=2026-02')
            ->assertOk()
            ->assertJsonPath('data.summary.month', '2026-02');

        // A malformed month still falls back to the current month.
        $this->getJson('/api/v1/attendance/dashboard?month=2026-13')
            ->assertOk()
            ->assertJsonPath('data.summary.month', '2026-01');
    }

    public function test_dashboard_recap_for_a_historical_month_keeps_the_existing_rules(): void
    {
        $user = $this->activeInternUser();

        $record = fn (string $date, array $overrides = []) => Attendance::factory()->create(array_merge([
            'user_id' => $user->id,
            'attendance_date' => $date,
            'check_in_time' => '07:50',
            'check_out_time' => '17:00',
            'status' => 'present',
            'work_mode' => Attendance::WORK_MODE_WFO,
        ], $overrides));

        $leave = function (string $type, string $start, string $end) use ($user, $record): void {
            LeaveRequest::factory()->approved()->create([
                'user_id' => $user->id,
                'type' => $type,
                'start_date' => $start,
                'end_date' => $end,
            ]);

            // Rows as written by leave approval, weekend included.
            for ($day = Carbon::parse($start); $day->lessThanOrEqualTo(Carbon::parse($end)); $day->addDay()) {
                $record($day->toDateString(), [
                    'check_in_time' => null,
                    'check_out_time' => null,
                    'status' => Attendance::statusForLeaveType($type),
                    'work_mode' => null,
                ]);
            }
        };

        // June 2026 has 22 Mon-Fri days; Mon 1 June is a registered holiday,
        // leaving 21 working days, all elapsed relative to 6 July.
        NonWorkingDay::factory()->create([
            'date' => '2026-06-01',
            'type' => NonWorkingDay::TYPE_NATIONAL_HOLIDAY,
        ]);

        $record('2026-06-01');                                                      // holiday: ignored
        $record('2026-06-02');                                                      // hadir
        $record('2026-06-03', ['check_in_time' => '08:30', 'status' => 'late']);    // hadir + terlambat
        $record('2026-06-04', ['work_mode' => Attendance::WORK_MODE_DINAS]);        // hadir + dinas
        $record('2026-06-05', ['check_out_time' => null]);                          // hadir (no check-out)
        $record('2026-06-06');                                                      // Saturday: ignored
        $leave('sakit', '2026-06-08', '2026-06-09');                                // sakit x2
        $leave('izin', '2026-06-12', '2026-06-15');                                 // izin x2 (Fri + Mon)

        // A pending leave is not counted as leave.
        LeaveRequest::factory()->create([
            'user_id' => $user->id,
            'type' => 'izin',
            'start_date' => '2026-06-16',
            'end_date' => '2026-06-16',
        ]);

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/attendance/dashboard?month=2026-06')
            ->assertOk()
            // The today card is always today, regardless of the recap month.
            ->assertJsonPath('data.today.date', '2026-07-06')
            ->assertJsonPath('data.summary.month', '2026-06')
            // hadir includes the late and the dinas attendance.
            ->assertJsonPath('data.summary.hadir', 4)
            ->assertJsonPath('data.summary.terlambat', 1)
            ->assertJsonPath('data.summary.dinas', 1)
            ->assertJsonPath('data.summary.sakit', 2)
            ->assertJsonPath('data.summary.izin', 2)
            // 21 working days - 4 hadir - 2 sakit - 2 izin.
            ->assertJsonPath('data.summary.tidak_absen', 13);

        // History for the same month lists the working-day records only.
        $dates = array_column(
            $this->getJson('/api/v1/attendance/history?month=2026-06')->assertOk()->json('data.items'),
            'attendance_date',
        );

        $this->assertSame([
            '2026-06-15', '2026-06-12', '2026-06-09', '2026-06-08',
            '2026-06-05', '2026-06-04', '2026-06-03', '2026-06-02',
        ], $dates);
    }
}
