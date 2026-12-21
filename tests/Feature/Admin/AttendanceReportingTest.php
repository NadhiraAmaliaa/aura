<?php

namespace Tests\Feature\Admin;

use App\Models\Attendance;
use App\Models\Division;
use App\Models\Intern;
use App\Models\University;
use App\Models\User;
use App\Services\AttendanceReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

/**
 * Covers Reporting Absensi after the manual attendance correction feature and
 * the Mood placeholder columns were removed: recorded attendance cannot be
 * modified through the admin or supervisor interface, and the Excel export
 * has exactly 23 columns (A–W) with the header styling ending at W
 * (Keterangan follows Jenis Absen in column J; the columns after it moved one
 * to the right, Keterlambatan is now W).
 */
class AttendanceReportingTest extends TestCase
{
    use RefreshDatabase;

    private const EXPORT_HEADINGS = [
        'No', 'Nomor Identitas', 'Nama', 'Tanggal', 'Program Magang', 'Divisi', 'Hari', 'Hari Kerja',
        'Jenis Absen', 'Keterangan', 'Check In Skedul', 'Check In', 'Check In Lat', 'Check In Long',
        'Check Out Skedul', 'Check Out', 'Check Out Lat', 'Check Out Long',
        'Jam Bekerja', 'Jarak', 'Status Kedatangan', 'Status Kepulangan', 'Keterlambatan',
    ];

    private const ROW_KEYS = [
        'intern_id', 'nim', 'nama', 'tanggal', 'program', 'divisi', 'hari', 'hari_kerja',
        'category', 'jenis_absen', 'is_late', 'check_in_schedule', 'check_in', 'check_in_lat',
        'check_in_long', 'check_out_schedule', 'check_out', 'check_out_lat', 'check_out_long',
        'jam_bekerja', 'jarak', 'status_kedatangan', 'status_kepulangan', 'keterlambatan',
        'keterangan', 'late_arrival_notice',
    ];

    private Division $divisionA;

    private Division $divisionB;

