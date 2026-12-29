<?php

namespace Tests\Feature;

use App\Models\InstitutionType;
use App\Models\Intern;
use App\Models\LateArrivalNotice;
use App\Models\LeaveRequest;
use App\Models\StudyProgram;
use App\Models\University;
use App\Models\User;
use App\Notifications\LateArrivalNoticeSubmittedNotification;
use App\Services\AttendanceReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\View;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * What the outputs call a participant's identifier and study program.
 *
 * - One participant: the institution type's own identifier name (NIM, NISN,
 *   or the name an administrator set). The study program is Program Studi,
 *   Jurusan or Prodi/Jurusan, and left out for a type without one.
 * - Several participants (listings, Reporting, Excel): "Nomor Identitas"
 *   (the Excel header is checked in AttendanceReportingTest).
 *
 * The API only gains fields.
 */
class InstitutionTypeOutputsTest extends TestCase
{
    use RefreshDatabase;

    private const FROM = '2026-11-16';

    private const TO = '2026-11-17';

    private string $previousTimezone;

    private University $casual;

    private University $training;

    private StudyProgram $trainingProgram;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousTimezone = date_default_timezone_get();
        config(['app.timezone' => 'Asia/Jakarta']);
        date_default_timezone_set('Asia/Jakarta');

        $this->casual = University::factory()
            ->ofType(InstitutionType::factory()->create(['name' => 'Pekerja Casual', 'identifier_label' => 'Nomor Pekerja']))
            ->create(['name' => 'Pekerja Casual Regional I']);
        $this->training = University::factory()
            ->ofType(InstitutionType::factory()->withStudyProgram()->create(['name' => 'Lembaga Pelatihan', 'identifier_label' => 'Nomor Registrasi']))
            ->create(['name' => 'Balai Latihan Kerja']);
        $this->trainingProgram = StudyProgram::factory()->create(['university_id' => $this->training->id, 'name' => 'Mekanisasi Pertanian']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        date_default_timezone_set($this->previousTimezone);

        parent::tearDown();
    }

    /**
     * A current participant at the institution, with its study program when
     * the institution has one (null otherwise).
     */
    private function participant(?University $institution, string $identifier, ?StudyProgram $program = null, array $attributes = []): Intern
    {
        return Intern::factory()->create([
            'user_id' => User::factory()->create(['role' => 'intern', 'nik' => null, 'name' => 'Peserta '.$identifier])->id,
            'university_id' => $institution?->id,
            'study_program_id' => $program?->id,
            'major' => $program?->name,
            'nim' => $identifier,
            'start_date' => now()->subMonth()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
            ...$attributes,
        ]);
    }

    public function test_the_profile_names_the_identifier_and_study_program_by_type(): void
    {
        $university = University::factory()->create();
        $school = University::factory()->school()->create();

        $cases = [
            [$this->participant($university, '21/473857/PA/20504', StudyProgram::factory()->create(['university_id' => $university->id])), 'NIM', true, 'Program Studi'],
            [$this->participant($school, '0012345678', StudyProgram::factory()->create(['university_id' => $school->id])), 'NISN', true, 'Jurusan'],
            [$this->participant($this->casual, '00123A'), 'Nomor Pekerja', false, null],
            [$this->participant($this->training, 'REG-1', $this->trainingProgram), 'Nomor Registrasi', true, 'Prodi/Jurusan'],
            // A legacy record without an institution keeps the generic names.
            [$this->participant(null, 'LAMA-1'), 'Nomor Identitas', true, 'Program Studi/Jurusan'],
        ];

        foreach ($cases as [$intern, $identifier, $uses, $studyProgram]) {
            Sanctum::actingAs($intern->user);

            $this->getJson('/api/v1/auth/me')
                ->assertOk()
                ->assertJsonPath('data.intern.nim', $intern->nim)
                ->assertJsonPath('data.intern.identifier_label', $identifier)
                ->assertJsonPath('data.intern.uses_study_program', $uses)
                ->assertJsonPath('data.intern.study_program_label', $studyProgram);
        }
    }

    public function test_the_login_answer_carries_the_same_names(): void
    {
        $intern = $this->participant($this->casual, '00123A');
        $intern->user->update(['password' => 'rahasia']);

        $this->postJson('/api/v1/auth/login', ['university_id' => $this->casual->id, 'nim' => '00123A', 'password' => 'rahasia'])
            ->assertOk()
            ->assertJsonPath('user.intern.institution_type', $this->casual->institution_type)
            ->assertJsonPath('user.intern.identifier_label', 'Nomor Pekerja')
            ->assertJsonPath('user.intern.uses_study_program', false)
            ->assertJsonPath('user.intern.study_program_label', null)
            ->assertJsonPath('user.intern.major', null);
    }

    public function test_the_login_picker_names_each_institutions_identifier(): void
    {
        $university = University::factory()->create(['name' => 'A Universitas']);
        $school = University::factory()->school()->create(['name' => 'B Sekolah']);
        $this->participant($university, 'NIM-1');
        $this->participant($school, '0012345678');
        $this->participant($this->casual, '00123A');

        $this->getJson('/api/v1/universities')
            ->assertOk()
            ->assertExactJson([
                ['id' => $university->id, 'name' => 'A Universitas', 'identifier_label' => 'NIM'],
                ['id' => $school->id, 'name' => 'B Sekolah', 'identifier_label' => 'NISN'],
                ['id' => $this->casual->id, 'name' => 'Pekerja Casual Regional I', 'identifier_label' => 'Nomor Pekerja'],
            ]);
    }

