<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Intern;
use App\Models\LateArrivalNotice;
use App\Models\LeaveRequest;
use App\Models\NonWorkingDay;
use App\Models\User;
use App\Models\WorkingHour;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator as Paginated;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Read-only dashboard data for a single intern's attendance.
 *
 * Produces the pieces the mobile attendance screens need:
 *  - the "today" snapshot (working hours, today's record and any approved
 *    leave covering today),
 *  - a monthly recap (present / late / permission / sick / dinas / absent), and
 *  - the paginated history of existing records on working days, optionally
 *    with the month's unrecorded elapsed working days (response-only).
 *
 * All attendance business rules (working days, non-working days, late status)
 * live in the models; this service only reads and aggregates them. It performs
 * a single in-memory pass over the month using pre-fetched maps to avoid N+1
 * queries, mirroring {@see AttendanceReportService}.
 */
class InternAttendanceSummaryService
{
    /**
     * Build the today snapshot for the user.
     *
     * @return array<string, mixed>
     */
    public function todaySnapshot(User $user): array
    {
        $today = Carbon::today();

        $attendance = Attendance::where('user_id', $user->id)
            ->whereDate('attendance_date', $today)
            ->first();

        $leave = LeaveRequest::approvedCovering($user->id, $today)->first();

        $lateArrivalNotice = LateArrivalNotice::forUserOn($user->id, $today)->first();

        return [
            'date' => $today->toDateString(),
            'is_working_day' => ! Attendance::isNonWorkingDay($today),
            'work_hours' => [
                'start' => WorkingHour::startTimeFor($today),
                'end' => WorkingHour::endTimeFor($today),
            ],
            'attendance' => $attendance,
            'leave' => $leave === null ? null : [
                'type' => $leave->type,
                'type_label' => $leave->typeLabel(),
            ],
            // Today's Izin Datang Terlambat notice, if any. The app caches it
            // with the snapshot so its offline check-in lock survives restarts.
            'late_arrival_notice' => $lateArrivalNotice,
        ];
    }

    /**
     * Build the monthly attendance recap for the user.
     *
     * Counts are derived by walking every day of the month once. Working days
     * outside the intern's active period are ignored; future working days with
     * no record yet are not counted as absent.
     *
     * @return array<string, mixed>
     */
    public function monthlySummary(User $user, Carbon $month): array
    {
        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth();
        $today = Carbon::today();

        $intern = $user->intern;

        $attendances = $this->attendancesByDate($user->id, $start, $end);
        $leaves = $this->approvedLeaves($user->id, $start, $end);
        $holidays = $this->holidaySet($start, $end);

        $counts = [
            'hadir' => 0,
            'terlambat' => 0,
            'izin' => 0,
            'sakit' => 0,
            'dinas' => 0,
            'tidak_absen' => 0,
        ];

        for ($day = $start->copy(); $day->lessThanOrEqualTo($end); $day->addDay()) {
            if (! $this->isWorkingDay($day, $holidays)) {
                continue;
            }

            if ($intern !== null && ! $intern->isWithinPeriod($day)) {
                continue;
            }

            $attendance = $attendances->get($day->toDateString());
            $leave = $this->leaveCovering($leaves, $day);

            if ($attendance !== null && $attendance->check_in_time !== null) {
                $counts['hadir']++;

                if ($attendance->status === 'late') {
                    $counts['terlambat']++;
                }

                if ($attendance->work_mode === Attendance::WORK_MODE_DINAS) {
                    $counts['dinas']++;
                }

                continue;
            }

            if ($leave !== null) {
                if ($leave->type === 'sakit') {
                    $counts['sakit']++;
                } else {
                    $counts['izin']++;
                }

                continue;
            }

            // Only elapsed working days can count as an absence.
            if ($day->lessThanOrEqualTo($today)) {
                $counts['tidak_absen']++;
            }
        }

        return array_merge(['month' => $start->format('Y-m')], $counts);
    }

