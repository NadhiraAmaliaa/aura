<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\AttendanceLocation;
use App\Models\InstitutionType;
use App\Models\Intern;
use App\Models\LateArrivalNotice;
use App\Models\LeaveRequest;
use App\Models\WorkingHour;
use App\Support\Geo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Builds the attendance report for a date range.
 *
 * The report is presentation-oriented: for each date in the range it produces
 * one row per intern whose registered internship period covers that date
 * (optionally filtered by program and division). Archiving and the stored
 * status column (including a legacy `inactive`) never hide attendance history.
 * Records are grouped into reporting categories (WFO / WFH / Dinas / Izin /
 * Tidak Absen) rather than raw attendance statuses.
 *
 * The underlying attendance business logic (status, working days, schedules)
 * lives in the models; this service only reads and presents it.
 */
class AttendanceReportService
{
    /**
     * Reporting category keys used by the summary, chart and table.
     */
    public const CATEGORY_WFO = 'wfo';

    public const CATEGORY_WFH = 'wfh';

    public const CATEGORY_DINAS = 'dinas';

    public const CATEGORY_IZIN = 'izin';

    public const CATEGORY_SAKIT = 'sakit';

    public const CATEGORY_ALPHA = 'alpha';

    public const CATEGORY_TIDAK_ABSEN = 'tidak_absen';

    /**
     * Build the report for the given date range.
     *
     * @return array<string, mixed>
     */
    public function build(
        Carbon $startDate,
        Carbon $endDate,
        ?int $programId = null,
        ?int $divisionId = null
    ): array {
        $start = $startDate->copy()->startOfDay();
        $end = $endDate->copy()->startOfDay();

        if ($end->lt($start)) {
            $end = $start->copy();
        }

        // Pre-fetch data for the entire range to avoid N+1.
        $candidates = $this->candidateInterns($start, $end, $programId, $divisionId);
        $allUserIds = $candidates->pluck('user_id')->filter()->values()->all();

        $attendanceMap = $this->attendancesByUserAndDate($allUserIds, $start, $end);
        $leavesByUser = $this->approvedLeavesGroupedByUser($allUserIds, $start, $end);
        $noticeMap = $this->lateArrivalNoticesByUserAndDate($allUserIds, $start, $end);
        $locations = AttendanceLocation::active()->get();

        $allRows = [];
        $hasWorkingDay = false;

        foreach ($this->dateRange($start, $end) as $day) {
            $isWorkingDay = ! Attendance::isNonWorkingDay($day);
            $hasWorkingDay = $hasWorkingDay || $isWorkingDay;
            $dayLabel = WorkingHour::dayLabels()[$day->dayOfWeekIso] ?? '';
            $checkInSchedule = WorkingHour::startTimeFor($day);
            $checkOutSchedule = WorkingHour::endTimeFor($day);

            foreach ($candidates as $intern) {
                if (! $this->isWithinInternship($intern, $day)) {
                    continue;
                }

                $mapKey = $intern->user_id.'_'.$day->toDateString();
                $attendance = $attendanceMap->get($mapKey);
                $leave = $this->findLeaveForDate(
                    $leavesByUser->get($intern->user_id, collect()),
                    $day
                );

                $allRows[] = $this->buildRow(
                    $intern,
                    $attendance,
                    $leave,
                    $day->toDateString(),
                    $dayLabel,
                    $isWorkingDay,
                    $checkInSchedule,
                    $checkOutSchedule,
                    $locations,
                    $noticeMap->get($mapKey)
                );
            }
        }

        // Sort by date then name for consistent output.
        usort($allRows, fn (array $a, array $b): int =>
            $a['tanggal'] !== $b['tanggal']
                ? strcmp($a['tanggal'], $b['tanggal'])
                : strcmp((string) $a['nama'], (string) $b['nama'])
        );

        return [
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            // Every date in the range is a non-working day (calendar only,
            // regardless of who is interning). The page uses it to explain an
            // empty chart; no figure depends on it.
            'only_non_working_days' => ! $hasWorkingDay,
            'summary' => $this->summarize($allRows),
            'chart' => $this->chart($allRows),
            'rows' => $allRows,
        ];
    }

