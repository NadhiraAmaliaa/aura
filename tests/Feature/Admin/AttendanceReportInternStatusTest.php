<?php

namespace Tests\Feature\Admin;

use App\Models\Attendance;
use App\Models\Division;
use App\Models\Intern;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Services\AttendanceReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

/**
 * Reporting follows each intern's registered internship period only. The
 * effective status (Akan Datang / Aktif / Selesai), archiving and the stored
 * status column (including a legacy `inactive` from the removed manual
 * deactivation) never hide history; changing the registered dates (extension
 * or early termination) is what moves the reporting window.
 *
 * Every intern here is registered for Mon 2 – Fri 27 Nov 2026 and checked in
 * on Wed 4 Nov.
 */
class AttendanceReportInternStatusTest extends TestCase
{
    use RefreshDatabase;

    private string $previousTimezone;

    private User $admin;

    private Division $divisionA;

    private Division $divisionB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousTimezone = date_default_timezone_get();
        config(['app.timezone' => 'Asia/Jakarta']);
        date_default_timezone_set('Asia/Jakarta');
        Carbon::setTestNow(Carbon::parse('2026-11-18 10:00:00'));

        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->divisionA = Division::factory()->create(['name' => 'Divisi A']);
        $this->divisionB = Division::factory()->create(['name' => 'Divisi B']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        date_default_timezone_set($this->previousTimezone);

        parent::tearDown();
    }

    private function intern(string $name, ?Division $division = null, string $storedStatus = Intern::STATUS_ACTIVE): Intern
    {
        $intern = Intern::factory()->create([
            'user_id' => User::factory()->create(['role' => 'intern', 'name' => $name, 'nik' => null])->id,
            'division_id' => ($division ?? $this->divisionA)->id,
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-27',
            'status' => $storedStatus,
        ]);

        Attendance::factory()->create([
            'user_id' => $intern->user_id, 'attendance_date' => '2026-11-04', 'status' => 'present', 'work_mode' => 'wfo',
            'check_in_time' => '07:55', 'check_out_time' => '17:00', 'check_in_latitude' => null, 'check_in_longitude' => null,
            'check_out_latitude' => null, 'check_out_longitude' => null, 'notes' => null,
        ]);

        return $intern;
    }

    private function now(string $moment): void
    {
        Carbon::setTestNow(Carbon::parse($moment));
    }

    /** Change the registered end date through the admin intern form. */
    private function setEndDate(Intern $intern, string $endDate): void
    {
        $intern->refresh();

        $this->actingAs($this->admin)
            ->put(route('admin.interns.update', $intern), [
                'name' => $intern->user->name,
                'intern_program_id' => (string) $intern->intern_program_id,
                'university_id' => $intern->university_id,
                'study_program_id' => $intern->study_program_id,
                'division_id' => $intern->division_id,
                'nim' => $intern->nim,
                'start_date' => $intern->start_date->toDateString(),
                'end_date' => $endDate,
            ])
            ->assertSessionHasNoErrors();
    }

    private function archive(Intern $intern): void
    {
        $this->actingAs($this->admin)
            ->delete(route('admin.interns.destroy', $intern))
            ->assertSessionHas('status');

        $this->assertSoftDeleted('interns', ['id' => $intern->id]);
    }

    /**
     * @return array<string, mixed>
     */
    private function report(string $from = '2026-11-01', string $to = '2026-11-30'): array
    {
        return app(AttendanceReportService::class)->build(Carbon::parse($from), Carbon::parse($to));
    }

    /**
     * The intern's rows keyed by date.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, array<string, mixed>>
     */
    private function rowsOf(array $report, Intern $intern): array
    {
        return collect($report['rows'])
            ->where('intern_id', $intern->id)
            ->keyBy('tanggal')
            ->all();
    }

    private function exportNames(User $user, array $query): array
    {
        $response = $this->actingAs($user)->get(route('admin.attendances.export', $query))->assertOk();
        $this->assertInstanceOf(BinaryFileResponse::class, $response->baseResponse);
        $path = $response->baseResponse->getFile()->getPathname();
        $sheet = IOFactory::load($path)->getActiveSheet();
        @unlink($path);

        $this->assertSame('V', $sheet->getHighestColumn());

        $byName = [];
        for ($row = 2; $row <= $sheet->getHighestRow(); $row++) {
            $byName[$sheet->getCell('C'.$row)->getValue()][$sheet->getCell('D'.$row)->getValue()] = $sheet->getCell('I'.$row)->getValue();
        }

        return $byName;
    }

    public function test_legacy_inactive_intern_is_reported_for_the_whole_period(): void
    {
        $budi = $this->intern('Budi', storedStatus: 'inactive');
        LeaveRequest::create([
            'user_id' => $budi->user_id, 'type' => 'izin', 'reason' => 'Uji', 'start_date' => '2026-11-12',
            'end_date' => '2026-11-12', 'total_days' => 1, 'status' => 'approved', 'approved_at' => now(),
        ]);

        $this->assertSame(Intern::STATUS_ACTIVE, $budi->effectiveStatus());

        $rows = $this->rowsOf($this->report(), $budi);

        $this->assertSame('2026-11-02', array_key_first($rows));
        $this->assertSame('2026-11-27', array_key_last($rows));
        $this->assertCount(26, $rows);
        $this->assertSame('WFO', $rows['2026-11-04']['jenis_absen']);
        $this->assertSame('Tidak Absen', $rows['2026-11-10']['jenis_absen']);
        $this->assertSame('Izin', $rows['2026-11-12']['jenis_absen']);
        $this->assertFalse($rows['2026-11-14']['hari_kerja']); // Saturday

        $summary = app(AttendanceReportService::class)->applySearch($this->report(), 'Budi')['summary'];
        $this->assertSame([
            'total_peserta' => 1,
            'total_hari_kerja' => 20,
            'total_hadir' => 1,
            'terlambat' => 0,
            'izin' => 1,
            'tidak_hadir' => 18,
            'hadir_hari_libur' => 0,
        ], $summary);
    }

