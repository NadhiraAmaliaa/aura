<?php

namespace Tests\Feature\Api\V1\LateArrival;

use App\Models\Intern;
use App\Models\LateArrivalNotice;
use App\Models\User;
use App\Models\WorkingHour;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Reading Izin Datang Terlambat data from the mobile app: the intern's own
 * history (T4), the private attachment (T1) and today's notice on the
 * attendance dashboard (offline lock source).
 */
class LateArrivalNoticeReadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-07-06 07:45:00')); // Monday

        WorkingHour::ensureSeeded();
        Storage::fake('local');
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

    public function test_history_lists_only_own_notices_newest_first(): void
    {
        $user = $this->activeInternUser();
        $other = $this->activeInternUser();

        LateArrivalNotice::factory()->create(['user_id' => $user->id, 'notice_date' => '2026-07-01', 'reason' => 'Pertama']);
        LateArrivalNotice::factory()->create(['user_id' => $user->id, 'notice_date' => '2026-07-03', 'reason' => 'Kedua']);
        LateArrivalNotice::factory()->create(['user_id' => $other->id, 'notice_date' => '2026-07-02', 'reason' => 'Orang lain']);

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/late-arrival-notices')
            ->assertOk()
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.date', '2026-07-03')
            ->assertJsonPath('data.items.0.reason', 'Kedua')
            ->assertJsonPath('data.items.0.code', 'IDT')
            ->assertJsonPath('data.items.1.date', '2026-07-01')
            ->assertJsonPath('data.pagination.total', 2)
            ->assertJsonPath('data.pagination.has_more', false);
    }

    public function test_history_is_paginated(): void
    {
        $user = $this->activeInternUser();

        foreach (['2026-06-29', '2026-06-30', '2026-07-01'] as $date) {
            LateArrivalNotice::factory()->create(['user_id' => $user->id, 'notice_date' => $date]);
        }

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/late-arrival-notices?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.pagination.per_page', 2)
            ->assertJsonPath('data.pagination.last_page', 2)
            ->assertJsonPath('data.pagination.has_more', true);
    }

    public function test_history_requires_authentication(): void
    {
        $this->getJson('/api/v1/late-arrival-notices')->assertUnauthorized();
    }

    public function test_owner_can_download_the_private_attachment(): void
    {
        $user = $this->activeInternUser();
        Sanctum::actingAs($user);

        $this->post('/api/v1/late-arrival-notices', [
            'reason' => 'Mengantar orang tua ke rumah sakit.',
            'attachment' => UploadedFile::fake()->createWithContent('surat.pdf', '%PDF-1.4 isi'),
        ], ['Accept' => 'application/json'])->assertCreated();

        $notice = LateArrivalNotice::where('user_id', $user->id)->sole();

        $response = $this->get("/api/v1/late-arrival-notices/{$notice->id}/attachment");

        $response->assertOk();
        $this->assertSame('%PDF-1.4 isi', $response->streamedContent());
        $this->assertStringContainsString('surat.pdf', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_another_intern_cannot_download_the_attachment(): void
    {
        $owner = $this->activeInternUser();
        Storage::disk('local')->put('late-arrival-notices/rahasia.pdf', '%PDF');
        $notice = LateArrivalNotice::factory()->create([
            'user_id' => $owner->id,
            'attachment_path' => 'late-arrival-notices/rahasia.pdf',
            'attachment_name' => 'rahasia.pdf',
        ]);

        Sanctum::actingAs($this->activeInternUser());

        $this->get("/api/v1/late-arrival-notices/{$notice->id}/attachment")->assertForbidden();
    }

    public function test_notice_without_attachment_returns_not_found(): void
    {
        $user = $this->activeInternUser();
        $notice = LateArrivalNotice::factory()->create(['user_id' => $user->id]);

        Sanctum::actingAs($user);

        $this->get("/api/v1/late-arrival-notices/{$notice->id}/attachment")->assertNotFound();
    }

    public function test_attachment_requires_authentication(): void
    {
        $notice = LateArrivalNotice::factory()->create();

        $this->getJson("/api/v1/late-arrival-notices/{$notice->id}/attachment")->assertUnauthorized();
    }

    public function test_dashboard_today_has_no_notice_by_default(): void
    {
        Sanctum::actingAs($this->activeInternUser());

        $this->getJson('/api/v1/attendance/dashboard')
            ->assertOk()
            ->assertJsonPath('data.today.late_arrival_notice', null)
            // Existing keys are unchanged.
            ->assertJsonPath('data.today.date', '2026-07-06')
            ->assertJsonPath('data.today.work_hours.start', '08:00')
            ->assertJsonPath('data.today.attendance', null)
            ->assertJsonPath('data.today.leave', null);
    }

    public function test_dashboard_today_carries_todays_notice(): void
    {
        $user = $this->activeInternUser();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/late-arrival-notices', ['reason' => 'Ban motor bocor di jalan.'])
            ->assertCreated();

        $this->getJson('/api/v1/attendance/dashboard')
            ->assertOk()
            ->assertJsonPath('data.today.late_arrival_notice.code', 'IDT')
            ->assertJsonPath('data.today.late_arrival_notice.date', '2026-07-06')
            ->assertJsonPath('data.today.late_arrival_notice.reason', 'Ban motor bocor di jalan.')
            ->assertJsonPath('data.today.late_arrival_notice.has_attachment', false)
            ->assertJsonPath('data.today.late_arrival_notice.submitted_at', '2026-07-06T07:45:00+07:00')
            ->assertJsonPath('data.today.attendance', null);
    }

    public function test_dashboard_ignores_a_notice_from_another_day(): void
    {
        $user = $this->activeInternUser();
        LateArrivalNotice::factory()->create(['user_id' => $user->id, 'notice_date' => '2026-07-03']);

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/attendance/dashboard')
            ->assertOk()
            ->assertJsonPath('data.today.late_arrival_notice', null);
    }
}