    /**
     * Filter report rows by a free-text search term across the same fields the
     * table searches on, so an export mirrors what the user sees. The summary
     * and chart are recomputed so totals match the filtered rows.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    public function applySearch(array $report, ?string $term): array
    {
        $term = trim((string) $term);

        if ($term === '') {
            return $report;
        }

        $needle = mb_strtolower($term);

        $rows = array_values(array_filter(
            $report['rows'],
            fn (array $row): bool => str_contains(
                mb_strtolower(implode(' ', [
                    $row['nim'], $row['nama'], $row['program'], $row['divisi'],
                    $row['hari'], $row['jenis_absen'], $row['check_in'], $row['check_out'],
                    $row['keterangan'] ?? '',
                ])),
                $needle
            )
        ));

        $report['rows'] = $rows;
        $report['summary'] = $this->summarize($rows);
        $report['chart'] = $this->chart($rows);

        return $report;
    }

    /**
     * Fetch interns whose internship overlaps the date range, optionally
     * filtered. Archived interns are included: reporting follows the
     * registered internship dates only. Per-date filtering is done in PHP via
     * isWithinInternship().
     *
     * @return Collection<int, Intern>
     */
    private function candidateInterns(
        Carbon $start,
        Carbon $end,
        ?int $programId,
        ?int $divisionId
    ): Collection {
        return Intern::query()
            ->withTrashed()
            ->whereHas('user')
            // The institution's type names the identifier in the IDT dialog.
            ->with(['user', 'internProgram', 'divisionRef', 'universityRef.type'])
            ->where(fn ($q) => $q->whereNull('start_date')->orWhere('start_date', '<=', $end->toDateString()))
            ->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>=', $start->toDateString()))
            ->when($programId, fn ($q) => $q->where('intern_program_id', $programId))
            ->when($divisionId, fn ($q) => $q->where('division_id', $divisionId))
            ->get()
            ->sortBy(fn (Intern $intern): string => (string) $intern->user?->name)
            ->values();
    }

    /**
     * Whether the date falls within the intern's registered internship period
     * (in-memory check). The stored status column is deliberately ignored;
     * every working day in the period follows the normal attendance rules.
     */
    private function isWithinInternship(Intern $intern, Carbon $day): bool
    {
        /** @var Carbon|null $startDate */
        $startDate = $intern->start_date;
        /** @var Carbon|null $endDate */
        $endDate = $intern->end_date;

        if ($startDate !== null && $day->lt($startDate)) {
            return false;
        }

        if ($endDate !== null && $day->gt($endDate)) {
            return false;
        }

        return true;
    }

    /**
     * Batch-fetch attendances for the range, keyed by "{user_id}_{date}".
     *
     * @param  array<int, int>  $userIds
     * @return Collection<string, Attendance>
     */
    private function attendancesByUserAndDate(
        array $userIds,
        Carbon $start,
        Carbon $end
    ): Collection {
        if ($userIds === []) {
            return collect();
        }

        return Attendance::query()
            ->whereIn('user_id', $userIds)
            ->whereBetween('attendance_date', [$start->toDateString(), $end->toDateString()])
            ->get()
            ->keyBy(fn (Attendance $a): string => $a->user_id.'_'.$a->attendance_date->toDateString());
    }

    /**
     * Batch-fetch Izin Datang Terlambat notices for the range, keyed by
     * "{user_id}_{date}" (at most one per intern per day).
     *
     * The end bound is "before the next day" rather than whereBetween, so a
     * notice on the last day is also found in SQLite, where date casts are
     * stored with a time part.
     *
     * @param  array<int, int>  $userIds
     * @return Collection<string, LateArrivalNotice>
     */
    private function lateArrivalNoticesByUserAndDate(
        array $userIds,
        Carbon $start,
        Carbon $end
    ): Collection {
        if ($userIds === []) {
            return collect();
        }

        return LateArrivalNotice::query()
            ->whereIn('user_id', $userIds)
            ->where('notice_date', '>=', $start->toDateString())
            ->where('notice_date', '<', $end->copy()->addDay()->toDateString())
            ->get()
            ->keyBy(fn (LateArrivalNotice $n): string => $n->user_id.'_'.$n->notice_date->toDateString());
    }

    /**
     * Batch-fetch approved leaves that overlap the range, grouped by user_id.
     *
     * @param  array<int, int>  $userIds
     * @return Collection<int, Collection<int, LeaveRequest>>
     */
    private function approvedLeavesGroupedByUser(
        array $userIds,
        Carbon $start,
        Carbon $end
    ): Collection {
        if ($userIds === []) {
            return collect();
        }

        return LeaveRequest::query()
            ->whereIn('user_id', $userIds)
            ->where('status', 'approved')
            ->where('start_date', '<=', $end->toDateString())
            ->where('end_date', '>=', $start->toDateString())
            ->get()
            ->groupBy('user_id');
    }