    public function test_status_transitions_never_change_the_reported_history(): void
    {
        $citra = $this->intern('Citra');

        $this->now('2026-10-30 09:00:00');
        $this->assertSame(Intern::STATUS_UPCOMING, $citra->effectiveStatus());
        $asUpcoming = $this->rowsOf($this->report(), $citra);

        $this->now('2026-11-18 09:00:00');
        $this->assertSame(Intern::STATUS_ACTIVE, $citra->effectiveStatus());
        $asActive = $this->rowsOf($this->report(), $citra);

        $this->now('2026-11-30 09:00:00');
        $this->assertSame(Intern::STATUS_COMPLETED, $citra->effectiveStatus());
        $asCompleted = $this->rowsOf($this->report(), $citra);

        $this->assertCount(26, $asActive);
        $this->assertSame($asActive, $asUpcoming);
        $this->assertSame($asActive, $asCompleted);
    }

    public function test_early_termination_and_extension_move_the_reporting_window(): void
    {
        $andi = $this->intern('Andi');

        // Early termination: the registered end date is brought forward.
        $this->setEndDate($andi, '2026-11-13');
        $rows = $this->rowsOf($this->report(), $andi);
        $this->assertSame('2026-11-13', array_key_last($rows));
        $this->assertCount(12, $rows);
        $this->assertSame(Intern::STATUS_COMPLETED, $andi->refresh()->effectiveStatus());

        // Extension: the end date moves past the original one.
        $this->setEndDate($andi, '2026-12-04');
        $rows = $this->rowsOf($this->report('2026-11-01', '2026-12-31'), $andi);
        $this->assertSame('2026-12-04', array_key_last($rows));
        $this->assertCount(33, $rows);
        $this->assertSame(Intern::STATUS_ACTIVE, $andi->refresh()->effectiveStatus());
        $this->assertSame('Tidak Absen', $rows['2026-12-01']['jenis_absen']);
    }

    public function test_archived_completed_interns_stay_in_the_report(): void
    {
        $andi = $this->intern('Andi');
        $legacy = $this->intern('Budi', storedStatus: 'inactive');

        $this->now('2026-11-30 09:00:00');
        $this->archive($andi);
        $this->archive($legacy);

        $report = $this->report();
        foreach ([$andi, $legacy] as $intern) {
            $rows = $this->rowsOf($report, $intern);
            $this->assertCount(26, $rows, $intern->user->name);
            $this->assertSame('WFO', $rows['2026-11-04']['jenis_absen'], $intern->user->name);
        }

        // Restoring keeps the history.
        $this->actingAs($this->admin)->patch(route('admin.interns.restore', $andi->id));
        $this->assertNotSoftDeleted('interns', ['id' => $andi->id]);
        $this->assertCount(26, $this->rowsOf($this->report(), $andi));
    }

    public function test_dates_outside_the_internship_are_never_reported(): void
    {
        $budi = $this->intern('Budi', storedStatus: 'inactive');

        $rows = $this->rowsOf($this->report('2026-10-26', '2026-12-04'), $budi);

        $this->assertSame('2026-11-02', array_key_first($rows));
        $this->assertSame('2026-11-27', array_key_last($rows));
        $this->assertCount(26, $rows);
    }

    public function test_supervisors_only_see_their_division_including_archived_and_legacy_rows(): void
    {
        $andi = $this->intern('Andi', $this->divisionA);
        $this->intern('Budi', $this->divisionA, 'inactive');
        $this->intern('Dewi', $this->divisionB, 'inactive');

        $this->now('2026-11-30 09:00:00');
        $this->archive($andi);

        $supervisor = User::factory()->create([
            'role' => 'supervisor', 'division_id' => $this->divisionA->id, 'email' => 'mentor@example.test',
        ]);
        $range = ['start_date' => '2026-11-02', 'end_date' => '2026-11-27', 'division' => $this->divisionB->id];

        $this->actingAs($supervisor)
            ->get(route('admin.attendances.index', $range))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.division', $this->divisionA->id)
                ->where('report.summary.total_peserta', 2)
                ->has('report.rows', 52));

        $names = $this->exportNames($supervisor, $range);
        $this->assertSame(['Andi', 'Budi'], array_keys($names));
    }

    public function test_excel_export_includes_archived_and_legacy_inactive_interns(): void
    {
        $this->intern('Aktif');
        $this->intern('Legacy', storedStatus: 'inactive');
        $archived = $this->intern('Diarsipkan');

        $this->now('2026-11-30 09:00:00');
        $this->archive($archived);

        $byName = $this->exportNames($this->admin, ['start_date' => '2026-11-02', 'end_date' => '2026-11-27']);

        $this->assertSame(['Aktif', 'Diarsipkan', 'Legacy'], array_keys($byName));
        foreach ($byName as $name => $days) {
            $this->assertCount(26, $days, $name);
            $this->assertSame('WFO', $days['2026-11-04'], $name);
            $this->assertSame('Tidak Absen', $days['2026-11-10'], $name);
        }
    }
}
