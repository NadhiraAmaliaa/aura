<?php

namespace Tests\Feature\Admin;

use App\Models\Attendance;
use App\Models\Division;
use App\Models\Intern;
use App\Models\LeaveRequest;
use App\Models\NonWorkingDay;
use App\Models\User;
use App\Services\AttendanceReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

/**
 * Regression tests for the web Reporting calculations:
 *  - attendance on a non-working day (national holiday, collective leave,
 *    weekend) is displayed but never late and never counted;
 *  - every summary figure is counted over eligible working days (intern x day
 *    within the period and the internship), which is also the percentage
 *    denominator;
 *  - the chart's Izin and Tidak Hadir use the same working days, while its
 *    WFO / WFH / Dinas also count actual attendance on non-working days
 *    (reported as hadir_hari_libur, never in a card or percentage);
 *  - the intentional rules (future and today counted as Tidak Absen, sick leave
 *    after a check-in keeps the record, no check-out still counts as present).
 *
 * Calendar: November 2026, "today" = Wed 18 Nov 10:00 (before any check-in).
 * Holidays: Tue 10 Nov (national), Wed 11 Nov (collective leave).
 * Ranges never end on a date that holds an attendance record: SQLite stores
 * date casts as datetime text, so whereBetween would miss the end bound there
 * (the known SQLite-only issue, handled separately; SQL Server is unaffected).
 */
class AttendanceReportCalculationTest extends TestCase
{
    use RefreshDatabase;

    private string $previousTimezone;

    private Division $divisionA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousTimezone = date_default_timezone_get();
        config(['app.timezone' => 'Asia/Jakarta']);
        date_default_timezone_set('Asia/Jakarta');
        Carbon::setTestNow(Carbon::parse('2026-11-18 10:00:00'));

        $this->divisionA = Division::factory()->create(['name' => 'Divisi A']);
        $divisionB = Division::factory()->create(['name' => 'Divisi B']);

        NonWorkingDay::create(['date' => '2026-11-10', 'name' => 'Libur Nasional Uji', 'type' => NonWorkingDay::TYPE_NATIONAL_HOLIDAY]);
        NonWorkingDay::create(['date' => '2026-11-11', 'name' => 'Cuti Bersama Uji', 'type' => NonWorkingDay::TYPE_COLLECTIVE_LEAVE]);

        $andi = $this->intern('Andi', $this->divisionA, '0012345', '2026-11-02', '2026-11-27');
        $budi = $this->intern('Budi', $this->divisionA, '2026002', '2026-11-09', '2026-11-20');
        $citra = $this->intern('Citra', $divisionB, '2026003', '2026-11-02', '2026-11-27');

        // Working days.
        $this->attendance($andi, '2026-11-04', ['check_in_time' => '07:55', 'check_out_time' => '17:00']);
        $this->attendance($andi, '2026-11-05', ['status' => 'late', 'work_mode' => 'wfh', 'check_in_time' => '08:20']);
        $this->attendance($andi, '2026-11-16', ['check_in_time' => '07:50', 'check_out_time' => '17:00']);
        $this->attendance($andi, '2026-11-12', ['status' => 'permission', 'work_mode' => null, 'notes' => 'Otomatis dari pengajuan.']);
        $this->attendance($budi, '2026-11-09', ['status' => 'late', 'check_in_time' => '08:05', 'check_out_time' => '17:00']);
        $this->attendance($citra, '2026-11-04', ['check_in_time' => '07:58', 'check_out_time' => '17:00']);

        // Non-working days (stored as present, as check-in does).
        $this->attendance($andi, '2026-11-10', ['check_in_time' => '09:00', 'check_out_time' => '15:00']);
        $this->attendance($andi, '2026-11-11', ['work_mode' => 'dinas', 'check_in_time' => '10:00']);
        $this->attendance($andi, '2026-11-14', ['check_in_time' => '09:00', 'check_out_time' => '12:00']);
        $this->attendance($andi, '2026-11-15', ['status' => 'permission', 'work_mode' => null, 'notes' => 'Otomatis dari pengajuan.']);

        $this->approvedLeave($andi, 'izin', '2026-11-12', '2026-11-12');
        $this->approvedLeave($andi, 'izin', '2026-11-15', '2026-11-15');
        $this->approvedLeave($andi, 'sakit', '2026-11-16', '2026-11-16'); // approved after the check-in
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        date_default_timezone_set($this->previousTimezone);

