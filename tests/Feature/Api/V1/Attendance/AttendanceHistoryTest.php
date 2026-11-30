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
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttendanceHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Monday 6 July 2026.
        Carbon::setTestNow(Carbon::parse('2026-07-06 09:00:00'));

        // Default calendar (Mon-Fri working) and a fresh per-request cache.
        WorkingHour::ensureSeeded();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        WorkingHour::flushCache();

        parent::tearDown();
    }

    /**
     * Create an active intern user for 2026 and return the user.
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

    /**
     * Create a deterministic attendance record for the user on a date.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function record(User $user, string $date, array $overrides = []): Attendance
    {
        return Attendance::factory()->create(array_merge([
            'user_id' => $user->id,
            'attendance_date' => $date,
            'check_in_time' => '07:55',
            'check_out_time' => '17:00',
            'status' => 'present',
            'work_mode' => Attendance::WORK_MODE_WFO,
        ], $overrides));
    }

    /**
     * Create the attendance rows an approved leave produces for each covered
     * date (no times, status mapped from the leave type), plus the leave itself.
     */
    private function approvedLeaveRows(User $user, string $type, string $start, string $end): void
    {
        $leave = LeaveRequest::factory()->approved()->create([
            'user_id' => $user->id,
            'type' => $type,
            'start_date' => $start,
            'end_date' => $end,
        ]);

        for ($day = Carbon::parse($start); $day->lessThanOrEqualTo(Carbon::parse($end)); $day->addDay()) {
            $this->record($user, $day->toDateString(), [
                'check_in_time' => null,
                'check_out_time' => null,
                'status' => Attendance::statusForLeaveType($type),
                'work_mode' => null,
                'notes' => 'Otomatis dari pengajuan '.$leave->request_number.'.',
            ]);
        }
    }

    /**
     * The attendance dates in a history response, in response order.
     *
     * @return array<int, string>
     */
    private function dates(TestResponse $response): array
    {
        return array_column($response->json('data.items'), 'attendance_date');
    }

    public function test_history_requires_authentication(): void
    {
        $this->getJson('/api/v1/attendance/history')->assertUnauthorized();
    }

    public function test_history_returns_records_newest_first(): void
    {
        $user = $this->activeInternUser();

        Attendance::factory()->create([
            'user_id' => $user->id,
            'attendance_date' => '2026-07-01',
            'status' => 'present',
            'work_mode' => Attendance::WORK_MODE_WFO,
        ]);
        Attendance::factory()->create([
            'user_id' => $user->id,
            'attendance_date' => '2026-07-03',
            'status' => 'late',
            'work_mode' => Attendance::WORK_MODE_WFH,
        ]);
        Attendance::factory()->create([
            'user_id' => $user->id,
            'attendance_date' => '2026-07-06',
            'status' => 'present',
            'work_mode' => Attendance::WORK_MODE_DINAS,
        ]);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/attendance/history');

        $response->assertOk()
            ->assertJsonPath('data.pagination.total', 3)
            ->assertJsonPath('data.pagination.current_page', 1)
            ->assertJsonPath('data.pagination.has_more', false)
            ->assertJsonCount(3, 'data.items')
            // Newest record first.
            ->assertJsonPath('data.items.0.attendance_date', '2026-07-06')
            ->assertJsonPath('data.items.1.attendance_date', '2026-07-03')
            ->assertJsonPath('data.items.2.attendance_date', '2026-07-01');
    }

    public function test_history_only_returns_the_authenticated_intern_records(): void
    {
        $user = $this->activeInternUser();
        $other = $this->activeInternUser();

        Attendance::factory()->create([
            'user_id' => $user->id,
            'attendance_date' => '2026-07-01',
            'status' => 'present',
            'work_mode' => Attendance::WORK_MODE_WFO,
        ]);
        Attendance::factory()->create([
            'user_id' => $other->id,
            'attendance_date' => '2026-07-02',
            'status' => 'present',
            'work_mode' => Attendance::WORK_MODE_WFO,
        ]);

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/attendance/history')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.attendance_date', '2026-07-01');
    }

    public function test_history_paginates_and_reports_more_pages(): void
    {
        $user = $this->activeInternUser();

        // 20 records on consecutive working days (1-26 June 2026, weekends
        // skipped); per_page=15 -> two pages.
        $day = Carbon::parse('2026-06-01');
        for ($created = 0; $created < 20; $day->addDay()) {
            if ($day->isWeekend()) {
                continue;
            }

            $this->record($user, $day->toDateString());
            $created++;
        }

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/attendance/history')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 20)
            ->assertJsonPath('data.pagination.last_page', 2)
            ->assertJsonPath('data.pagination.has_more', true)
            ->assertJsonCount(15, 'data.items');

        $this->getJson('/api/v1/attendance/history?page=2')
            ->assertOk()
            ->assertJsonPath('data.pagination.current_page', 2)
            ->assertJsonPath('data.pagination.has_more', false)
            ->assertJsonCount(5, 'data.items');
    }

    public function test_history_clamps_per_page_to_the_allowed_maximum(): void
    {
        $user = $this->activeInternUser();

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/attendance/history?per_page=999')
            ->assertOk()
            ->assertJsonPath('data.pagination.per_page', 50);
    }

    public function test_history_without_month_returns_working_day_records_across_months(): void
    {
        $user = $this->activeInternUser();

        $this->record($user, '2026-05-29'); // Fri
        $this->record($user, '2026-05-30'); // Sat
        $this->record($user, '2026-06-30'); // Tue
        $this->record($user, '2026-07-05'); // Sun
        $this->record($user, '2026-07-06'); // Mon

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/attendance/history')->assertOk();

        $this->assertSame(['2026-07-06', '2026-06-30', '2026-05-29'], $this->dates($response));
        $response->assertJsonPath('data.pagination.total', 3);

        // An empty value is treated as omitted.
        $this->assertSame(
            ['2026-07-06', '2026-06-30', '2026-05-29'],
            $this->dates($this->getJson('/api/v1/attendance/history?month=')->assertOk()),
        );
    }

    public function test_history_excludes_records_on_weekends_and_registered_holidays(): void
    {
        $user = $this->activeInternUser();

        NonWorkingDay::factory()->create([
            'date' => '2026-07-03',
            'type' => NonWorkingDay::TYPE_NATIONAL_HOLIDAY,
        ]);

        $this->record($user, '2026-07-02'); // Thu
        $this->record($user, '2026-07-03'); // Fri, registered holiday
        $this->record($user, '2026-07-04'); // Sat
        $this->record($user, '2026-07-05'); // Sun
        $this->record($user, '2026-07-06'); // Mon

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/attendance/history')->assertOk();

        $this->assertSame(['2026-07-06', '2026-07-02'], $this->dates($response));
        $response->assertJsonPath('data.pagination.total', 2);
    }

    public function test_history_excludes_a_holiday_on_the_most_recent_record_date(): void
    {
        $user = $this->activeInternUser();

        NonWorkingDay::factory()->create([
            'date' => '2026-07-06',
            'type' => NonWorkingDay::TYPE_COLLECTIVE_LEAVE,
        ]);

        $this->record($user, '2026-07-01');
        $this->record($user, '2026-07-06');

        Sanctum::actingAs($user);

        $this->assertSame(
            ['2026-07-01'],
            $this->dates($this->getJson('/api/v1/attendance/history')->assertOk()),
        );
        $this->assertSame(
            ['2026-07-01'],
            $this->dates($this->getJson('/api/v1/attendance/history?month=2026-07')->assertOk()),
        );
    }

    public function test_history_follows_the_configured_working_day_calendar(): void
    {
        $user = $this->activeInternUser();

        // Saturday becomes a working day and Friday a non-working day. Saved
        // through the model so the per-request calendar cache is flushed.
        WorkingHour::where('day_of_week', 6)->firstOrFail()->update([
            'is_working_day' => true,
            'start_time' => '08:00',
            'end_time' => '12:00',
        ]);
        WorkingHour::where('day_of_week', 5)->firstOrFail()->update([
            'is_working_day' => false,
            'start_time' => null,
            'end_time' => null,
        ]);

        $this->record($user, '2026-07-02'); // Thu, working
        $this->record($user, '2026-07-03'); // Fri, configured non-working
        $this->record($user, '2026-07-04'); // Sat, configured working
        $this->record($user, '2026-07-05'); // Sun, non-working

        Sanctum::actingAs($user);

        $this->assertSame(
            ['2026-07-04', '2026-07-02'],
            $this->dates($this->getJson('/api/v1/attendance/history')->assertOk()),
        );
    }

    public function test_history_lists_leave_records_on_working_days_only(): void
    {
        $user = $this->activeInternUser();

        // Fri 3 - Mon 6 July: approval writes a row for every covered date,
        // including the weekend.
        $this->approvedLeaveRows($user, 'sakit', '2026-07-03', '2026-07-06');

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/attendance/history?month=2026-07')->assertOk();

        $this->assertSame(['2026-07-06', '2026-07-03'], $this->dates($response));
        $response->assertJsonPath('data.pagination.total', 2)
            ->assertJsonPath('data.items.0.status', 'sick')
            ->assertJsonPath('data.items.0.status_label', 'Sakit')
            ->assertJsonPath('data.items.0.check_in_time', null)
            ->assertJsonPath('data.items.1.status', 'sick');

        // The weekend rows still exist; they are only hidden from history.
        $this->assertSame(4, Attendance::where('user_id', $user->id)->count());
    }

    public function test_history_filters_by_month_with_inclusive_bounds(): void
    {
        $user = $this->activeInternUser();

        $this->record($user, '2026-06-30'); // Tue, previous month
        $this->record($user, '2026-07-01'); // Wed, first day
        $this->record($user, '2026-07-31'); // Fri, last day
        $this->record($user, '2026-08-03'); // Mon, next month

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/attendance/history?month=2026-07')->assertOk();

        $this->assertSame(['2026-07-31', '2026-07-01'], $this->dates($response));
        $response->assertJsonPath('data.pagination.total', 2)
            ->assertJsonPath('data.pagination.has_more', false);
    }

    public function test_history_excludes_a_holiday_on_the_last_day_of_the_selected_month(): void
    {
        $user = $this->activeInternUser();

        NonWorkingDay::factory()->create([
            'date' => '2026-07-31', // Fri, last day of July
            'type' => NonWorkingDay::TYPE_NATIONAL_HOLIDAY,
        ]);

        $this->record($user, '2026-07-30'); // Thu
        $this->record($user, '2026-07-31'); // Fri, registered holiday
        $this->record($user, '2026-08-03'); // Mon, next month

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/attendance/history?month=2026-07')->assertOk();

        $this->assertSame(['2026-07-30'], $this->dates($response));
        $response->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.pagination.has_more', false);

        // The following month is unaffected by the July holiday.
        $this->assertSame(
            ['2026-08-03'],
            $this->dates($this->getJson('/api/v1/attendance/history?month=2026-08')->assertOk()),
        );
    }

    public function test_history_month_filter_respects_year_boundaries(): void
    {
        $user = $this->activeInternUser();

        $this->record($user, '2025-12-31'); // Wed
        $this->record($user, '2026-01-01'); // Thu
        $this->record($user, '2026-01-02'); // Fri

        Sanctum::actingAs($user);

        $this->assertSame(
            ['2025-12-31'],
            $this->dates($this->getJson('/api/v1/attendance/history?month=2025-12')->assertOk()),
        );
        $this->assertSame(
            ['2026-01-02', '2026-01-01'],
            $this->dates($this->getJson('/api/v1/attendance/history?month=2026-01')->assertOk()),
        );
    }

    public function test_history_month_does_not_overflow_on_late_days_of_the_month(): void
    {
        $user = $this->activeInternUser();

        $this->record($user, '2026-02-02'); // Mon
        $this->record($user, '2026-03-02'); // Mon
        $this->record($user, '2026-11-02'); // Mon
        $this->record($user, '2026-12-01'); // Tue

        Sanctum::actingAs($user);

        // On 31 Oct, "2026-11" used to resolve to December.
        Carbon::setTestNow(Carbon::parse('2026-10-31 09:00:00'));
        $this->assertSame(
            ['2026-11-02'],
            $this->dates($this->getJson('/api/v1/attendance/history?month=2026-11')->assertOk()),
        );

        // On 30 Jan, "2026-02" used to resolve to March.
        Carbon::setTestNow(Carbon::parse('2026-01-30 09:00:00'));
        $this->assertSame(
            ['2026-02-02'],
            $this->dates($this->getJson('/api/v1/attendance/history?month=2026-02')->assertOk()),
        );
    }

    public function test_history_with_a_malformed_month_falls_back_to_the_current_month(): void
    {
        $user = $this->activeInternUser();

        $this->record($user, '2026-06-30');
        $this->record($user, '2026-07-01');

        Sanctum::actingAs($user);

        // Same fallback as the dashboard recap: today is July 2026.
        foreach (['2026-13', '2026-00', 'juli', '2026-7'] as $month) {
            $this->assertSame(
                ['2026-07-01'],
                $this->dates($this->getJson('/api/v1/attendance/history?month='.$month)->assertOk()),
                "month={$month}",
            );
        }
    }

    public function test_history_reads_the_month_from_the_query_string_only(): void
    {
        $user = $this->activeInternUser();

        $this->record($user, '2026-06-30');
        $this->record($user, '2026-07-01');

        Sanctum::actingAs($user);

        // A month in the request body is ignored: no month filter applies.
        $this->assertSame(
            ['2026-07-01', '2026-06-30'],
            $this->dates($this->json('GET', '/api/v1/attendance/history', ['month' => '2026-06'])->assertOk()),
        );

        // A whitespace-only query value is treated as omitted.
        $this->assertSame(
            ['2026-07-01', '2026-06-30'],
            $this->dates($this->getJson('/api/v1/attendance/history?month=%20%20')->assertOk()),
        );
    }

    public function test_history_paginates_after_filtering(): void
    {
        $user = $this->activeInternUser();

        // Every day of July 2026: 23 working days + 8 weekend days.
        for ($day = Carbon::parse('2026-07-01'); $day->month === 7; $day->addDay()) {
            $this->record($user, $day->toDateString());
        }
        // Outside the requested month.
        $this->record($user, '2026-06-30');
        $this->record($user, '2026-08-03');

        Sanctum::actingAs($user);

        $first = $this->getJson('/api/v1/attendance/history?month=2026-07')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 23)
            ->assertJsonPath('data.pagination.per_page', 15)
            ->assertJsonPath('data.pagination.last_page', 2)
            ->assertJsonPath('data.pagination.has_more', true)
            ->assertJsonCount(15, 'data.items');

        $second = $this->getJson('/api/v1/attendance/history?month=2026-07&page=2')
            ->assertOk()
            ->assertJsonPath('data.pagination.current_page', 2)
            ->assertJsonPath('data.pagination.has_more', false)
            ->assertJsonCount(8, 'data.items');

        $dates = [...$this->dates($first), ...$this->dates($second)];

        $this->assertCount(23, array_unique($dates));
        $this->assertSame('2026-07-31', $dates[0]);
        $this->assertSame('2026-07-01', $dates[22]);

        $sorted = $dates;
        rsort($sorted);
        $this->assertSame($sorted, $dates, 'Pages must stay newest first.');

        foreach ($dates as $date) {
            $this->assertFalse(Carbon::parse($date)->isWeekend(), "{$date} is a weekend");
        }
    }

    public function test_history_month_filter_only_returns_the_authenticated_intern_records(): void
    {
        $user = $this->activeInternUser();
        $other = $this->activeInternUser();

        $this->record($user, '2026-07-01');
        $this->record($other, '2026-07-02');
        $this->record($other, '2026-07-03');

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/attendance/history?month=2026-07')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.attendance_date', '2026-07-01');
    }
}
