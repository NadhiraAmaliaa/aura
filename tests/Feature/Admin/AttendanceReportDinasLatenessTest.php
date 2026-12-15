<?php

namespace Tests\Feature\Admin;

use App\Models\Attendance;
use App\Models\Division;
use App\Models\Intern;
use App\Models\User;
use App\Services\AttendanceReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

/**
 * Dinas is never late: the reporting must agree with the attendance status.
 *
 * Check-in stores Dinas as `present` at any time (Attendance::determineStatus),
 * and the mobile recap counts lateness from that status. The web report, its
 * summary card and the Excel export derive lateness from the check-in time
 * instead, so a Dinas check-in after the start time used to show as
 * "Terlambat Datang". These tests pin the corrected behaviour: Dinas rows are
 * never late, while WFO / WFH lateness, attendance counts and the chart (and
 * therefore the attendance percentages) stay exactly as before.
 *
 * Mon 16 - Tue 17 Nov 2026 are working days (08:00 start). The range ends on
 * a date without records (the SQLite-only whereBetween end-bound issue).
 */
class AttendanceReportDinasLatenessTest extends TestCase
{
    use RefreshDatabase;

    private const FROM = '2026-11-16';

    private const TO = '2026-11-17';

    private string $previousTimezone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousTimezone = date_default_timezone_get();
        config(['app.timezone' => 'Asia/Jakarta']);
        date_default_timezone_set('Asia/Jakarta');
        Carbon::setTestNow(Carbon::parse('2026-11-18 10:00:00'));

        $division = Division::factory()->create(['name' => 'Divisi Uji']);

        $this->checkIn($this->intern('Andi', $division), 'wfo', '08:30', 'late');
        $this->checkIn($this->intern('Budi', $division), 'wfh', '08:30', 'late');
        $this->checkIn($this->intern('Citra', $division), 'dinas', '08:30', 'present');
        $this->checkIn($this->intern('Dodi', $division), 'dinas', '07:50', 'present');
        $this->checkIn($this->intern('Eka', $division), 'wfo', '07:55', 'present');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        date_default_timezone_set($this->previousTimezone);

