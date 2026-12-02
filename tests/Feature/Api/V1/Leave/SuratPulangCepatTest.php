<?php

namespace Tests\Feature\Api\V1\Leave;

use App\Models\Division;
use App\Models\Intern;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\View;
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
}
