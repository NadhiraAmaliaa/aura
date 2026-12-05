<?php

namespace Tests\Feature\Api\V1\Leave;

use App\Models\Division;
use App\Models\Intern;
use App\Models\StudyProgram;
use App\Models\University;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuratPulangCepatTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-07-06 09:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function activeInternUser(): User
    {
        $user = User::factory()->create(['role' => 'intern']);

        Intern::factory()->create([
            'user_id' => $user->id,
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'status' => Intern::STATUS_ACTIVE,
        ]);

        return $user->fresh();
    }

    /**
     * @return array<string, string>
     */
    private function validPayload(): array
    {
        return [
            'early_leave_date' => '2026-07-06',
            'leave_time' => '14:30',
            'reason' => 'Ada keperluan keluarga yang mendesak.',
        ];
    }

    public function test_requires_authentication(): void
    {
        $this->postJson('/api/v1/surat-pulang-cepat/pdf', $this->validPayload())
            ->assertUnauthorized();
    }

    public function test_active_intern_can_generate_letter(): void
    {
        $user = $this->activeInternUser();

        Sanctum::actingAs($user);

        $response = $this->post('/api/v1/surat-pulang-cepat/pdf', $this->validPayload());

        $response->assertOk();
        $this->assertStringContainsString(
            'application/pdf',
            $response->headers->get('content-type')
        );
    }

    /**
     * Generate the letter as the given intern and return the HTML that was fed
     * to DomPDF, so the signature block can be asserted as text.
     */
    private function renderedLetterFor(User $user): string
    {
        $data = null;

        View::composer('surat-pulang-cepat.pdf', function ($view) use (&$data): void {
            $data = $view->getData();
        });

        Sanctum::actingAs($user);

        $this->post('/api/v1/surat-pulang-cepat/pdf', $this->validPayload())->assertOk();

        $this->assertNotNull($data, 'The letter view was not rendered.');

        // Re-render from the captured data once the composer has fired; doing
        // it inside the composer would recurse into the same view.
        return view('surat-pulang-cepat.pdf', $data)->render();
    }

    public function test_letter_is_acknowledged_by_the_interns_division_mentor(): void
    {
        $user = $this->activeInternUser();

        User::factory()->create([
            'name' => 'Budi Mentor',
            'role' => 'supervisor',
            'division_id' => $user->intern->division_id,
            'is_active' => true,
        ]);

        $html = $this->renderedLetterFor($user);

        $this->assertStringContainsString('Budi Mentor', $html);
        $this->assertStringContainsString('<div class="sign-role">Mentor</div>', $html);
        $this->assertStringNotContainsString('Petugas / SDM', $html);
        $this->assertStringNotContainsString('.......................................', $html);
    }

    public function test_letter_keeps_blank_placeholder_without_an_assigned_mentor(): void
    {
        $user = $this->activeInternUser();

        $html = $this->renderedLetterFor($user);

        $this->assertStringContainsString(
            '<div class="sign-name">(&nbsp;.......................................&nbsp;)</div>',
            $html
        );
        $this->assertStringContainsString('<div class="sign-role">Mentor</div>', $html);
        $this->assertStringNotContainsString('Petugas / SDM', $html);
    }

    public function test_letter_ignores_inactive_and_other_division_supervisors(): void
    {
        $user = $this->activeInternUser();

        User::factory()->create([
            'name' => 'Mentor Nonaktif',
            'role' => 'supervisor',
            'division_id' => $user->intern->division_id,
            'is_active' => false,
        ]);
        User::factory()->create([
            'name' => 'Mentor Divisi Lain',
            'role' => 'supervisor',
            'division_id' => Division::factory()->create()->id,
            'is_active' => true,
        ]);

        $html = $this->renderedLetterFor($user);

        $this->assertStringNotContainsString('Mentor Nonaktif', $html);
        $this->assertStringNotContainsString('Mentor Divisi Lain', $html);
        $this->assertStringContainsString('.......................................', $html);
    }

    /**
     * Generate the letter for an active intern with [$nim] and return the
     * response with the HTML that was fed to DomPDF.
     *
     * @return array{0: TestResponse, 1: string}
     */
    private function letterForNim(string $nim): array
    {
        $user = User::factory()->create(['role' => 'intern']);
        Intern::factory()->create([
            'user_id' => $user->id,
            'nim' => $nim,
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
        ]);

        $data = null;
        View::composer('surat-pulang-cepat.pdf', function ($view) use (&$data): void {
            $data = $view->getData();
        });

        Sanctum::actingAs($user->fresh());

        $response = $this->post('/api/v1/surat-pulang-cepat/pdf', $this->validPayload());

        $response->assertOk();
        $this->assertStringContainsString('application/pdf', $response->headers->get('content-type'));
        $this->assertNotNull($data, 'The letter view was not rendered.');

        return [$response, view('surat-pulang-cepat.pdf', $data)->render()];
    }

    public function test_letter_downloads_when_the_identifier_has_characters_unfit_for_a_file_name(): void
    {
        // The file name only keeps letters and digits from the identifier;
        // the letter itself shows the identifier exactly as registered.
        $cases = [
            '21/473857/PA/20504' => 'surat-izin-pulang-21-473857-PA-20504-20260706.pdf',
            'A\\B 12%3.x' => 'surat-izin-pulang-A-B-12-3-x-20260706.pdf',
            '///' => 'surat-izin-pulang-peserta-20260706.pdf',
        ];

        foreach ($cases as $nim => $fileName) {
            [$response, $html] = $this->letterForNim($nim);

            $this->assertSame(
                'inline; filename='.$fileName,
                $response->headers->get('content-disposition'),
                "Unexpected file name for NIM {$nim}."
            );
            $this->assertStringContainsString('<td>'.e($nim).'</td>', $html);
            $this->assertSame($nim, Intern::query()->where('nim', $nim)->value('nim'));
        }
    }

    public function test_letter_file_name_is_unchanged_for_an_ordinary_identifier(): void
    {
        [$response, $html] = $this->letterForNim('0021051100');

        $this->assertSame(
            'inline; filename=surat-izin-pulang-0021051100-20260706.pdf',
            $response->headers->get('content-disposition')
        );
        $this->assertStringContainsString('<td>0021051100</td>', $html);
    }

    public function test_non_intern_cannot_generate_letter(): void
    {
        $supervisor = User::factory()->create(['role' => 'supervisor']);

        Sanctum::actingAs($supervisor);

        $this->postJson('/api/v1/surat-pulang-cepat/pdf', $this->validPayload())
            ->assertForbidden();
    }

    public function test_validation_fails_when_fields_missing(): void
    {
        $user = $this->activeInternUser();

        Sanctum::actingAs($user);

        $this->postJson('/api/v1/surat-pulang-cepat/pdf', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['early_leave_date', 'leave_time', 'reason']);
    }

    public function test_validation_fails_on_bad_time_format(): void
    {
        $user = $this->activeInternUser();

        Sanctum::actingAs($user);

        $this->postJson('/api/v1/surat-pulang-cepat/pdf', [
            ...$this->validPayload(),
            'leave_time' => '2.30 PM',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['leave_time']);
    }

    public function test_completed_intern_cannot_generate_letter(): void
    {
        $user = User::factory()->create(['role' => 'intern']);
        Intern::factory()->create([
            'user_id' => $user->id,
            'start_date' => '2026-01-01',
            'end_date' => '2026-07-05',
            'status' => Intern::STATUS_ACTIVE,
        ]);

        Sanctum::actingAs($user->fresh());

        $this->postJson('/api/v1/surat-pulang-cepat/pdf', $this->validPayload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['early_leave_date']);
    }

    public function test_legacy_inactive_status_does_not_block_the_letter(): void
    {
        // Manual deactivation was removed; only the registered dates decide.
        $user = User::factory()->create(['role' => 'intern']);
        Intern::factory()->create([
            'user_id' => $user->id,
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'status' => 'inactive',
        ]);

        Sanctum::actingAs($user->fresh());

        $this->post('/api/v1/surat-pulang-cepat/pdf', $this->validPayload())->assertOk();
    }

    /**
     * The letter for an intern registered at the given institution: the
     * response and the HTML that was fed to DomPDF.
     *
     * @return array{0: TestResponse, 1: string}
     */
    private function letterAt(University $institution, string $identifier, string $studyProgram): array
    {
        $user = User::factory()->create(['role' => 'intern']);
        Intern::factory()->create([
            'user_id' => $user->id,
            'university_id' => $institution->id,
            'study_program_id' => StudyProgram::factory()->create(['university_id' => $institution->id, 'name' => $studyProgram])->id,
            'nim' => $identifier,
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
        ]);

        $data = null;
        View::composer('surat-pulang-cepat.pdf', function ($view) use (&$data): void {
            $data = $view->getData();
        });

        Sanctum::actingAs($user->fresh());

        $response = $this->post('/api/v1/surat-pulang-cepat/pdf', $this->validPayload())->assertOk();
        $this->assertNotNull($data, 'The letter view was not rendered.');

        return [$response, view('surat-pulang-cepat.pdf', $data)->render()];
    }

    /**
     * Assert a label row of the letter: label, colon, value.
     */
    private function assertLetterRow(string $html, string $label, string $value): void
    {
        $this->assertMatchesRegularExpression(
            '~<td class="label">'.preg_quote($label, '~').'</td><td class="colon">:</td>\s*<td>'.preg_quote(e($value), '~').'</td>~',
            $html
        );
    }

    public function test_letter_labels_a_university_intern_with_nim_and_program_studi(): void
    {
        $university = University::factory()->create(['name' => 'Universitas Surat']);
        [, $html] = $this->letterAt($university, '21/473857/PA/20504', 'Agroteknologi');

        $this->assertLetterRow($html, 'NIM', '21/473857/PA/20504');
        $this->assertLetterRow($html, 'Institusi Pendidikan', 'Universitas Surat');
        $this->assertLetterRow($html, 'Program Studi', 'Agroteknologi');
        $this->assertStringNotContainsString('>Universitas</td>', $html);
        $this->assertStringNotContainsString('>NISN</td>', $html);
    }

    public function test_letter_labels_a_school_student_with_nisn_and_jurusan(): void
    {
        $school = University::factory()->school()->create(['name' => 'SMK Negeri Surat']);
        [$response, $html] = $this->letterAt($school, '0012345678', 'Akuntansi');

        $this->assertLetterRow($html, 'NISN', '0012345678');
        $this->assertLetterRow($html, 'Institusi Pendidikan', 'SMK Negeri Surat');
        $this->assertLetterRow($html, 'Jurusan', 'Akuntansi');
        $this->assertStringNotContainsString('>NIM</td>', $html);

        // The file name keeps the leading zeros, as for any digit identifier.
        $this->assertSame(
            'inline; filename=surat-izin-pulang-0012345678-20260706.pdf',
            $response->headers->get('content-disposition')
        );
    }
}