    /**
     * Find the first approved leave for a user that covers the given date.
     *
     * @param  Collection<int, LeaveRequest>  $leaves
     */
    private function findLeaveForDate(Collection $leaves, Carbon $day): ?LeaveRequest
    {
        return $leaves->first(
            fn (LeaveRequest $l): bool => ! $day->lt($l->start_date) && ! $day->gt($l->end_date)
        );
    }

    /**
     * Produce all dates in the inclusive range as Carbon instances.
     *
     * @return array<int, Carbon>
     */
    private function dateRange(Carbon $start, Carbon $end): array
    {
        $dates = [];
        $current = $start->copy();

        while (! $current->gt($end)) {
            $dates[] = $current->copy();
            $current->addDay();
        }

        return $dates;
    }

    /**
     * Build a single report row for an intern on a date.
     *
     * An Izin Datang Terlambat notice only fills the Keterangan column (and
     * its detail); it never adds a row or changes the category, lateness or
     * any summary figure.
     *
     * @param  Collection<int, AttendanceLocation>  $locations
     * @return array<string, mixed>
     */
    private function buildRow(
        Intern $intern,
        ?Attendance $attendance,
        ?LeaveRequest $leave,
        string $date,
        string $dayLabel,
        bool $isWorkingDay,
        ?string $checkInSchedule,
        ?string $checkOutSchedule,
        Collection $locations,
        ?LateArrivalNotice $notice = null
    ): array {
        [$category, $jenisAbsen] = $this->resolveCategory($attendance, $leave);

        $checkInStr = $attendance?->check_in_time?->format('H:i');
        $checkOutStr = $attendance?->check_out_time?->format('H:i');

        // Lateness is derived from the actual check-in time vs the schedule,
        // not from the stored status, so it is always accurate. It only
        // applies to working days: attendance on a holiday, collective leave
        // day, weekend or other non-working day is never late, matching the
        // check-in rule (the weekday schedule ignores registered holidays).
        // Dinas is never late either (see lateArrivalSeconds).
        $lateSeconds = $isWorkingDay
            ? $this->lateArrivalSeconds($checkInStr, $checkInSchedule, $category)
            : null;
        $isLate = ($lateSeconds ?? 0) > 0;

        return [
            'intern_id' => $intern->id,
            'nim' => $intern->nim,
            'nama' => $intern->user?->name,
            'tanggal' => $date,
            'program' => $intern->internProgram?->name,
            'divisi' => $intern->divisionRef?->name ?? $intern->division,
            'hari' => $dayLabel,
            'hari_kerja' => $isWorkingDay,
            'category' => $category,
            'jenis_absen' => $jenisAbsen,
            'is_late' => $isLate,
            'check_in_schedule' => $checkInSchedule,
            'check_in' => $checkInStr,
            'check_in_lat' => $attendance?->check_in_latitude,
            'check_in_long' => $attendance?->check_in_longitude,
            'check_out_schedule' => $checkOutSchedule,
            'check_out' => $checkOutStr,
            'check_out_lat' => $attendance?->check_out_latitude,
            'check_out_long' => $attendance?->check_out_longitude,
            // Computed columns.
            'jam_bekerja' => $this->computeJamBekerja($checkInStr, $checkOutStr),
            'jarak' => $this->computeJarak($attendance, $locations),
            'status_kedatangan' => $this->computeStatusKedatangan($category, $isLate),
            'status_kepulangan' => $this->computeStatusKepulangan($category, $attendance),
            'keterlambatan' => $this->formatKeterlambatan($lateSeconds),
            'keterangan' => $notice !== null ? LateArrivalNotice::CODE : '',
            // Detail for the web dialog. Times are preformatted in the app
            // timezone (Asia/Jakarta) so Inertia does not shift them to UTC.
            'late_arrival_notice' => $notice === null ? null : [
                'id' => $notice->id,
                'reason' => $notice->reason,
                'submitted_at' => $notice->created_at?->format('d-m-Y H:i:s'),
                'has_attachment' => $notice->hasAttachment(),
                'attachment_name' => $notice->attachment_name,
                // One participant: their institution type's own name.
                'identifier_label' => $intern->universityRef?->identifierLabel() ?? InstitutionType::GENERIC_IDENTIFIER_LABEL,
            ],
        ];
    }

