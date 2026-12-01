<?php

namespace Tests\Feature\Admin;

use App\Models\AttendanceLocation;
use App\Models\Division;
use App\Models\Intern;
use App\Models\InternProgram;
use App\Models\StudyProgram;
use App\Models\University;
use App\Models\User;
use App\Models\WorkingHour;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The intern lifecycle after removing manual deactivation: statuses come
 * exclusively from the registered internship dates (Akan Datang / Aktif /
 * Selesai), only completed interns can be archived, and a legacy stored
 * `inactive` is ignored everywhere. Staff account activation is unchanged.
 *
 * "Today" is Mon 6 Jul 2026, 07:50 (before the 08:00 start).
 */
class InternStatusLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ThrottleRequests::class);
        Carbon::setTestNow(Carbon::parse('2026-07-06 07:50:00'));
        WorkingHour::ensureSeeded();

        AttendanceLocation::create([
            'name' => 'Kantor Pusat', 'latitude' => 3.5952000, 'longitude' => 98.6722000, 'radius' => 200, 'is_active' => true,
        ]);

        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function intern(string $name, string $start, string $end, string $storedStatus = Intern::STATUS_ACTIVE): Intern
    {
        return Intern::factory()->create([
            'user_id' => User::factory()->create(['role' => 'intern', 'name' => $name, 'nik' => null])->id,
            'nim' => (string) fake()->unique()->numerify('##########'),
            'start_date' => $start,
            'end_date' => $end,
            'status' => $storedStatus,
        ]);
    }

    private function legacyInactiveIntern(): Intern
    {
        // A record deactivated before the feature was removed, period current.
        return $this->intern('Legacy', '2026-07-01', '2026-12-31', 'inactive');
    }

    /**
     * @return array<string, mixed>
     */
    private function formPayload(Intern $intern, array $overrides = []): array
    {
        return array_merge([
            'name' => $intern->user->name,
            'intern_program_id' => (string) $intern->intern_program_id,
            'university_id' => $intern->university_id,
            'study_program_id' => $intern->study_program_id,
            'division_id' => $intern->division_id,
            'nim' => $intern->nim,
            'start_date' => $intern->start_date->toDateString(),
            'end_date' => $intern->end_date->toDateString(),
        ], $overrides);
    }

    private function adminListNames(array $query = []): array
    {
        return collect($this->actingAs($this->admin)->get(route('admin.interns.index', $query))
            ->assertOk()->viewData('page')['props']['interns'])->pluck('user.name')->sort()->values()->all();
    }

    public function test_statuses_follow_the_registered_dates_in_the_admin_list(): void
    {
        $this->intern('Akan Datang', '2026-07-07', '2026-12-31');
        $this->intern('Aktif', '2026-07-01', '2026-07-06'); // ends today: still active
        $this->intern('Selesai', '2026-01-01', '2026-07-05');
        $this->legacyInactiveIntern();

        $statuses = collect($this->actingAs($this->admin)->get(route('admin.interns.index'))
            ->viewData('page')['props']['interns'])->pluck('effective_status', 'user.name')->all();

        $this->assertSame(['Akan Datang' => 'upcoming', 'Aktif' => 'active', 'Selesai' => 'completed', 'Legacy' => 'active'], $statuses);
        $this->assertSame(['Akan Datang'], $this->adminListNames(['status' => 'upcoming']));
        $this->assertSame(['Aktif', 'Legacy'], $this->adminListNames(['status' => 'active']));
        $this->assertSame(['Selesai'], $this->adminListNames(['status' => 'completed']));

        // The removed "inactive" filter value is simply ignored.
        $this->assertCount(4, $this->adminListNames(['status' => 'inactive']));

        // Transitions are automatic with the calendar.
        Carbon::setTestNow(Carbon::parse('2026-07-07 09:00:00'));
        $this->assertSame(['Akan Datang', 'Legacy'], $this->adminListNames(['status' => 'active']));
        $this->assertSame(['Aktif', 'Selesai'], $this->adminListNames(['status' => 'completed']));
    }

    public function test_intern_form_can_no_longer_deactivate(): void
    {
        $university = University::factory()->create();
        $studyProgram = StudyProgram::factory()->create(['university_id' => $university->id]);

        // A stray is_active=false (old form) is ignored on create...
        $this->actingAs($this->admin)->post(route('admin.interns.store'), [
            'name' => 'Peserta Baru', 'password' => 'rahasia', 'password_confirmation' => 'rahasia',
            'intern_program_id' => (string) InternProgram::factory()->create()->id,
            'university_id' => $university->id, 'study_program_id' => $studyProgram->id,
            'division_id' => Division::factory()->create()->id, 'nim' => '1234567890',
            'start_date' => '2026-07-01', 'end_date' => '2026-12-31', 'is_active' => false,
        ])->assertSessionHasNoErrors();

        $created = Intern::where('nim', '1234567890')->sole();
        $this->assertSame(Intern::STATUS_ACTIVE, $created->status);
        $this->assertSame(Intern::STATUS_ACTIVE, $created->effectiveStatus());

        // ...and on update.
        $this->actingAs($this->admin)
            ->put(route('admin.interns.update', $created), $this->formPayload($created, ['is_active' => false]))
            ->assertSessionHasNoErrors();
        $this->assertSame(Intern::STATUS_ACTIVE, $created->refresh()->status);

        // Saving a legacy record replaces the stored "inactive" snapshot.
        $legacy = $this->legacyInactiveIntern();
        $this->actingAs($this->admin)
            ->put(route('admin.interns.update', $legacy), $this->formPayload($legacy))
            ->assertSessionHasNoErrors();
        $this->assertSame(Intern::STATUS_ACTIVE, $legacy->refresh()->status);
    }

    public function test_only_completed_interns_can_be_archived_and_restore_is_unchanged(): void
    {
        $upcoming = $this->intern('Akan Datang', '2026-07-07', '2026-12-31');
        $active = $this->intern('Aktif', '2026-07-01', '2026-12-31');
        $legacy = $this->legacyInactiveIntern();
        $completed = $this->intern('Selesai', '2026-01-01', '2026-07-05');

        foreach ([$upcoming, $active, $legacy] as $intern) {
            $this->actingAs($this->admin)
                ->delete(route('admin.interns.destroy', $intern))
                ->assertSessionHas('error', 'Hanya peserta dengan status Selesai yang dapat diarsipkan.');
            $this->assertNotSoftDeleted('interns', ['id' => $intern->id]);
        }

        $this->actingAs($this->admin)
            ->delete(route('admin.interns.destroy', $completed))
            ->assertSessionHas('status');
        $this->assertSoftDeleted('interns', ['id' => $completed->id]);
        $this->assertSame(['Selesai'], collect($this->actingAs($this->admin)->get(route('admin.interns.index', ['tab' => 'arsip']))
            ->viewData('page')['props']['interns'])->pluck('user.name')->all());

        $this->actingAs($this->admin)->patch(route('admin.interns.restore', $completed->id))->assertSessionHas('status');
        $this->assertNotSoftDeleted('interns', ['id' => $completed->id]);
        $this->assertSame(Intern::STATUS_COMPLETED, $completed->refresh()->effectiveStatus());

        // Early termination makes an intern archivable.
        $this->actingAs($this->admin)
            ->put(route('admin.interns.update', $active), $this->formPayload($active, ['end_date' => '2026-07-03']))
            ->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->delete(route('admin.interns.destroy', $active))->assertSessionHas('status');
        $this->assertSoftDeleted('interns', ['id' => $active->id]);
    }

    public function test_staff_account_activation_is_unchanged(): void
    {
        $division = Division::factory()->create();
        $supervisor = User::factory()->create([
            'role' => 'supervisor', 'nik' => '7001', 'email' => 'mentor@example.test', 'division_id' => $division->id,
        ]);

        $payload = fn (bool $active) => [
            'name' => $supervisor->name, 'email' => 'mentor@example.test', 'nik' => '7001',
            'role' => 'supervisor', 'division_id' => $division->id, 'is_active' => $active,
        ];

        $this->actingAs($this->admin)->put(route('admin.users.update', $supervisor), $payload(false))->assertSessionHasNoErrors();
        $this->assertFalse($supervisor->refresh()->is_active);
        auth()->logout();

        $this->post('/login', ['login_as' => 'admin', 'nik' => '7001', 'password' => 'password']);
        $this->assertGuest();

        $this->actingAs($this->admin)->put(route('admin.users.update', $supervisor), $payload(true))->assertSessionHasNoErrors();
        $this->assertTrue($supervisor->refresh()->is_active);
        auth()->logout();

        $this->post('/login', ['login_as' => 'admin', 'nik' => '7001', 'password' => 'password']);
        $this->assertAuthenticatedAs($supervisor);
    }

    public function test_web_portal_access_follows_the_registered_dates(): void
    {
        $legacy = $this->legacyInactiveIntern();
        $upcoming = $this->intern('Akan Datang', '2026-07-07', '2026-12-31');
        $completed = $this->intern('Selesai', '2026-01-01', '2026-07-05');

        $this->post('/login', ['login_as' => 'intern', 'university_id' => $legacy->university_id, 'nim' => $legacy->nim, 'password' => 'password']);
        $this->assertAuthenticatedAs($legacy->user);
        $this->get(route('intern.dashboard'))->assertOk();
        auth()->logout();

        $this->actingAs($upcoming->user)->get(route('intern.dashboard'))->assertOk();
        auth()->logout();

        $this->actingAs($completed->user)->get(route('intern.dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('error', 'Masa magang Anda telah berakhir (berakhir 05-07-2026), sehingga tidak dapat melakukan absensi.');
        $this->assertGuest();
    }

    public function test_mobile_login_follows_the_registered_dates(): void
    {
        $login = fn (Intern $intern) => $this->postJson('/api/v1/auth/login', [
            'university_id' => $intern->university_id, 'nim' => $intern->nim, 'password' => 'password',
        ]);

        $legacy = $login($this->legacyInactiveIntern())->assertOk();
        $legacy->assertJsonPath('user.intern.status', 'active');
        $this->assertEqualsCanonicalizing(
            ['token', 'token_type', 'user'],
            array_keys($legacy->json())
        );

        $login($this->intern('Akan Datang', '2026-07-07', '2026-12-31'))
            ->assertOk()
            ->assertJsonPath('user.intern.status', 'upcoming');

        $login($this->intern('Selesai', '2026-01-01', '2026-07-05'))
            ->assertForbidden()
            ->assertJsonPath('message', 'Masa magang Anda telah berakhir (berakhir 05-07-2026).');
    }

    public function test_attendance_and_leave_eligibility_follow_the_registered_dates(): void
    {
        $checkIn = ['work_mode' => 'wfo', 'latitude' => 3.5952000, 'longitude' => 98.6722000];
        $izinTomorrow = [
            'type' => 'izin', 'reason' => 'Keperluan keluarga.',
            'start_date' => '2026-07-07', 'end_date' => '2026-07-07',
        ];

        Sanctum::actingAs($this->legacyInactiveIntern()->user);
        $this->postJson('/api/v1/attendance/check-in', $checkIn)->assertCreated();
        $this->postJson('/api/v1/leave-requests', $izinTomorrow)->assertCreated();

        Sanctum::actingAs($this->intern('Akan Datang', '2026-07-07', '2026-12-31')->user);
        $this->postJson('/api/v1/attendance/check-in', $checkIn)
            ->assertStatus(422)
            ->assertJsonPath('message', 'Masa magang Anda belum dimulai (mulai 07-07-2026), sehingga belum dapat melakukan absensi.');

        Sanctum::actingAs($this->intern('Selesai', '2026-01-01', '2026-07-05')->user);
        $this->postJson('/api/v1/attendance/check-in', $checkIn)
            ->assertStatus(422)
            ->assertJsonPath('message', 'Masa magang Anda telah berakhir (berakhir 05-07-2026), sehingga tidak dapat melakukan absensi.');
        $this->postJson('/api/v1/leave-requests', $izinTomorrow)->assertUnprocessable();
    }

    public function test_university_picker_and_dashboard_count_by_dates(): void
    {
        $legacy = $this->legacyInactiveIntern();
        $completed = $this->intern('Selesai', '2026-01-01', '2026-07-05');

        $ids = collect($this->getJson('/api/v1/universities')->assertOk()->json())->pluck('id')->all();
        $this->assertContains($legacy->university_id, $ids);
        $this->assertNotContains($completed->university_id, $ids);

        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('stats.total_interns', 2)
                ->where('stats.active_interns', 1));
    }
}