    private function earlyLeaveLetterFor(Intern $intern): string
    {
        Carbon::setTestNow(Carbon::parse('2026-07-06 09:00:00'));
        $intern->update(['start_date' => '2026-01-01', 'end_date' => '2026-12-31']);

        $data = null;
        View::composer('surat-pulang-cepat.pdf', function ($view) use (&$data): void {
            $data = $view->getData();
        });

        Sanctum::actingAs($intern->user->fresh());
        $this->post('/api/v1/surat-pulang-cepat/pdf', [
            'early_leave_date' => '2026-07-06',
            'leave_time' => '14:30',
            'reason' => 'Ada keperluan keluarga yang mendesak.',
        ])->assertOk();
        $this->assertNotNull($data, 'The letter view was not rendered.');

        return view('surat-pulang-cepat.pdf', $data)->render();
    }

    public function test_the_early_leave_letter_follows_the_type(): void
    {
        $html = $this->earlyLeaveLetterFor($this->participant($this->casual, '00123A'));
        $this->assertMatchesRegularExpression('~<td class="label">Nomor Pekerja</td><td class="colon">:</td>\s*<td>00123A</td>~', $html);
        $this->assertStringNotContainsString('Prodi/Jurusan', $html);
        $this->assertStringNotContainsString('<td class="label">Program Studi', $html);
        $this->assertStringContainsString('<td class="label">Institusi Pendidikan</td>', $html);

        $html = $this->earlyLeaveLetterFor($this->participant($this->training, 'REG-1', $this->trainingProgram));
        $this->assertMatchesRegularExpression('~<td class="label">Nomor Registrasi</td><td class="colon">:</td>\s*<td>REG-1</td>~', $html);
        $this->assertMatchesRegularExpression('~<td class="label">Prodi/Jurusan</td><td class="colon">:</td>\s*<td>Mekanisasi Pertanian</td>~', $html);

        $university = University::factory()->create();
        $html = $this->earlyLeaveLetterFor($this->participant($university, 'NIM-1', StudyProgram::factory()->create(['university_id' => $university->id, 'name' => 'Agroteknologi'])));
        $this->assertMatchesRegularExpression('~<td class="label">NIM</td><td class="colon">:</td>\s*<td>NIM-1</td>~', $html);
        $this->assertMatchesRegularExpression('~<td class="label">Program Studi</td><td class="colon">:</td>\s*<td>Agroteknologi</td>~', $html);
    }

    public function test_the_leave_letter_and_details_name_a_custom_identifier(): void
    {
        $intern = $this->participant($this->casual, '00123A');
        $leaveRequest = LeaveRequest::factory()->for($intern->user)->approved()->create();
        $admin = User::factory()->create(['role' => 'admin']);

        $data = null;
        View::composer('leave-requests.pdf', function ($view) use (&$data): void {
            $data = $view->getData();
        });
        $this->actingAs($admin)->get(route('leave-requests.pdf', $leaveRequest))->assertOk();
        $html = view('leave-requests.pdf', $data)->render();
        $this->assertMatchesRegularExpression('~<td class="label">Nomor Pekerja</td><td class="colon">:</td>\s*<td>00123A</td>~', $html);

        $this->actingAs($admin)
            ->get(route('admin.leave-requests.show', $leaveRequest))
            ->assertInertia(fn (Assert $page) => $page
                ->where('leaveRequest.user.intern.university_ref.institution_type', $this->casual->institution_type)
                ->where('leaveRequest.user.intern.university_ref.type.identifier_label', 'Nomor Pekerja'));
    }

    public function test_the_mentor_email_names_the_participants_identifier(): void
    {
        $mentor = User::factory()->create(['role' => 'supervisor', 'email' => 'mentor@example.test']);

        foreach ([[$this->casual, '00123A', 'Nomor Pekerja'], [null, 'LAMA-1', 'Nomor Identitas']] as [$institution, $identifier, $label]) {
            $intern = $this->participant($institution, $identifier);
            $notice = LateArrivalNotice::factory()->create(['user_id' => $intern->user_id]);

            $html = (string) (new LateArrivalNoticeSubmittedNotification($notice, '08:00'))->toMail($mentor)->render();

            $this->assertMatchesRegularExpression('~<td class="label">'.preg_quote($label, '~').'</td>\s*<td>'.preg_quote($identifier, '~').'</td>~', $html);
            $this->assertStringNotContainsString('NIM/NISN', $html);
        }
    }

    public function test_reporting_names_one_participant_by_type(): void
    {
        // The Excel header ("Nomor Identitas") and its text column are
        // checked by the export tests in AttendanceReportingTest.
        Carbon::setTestNow(Carbon::parse('2026-11-18 10:00:00'));

        $intern = $this->participant($this->casual, '000777', null, ['start_date' => self::FROM, 'end_date' => self::TO]);
        $notice = LateArrivalNotice::factory()->create([
            'user_id' => $intern->user_id,
            'notice_date' => self::FROM,
            'reason' => 'Ban motor bocor.',
        ]);
        $notice->forceFill(['created_at' => Carbon::parse(self::FROM.' 07:40:00')])->save();

        $report = app(AttendanceReportService::class)->build(Carbon::parse(self::FROM), Carbon::parse(self::TO));
        $row = collect($report['rows'])->first(fn (array $row): bool => $row['nim'] === '000777' && $row['tanggal'] === self::FROM);

        $this->assertNotNull($row);
        $this->assertSame('IDT', $row['keterangan']);
        $this->assertSame('Nomor Pekerja', $row['late_arrival_notice']['identifier_label']);
    }
}