    /**
     * Paginate the user's attendance history, most recent first.
     *
     * Only records that fall on a working day (same rule as the monthly recap)
     * are listed. When a [month] is given the list is limited to that calendar
     * month. Both filters are applied before pagination so the page totals
     * describe the filtered set.
     *
     * By default only existing records are returned. With [includeMissing] and
     * a [month], the elapsed working days the monthly recap counts as "Tidak
     * Absen" and that have no record are added as plain dates (Carbon), merged
     * with the records newest first before pagination. They are response-only:
     * nothing is written to the database. Without a month the flag is ignored.
     *
     * @return LengthAwarePaginator<int, Attendance|Carbon>
     */
    public function history(User $user, ?Carbon $month, int $perPage, bool $includeMissing = false): LengthAwarePaginator
    {
        $query = Attendance::query()->where('user_id', $user->id);

        if ($month !== null) {
            // whereDate keeps both bounds inclusive however the driver stores
            // the date column (plain date on SQL Server, datetime text on SQLite).
            $query->whereDate('attendance_date', '>=', $month->copy()->startOfMonth()->toDateString())
                ->whereDate('attendance_date', '<=', $month->copy()->endOfMonth()->toDateString());
        }

        $query->whereNotIn('id', $this->nonWorkingDayRecordIds(clone $query));

        if ($month === null || ! $includeMissing) {
            return $query->orderByDesc('attendance_date')->paginate($perPage);
        }

        return $this->historyWithMissingDays($user, $month, $query, $perPage);
    }

    /**
     * Merge the month's working-day records with its unrecorded elapsed
     * working days, newest first, and paginate the result in memory.
     *
     * A month holds at most 31 entries, so loading it whole is cheap. Records
     * are unique per user and date, and a missing day is only produced for a
     * date without a record, so no date appears twice.
     *
     * @param  Builder<Attendance>  $records
     * @return LengthAwarePaginator<int, Attendance|Carbon>
     */
    private function historyWithMissingDays(User $user, Carbon $month, Builder $records, int $perPage): LengthAwarePaginator
    {
        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth();

        $existing = $records->orderByDesc('attendance_date')->orderByDesc('id')->get();

        $recordedDates = $existing
            ->map(fn (Attendance $a): string => $a->attendance_date->toDateString())
            ->flip();

        /** @var Collection<int, Attendance|Carbon> $items */
        $items = $existing
            ->toBase()
            ->concat($this->unrecordedWorkingDays($user, $start, $end, $recordedDates))
            ->sortByDesc(fn (Attendance|Carbon $item): string => $item instanceof Attendance
                ? $item->attendance_date->toDateString()
                : $item->toDateString())
            ->values();

        $page = Paginator::resolveCurrentPage();

        return new Paginated(
            $items->forPage($page, $perPage)->values(),
            $items->count(),
            $perPage,
            $page,
            ['path' => Paginator::resolveCurrentPath()],
        );
    }

    /**
     * Elapsed working days in the range with no attendance record and no
     * approved leave, oldest first.
     *
     * These are exactly the days the monthly recap counts as "Tidak Absen":
     * same working-day calendar and registered holidays, same internship
     * period, same approved-leave rule, and only up to today (today counts
     * until the intern checks in). Days that already have a record are skipped
     * because the record itself is listed.
     *
     * @param  Collection<string, int>  $recordedDates  date strings with a record
     * @return Collection<int, Carbon>
     */
    private function unrecordedWorkingDays(User $user, Carbon $start, Carbon $end, Collection $recordedDates): Collection
    {
        $today = Carbon::today();
        $last = $end->lessThan($today) ? $end : $today;

        $intern = $user->intern;

        // Upper bounds are padded by a day: these lookups compare plain date
        // strings, which miss the last day where the driver stores dates as
        // datetime text (SQLite). Extra entries are harmless; only days inside
        // the range are checked.
        $paddedEnd = $end->copy()->addDay();
        $holidays = $this->holidaySet($start, $paddedEnd);
        $leaves = $this->approvedLeaves($user->id, $start, $paddedEnd);

        $days = collect();

        for ($day = $start->copy(); $day->lessThanOrEqualTo($last); $day->addDay()) {
            if (! $this->isWorkingDay($day, $holidays)) {
                continue;
            }

            if ($intern !== null && ! $intern->isWithinPeriod($day)) {
                continue;
            }

            if ($recordedDates->has($day->toDateString())) {
                continue;
            }

            if ($this->leaveCovering($leaves, $day) !== null) {
                continue;
            }

            $days->push($day->copy());
        }

        return $days;
    }