        parent::tearDown();
    }

    private function intern(string $name, Division $division): Intern
    {
        return Intern::factory()->create([
            'user_id' => User::factory()->create(['role' => 'intern', 'name' => $name, 'nik' => null])->id,
            'division_id' => $division->id,
            'start_date' => self::FROM,
            'end_date' => self::TO,
        ]);
    }

    private function checkIn(Intern $intern, string $workMode, string $time, string $status): void
    {
        Attendance::factory()->create([
            'user_id' => $intern->user_id,
            'attendance_date' => self::FROM,
            'status' => $status,
            'work_mode' => $workMode,
            'check_in_time' => $time,
            'check_out_time' => '17:00',
            'check_in_latitude' => null,
            'check_in_longitude' => null,
            'check_out_latitude' => null,
            'check_out_longitude' => null,
            'notes' => null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function report(): array
    {
        return app(AttendanceReportService::class)->build(Carbon::parse(self::FROM), Carbon::parse(self::TO));
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function row(array $report, string $name): array
    {
        foreach ($report['rows'] as $row) {
            if ($row['nama'] === $name && $row['tanggal'] === self::FROM) {
                return $row;
            }
        }

        $this->fail("No report row for {$name} on ".self::FROM.'.');
    }

    public function test_a_dinas_check_in_after_the_start_is_not_late(): void
    {
        $row = $this->row($this->report(), 'Citra');

        $this->assertSame('Dinas', $row['jenis_absen']);
        $this->assertSame('08:30', $row['check_in']);
        $this->assertTrue($row['hari_kerja']);
        $this->assertFalse($row['is_late']);
        $this->assertSame('0', $row['keterlambatan']);
        $this->assertSame('', $row['status_kedatangan']);
    }

    public function test_an_on_time_dinas_check_in_is_still_not_late(): void
    {
        $row = $this->row($this->report(), 'Dodi');

        $this->assertFalse($row['is_late']);
        $this->assertSame('0', $row['keterlambatan']);
        $this->assertSame('', $row['status_kedatangan']);
    }

    public function test_wfo_and_wfh_lateness_is_unchanged(): void
    {
        $report = $this->report();

        foreach (['Andi' => 'WFO', 'Budi' => 'WFH'] as $name => $jenis) {
            $row = $this->row($report, $name);

            $this->assertSame($jenis, $row['jenis_absen'], $name);
            $this->assertTrue($row['is_late'], $name);
            $this->assertSame('00:30:00', $row['keterlambatan'], $name);
            $this->assertSame('Terlambat Datang', $row['status_kedatangan'], $name);
        }

        $onTime = $this->row($report, 'Eka');
        $this->assertFalse($onTime['is_late']);
        $this->assertSame('0', $onTime['keterlambatan']);
    }

    public function test_the_late_card_counts_wfo_and_wfh_only_and_attendance_figures_are_unchanged(): void
    {
        $report = $this->report();

        $this->assertSame([
            'total_peserta' => 5,
            'total_hari_kerja' => 10, // 5 interns x 2 working days
            'total_hadir' => 5,       // Dinas still counts as present
            'terlambat' => 2,         // Andi (WFO) + Budi (WFH); not Citra (Dinas)
            'izin' => 0,
            'tidak_hadir' => 5,       // nobody checked in on the 17th
            'hadir_hari_libur' => 0,
        ], $report['summary']);

        // The chart counts attendance by work mode, not lateness.
        $this->assertSame(['wfo' => 2, 'wfh' => 1, 'dinas' => 2, 'izin' => 0, 'tidak_hadir' => 5], $report['chart']);
    }

    public function test_the_report_page_shows_the_corrected_card(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.attendances.index', ['start_date' => self::FROM, 'end_date' => self::TO]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('report.summary.terlambat', 2)
                ->where('report.summary.total_hadir', 5)
                ->where('report.summary.total_hari_kerja', 10));
    }

    public function test_excel_shows_dinas_without_lateness_and_keeps_wfo_lateness(): void
    {
        $sheet = $this->exportSheet();

        $byName = [];
        for ($r = 2; $r <= $sheet->getHighestRow(); $r++) {
            if ($sheet->getCell('D'.$r)->getValue() === self::FROM) {
                $byName[$sheet->getCell('C'.$r)->getValue()] = $r;
            }
        }

        $dinas = $byName['Citra'];
        $this->assertSame('Dinas', $sheet->getCell('I'.$dinas)->getValue());
        $this->assertSame('08:30', $sheet->getCell('K'.$dinas)->getValue());
        $this->assertNull($sheet->getCell('T'.$dinas)->getValue());
        $this->assertSame('0', (string) $sheet->getCell('V'.$dinas)->getValue());

        $wfo = $byName['Andi'];
        $this->assertSame('Terlambat Datang', $sheet->getCell('T'.$wfo)->getValue());
        $this->assertSame('00:30:00', $sheet->getCell('V'.$wfo)->getValue());
    }

    public function test_the_stored_dinas_status_is_untouched(): void
    {
        $this->report();

        $this->assertSame(2, Attendance::where('work_mode', 'dinas')->where('status', 'present')->count());
        $this->assertSame(0, Attendance::where('work_mode', 'dinas')->where('status', 'late')->count());
    }

    private function exportSheet(): Worksheet
    {
        $response = $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.attendances.export', ['start_date' => self::FROM, 'end_date' => self::TO]))
            ->assertOk();

        $this->assertInstanceOf(BinaryFileResponse::class, $response->baseResponse);
        $path = $response->baseResponse->getFile()->getPathname();
        $sheet = IOFactory::load($path)->getActiveSheet();
        @unlink($path);

        return $sheet;
    }
}