        parent::tearDown();
    }

    private function intern(string $name, Division $division, string $nim, string $start, string $end): Intern
    {
        return Intern::factory()->create([
            'user_id' => User::factory()->create(['role' => 'intern', 'name' => $name, 'nik' => null])->id,
            'division_id' => $division->id,
            'nim' => $nim,
            'start_date' => $start,
            'end_date' => $end,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function attendance(Intern $intern, string $date, array $overrides): void
    {
        Attendance::factory()->create(array_merge([
            'user_id' => $intern->user_id, 'attendance_date' => $date, 'status' => 'present', 'work_mode' => 'wfo',
            'check_in_time' => null, 'check_out_time' => null, 'check_in_latitude' => null, 'check_in_longitude' => null,
            'check_out_latitude' => null, 'check_out_longitude' => null, 'notes' => null,
        ], $overrides));
    }

    private function approvedLeave(Intern $intern, string $type, string $from, string $to): void
    {
        LeaveRequest::create([
            'user_id' => $intern->user_id, 'type' => $type, 'reason' => 'Uji', 'start_date' => $from,
            'end_date' => $to, 'total_days' => 1, 'status' => 'approved', 'approved_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function report(string $from, string $to): array
    {
        return app(AttendanceReportService::class)->build(Carbon::parse($from), Carbon::parse($to));
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function row(array $report, string $name, string $date): array
    {
        foreach ($report['rows'] as $row) {
            if ($row['nama'] === $name && $row['tanggal'] === $date) {
                return $row;
            }
        }

        $this->fail("No report row for {$name} on {$date}.");
    }

    /**
     * The cards split the eligible working days without overlap; the chart
     * adds only the attendance on non-working days on top of them.
     *
     * @param  array<string, mixed>  $report
     */
    private function assertConsistent(array $report): void
    {
        $summary = $report['summary'];
        $chart = $report['chart'];

        $this->assertSame($summary['total_hari_kerja'], $summary['total_hadir'] + $summary['izin'] + $summary['tidak_hadir']);
        $this->assertSame($summary['total_hadir'] + $summary['hadir_hari_libur'], $chart['wfo'] + $chart['wfh'] + $chart['dinas']);
        $this->assertSame($summary['izin'], $chart['izin']);
        $this->assertSame($summary['tidak_hadir'], $chart['tidak_hadir']);
        $this->assertSame($summary['total_hari_kerja'] + $summary['hadir_hari_libur'], array_sum($chart));
        $this->assertLessThanOrEqual($summary['total_hadir'], $summary['terlambat']);
    }

    public function test_attendance_on_non_working_days_is_shown_but_never_late(): void
    {
        $report = $this->report('2026-11-01', '2026-11-30');

        foreach ([['2026-11-10', 'WFO', '09:00'], ['2026-11-11', 'Dinas', '10:00'], ['2026-11-14', 'WFO', '09:00']] as [$date, $jenis, $in]) {
            $row = $this->row($report, 'Andi', $date);
            $this->assertFalse($row['hari_kerja'], $date);
            $this->assertSame($jenis, $row['jenis_absen'], $date);
            $this->assertSame($in, $row['check_in'], $date);
            $this->assertFalse($row['is_late'], $date);
            $this->assertSame('0', $row['keterlambatan'], $date);
            $this->assertSame('', $row['status_kedatangan'], $date);
        }

        // A non-working day without attendance keeps its "Tidak Absen" label.
        $holiday = $this->row($report, 'Citra', '2026-11-10');
        $this->assertSame('Tidak Absen', $holiday['jenis_absen']);
        $this->assertSame('Tidak Absen', $holiday['status_kedatangan']);
        $this->assertFalse($holiday['hari_kerja']);

        // Leave recorded on a weekend is displayed as such.
        $this->assertSame('Izin', $this->row($report, 'Andi', '2026-11-15')['jenis_absen']);
    }

    public function test_lateness_on_working_days_is_unchanged(): void
    {
        $report = $this->report('2026-11-01', '2026-11-30');

        $late = $this->row($report, 'Andi', '2026-11-05');
        $this->assertTrue($late['is_late']);
        $this->assertSame('00:20:00', $late['keterlambatan']);
        $this->assertSame('Terlambat Datang', $late['status_kedatangan']);
        $this->assertSame('Tidak Check Out', $late['status_kepulangan']);

        $this->assertSame('00:05:00', $this->row($report, 'Budi', '2026-11-09')['keterlambatan']);
        $this->assertSame('0', $this->row($report, 'Andi', '2026-11-04')['keterlambatan']);
    }

    public function test_multi_day_summary_counts_only_eligible_working_days(): void
    {
        $report = $this->report('2026-11-01', '2026-11-30');

        // Rows follow each internship period: Andi and Citra 2–27 Nov, Budi 9–20 Nov.
        $this->assertCount(26 + 26 + 12, $report['rows']);

        // Working days: Andi 18, Citra 18 (20 weekdays minus 2 holidays), Budi 8.
        $this->assertSame([
            'total_peserta' => 3,
            'total_hari_kerja' => 44,
            'total_hadir' => 5,   // Andi 4, 5, 16 Nov; Budi 9 Nov; Citra 4 Nov
            'terlambat' => 2,     // Andi 5 Nov, Budi 9 Nov (not the holiday check-ins)
            'izin' => 1,          // Andi 12 Nov (not the Sunday record)
            'tidak_hadir' => 38,  // includes today and future working days
            'hadir_hari_libur' => 3, // Andi 10 Nov WFO, 11 Nov Dinas, 14 Nov WFO (not the Sunday Izin)
        ], $report['summary']);

        // Mixed range: the working days above plus the three holiday check-ins.
        $this->assertSame(['wfo' => 6, 'wfh' => 1, 'dinas' => 1, 'izin' => 1, 'tidak_hadir' => 38], $report['chart']);
        $this->assertConsistent($report);
    }

    public function test_working_day_only_range_is_unchanged(): void
    {
        // Mon 2 - Fri 6 Nov: Andi and Citra, five working days each.
        $report = $this->report('2026-11-02', '2026-11-06');

        $this->assertSame([
            'total_peserta' => 2,
            'total_hari_kerja' => 10,
            'total_hadir' => 3,
            'terlambat' => 1,
            'izin' => 0,
            'tidak_hadir' => 7,
            'hadir_hari_libur' => 0,
        ], $report['summary']);
        $this->assertSame(['wfo' => 2, 'wfh' => 1, 'dinas' => 0, 'izin' => 0, 'tidak_hadir' => 7], $report['chart']);
        $this->assertSame($report['summary']['total_hari_kerja'], array_sum($report['chart']));
        $this->assertConsistent($report);
    }

    public function test_mixed_range_counts_holiday_attendance_only_in_the_chart(): void
    {
        // Mon 9 - Fri 13 Nov: working days 9, 12, 13 and the holidays 10, 11.
        $report = $this->report('2026-11-09', '2026-11-13');

        // Cards: working days only, exactly as before (3 interns x 3 days).
        $this->assertSame([
            'total_peserta' => 3,
            'total_hari_kerja' => 9,
            'total_hadir' => 1,   // Budi 9 Nov
            'terlambat' => 1,
            'izin' => 1,          // Andi 12 Nov
            'tidak_hadir' => 7,
            'hadir_hari_libur' => 2,
        ], $report['summary']);

        // Chart: Andi's holiday WFO (10 Nov) and Dinas (11 Nov) are added;
        // they do not reduce Tidak Hadir, and nobody is absent on a holiday.
        $this->assertSame(['wfo' => 2, 'wfh' => 0, 'dinas' => 1, 'izin' => 1, 'tidak_hadir' => 7], $report['chart']);
        $this->assertConsistent($report);
    }

    public function test_holiday_only_range_with_attendance_shows_it_in_the_chart(): void
    {
        // Sat 14 - Sun 15 Nov: Andi checks in WFO on Saturday and has an
        // approved Izin on Sunday; Budi and Citra do not attend.
        $report = $this->report('2026-11-14', '2026-11-15');

        $this->assertSame([
            'total_peserta' => 3,
            'total_hari_kerja' => 0,
            'total_hadir' => 0,
            'terlambat' => 0,
            'izin' => 0,
            'tidak_hadir' => 0,
            'hadir_hari_libur' => 1,
        ], $report['summary']);
        $this->assertSame(['wfo' => 1, 'wfh' => 0, 'dinas' => 0, 'izin' => 0, 'tidak_hadir' => 0], $report['chart']);
        $this->assertConsistent($report);
    }

    public function test_the_report_flags_periods_of_only_non_working_days(): void
    {
        // Weekend, registered holidays, and a weekend no internship covers.
        foreach ([['2026-11-14', '2026-11-15'], ['2026-11-10', '2026-11-11'], ['2026-10-03', '2026-10-04']] as [$from, $to]) {
            $this->assertTrue($this->report($from, $to)['only_non_working_days'], "{$from}–{$to}");
        }

        // Any working day in the range clears the flag, with or without interns.
        foreach ([['2026-11-09', '2026-11-13'], ['2026-11-13', '2026-11-14'], ['2026-11-02', '2026-11-06'], ['2026-10-01', '2026-10-05']] as [$from, $to]) {
            $this->assertFalse($this->report($from, $to)['only_non_working_days'], "{$from}–{$to}");
        }

        // The page receives it, and search keeps it.
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.attendances.index', ['start_date' => '2026-11-14', 'end_date' => '2026-11-15']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('report.only_non_working_days', true));
        $searched = app(AttendanceReportService::class)->applySearch($this->report('2026-11-14', '2026-11-15'), 'budi');
        $this->assertTrue($searched['only_non_working_days']);
    }

    public function test_holidays_without_attendance_leave_the_chart_empty(): void
    {
        // Divisi B (Citra) has no record on the two holidays.
        $report = app(AttendanceReportService::class)->build(
            Carbon::parse('2026-11-10'),
            Carbon::parse('2026-11-11'),
            null,
            Division::where('name', 'Divisi B')->value('id'),
        );

        $this->assertCount(2, $report['rows']);
        $this->assertSame('Tidak Absen', $this->row($report, 'Citra', '2026-11-10')['jenis_absen']);
        $this->assertSame(0, $report['summary']['total_hari_kerja']);
        $this->assertSame(0, $report['summary']['hadir_hari_libur']);
        $this->assertSame(0, array_sum($report['chart']));
        $this->assertConsistent($report);
    }

    public function test_preserved_rules_for_today_future_sick_leave_and_missing_check_out(): void
    {
        $report = $this->report('2026-11-01', '2026-11-30');

        // Sick leave approved after a check-in keeps the attendance record.
        $this->assertSame('WFO', $this->row($report, 'Andi', '2026-11-16')['jenis_absen']);

        // Today before check-in and future working days are "Tidak Absen".
        foreach (['2026-11-18', '2026-11-19', '2026-11-27'] as $date) {
            $row = $this->row($report, 'Citra', $date);
            $this->assertSame('Tidak Absen', $row['jenis_absen'], $date);
            $this->assertTrue($row['hari_kerja'], $date);
        }

        foreach (['2026-11-18' => 3, '2026-11-19' => 3] as $day => $interns) {
            $single = $this->report($day, $day);
            $this->assertSame($interns, $single['summary']['total_hari_kerja'], $day);
            $this->assertSame($interns, $single['summary']['tidak_hadir'], $day);
            $this->assertConsistent($single);
        }
    }

    public function test_single_working_day_with_mixed_results(): void
    {
        // Wed 4 Nov: only Andi and Citra are within their internship (Budi
        // starts on 9 Nov), so there are two eligible working days.
        $report = $this->report('2026-11-04', '2026-11-04');

        $this->assertCount(2, $report['rows']);
        $this->assertSame(2, $report['summary']['total_hari_kerja']);
        $this->assertConsistent($report);
    }

    public function test_periods_with_zero_working_days_are_safe(): void
    {
        // Two holidays (national + collective leave), then a weekend.
        foreach ([['2026-11-10', '2026-11-11'], ['2026-11-14', '2026-11-15']] as [$from, $to]) {
            $report = $this->report($from, $to);

            $this->assertNotEmpty($report['rows'], "{$from}–{$to}");
            $this->assertSame(0, $report['summary']['total_hari_kerja'], "{$from}–{$to}");
            $this->assertSame(0, $report['summary']['total_hadir'] + $report['summary']['terlambat'] + $report['summary']['izin'] + $report['summary']['tidak_hadir']);
            // Only holiday attendance can reach the chart: no Izin, no Tidak Hadir.
            $this->assertSame(0, $report['chart']['izin'] + $report['chart']['tidak_hadir']);
            $this->assertConsistent($report);
        }

        $this->assertSame('WFO', $this->row($this->report('2026-11-14', '2026-11-15'), 'Andi', '2026-11-14')['jenis_absen']);

        // A period no internship overlaps.
        $empty = $this->report('2026-10-01', '2026-10-05');
        $this->assertSame([], $empty['rows']);
        $this->assertSame(0, $empty['summary']['total_peserta']);
        $this->assertSame(0, $empty['summary']['total_hari_kerja']);
    }

    public function test_search_recomputes_the_working_day_figures(): void
    {
        $service = app(AttendanceReportService::class);
        $report = $service->applySearch($this->report('2026-11-01', '2026-11-30'), 'budi');

        $this->assertSame([
            'total_peserta' => 1,
            'total_hari_kerja' => 8,
            'total_hadir' => 1,
            'terlambat' => 1,
            'izin' => 0,
            'tidak_hadir' => 7,
            'hadir_hari_libur' => 0,
        ], $report['summary']);
        $this->assertConsistent($report);
    }

    public function test_report_page_for_admin_and_supervisor(): void
    {
        $range = ['start_date' => '2026-11-01', 'end_date' => '2026-11-30'];

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.attendances.index', $range))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('report.summary.total_hari_kerja', 44)
                ->where('report.summary.total_hadir', 5)
                ->where('report.chart.tidak_hadir', 38)
                ->where('report.chart.wfo', 6)
                ->where('report.summary.hadir_hari_libur', 3));

        // Supervisors only see their division (Andi + Budi): 18 + 8 working days.
        $supervisor = User::factory()->create(['role' => 'supervisor', 'division_id' => $this->divisionA->id, 'email' => 'mentor@example.test']);

        $this->actingAs($supervisor)
            ->get(route('admin.attendances.index', $range))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('report.summary.total_peserta', 2)
                ->where('report.summary.total_hari_kerja', 26)
                ->where('report.summary.total_hadir', 4)
                ->where('report.summary.terlambat', 2)
                ->where('report.summary.tidak_hadir', 21));
    }

    public function test_excel_keeps_nim_as_text_and_matches_the_corrected_report(): void
    {
        $sheet = $this->exportSheet(['start_date' => '2026-11-09', 'end_date' => '2026-11-12']);

        $this->assertSame('V', $sheet->getHighestColumn());

        $byKey = [];
        for ($r = 2; $r <= $sheet->getHighestRow(); $r++) {
            $byKey[$sheet->getCell('C'.$r)->getValue().' '.$sheet->getCell('D'.$r)->getValue()] = $r;
        }

        // NIM stays text, including the leading zeros.
        $andi = $byKey['Andi 2026-11-09'];
        $this->assertSame('0012345', $sheet->getCell('B'.$andi)->getValue());
        $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('B'.$andi)->getDataType());
        $this->assertSame('2026002', $sheet->getCell('B'.$byKey['Budi 2026-11-09'])->getValue());
        $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('B'.$byKey['Budi 2026-11-09'])->getDataType());
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('A'.$andi)->getDataType()); // No stays numeric

        // Holiday check-in: shown, not a working day, not late.
        $holiday = $byKey['Andi 2026-11-10'];
        $this->assertSame('Tidak', $sheet->getCell('H'.$holiday)->getValue());
        $this->assertSame('WFO', $sheet->getCell('I'.$holiday)->getValue());
        $this->assertSame('09:00', $sheet->getCell('K'.$holiday)->getValue());
        $this->assertNull($sheet->getCell('T'.$holiday)->getValue());
        $this->assertSame('0', (string) $sheet->getCell('V'.$holiday)->getValue());

        // Working-day lateness is unchanged.
        $late = $byKey['Budi 2026-11-09'];
        $this->assertSame('Terlambat Datang', $sheet->getCell('T'.$late)->getValue());
        $this->assertSame('00:05:00', $sheet->getCell('V'.$late)->getValue());
    }

    /**
     * @param  array<string, string>  $query
     */
    private function exportSheet(array $query): Worksheet
    {
        $response = $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.attendances.export', $query))
            ->assertOk();

        $this->assertInstanceOf(BinaryFileResponse::class, $response->baseResponse);
        $path = $response->baseResponse->getFile()->getPathname();
        $sheet = IOFactory::load($path)->getActiveSheet();
        @unlink($path);

        return $sheet;
    }
}
