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
 * Reporting follows each intern's registered internship period regardless of
 * account status or archiving. Deactivation (Non Aktif) only suspends access:
 * the intern's history stays in the web report and the Excel export, and the
 * working days during a suspension follow the normal attendance rules.
 *
 * Every intern here is registered for Mon 2 – Fri 27 Nov 2026 and checked in
 * on Wed 4 Nov. Status changes go through the real admin endpoints.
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
        Carbon::setTestNow(Carbon::parse('2026-11-03 09:00:00'));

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

    private function intern(string $name, ?Division $division = null): Intern
    {
        $intern = Intern::factory()->create([
            'user_id' => User::factory()->create(['role' => 'intern', 'name' => $name, 'nik' => null])->id,
            'division_id' => ($division ?? $this->divisionA)->id,
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-27',
            'status' => Intern::STATUS_ACTIVE,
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

    /** Toggle "Akun aktif" through the admin intern form. */
    private function setActive(Intern $intern, bool $active): void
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
                'end_date' => $intern->end_date->toDateString(),
                'is_active' => $active,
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

    public function test_deactivated_intern_keeps_their_whole_internship_in_the_report(): void
    {
        $budi = $this->intern('Budi');
        LeaveRequest::create([
            'user_id' => $budi->user_id, 'type' => 'izin', 'reason' => 'Uji', 'start_date' => '2026-11-12',
            'end_date' => '2026-11-12', 'total_days' => 1, 'status' => 'approved', 'approved_at' => now(),
        ]);

        $this->now('2026-11-10 09:00:00');
        $this->setActive($budi, false);

        // Status behaviour is unchanged: Non Aktif wins and access is suspended.
        $budi->refresh();
        $this->assertSame(Intern::STATUS_INACTIVE, $budi->status);
        $this->assertSame(Intern::STATUS_INACTIVE, $budi->effectiveStatus());
        $this->assertFalse($budi->canAccessPortal());

        $this->now('2026-11-18 10:00:00');
        $rows = $this->rowsOf($this->report(), $budi);

        // Every date of the registered period, nothing outside it.
        $this->assertSame('2026-11-02', array_key_first($rows));
        $this->assertSame('2026-11-27', array_key_last($rows));
        $this->assertCount(26, $rows);

        // History before the suspension is kept.
        $this->assertSame('WFO', $rows['2026-11-04']['jenis_absen']);

        // Suspended working days follow the normal rules.
        $this->assertSame('Tidak Absen', $rows['2026-11-10']['jenis_absen']);
        $this->assertTrue($rows['2026-11-10']['hari_kerja']);
        $this->assertSame('Izin', $rows['2026-11-12']['jenis_absen']);
        $this->assertSame('Tidak Absen', $rows['2026-11-14']['jenis_absen']); // Saturday
        $this->assertFalse($rows['2026-11-14']['hari_kerja']);

        $summary = app(AttendanceReportService::class)->applySearch($this->report(), 'Budi')['summary'];
        $this->assertSame([
            'total_peserta' => 1,
            'total_hari_kerja' => 20,
            'total_hadir' => 1,
            'terlambat' => 0,
            'izin' => 1,
            'tidak_hadir' => 18,
        ], $summary);
    }

    public function test_deactivating_and_reactivating_never_changes_the_reported_history(): void
    {
        $citra = $this->intern('Citra');

        $this->now('2026-11-09 09:00:00');
        $beforeSuspension = $this->rowsOf($this->report(), $citra);

        $this->now('2026-11-10 09:00:00');
        $this->setActive($citra, false);
        $duringSuspension = $this->rowsOf($this->report(), $citra);

        $this->now('2026-11-12 09:00:00');
        $this->setActive($citra, true);
        $this->assertSame(Intern::STATUS_ACTIVE, $citra->refresh()->effectiveStatus());
        $afterReactivation = $this->rowsOf($this->report(), $citra);

        $this->assertCount(26, $beforeSuspension);
        $this->assertSame($beforeSuspension, $duringSuspension);
        $this->assertSame($beforeSuspension, $afterReactivation);
        $this->assertSame('Tidak Absen', $afterReactivation['2026-11-10']['jenis_absen']);
    }

    public function test_completed_and_still_deactivated_interns_after_the_period_ended(): void
    {
        $andi = $this->intern('Andi');
        $budi = $this->intern('Budi');

        $this->now('2026-11-10 09:00:00');
        $this->setActive($budi, false);

        $this->now('2026-11-30 09:00:00');

        // Status precedence is unchanged.
        $this->assertSame(Intern::STATUS_COMPLETED, $andi->refresh()->effectiveStatus());
        $this->assertSame(Intern::STATUS_INACTIVE, $budi->refresh()->effectiveStatus());

        $report = $this->report();
        foreach ([$andi, $budi] as $intern) {
            $rows = $this->rowsOf($report, $intern);
            $this->assertCount(26, $rows, $intern->user->name);
            $this->assertSame('WFO', $rows['2026-11-04']['jenis_absen'], $intern->user->name);
            $this->assertArrayNotHasKey('2026-11-30', $rows, $intern->user->name);
        }

        // A deactivated intern whose period ended can still be reactivated.
        $this->setActive($budi, true);
        $this->assertSame(Intern::STATUS_COMPLETED, $budi->refresh()->effectiveStatus());
        $this->assertCount(26, $this->rowsOf($this->report(), $budi));
    }

    public function test_archived_completed_and_deactivated_interns_stay_in_the_report(): void
    {
        $andi = $this->intern('Andi');
        $budi = $this->intern('Budi');

        $this->now('2026-11-10 09:00:00');
        $this->setActive($budi, false);

        $this->now('2026-11-30 09:00:00');
        $this->archive($andi); // completed
        $this->archive($budi); // deactivated

        $report = $this->report();
        foreach ([$andi, $budi] as $intern) {
            $rows = $this->rowsOf($report, $intern);
            $this->assertCount(26, $rows, $intern->user->name);
            $this->assertSame('WFO', $rows['2026-11-04']['jenis_absen'], $intern->user->name);
        }

        // Restoring keeps the status and the history.
        $this->actingAs($this->admin)->patch(route('admin.interns.restore', $budi->id));
        $this->assertNotSoftDeleted('interns', ['id' => $budi->id]);
        $this->assertSame(Intern::STATUS_INACTIVE, $budi->refresh()->status);
        $this->assertCount(26, $this->rowsOf($this->report(), $budi));
    }

    public function test_dates_outside_the_internship_are_never_reported_for_any_status(): void
    {
        $budi = $this->intern('Budi');

        $this->now('2026-11-10 09:00:00');
        $this->setActive($budi, false);

        $rows = $this->rowsOf($this->report('2026-10-26', '2026-12-04'), $budi);

        $this->assertSame('2026-11-02', array_key_first($rows));
        $this->assertSame('2026-11-27', array_key_last($rows));
        $this->assertCount(26, $rows);
    }

    public function test_supervisors_only_see_suspended_and_archived_interns_of_their_division(): void
    {
        $andi = $this->intern('Andi', $this->divisionA);
        $dewi = $this->intern('Dewi', $this->divisionB);

        $this->now('2026-11-10 09:00:00');
        $this->setActive($andi, false);
        $this->setActive($dewi, false);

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
                ->where('report.summary.total_peserta', 1)
                ->has('report.rows', 26)
                ->where('report.rows.0.nama', 'Andi'));

        $response = $this->actingAs($supervisor)->get(route('admin.attendances.export', $range))->assertOk();
        $this->assertInstanceOf(BinaryFileResponse::class, $response->baseResponse);
        $path = $response->baseResponse->getFile()->getPathname();
        $sheet = IOFactory::load($path)->getActiveSheet();
        @unlink($path);

        $names = [];
        for ($row = 2; $row <= $sheet->getHighestRow(); $row++) {
            $names[] = $sheet->getCell('C'.$row)->getValue();
        }
        $this->assertSame(['Andi'], array_values(array_unique($names)));
        $this->assertCount(26, $names);
        $this->assertSame('V', $sheet->getHighestColumn());
    }

    public function test_excel_export_includes_deactivated_and_archived_interns(): void
    {
        $active = $this->intern('Aktif');
        $deactivated = $this->intern('Nonaktif');
        $archived = $this->intern('Diarsipkan');

        $this->now('2026-11-10 09:00:00');
        $this->setActive($deactivated, false);
        $this->setActive($archived, false);
        $this->archive($archived);

        $response = $this->actingAs($this->admin)
            ->get(route('admin.attendances.export', ['start_date' => '2026-11-02', 'end_date' => '2026-11-27']))
            ->assertOk();
        $this->assertInstanceOf(BinaryFileResponse::class, $response->baseResponse);
        $path = $response->baseResponse->getFile()->getPathname();
        $sheet = IOFactory::load($path)->getActiveSheet();
        @unlink($path);

        $byName = [];
        for ($row = 2; $row <= $sheet->getHighestRow(); $row++) {
            $byName[$sheet->getCell('C'.$row)->getValue()][$sheet->getCell('D'.$row)->getValue()] = $sheet->getCell('I'.$row)->getValue();
        }

        $this->assertSame(['Aktif', 'Diarsipkan', 'Nonaktif'], array_keys($byName));
        foreach ($byName as $name => $days) {
            $this->assertCount(26, $days, $name);
            $this->assertSame('WFO', $days['2026-11-04'], $name);
            $this->assertSame('Tidak Absen', $days['2026-11-10'], $name);
        }
        $this->assertSame('V', $sheet->getHighestColumn());
    }
}