    /**
     * Resolve the reporting category and display label for a row.
     *
     * @return array{0: string, 1: string}
     */
    private function resolveCategory(?Attendance $attendance, ?LeaveRequest $leave): array
    {
        if ($attendance !== null) {
            return match ($attendance->status) {
                'present', 'late' => [
                    $attendance->work_mode ?: self::CATEGORY_WFO,
                    Attendance::workModeLabels()[$attendance->work_mode] ?? 'Hadir',
                ],
                'permission' => [self::CATEGORY_IZIN, 'Izin'],
                'sick' => [self::CATEGORY_SAKIT, 'Sakit'],
                'absent' => [self::CATEGORY_ALPHA, 'Alpha'],
                default => [self::CATEGORY_TIDAK_ABSEN, 'Tidak Absen'],
            };
        }

        if ($leave !== null) {
            return $leave->type === 'sakit'
                ? [self::CATEGORY_SAKIT, 'Sakit']
                : [self::CATEGORY_IZIN, 'Izin'];
        }

        return [self::CATEGORY_TIDAK_ABSEN, 'Tidak Absen'];
    }

    /**
     * Calculate working duration (HH:MM:SS) between check-in and check-out.
     * Returns null when check-out is missing.
     */
    private function computeJamBekerja(?string $checkIn, ?string $checkOut): ?string
    {
        if ($checkIn === null || $checkOut === null) {
            return null;
        }

        $in = Carbon::createFromFormat('H:i', $checkIn);
        $out = Carbon::createFromFormat('H:i', $checkOut);

        if ($out->lessThan($in)) {
            // Handle midnight crossover (unlikely but safe).
            $out->addDay();
        }

        $seconds = (int) abs($out->diffInSeconds($in));

        return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }

    /**
     * Calculate the distance in metres from the check-in location to the
     * nearest active attendance location. Returns null when coordinates or
     * locations are unavailable.
     *
     * @param  Collection<int, AttendanceLocation>  $locations
     */
    private function computeJarak(?Attendance $attendance, Collection $locations): ?int
    {
        if ($attendance === null
            || $attendance->check_in_latitude === null
            || $attendance->check_in_longitude === null
            || $locations->isEmpty()
        ) {
            return null;
        }

        $lat = (float) $attendance->check_in_latitude;
        $lng = (float) $attendance->check_in_longitude;
        $minDist = PHP_INT_MAX;

        foreach ($locations as $loc) {
            $dist = $this->haversine($lat, $lng, (float) $loc->latitude, (float) $loc->longitude);
            if ($dist < $minDist) {
                $minDist = $dist;
            }
        }

        return $minDist < PHP_INT_MAX ? (int) round($minDist) : null;
    }

    /**
     * Resolve Status Kedatangan for a row.
     * "Terlambat Datang" when late; "Tidak Absen" when absent; empty otherwise.
     */
    private function computeStatusKedatangan(string $category, bool $isLate): string
    {
        if ($category === self::CATEGORY_TIDAK_ABSEN || $category === self::CATEGORY_ALPHA) {
            return 'Tidak Absen';
        }

        return $isLate ? 'Terlambat Datang' : '';
    }

    /**
     * Resolve Status Kepulangan for a row.
     * "Tidak Check Out" when checked in but no check-out; "Tidak Absen" when
     * absent; empty otherwise.
     */
    private function computeStatusKepulangan(string $category, ?Attendance $attendance): string
    {
        if ($category === self::CATEGORY_TIDAK_ABSEN || $category === self::CATEGORY_ALPHA) {
            return 'Tidak Absen';
        }

        if ($attendance !== null
            && $attendance->check_in_time !== null
            && $attendance->check_out_time === null
        ) {
            return 'Tidak Check Out';
        }

        return '';
    }

    /**
     * Seconds late on arrival = check-in minus schedule.
     *
     * Returns null when there is no arrival to evaluate (absent / leave rows),
     * 0 when the intern arrived on time or early, and the positive difference
     * (in seconds) when late.
     *
     * Dinas (official duty) is never late, whatever the check-in time: it
     * mirrors Attendance::determineStatus, which always records Dinas as
     * present, so the row, the Terlambat card and the Excel agree with the
     * stored status. Dinas still counts as attendance.
     */
    private function lateArrivalSeconds(?string $checkIn, ?string $schedule, string $category): ?int
    {
        if ($checkIn === null
            || $schedule === null
            || $category === self::CATEGORY_TIDAK_ABSEN
            || $category === self::CATEGORY_ALPHA
            || $category === self::CATEGORY_IZIN
            || $category === self::CATEGORY_SAKIT
        ) {
            return null;
        }

        if ($category === self::CATEGORY_DINAS) {
            return 0;
        }

        $scheduleCarbon = Carbon::createFromFormat('H:i', $schedule);
        $checkInCarbon = Carbon::createFromFormat('H:i', $checkIn);

        if ($checkInCarbon->lessThanOrEqualTo($scheduleCarbon)) {
            return 0;
        }

        return (int) abs($checkInCarbon->diffInSeconds($scheduleCarbon));
    }

