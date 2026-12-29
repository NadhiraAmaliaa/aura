<?php

namespace Tests\Feature\Api\V1\Leave;

use App\Models\Intern;
use App\Models\LeaveRequest;
use App\Models\StudyProgram;
use App\Models\University;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\View;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LeaveRequestPdfTest extends TestCase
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

    public function test_pdf_requires_authentication(): void
    {
        $leaveRequest = LeaveRequest::factory()->approved()->create();

        $this->getJson("/api/v1/leave-requests/{$leaveRequest->id}/pdf")->assertUnauthorized();
    }

    public function test_owner_can_download_approved_pdf(): void
    {
        $user = $this->activeInternUser();
        $leaveRequest = LeaveRequest::factory()->for($user)->approved()->create();

        Sanctum::actingAs($user);

        $response = $this->get("/api/v1/leave-requests/{$leaveRequest->id}/pdf");

        $response->assertOk();
        $this->assertStringContainsString('application/pdf', $response->headers->get('content-type'));
    }

    public function test_pending_request_has_no_pdf(): void
    {
        $user = $this->activeInternUser();
        $leaveRequest = LeaveRequest::factory()->for($user)->create(['status' => 'pending']);

        Sanctum::actingAs($user);

        $this->get("/api/v1/leave-requests/{$leaveRequest->id}/pdf")->assertForbidden();
    }

    public function test_intern_cannot_download_another_interns_pdf(): void
    {
        $user = $this->activeInternUser();
        $other = $this->activeInternUser();
        $leaveRequest = LeaveRequest::factory()->for($other)->approved()->create();

        Sanctum::actingAs($user);

        $this->get("/api/v1/leave-requests/{$leaveRequest->id}/pdf")->assertForbidden();
    }

    /**
     * The approved leave letter of an intern registered at the given
     * institution, downloaded by an administrator: the HTML fed to DomPDF.
     */
    private function letterHtmlAt(University $institution, string $identifier, bool $archived = false): string
    {
        $user = User::factory()->create(['role' => 'intern']);
        $intern = Intern::factory()->create([
            'user_id' => $user->id,
            'university_id' => $institution->id,
            'study_program_id' => StudyProgram::factory()->create(['university_id' => $institution->id])->id,
            'nim' => $identifier,
            'start_date' => '2026-01-01',
            'end_date' => $archived ? '2026-06-30' : '2026-12-31',
        ]);
        $leaveRequest = LeaveRequest::factory()->for($user)->approved()->create();

        if ($archived) {
            $intern->delete();
        }

        $data = null;
        View::composer('leave-requests.pdf', function ($view) use (&$data): void {
            $data = $view->getData();
        });

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('leave-requests.pdf', $leaveRequest))
            ->assertOk()
            ->assertHeader('content-disposition', "inline; filename=pengajuan-{$leaveRequest->request_number}.pdf");
        $this->assertNotNull($data, 'The letter view was not rendered.');

        return view('leave-requests.pdf', $data)->render();
    }

    public function test_letter_labels_the_identifier_after_the_institution(): void
    {
        $html = $this->letterHtmlAt(University::factory()->school()->create(), '0012345678');
        $this->assertMatchesRegularExpression('~<td class="label">NISN</td><td class="colon">:</td>\s*<td>0012345678</td>~', $html);

        $html = $this->letterHtmlAt(University::factory()->create(), '21/473857/PA/20504');
        $this->assertMatchesRegularExpression('~<td class="label">NIM</td><td class="colon">:</td>\s*<td>21/473857/PA/20504</td>~', $html);
    }

    public function test_letter_of_an_archived_intern_still_renders_with_the_generic_name(): void
    {
        // The archived intern is not found through the user (the documented,
        // deferred archived-participant leave issue), so the letter keeps its
        // placeholder and the generic name of the identifier.
        $html = $this->letterHtmlAt(University::factory()->school()->create(), '0012345678', archived: true);

        $this->assertStringContainsString('<td class="label">Nomor Identitas</td>', $html);
    }
}