    protected function setUp(): void
    {
        parent::setUp();

        // Monday, after working hours.
        Carbon::setTestNow(Carbon::parse('2026-07-06 18:00:00'));

        $this->divisionA = Division::factory()->create(['name' => 'Divisi A']);
        $this->divisionB = Division::factory()->create(['name' => 'Divisi B']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function supervisorOf(Division $division): User
    {
        return User::factory()->create([
            'role' => 'supervisor',
            'division_id' => $division->id,
            'email' => 'mentor'.$division->id.'@example.test',
        ]);
    }

    private function internNamed(string $name, Division $division, string $nim): Intern
    {
        return Intern::factory()->create([
            'user_id' => User::factory()->create(['role' => 'intern', 'name' => $name, 'nik' => null])->id,
            'division_id' => $division->id,
            'nim' => $nim,
            'start_date' => '2026-07-01',
            'end_date' => '2026-12-31',
        ]);
    }

    private function checkedIn(Intern $intern): Attendance
    {
        return Attendance::factory()->create([
            'user_id' => $intern->user_id,
            'attendance_date' => '2026-07-06',
            'status' => 'present',
            'work_mode' => Attendance::WORK_MODE_WFO,
            'check_in_time' => '08:10',
            'check_out_time' => '17:05',
            'check_in_latitude' => -6.2,
            'check_in_longitude' => 106.8,
            'check_out_latitude' => null,
            'check_out_longitude' => null,
            'notes' => null,
        ]);
    }

    /**
     * Download the export as the given user and open its only worksheet.
     *
     * @param  array<string, mixed>  $query
     */
    private function exportSheet(User $user, array $query = []): Worksheet
    {
        $response = $this->actingAs($user)
            ->get(route('admin.attendances.export', ['start_date' => '2026-07-06', 'end_date' => '2026-07-06', ...$query]))
            ->assertOk();

        $this->assertInstanceOf(BinaryFileResponse::class, $response->baseResponse);
        $path = $response->baseResponse->getFile()->getPathname();
        $sheet = IOFactory::load($path)->getActiveSheet();
        @unlink($path);

        return $sheet;
    }

    public function test_attendance_correction_routes_are_removed(): void
    {
        $this->assertFalse(Route::has('admin.attendances.edit'));
        $this->assertFalse(Route::has('admin.attendances.update'));

        $attendance = $this->checkedIn($this->internNamed('Andi', $this->divisionA, '1001'));

        foreach ([$this->admin(), $this->supervisorOf($this->divisionA)] as $user) {
            $this->actingAs($user)
                ->get('/admin/attendances/'.$attendance->id.'/edit')
                ->assertNotFound();

            $this->actingAs($user)
                ->patch('/admin/attendances/'.$attendance->id, [
                    'status' => 'absent',
                    'work_mode' => Attendance::WORK_MODE_WFH,
                    'notes' => 'Dikoreksi',
                ])
                ->assertNotFound();
        }

        $attendance->refresh();
        $this->assertSame('present', $attendance->status);
        $this->assertSame(Attendance::WORK_MODE_WFO, $attendance->work_mode);
        $this->assertNull($attendance->notes);
    }

    public function test_report_rows_no_longer_carry_correction_or_mood_fields(): void
    {
        $this->checkedIn($this->internNamed('Andi', $this->divisionA, '1001'));

        $response = $this->actingAs($this->admin())
            ->get(route('admin.attendances.index', ['start_date' => '2026-07-06', 'end_date' => '2026-07-06']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/Attendances/Report')
                ->missing('report.rows.0.attendance_id')
                ->missing('report.rows.0.mood_in')
                ->missing('report.rows.0.mood_out'));

        $this->assertSame(self::ROW_KEYS, array_keys($response->viewData('page')['props']['report']['rows'][0]));
    }

    public function test_excel_export_has_23_aligned_columns_ending_at_w(): void
    {
        $andi = $this->internNamed('Andi', $this->divisionA, '1001');
        $this->checkedIn($andi);
        $this->internNamed('Budi', $this->divisionA, '1002');

        // Mon 6 – Tue 7 Jul. The attendance deliberately is not on the range's
        // end date: SQLite stores date casts as datetime text, so whereBetween
        // would miss a record on the end bound here (not on SQL Server).
        $range = ['start_date' => '2026-07-06', 'end_date' => '2026-07-07'];
        $expected = app(AttendanceReportService::class)
            ->build(Carbon::parse($range['start_date']), Carbon::parse($range['end_date']))['rows'];

        $sheet = $this->exportSheet($this->admin(), $range);

        $this->assertSame('Data Lengkap', $sheet->getTitle());
        $this->assertSame(self::EXPORT_HEADINGS, $sheet->rangeToArray('A1:W1')[0]);
        $this->assertSame('W', $sheet->getHighestColumn());
        $this->assertSame('W', $sheet->getHighestDataColumn());
        $this->assertSame(1 + count($expected), $sheet->getHighestRow());
        $this->assertSame(5, $sheet->getHighestRow());

        // Header styling covers exactly A1:W1; nothing is styled beyond it.
        foreach (['A1', 'V1', 'W1'] as $cell) {
            $style = $sheet->getStyle($cell);
            $this->assertSame(Fill::FILL_SOLID, $style->getFill()->getFillType(), $cell);
            $this->assertSame('FF4285F4', $style->getFill()->getStartColor()->getARGB(), $cell);
            $this->assertTrue($style->getFont()->getBold(), $cell);
            $this->assertSame('FFFFFFFF', $style->getFont()->getColor()->getARGB(), $cell);
        }
        $this->assertSame(Fill::FILL_NONE, $sheet->getStyle('X1')->getFill()->getFillType());
        $this->assertNull($sheet->getCell('X1')->getValue());
        $this->assertNull($sheet->getCell('X2')->getValue());
        // Keterangan stays empty without an Izin Datang Terlambat notice.
        $this->assertSame('Keterangan', $sheet->getCell('J1')->getValue());
        $this->assertNull($sheet->getCell('J2')->getValue());

        // Data stays aligned with its headers (rows are sorted by name).
        $andiRow = $expected[0];
        $this->assertSame('Andi', $andiRow['nama']);
        $this->assertSame(1, $sheet->getCell('A2')->getValue());
        // Numeric NIMs are stored as numbers by the default value binder.
        $this->assertSame('1001', (string) $sheet->getCell('B2')->getValue());
        $this->assertSame('Andi', $sheet->getCell('C2')->getValue());
        $this->assertSame('2026-07-06', $sheet->getCell('D2')->getValue());
        $this->assertSame('Divisi A', $sheet->getCell('F2')->getValue());
        $this->assertSame('Ya', $sheet->getCell('H2')->getValue());
        $this->assertSame('WFO', $sheet->getCell('I2')->getValue());
        $this->assertSame('08:10', $sheet->getCell('L2')->getValue());
        $this->assertSame('17:05', $sheet->getCell('P2')->getValue());
        $this->assertSame('08:55:00', $sheet->getCell('S2')->getValue());
        $this->assertSame($andiRow['keterlambatan'], (string) $sheet->getCell('W2')->getValue());
        $this->assertSame('Budi', $sheet->getCell('C3')->getValue());
        $this->assertSame('Tidak Absen', $sheet->getCell('I3')->getValue());
        $this->assertSame('Tidak Absen', $sheet->getCell('U3')->getValue());

        // Layout of the company reference format is unchanged.
        $this->assertSame('A2', $sheet->getFreezePane());
        $this->assertSame([], $sheet->getMergeCells());
        $this->assertSame('', $sheet->getAutoFilter()->getRange());
        $this->assertFalse($sheet->getColumnDimension('A')->getAutoSize());
        $this->assertEquals(4, $sheet->getColumnDimension('A')->getWidth());
    }

    public function test_export_keeps_a_school_students_nisn_as_text_under_the_nomor_identitas_header(): void
    {
        $student = $this->internNamed('Citra', $this->divisionA, '0012345678');
        $student->update(['university_id' => University::factory()->school()->create()->id]);
        $this->checkedIn($student);
        $this->internNamed('Dodi', $this->divisionA, '1003');

        // Mon 6 - Tue 7 Jul, so the attendance is not on the range's end date
        // (SQLite-only whereBetween gap, see the 23-column test above).
        $range = ['start_date' => '2026-07-06', 'end_date' => '2026-07-07'];
        $sheet = $this->exportSheet($this->admin(), $range);

        $this->assertSame('Nomor Identitas', $sheet->getCell('B1')->getValue());
        $this->assertSame('W', $sheet->getHighestColumn());
        $this->assertSame('Citra', $sheet->getCell('C2')->getValue());
        $this->assertSame('0012345678', $sheet->getCell('B2')->getValue());
        $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('B2')->getDataType());
        $this->assertSame('WFO', $sheet->getCell('I2')->getValue());

        // The table search finds a participant by NISN, leading zeros included.
        $sheet = $this->exportSheet($this->admin(), [...$range, 'search' => '0012345678']);
        $this->assertSame(3, $sheet->getHighestRow());
        $this->assertSame(['Citra', 'Citra'], [$sheet->getCell('C2')->getValue(), $sheet->getCell('C3')->getValue()]);
        $this->assertSame('0012345678', $sheet->getCell('B3')->getValue());
    }

    public function test_empty_export_still_has_the_23_column_header(): void
    {
        $sheet = $this->exportSheet($this->admin());

        $this->assertSame(1, $sheet->getHighestRow());
        $this->assertSame(self::EXPORT_HEADINGS, $sheet->rangeToArray('A1:W1')[0]);
        $this->assertSame('W', $sheet->getHighestColumn());
        $this->assertSame(Fill::FILL_NONE, $sheet->getStyle('X1')->getFill()->getFillType());
    }

    public function test_export_applies_the_table_search(): void
    {
        $this->checkedIn($this->internNamed('Andi', $this->divisionA, '1001'));
        $this->internNamed('Budi', $this->divisionA, '1002');

        $sheet = $this->exportSheet($this->admin(), ['search' => 'budi']);

        $this->assertSame(2, $sheet->getHighestRow());
        $this->assertSame('Budi', $sheet->getCell('C2')->getValue());
    }

    public function test_supervisor_report_and_export_are_scoped_to_their_division(): void
    {
        $this->checkedIn($this->internNamed('Andi', $this->divisionA, '1001'));
        $this->internNamed('Citra', $this->divisionB, '2001');
        $supervisor = $this->supervisorOf($this->divisionA);

        $this->actingAs($supervisor)
            ->get(route('admin.attendances.index', [
                'start_date' => '2026-07-06',
                'end_date' => '2026-07-06',
                'division' => $this->divisionB->id,
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('report.rows', 1)
                ->where('report.rows.0.nama', 'Andi')
                ->where('filters.division', $this->divisionA->id));

        $sheet = $this->exportSheet($supervisor, ['division' => $this->divisionB->id]);

        $this->assertSame(2, $sheet->getHighestRow());
        $this->assertSame('Andi', $sheet->getCell('C2')->getValue());
        $this->assertSame('W', $sheet->getHighestColumn());
    }
}