    /**
     * Attendances for the user in the range, keyed by date string.
     *
     * @return Collection<string, Attendance>
     */
    private function attendancesByDate(int $userId, Carbon $start, Carbon $end): Collection
    {
        return Attendance::where('user_id', $userId)
            ->whereBetween('attendance_date', [$start->toDateString(), $end->toDateString()])
            ->get()
            ->keyBy(fn (Attendance $a): string => $a->attendance_date->toDateString());
    }

    /**
     * IDs of the candidate records that fall on a non-working day.
     *
     * The working-day rule needs the configured calendar plus registered
     * holidays, which cannot be expressed portably in SQL, so the candidates'
     * dates are loaded (id + date only) and checked in memory with the same
     * helpers as the monthly recap. Excluding by id keeps the final query
     * independent of how the date column is stored.
     *
     * @param  Builder<Attendance>  $candidates
     * @return array<int, int>
     */
    private function nonWorkingDayRecordIds(Builder $candidates): array
    {
        /** @var Collection<int, Carbon> $dates */
        $dates = $candidates->pluck('attendance_date', 'id');

        if ($dates->isEmpty()) {
            return [];
        }

        // The upper bound is padded by a day: holidaySet() compares plain date
        // strings, which misses the last day where the driver stores dates as
        // datetime text (SQLite). Extra entries are harmless; only dates inside
        // the candidate range are looked up.
        $holidays = $this->holidaySet($dates->min(), $dates->max()->copy()->addDay());

        return $dates
            ->reject(fn (Carbon $date): bool => $this->isWorkingDay($date, $holidays))
            ->keys()
            ->all();
    }

    /**
     * Approved leave requests overlapping the range for the user.
     *
     * @return Collection<int, LeaveRequest>
     */
    private function approvedLeaves(int $userId, Carbon $start, Carbon $end): Collection
    {
        return LeaveRequest::where('user_id', $userId)
            ->where('status', 'approved')
            ->where('start_date', '<=', $end->toDateString())
            ->where('end_date', '>=', $start->toDateString())
            ->get();
    }

    /**
     * Registered non-working days in the range, as a set of date strings.
     *
     * @return Collection<string, string>
     */
    private function holidaySet(Carbon $start, Carbon $end): Collection
    {
        return NonWorkingDay::whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->pluck('date')
            ->map(fn ($date): string => Carbon::parse($date)->toDateString())
            ->flip();
    }

    /**
     * Whether a day is a working day (configured working day and not a holiday).
     *
     * @param  Collection<string, string>  $holidays
     */
    private function isWorkingDay(Carbon $day, Collection $holidays): bool
    {
        return WorkingHour::isWorkingDay($day) && ! $holidays->has($day->toDateString());
    }

    /**
     * The approved leave that covers the given day, or null.
     *
     * @param  Collection<int, LeaveRequest>  $leaves
     */
    private function leaveCovering(Collection $leaves, Carbon $day): ?LeaveRequest
    {
        return $leaves->first(function (LeaveRequest $leave) use ($day): bool {
            return $day->betweenIncluded($leave->start_date, $leave->end_date);
        });
    }
}