    /**
     * Format the lateness for display.
     * "0" when on time or not applicable; "HH:MM:SS" difference when late.
     */
    private function formatKeterlambatan(?int $lateSeconds): string
    {
        if ($lateSeconds === null || $lateSeconds <= 0) {
            return '0';
        }

        return sprintf(
            '%02d:%02d:%02d',
            intdiv($lateSeconds, 3600),
            intdiv($lateSeconds % 3600, 60),
            $lateSeconds % 60
        );
    }

    /**
     * Haversine distance formula — returns distance in metres.
     */
    private function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        return Geo::haversineMeters($lat1, $lng1, $lat2, $lng2);
    }

    /**
     * Aggregate summary card totals.
     *
     * Only working-day rows count: attendance, leave and absence on a holiday,
     * weekend or other non-working day stay visible in the table but never
     * contribute to a statistic. `total_hari_kerja` (eligible working days per
     * intern within the period and their internship) is the shared denominator
     * for the card percentages; Total Hadir, Izin/Sakit and Tidak Hadir split it
     * without overlap, and Terlambat is a subset of Total Hadir.
     *
     * `hadir_hari_libur` is not a card and not part of any percentage: it is
     * the attendance on non-working days that the chart adds on top of the
     * working days.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, int>
     */
    private function summarize(array $rows): array
    {
        $workingRows = $this->workingDayRows($rows);

        return [
            'total_peserta' => count(array_unique(array_column($rows, 'intern_id'))),
            'total_hari_kerja' => count($workingRows),
            'total_hadir' => $this->countCategories(
                $workingRows,
                [self::CATEGORY_WFO, self::CATEGORY_WFH, self::CATEGORY_DINAS]
            ),
            'terlambat' => count(array_filter($workingRows, fn (array $row): bool => $row['is_late'] === true)),
            'izin' => $this->countCategories($workingRows, [self::CATEGORY_IZIN, self::CATEGORY_SAKIT]),
            'tidak_hadir' => $this->countCategories($workingRows, [self::CATEGORY_TIDAK_ABSEN, self::CATEGORY_ALPHA]),
            'hadir_hari_libur' => $this->countCategories(
                $this->nonWorkingDayRows($rows),
                [self::CATEGORY_WFO, self::CATEGORY_WFH, self::CATEGORY_DINAS]
            ),
        ];
    }

    /**
     * Aggregate the chart distribution.
     *
     * WFO, WFH and Dinas count actual attendance on every day, including
     * non-working days. Izin and Tidak Hadir count working days only, like the
     * summary: nobody is absent on a holiday, and leave spanning a weekend is
     * not counted. The slices therefore add up to `total_hari_kerja` plus
     * `hadir_hari_libur`, and the cards are unaffected.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, int>
     */
    private function chart(array $rows): array
    {
        $workingRows = $this->workingDayRows($rows);

        return [
            'wfo' => $this->countCategories($rows, [self::CATEGORY_WFO]),
            'wfh' => $this->countCategories($rows, [self::CATEGORY_WFH]),
            'dinas' => $this->countCategories($rows, [self::CATEGORY_DINAS]),
            'izin' => $this->countCategories($workingRows, [self::CATEGORY_IZIN, self::CATEGORY_SAKIT]),
            'tidak_hadir' => $this->countCategories($workingRows, [self::CATEGORY_TIDAK_ABSEN, self::CATEGORY_ALPHA]),
        ];
    }

    /**
     * The rows that fall on a working day.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function workingDayRows(array $rows): array
    {
        return array_values(array_filter($rows, fn (array $row): bool => $row['hari_kerja'] === true));
    }

    /**
     * The rows that fall on a non-working day (holiday, collective leave,
     * weekend or other configured day off).
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function nonWorkingDayRows(array $rows): array
    {
        return array_values(array_filter($rows, fn (array $row): bool => $row['hari_kerja'] === false));
    }

    /**
     * Count rows whose category is in the given set.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, string>  $categories
     */
    private function countCategories(array $rows, array $categories): int
    {
        return count(array_filter(
            $rows,
            fn (array $row): bool => in_array($row['category'], $categories, true)
        ));
    }
}
