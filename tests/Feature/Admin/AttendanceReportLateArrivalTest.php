<?php

namespace Tests\Feature\Admin;

use App\Models\Attendance;
use App\Models\Division;
use App\Models\Intern;
use App\Models\LateArrivalNotice;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Services\AttendanceReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * Izin Datang Terlambat (IDT) in the web report and the Excel export.
 *
 * A notice only fills the Keterangan column (code IDT, detail in the dialog).
 * It never adds a row and never changes a category, the lateness or any
 * summary / chart figure, so attendance percentages are unaffected.
 *
 * Mon 16 - Tue 17 Nov 2026 are working days. Andi also has a notice on the
 * range's last day (whereBetween end bound in SQLite).
 */
class AttendanceReportLateArrivalTest extends TestCase
{
    use RefreshDatabase;

    private const FROM = '2026-11-16';

    private const TO = '2026-11-17';

    private string $previousTimezone;

    private Division $divisionA;

    private Division $divisionB;

    private LateArrivalNotice $andiNotice;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousTimezone = date_default_timezone_get();
        config(['app.timezone' => 'Asia/Jakarta']);
        date_default_timezone_set('Asia/Jakarta');
        Carbon::setTestNow(Carbon::parse('2026-11-18 10:00:00'));
        Storage::fake('local');

        $this->divisionA = Division::factory()->create(['name' => 'Divisi A']);
        $this->divisionB = Division::factory()->create(['name' => 'Divisi B']);

        $andi = $this->intern('Andi', $this->divisionA, '1001');
        $budi = $this->intern('Budi', $this->divisionA, '1002');
        $citra = $this->intern('Citra', $this->divisionA, '1003');
        $dodi = $this->intern('Dodi', $this->divisionA, '1004');
        $eka = $this->intern('Eka', $this->divisionB, '1005');

        // Andi: IDT with attachment, then a late WFO check-in; IDT again on
        // the last day without a check-in.
        Storage::disk('local')->put('late-arrival-notices/surat.pdf', '%PDF-1.4 surat');
        $this->andiNotice = $this->notice($andi, self::FROM, '07:40:00', 'Ban motor bocor.', 'late-arrival-notices/surat.pdf', 'surat.pdf');
        $this->attendance($andi, 'wfo', '08:30', 'late');
        $this->notice($andi, self::TO, '07:30:00', 'Antre servis motor.');

        // Budi: IDT, never checked in.
        $this->notice($budi, self::FROM, '07:20:00', 'Hujan deras.');

        // Citra: IDT, then sick leave approved for the day.
        $this->notice($citra, self::FROM, '07:10:00', 'Kurang enak badan.');
        LeaveRequest::factory()->sakit()->create([
            'user_id' => $citra->user_id,
            'start_date' => self::FROM,
            'end_date' => self::FROM,
            'status' => 'approved',
        ]);

        // Dodi: no IDT, on time.
        $this->attendance($dodi, 'wfo', '07:50', 'present');

        // Eka (another division): IDT, late WFH.
        $this->notice($eka, self::FROM, '07:45:00', 'Macet di jalan tol.');
        $this->attendance($eka, 'wfh', '08:10', 'late');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        date_default_timezone_set($this->previousTimezone);

