<?php

namespace Tests\Feature\Api\V1\Attendance;

use App\Models\Attendance;
use App\Models\Intern;
use App\Models\LeaveRequest;
use App\Models\NonWorkingDay;
use App\Models\User;
use App\Models\WorkingHour;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Opt-in `include_missing=1` on GET /api/v1/attendance/history: the month's
 * elapsed working days without a record are listed as response-only
 * `not_recorded` items, following the monthly recap's "Tidak Absen" rule.
 */
class AttendanceHistoryMissingDaysTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Keys every history item carries, record or missing day.
     */
    private const ITEM_KEYS = [
        'id',
        'attendance_date',
        'check_in_time',
        'check_out_time',
        'check_in_latitude',
        'check_in_longitude',
        'check_out_latitude',
        'check_out_longitude',
        'status',
        'status_label',
        'work_mode',
        'work_mode_label',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Monday 6 July 2026, before the 08:00 start (no check-in yet).
        Carbon::setTestNow(Carbon::parse('2026-07-06 07:30:00'));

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
     * Create an intern user with the given internship period, signed in.
     */
    private function signedInIntern(string $start = '2026-01-01', string $end = '2026-12-31'): User
    {
        $user = $this->internUser($start, $end);

        Sanctum::actingAs($user);

        return $user;
    }

    private function internUser(string $start = '2026-01-01', string $end = '2026-12-31'): User
    {
        $user = User::factory()->create(['role' => 'intern']);

        Intern::factory()->create([
            'user_id' => $user->id,
            'start_date' => $start,
            'end_date' => $end,
            'status' => Intern::STATUS_ACTIVE,
        ]);

        return $user->fresh();
    }

    /**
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
     * An approved leave plus the time-less attendance rows its approval
     * writes for every covered date.
     */
    private function approvedLeaveRows(User $user, string $type, string $start, string $end): void
    {
        $leave = $this->leave($user, $type, $start, $end, 'approved');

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

    private function leave(User $user, string $type, string $start, string $end, string $status): LeaveRequest
    {
        $factory = LeaveRequest::factory();

        $factory = match ($status) {
            'approved' => $factory->approved(),
            'rejected' => $factory->rejected(),
            default => $factory,
        };

        return $factory->create([
            'user_id' => $user->id,
            'type' => $type,
            'start_date' => $start,
            'end_date' => $end,
        ]);
    }

    private function history(string $query): TestResponse
    {
        return $this->getJson('/api/v1/attendance/history?'.$query)->assertOk();
    }

    /**
     * @return array<int, string>
     */
    private function dates(TestResponse $response): array
    {
        return array_column($response->json('data.items'), 'attendance_date');
    }

    /**
     * @return array<int, string>
     */
    private function statuses(TestResponse $response): array
    {
        return array_column($response->json('data.items'), 'status');
    }

    /**
     * @return array<int, string>
     */
    private function missingDates(TestResponse $response): array
    {
        return array_values(array_map(
            fn (array $item): string => $item['attendance_date'],
            array_filter(
                $response->json('data.items'),
                fn (array $item): bool => $item['status'] === 'not_recorded',
            ),
        ));
    }

    public function test_without_the_flag_a_month_lists_existing_records_only(): void
    {
        $user = $this->signedInIntern();
        $record = $this->record($user, '2026-07-02', [
            'check_in_latitude' => null,
            'check_in_longitude' => null,
            'check_out_latitude' => null,
            'check_out_longitude' => null,
        ]);

        $queries = [
            'month=2026-07',
            'month=2026-07&include_missing=0',
            'month=2026-07&include_missing=false',
            'month=2026-07&include_missing=',
            'month=2026-07&include_missing=abc',
        ];

        foreach ($queries as $query) {
            $response = $this->history($query);

            $this->assertSame(['2026-07-02'], $this->dates($response), $query);
            $response->assertJsonPath('data.pagination.total', 1)
                ->assertJsonPath('data.pagination.last_page', 1)
                ->assertJsonPath('data.pagination.has_more', false);

            // The record item keeps its exact shape (older builds need an id).
            $this->assertSame([
                'id' => $record->id,
                'attendance_date' => '2026-07-02',
                'check_in_time' => '07:55',
                'check_out_time' => '17:00',
                'check_in_latitude' => null,
                'check_in_longitude' => null,
                'check_out_latitude' => null,
                'check_out_longitude' => null,
                'status' => 'present',
                'status_label' => 'Hadir',
                'work_mode' => 'wfo',
                'work_mode_label' => 'WFO',
            ], $response->json('data.items.0'), $query);
        }
    }

    public function test_the_flag_is_ignored_without_a_month(): void
    {
        $user = $this->signedInIntern();
        $this->record($user, '2026-06-30');
        $this->record($user, '2026-07-02');

        foreach (['include_missing=1', 'month=&include_missing=1', 'month=%20&include_missing=1'] as $query) {
            $response = $this->history($query);

            $this->assertSame(['2026-07-02', '2026-06-30'], $this->dates($response), $query);
            $this->assertSame([], $this->missingDates($response), $query);
            $response->assertJsonPath('data.pagination.total', 2);
        }
    }

    public function test_the_flag_is_read_from_the_query_string_only(): void
    {
        $user = $this->signedInIntern();
        $this->record($user, '2026-07-02');

        $response = $this->json('GET', '/api/v1/attendance/history?month=2026-07', ['include_missing' => '1'])
            ->assertOk();

        $this->assertSame(['2026-07-02'], $this->dates($response));
    }

    public function test_lists_elapsed_working_days_without_a_record_newest_first(): void
    {
        $user = $this->signedInIntern();
        $record = $this->record($user, '2026-07-02'); // Thu

        foreach (['include_missing=1', 'include_missing=true'] as $flag) {
            $response = $this->history('month=2026-07&'.$flag);

            // Today (Mon 6) is listed before check-in; the weekend and the
            // rest of the month are not.
            $this->assertSame(['2026-07-06', '2026-07-03', '2026-07-02', '2026-07-01'], $this->dates($response), $flag);
            $this->assertSame(['not_recorded', 'not_recorded', 'present', 'not_recorded'], $this->statuses($response), $flag);
            $response->assertJsonPath('data.pagination.total', 4)
                ->assertJsonPath('data.pagination.current_page', 1)
                ->assertJsonPath('data.pagination.last_page', 1)
                ->assertJsonPath('data.pagination.has_more', false)
                ->assertJsonPath('data.items.2.id', $record->id);

            $this->assertSame([
                'id' => null,
                'attendance_date' => '2026-07-06',
                'check_in_time' => null,
                'check_out_time' => null,
                'check_in_latitude' => null,
                'check_in_longitude' => null,
                'check_out_latitude' => null,
                'check_out_longitude' => null,
                'status' => 'not_recorded',
                'status_label' => 'Tidak Absen',
                'work_mode' => null,
                'work_mode_label' => null,
            ], $response->json('data.items.0'), $flag);

            // Records and missing days share one shape.
            foreach ($response->json('data.items') as $item) {
                $this->assertSame(self::ITEM_KEYS, array_keys($item), $flag);
            }
        }
    }

    public function test_today_is_listed_as_its_record_once_checked_in(): void
    {
        $user = $this->signedInIntern();
        Carbon::setTestNow(Carbon::parse('2026-07-06 08:10:00'));
        $record = $this->record($user, '2026-07-06', [
            'check_in_time' => '08:05',
            'check_out_time' => null,
            'status' => 'late',
        ]);

        $response = $this->history('month=2026-07&include_missing=1');

        $this->assertSame(['2026-07-06', '2026-07-03', '2026-07-02', '2026-07-01'], $this->dates($response));
        $response->assertJsonPath('data.items.0.id', $record->id)
            ->assertJsonPath('data.items.0.status', 'late')
            ->assertJsonPath('data.items.0.check_out_time', null)
            ->assertJsonPath('data.pagination.total', 4);
    }

    public function test_skips_weekends_registered_holidays_and_configured_non_working_days(): void
    {
        $user = $this->signedInIntern();
        Carbon::setTestNow(Carbon::parse('2026-07-13 07:30:00')); // Mon

        // Saturday becomes a working day. Saved through the model so the
        // per-request calendar cache is flushed.
        WorkingHour::where('day_of_week', 6)->firstOrFail()->update([
            'is_working_day' => true,
            'start_time' => '08:00',
            'end_time' => '12:00',
        ]);

        NonWorkingDay::factory()->create(['date' => '2026-07-03', 'type' => NonWorkingDay::TYPE_NATIONAL_HOLIDAY]);
        NonWorkingDay::factory()->create(['date' => '2026-07-08', 'type' => NonWorkingDay::TYPE_COLLECTIVE_LEAVE]);

        // A record on a non-working day stays hidden and adds nothing.
        $this->record($user, '2026-07-05'); // Sun

        $response = $this->history('month=2026-07&include_missing=1');

        $this->assertSame([
            '2026-07-13',
            '2026-07-11', // Sat, configured working day
            '2026-07-10',
            '2026-07-09',
            '2026-07-07',
            '2026-07-06',
            '2026-07-04', // Sat, configured working day
            '2026-07-02',
            '2026-07-01',
        ], $this->dates($response));
        $this->assertSame(array_fill(0, 9, 'not_recorded'), $this->statuses($response));
        $response->assertJsonPath('data.pagination.total', 9);
    }

    public function test_approved_leave_days_are_not_listed_as_missing(): void
    {
        $user = $this->signedInIntern();
        Carbon::setTestNow(Carbon::parse('2026-07-10 07:30:00')); // Fri

        // Approved sick leave with its attendance rows: the rows are listed.
        $this->approvedLeaveRows($user, 'sakit', '2026-07-02', '2026-07-03');
        // Approved leave without rows: covered, so not missing (recap: Izin).
        $this->leave($user, 'izin', '2026-07-07', '2026-07-07', 'approved');
        // Pending and rejected leave do not cover a day.
        $this->leave($user, 'izin', '2026-07-08', '2026-07-08', 'pending');
        $this->leave($user, 'izin', '2026-07-09', '2026-07-09', 'rejected');

        $response = $this->history('month=2026-07&include_missing=1');

        $this->assertSame(
            ['2026-07-10', '2026-07-09', '2026-07-08', '2026-07-06', '2026-07-03', '2026-07-02', '2026-07-01'],
            $this->dates($response),
        );
        $this->assertSame(
            ['not_recorded', 'not_recorded', 'not_recorded', 'not_recorded', 'sick', 'sick', 'not_recorded'],
            $this->statuses($response),
        );
        $response->assertJsonPath('data.pagination.total', 7);
    }

    public function test_follows_the_internship_period(): void
    {
        $this->signedInIntern('2026-07-08', '2026-07-22');
        Carbon::setTestNow(Carbon::parse('2026-08-10 07:30:00'));

        $response = $this->history('month=2026-07&include_missing=1');

        $this->assertSame([
            '2026-07-22', '2026-07-21', '2026-07-20',
            '2026-07-17', '2026-07-16', '2026-07-15', '2026-07-14', '2026-07-13',
            '2026-07-10', '2026-07-09', '2026-07-08',
        ], $this->dates($response));
        $response->assertJsonPath('data.pagination.total', 11);

        // Months before the start and after the end have nothing to list.
        foreach (['2026-06', '2026-08'] as $month) {
            $this->history("month={$month}&include_missing=1")
                ->assertJsonPath('data.items', [])
                ->assertJsonPath('data.pagination.total', 0)
                ->assertJsonPath('data.pagination.last_page', 1)
                ->assertJsonPath('data.pagination.has_more', false);
        }
    }

    public function test_future_months_and_future_days_are_not_listed(): void
    {
        $this->signedInIntern();

        $this->history('month=2026-08&include_missing=1')
            ->assertJsonPath('data.items', [])
            ->assertJsonPath('data.pagination.total', 0);

        $dates = $this->dates($this->history('month=2026-07&include_missing=1'));
        foreach ($dates as $date) {
            $this->assertLessThanOrEqual('2026-07-06', $date);
        }
    }

    public function test_respects_month_end_boundaries(): void
    {
        $user = $this->signedInIntern('2025-12-01', '2026-12-31');
        Carbon::setTestNow(Carbon::parse('2026-08-03 07:30:00')); // Mon

        // Leave starting on the last day of June and a holiday on the last
        // day of July: both must be honoured on the range end date.
        $this->leave($user, 'izin', '2026-06-30', '2026-06-30', 'approved');
        NonWorkingDay::factory()->create(['date' => '2026-07-31', 'type' => NonWorkingDay::TYPE_NATIONAL_HOLIDAY]);
        $this->record($user, '2026-06-26'); // Fri

        // June: 22 working days, minus the leave on the 30th.
        $june = $this->history('month=2026-06&include_missing=1&per_page=50');
        $juneDates = $this->dates($june);
        $this->assertCount(21, $juneDates);
        $this->assertSame('2026-06-29', $juneDates[0]);
        $this->assertSame('2026-06-01', $juneDates[20]);
        $this->assertNotContains('2026-06-30', $juneDates);
        $this->assertSame(1, count(array_keys($juneDates, '2026-06-26')));
        $june->assertJsonPath('data.pagination.total', 21);

        // July: 23 working days, minus the holiday on the 31st.
        $july = $this->history('month=2026-07&include_missing=1&per_page=50');
        $julyDates = $this->dates($july);
        $this->assertCount(22, $julyDates);
        $this->assertSame('2026-07-30', $julyDates[0]);
        $this->assertSame('2026-07-01', $julyDates[21]);

        // August: only today so far; nothing leaks from July.
        $this->assertSame(['2026-08-03'], $this->dates($this->history('month=2026-08&include_missing=1')));

        // Year boundary: December ends on Wed 31, January starts on Thu 1.
        $december = $this->dates($this->history('month=2025-12&include_missing=1&per_page=50'));
        $this->assertSame('2025-12-31', $december[0]);
        $this->assertSame('2025-12-01', end($december));
        $this->assertCount(23, $december);

        $january = $this->dates($this->history('month=2026-01&include_missing=1&per_page=50'));
        $this->assertSame('2026-01-30', $january[0]); // 31 Jan is a Saturday
        $this->assertSame('2026-01-01', end($january));
        foreach ([...$december, ...$january] as $date) {
            $this->assertFalse(Carbon::parse($date)->isWeekend(), "{$date} is a weekend");
        }
    }

    public function test_merges_before_paginating_newest_first(): void
    {
        $user = $this->signedInIntern();
        Carbon::setTestNow(Carbon::parse('2026-08-03 07:30:00'));

        // Records on July's Mondays and Wednesdays; the other working days
        // are missing. Plus a hidden weekend record and next month's record.
        $recorded = ['2026-07-01', '2026-07-06', '2026-07-08', '2026-07-13', '2026-07-15',
            '2026-07-20', '2026-07-22', '2026-07-27', '2026-07-29'];
        foreach ($recorded as $date) {
            $this->record($user, $date);
        }
        $this->record($user, '2026-07-04'); // Sat
        $this->record($user, '2026-08-03');

        $pages = [];
        foreach ([1 => [10, true], 2 => [10, true], 3 => [3, false]] as $page => [$count, $hasMore]) {
            $pages[$page] = $this->history("month=2026-07&include_missing=1&per_page=10&page={$page}")
                ->assertJsonCount($count, 'data.items')
                ->assertJsonPath('data.pagination.current_page', $page)
                ->assertJsonPath('data.pagination.per_page', 10)
                ->assertJsonPath('data.pagination.total', 23)
                ->assertJsonPath('data.pagination.last_page', 3)
                ->assertJsonPath('data.pagination.has_more', $hasMore);
        }

        $items = array_merge(...array_map(fn (TestResponse $r): array => $r->json('data.items'), $pages));
        $dates = array_column($items, 'attendance_date');

        $this->assertCount(23, array_unique($dates));
        $this->assertSame('2026-07-31', $dates[0]);
        $this->assertSame('2026-07-01', $dates[22]);

        $sorted = $dates;
        rsort($sorted);
        $this->assertSame($sorted, $dates, 'Pages must stay newest first.');

        foreach ($items as $item) {
            $isRecord = in_array($item['attendance_date'], $recorded, true);

            $this->assertSame($isRecord ? 'present' : 'not_recorded', $item['status'], $item['attendance_date']);
            $this->assertSame($isRecord, $item['id'] !== null, $item['attendance_date']);
        }

        // A page past the end is empty but keeps the totals.
        $this->history('month=2026-07&include_missing=1&per_page=10&page=4')
            ->assertJsonPath('data.items', [])
            ->assertJsonPath('data.pagination.total', 23)
            ->assertJsonPath('data.pagination.last_page', 3)
            ->assertJsonPath('data.pagination.has_more', false);
    }

    public function test_missing_days_match_the_monthly_recap_tidak_absen_count(): void
    {
        $user = $this->signedInIntern('2026-07-02', '2026-12-31');
        Carbon::setTestNow(Carbon::parse('2026-07-20 07:30:00')); // Mon

        NonWorkingDay::factory()->create(['date' => '2026-07-10', 'type' => NonWorkingDay::TYPE_NATIONAL_HOLIDAY]);
        $this->record($user, '2026-07-06');
        $this->record($user, '2026-07-07', ['check_in_time' => '08:20', 'status' => 'late']);
        $this->record($user, '2026-07-13', ['work_mode' => Attendance::WORK_MODE_DINAS]);
        $this->record($user, '2026-07-04'); // Sat, hidden
        $this->approvedLeaveRows($user, 'sakit', '2026-07-14', '2026-07-15');
        $this->leave($user, 'izin', '2026-07-16', '2026-07-16', 'approved');
        $this->leave($user, 'izin', '2026-07-17', '2026-07-17', 'pending');

        $summary = $this->getJson('/api/v1/attendance/dashboard?month=2026-07')->assertOk();
        $history = $this->history('month=2026-07&include_missing=1');

        $missing = $this->missingDates($history);

        $this->assertSame(['2026-07-20', '2026-07-17', '2026-07-09', '2026-07-08', '2026-07-03', '2026-07-02'], $missing);
        $summary->assertJsonPath('data.summary.tidak_absen', count($missing));
        $history->assertJsonPath('data.pagination.total', 11);
    }

    public function test_other_interns_records_do_not_fill_missing_days(): void
    {
        $other = $this->internUser();
        $this->record($other, '2026-07-01');
        $this->record($other, '2026-07-02');

        $this->signedInIntern();

        $response = $this->history('month=2026-07&include_missing=1');

        $this->assertSame(['2026-07-06', '2026-07-03', '2026-07-02', '2026-07-01'], $this->dates($response));
        $this->assertSame(array_fill(0, 4, 'not_recorded'), $this->statuses($response));
    }

    public function test_missing_days_are_never_written_to_the_database(): void
    {
        $user = $this->signedInIntern();
        $this->record($user, '2026-07-02');

        $writes = [];
        DB::listen(function (QueryExecuted $query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });

        $this->history('month=2026-07&include_missing=1')
            ->assertJsonPath('data.pagination.total', 4);
        $this->history('month=2026-07&include_missing=1&per_page=1&page=3');

        $this->assertSame([], $writes);
        $this->assertSame(1, Attendance::count());
    }
}