        parent::tearDown();
    }

    private function intern(string $name, Division $division, string $nim): Intern
    {
        return Intern::factory()->create([
            'user_id' => User::factory()->create(['role' => 'intern', 'name' => $name, 'nik' => null])->id,
            'division_id' => $division->id,
            'nim' => $nim,
            'start_date' => self::FROM,
            'end_date' => self::TO,
        ]);
    }

    private function attendance(Intern $intern, string $workMode, string $checkIn, string $status): void
    {
        Attendance::factory()->create([
            'user_id' => $intern->user_id,
            'attendance_date' => self::FROM,
            'status' => $status,
            'work_mode' => $workMode,
            'check_in_time' => $checkIn,
            'check_out_time' => '17:00',
            'check_in_latitude' => null,
            'check_in_longitude' => null,
            'check_out_latitude' => null,
            'check_out_longitude' => null,
            'notes' => null,
        ]);
    }

    private function notice(
        Intern $intern,
        string $date,
        string $submittedAt,
        string $reason,
        ?string $path = null,
        ?string $name = null,
    ): LateArrivalNotice {
        $notice = LateArrivalNotice::factory()->create([
            'user_id' => $intern->user_id,
            'notice_date' => $date,
            'reason' => $reason,
            'attachment_path' => $path,
            'attachment_name' => $name,
        ]);
        $notice->forceFill(['created_at' => Carbon::parse($date.' '.$submittedAt)])->save();

        return $notice;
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
    private function row(array $report, string $name, string $date = self::FROM): array
    {
        foreach ($report['rows'] as $row) {
            if ($row['nama'] === $name && $row['tanggal'] === $date) {
                return $row;
            }
        }

        $this->fail("No report row for {$name} on {$date}.");
    }

    public function test_a_row_carries_the_idt_code_and_its_detail(): void
    {
        $row = $this->row($this->report(), 'Andi');

        $this->assertSame('IDT', $row['keterangan']);
        $this->assertSame([
            'id' => $this->andiNotice->id,
            'reason' => 'Ban motor bocor.',
            'submitted_at' => '16-11-2026 07:40:00',
            'has_attachment' => true,
            'attachment_name' => 'surat.pdf',
            // Andi studies at a Perguruan Tinggi.
            'identifier_label' => 'NIM',
        ], $row['late_arrival_notice']);

        // The attendance itself reads exactly as without a notice.
        $this->assertSame('WFO', $row['jenis_absen']);
        $this->assertTrue($row['is_late']);
        $this->assertSame('00:30:00', $row['keterlambatan']);
        $this->assertSame('Terlambat Datang', $row['status_kedatangan']);
    }

    public function test_rows_without_a_notice_have_an_empty_keterangan(): void
    {
        $row = $this->row($this->report(), 'Dodi');

        $this->assertSame('', $row['keterangan']);
        $this->assertNull($row['late_arrival_notice']);
    }

    public function test_idt_shows_on_absent_sick_and_last_day_rows(): void
    {
        $report = $this->report();

        $budi = $this->row($report, 'Budi');
        $this->assertSame('Tidak Absen', $budi['jenis_absen']);
        $this->assertSame('IDT', $budi['keterangan']);

        $citra = $this->row($report, 'Citra');
        $this->assertSame('Sakit', $citra['jenis_absen']);
        $this->assertSame('IDT', $citra['keterangan']);

        $lastDay = $this->row($report, 'Andi', self::TO);
        $this->assertSame('Tidak Absen', $lastDay['jenis_absen']);
        $this->assertSame('IDT', $lastDay['keterangan']);
        $this->assertSame('Antre servis motor.', $lastDay['late_arrival_notice']['reason']);
    }

    public function test_idt_never_adds_rows_or_changes_any_figure(): void
    {
        $with = $this->report();

        LateArrivalNotice::query()->delete();
        $without = $this->report();

        $this->assertCount(count($without['rows']), $with['rows']);
        $this->assertSame($without['summary'], $with['summary']);
        $this->assertSame($without['chart'], $with['chart']);

        $strip = fn (array $row): array => array_diff_key($row, ['keterangan' => true, 'late_arrival_notice' => true]);
        $this->assertSame(array_map($strip, $without['rows']), array_map($strip, $with['rows']));

        // 5 interns x 2 days; one row per intern per date.
        $this->assertCount(10, $with['rows']);
    }

    public function test_search_finds_idt_rows_in_the_table_and_the_export(): void
    {
        $service = app(AttendanceReportService::class);
        $found = $service->applySearch($this->report(), 'idt');

        $names = array_map(fn (array $row): string => $row['nama'].' '.$row['tanggal'], $found['rows']);
        sort($names);
        $this->assertSame([
            'Andi 2026-11-16', 'Andi 2026-11-17', 'Budi 2026-11-16', 'Citra 2026-11-16', 'Eka 2026-11-16',
        ], $names);

        $sheet = $this->exportSheet($this->admin(), ['search' => 'IDT']);
        $this->assertSame(1 + 5, $sheet->getHighestRow());
        for ($r = 2; $r <= 6; $r++) {
            $this->assertSame('IDT', $sheet->getCell('J'.$r)->getValue());
        }
    }

    public function test_excel_shows_the_code_in_column_j_right_after_jenis_absen(): void
    {
        $sheet = $this->exportSheet($this->admin());

        $this->assertSame('W', $sheet->getHighestColumn());
        $this->assertSame('Jenis Absen', $sheet->getCell('I1')->getValue());
        $this->assertSame('Keterangan', $sheet->getCell('J1')->getValue());
        $this->assertSame('Check In Skedul', $sheet->getCell('K1')->getValue());
        $this->assertSame('Keterlambatan', $sheet->getCell('W1')->getValue());

        $byKey = [];
        for ($r = 2; $r <= $sheet->getHighestRow(); $r++) {
            $byKey[$sheet->getCell('C'.$r)->getValue().' '.$sheet->getCell('D'.$r)->getValue()] = $r;
        }

        $andi = $byKey['Andi '.self::FROM];
        $this->assertSame('IDT', $sheet->getCell('J'.$andi)->getValue());
        $this->assertSame('00:30:00', $sheet->getCell('W'.$andi)->getValue());
        $this->assertSame('Terlambat Datang', $sheet->getCell('U'.$andi)->getValue());

        // Only the code is exported: no reason or attachment name.
        $this->assertNull($sheet->getCell('X'.$andi)->getValue());
        $this->assertNull($sheet->getCell('J'.$byKey['Dodi '.self::FROM])->getValue());
        $this->assertSame('IDT', $sheet->getCell('J'.$byKey['Andi '.self::TO])->getValue());
    }

    public function test_every_excel_column_holds_the_value_named_by_its_header(): void
    {
        $sheet = $this->exportSheet($this->admin());
        $headers = $sheet->rangeToArray('A1:W1')[0];

        $rowsByKey = [];
        foreach ($this->report()['rows'] as $row) {
            $rowsByKey[$row['nama'].' '.$row['tanggal']] = $row;
        }

        // Header => how the export renders the report row (empty cells read back as null).
        $text = fn ($value): ?string => $value === null || $value === '' ? null : (string) $value;
        $expected = fn (array $row): array => [
            'Nomor Identitas' => $row['nim'],
            'Nama' => $row['nama'],
            'Tanggal' => $row['tanggal'],
            'Program Magang' => $row['program'],
            'Divisi' => $row['divisi'],
            'Hari' => $row['hari'],
            'Hari Kerja' => $row['hari_kerja'] ? 'Ya' : 'Tidak',
            'Jenis Absen' => $row['jenis_absen'],
            'Keterangan' => $text($row['keterangan']),
            'Check In Skedul' => $row['check_in_schedule'],
            'Check In' => $row['check_in'],
            'Check In Lat' => $text($row['check_in_lat']),
            'Check In Long' => $text($row['check_in_long']),
            'Check Out Skedul' => $row['check_out_schedule'],
            'Check Out' => $row['check_out'],
            'Check Out Lat' => $text($row['check_out_lat']),
            'Check Out Long' => $text($row['check_out_long']),
            'Jam Bekerja' => $row['jam_bekerja'],
            'Jarak' => $text($row['jarak']),
            'Status Kedatangan' => $text($row['status_kedatangan']),
            'Status Kepulangan' => $text($row['status_kepulangan']),
            'Keterlambatan' => $row['keterlambatan'],
        ];

        foreach (['Andi '.self::FROM, 'Dodi '.self::FROM, 'Citra '.self::FROM] as $key) {
            $line = null;
            for ($r = 2; $r <= $sheet->getHighestRow(); $r++) {
                if ($sheet->getCell('C'.$r)->getValue().' '.$sheet->getCell('D'.$r)->getValue() === $key) {
                    $line = $r;
                }
            }
            $this->assertNotNull($line, $key);

            $cells = array_combine($headers, $sheet->rangeToArray('A'.$line.':W'.$line, null, false, false)[0]);
            unset($cells['No']);

            $actual = array_map(fn ($value): ?string => $value === null ? null : (string) $value, $cells);
            $this->assertSame($expected($rowsByKey[$key]), $actual, $key);
        }
    }

    public function test_report_page_sends_the_keterangan_and_the_detail(): void
    {
        $response = $this->actingAs($this->admin())
            ->get(route('admin.attendances.index', ['start_date' => self::FROM, 'end_date' => self::TO]))
            ->assertOk();

        $rows = collect($response->viewData('page')['props']['report']['rows']);
        $andi = $rows->first(fn (array $row): bool => $row['nama'] === 'Andi' && $row['tanggal'] === self::FROM);

        $this->assertSame('IDT', $andi['keterangan']);
        $this->assertSame('16-11-2026 07:40:00', $andi['late_arrival_notice']['submitted_at']);
        $this->assertSame('surat.pdf', $andi['late_arrival_notice']['attachment_name']);
        $this->assertArrayNotHasKey('attachment_path', $andi['late_arrival_notice']);
    }

    public function test_a_mentor_only_sees_notices_of_their_division(): void
    {
        $response = $this->actingAs($this->mentor($this->divisionA))
            ->get(route('admin.attendances.index', ['start_date' => self::FROM, 'end_date' => self::TO]))
            ->assertOk();

        $names = collect($response->viewData('page')['props']['report']['rows'])->pluck('nama')->unique()->sort()->values()->all();
        $this->assertSame(['Andi', 'Budi', 'Citra', 'Dodi'], $names);
    }

    public function test_admin_can_open_any_attachment_inline(): void
    {
        $response = $this->actingAs($this->admin())
            ->get(route('admin.late-arrival-notices.attachment', $this->andiNotice))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->assertSame('%PDF-1.4 surat', $response->streamedContent());
        $this->assertStringContainsString('inline', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('surat.pdf', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_a_mentor_opens_attachments_of_their_own_division_only(): void
    {
        $this->actingAs($this->mentor($this->divisionA))
            ->get(route('admin.late-arrival-notices.attachment', $this->andiNotice))
            ->assertOk();

        $this->actingAs($this->mentor($this->divisionB))
            ->get(route('admin.late-arrival-notices.attachment', $this->andiNotice))
            ->assertForbidden();
    }

    public function test_a_notice_without_attachment_returns_not_found(): void
    {
        $notice = LateArrivalNotice::where('reason', 'Hujan deras.')->sole();

        $this->actingAs($this->admin())
            ->get(route('admin.late-arrival-notices.attachment', $notice))
            ->assertNotFound();
    }

    public function test_guests_and_interns_cannot_open_attachments(): void
    {
        $this->get(route('admin.late-arrival-notices.attachment', $this->andiNotice))
            ->assertRedirect(route('login'));

        $intern = User::factory()->create(['role' => 'intern']);
        $response = $this->actingAs($intern)
            ->get(route('admin.late-arrival-notices.attachment', $this->andiNotice));

        $this->assertContains($response->getStatusCode(), [302, 403]);
        $this->assertNotInstanceOf(StreamedResponse::class, $response->baseResponse);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function mentor(Division $division): User
    {
        return User::factory()->create([
            'role' => 'supervisor',
            'division_id' => $division->id,
            'email' => 'mentor-'.$division->id.'@example.test',
        ]);
    }

    /**
     * @param  array<string, string>  $query
     */
    private function exportSheet(User $user, array $query = []): Worksheet
    {
        $response = $this->actingAs($user)
            ->get(route('admin.attendances.export', ['start_date' => self::FROM, 'end_date' => self::TO, ...$query]))
            ->assertOk();

        $this->assertInstanceOf(BinaryFileResponse::class, $response->baseResponse);
        $path = $response->baseResponse->getFile()->getPathname();
        $sheet = IOFactory::load($path)->getActiveSheet();
        @unlink($path);

        return $sheet;
    }
}
