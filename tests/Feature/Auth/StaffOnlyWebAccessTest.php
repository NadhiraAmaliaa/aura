<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\EnsureStaffWebAccess;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Division;
use App\Models\Intern;
use App\Models\LeaveRequest;
use App\Models\University;
use App\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Platform separation: the web application is for administrators and
 * supervisors only; interns use AURA Mobile. The legacy intern web portal is
 * gone, intern credentials never create a web session, and any non-staff web
 * session (including a remembered one) is signed out. A staff account that is
 * deactivated is signed out the same way on its next request. Mobile API
 * tokens are not affected.
 */
class StaffOnlyWebAccessTest extends TestCase
{
    use RefreshDatabase;

    private Division $division;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-07-06 09:00:00'));
        $this->division = Division::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'nik' => '1001']);
    }

    private function supervisor(?Division $division = null, string $nik = '2001'): User
    {
        return User::factory()->create([
            'role' => 'supervisor', 'nik' => $nik, 'email' => "mentor{$nik}@example.test",
            'division_id' => ($division ?? $this->division)->id,
        ]);
    }

    private function intern(): Intern
    {
        return Intern::factory()->create([
            'division_id' => $this->division->id,
            'phone' => '0811111111',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
        ]);
    }

    private function assertSignedOutToLogin(TestResponse $response, string $message = EnsureStaffWebAccess::MESSAGE): void
    {
        $response->assertRedirect(route('login'))
            ->assertSessionHas('status', $message);
        $this->assertGuest('web');
    }

    public function test_staff_log_in_with_their_nik(): void
    {
        foreach ([$this->admin(), $this->supervisor()] as $staff) {
            $this->post('/login', ['nik' => $staff->nik, 'password' => 'password'])
                ->assertRedirect(route('admin.dashboard', absolute: false));
            $this->assertAuthenticatedAs($staff);

            $this->get(route('admin.dashboard'))->assertOk();
            $this->post('/logout');
            $this->assertGuest();
        }
    }

    public function test_deactivated_staff_cannot_log_in(): void
    {
        $supervisor = $this->supervisor();
        $supervisor->update(['is_active' => false]);

        $this->post('/login', ['nik' => '2001', 'password' => 'password'])->assertSessionHasErrors('nik');
        $this->assertGuest();
    }

    public function test_open_session_of_deactivated_staff_is_signed_out_on_the_next_request(): void
    {
        $intern = $this->intern();
        $leave = LeaveRequest::factory()->create(['user_id' => $intern->user_id, 'status' => 'pending']);
        $admin = $this->admin();
        $supervisor = $this->supervisor();
        $otherAdmin = User::factory()->create(['role' => 'admin', 'nik' => '1002']);

        // Both accounts are signed in and working.
        $this->actingAs($supervisor)->get(route('admin.dashboard'))->assertOk();
        $this->actingAs($otherAdmin)->get(route('admin.users.index'))->assertOk();

        // An administrator deactivates the supervisor through User Management;
        // the second administrator is deactivated as well.
        $this->actingAs($admin)->put(route('admin.users.update', $supervisor), [
            'name' => $supervisor->name, 'email' => $supervisor->email, 'nik' => $supervisor->nik,
            'role' => 'supervisor', 'division_id' => $this->division->id, 'is_active' => false,
        ])->assertSessionHasNoErrors();
        $otherAdmin->update(['is_active' => false]);

        // The administrator who made the change keeps working.
        $this->actingAs($admin)->get(route('admin.users.index'))->assertOk();

        $requests = [
            ['get', '/dashboard'],
            ['get', '/admin/dashboard'],
            ['get', '/admin/interns'],
            ['get', '/admin/attendances/export'],
            ['get', "/admin/leave-requests/{$leave->id}"],
            ['patch', "/admin/leave-requests/{$leave->id}/approve"],
            ['get', '/admin/users'],
            ['get', '/profile'],
            ['patch', '/profile'],
            ['post', '/logout'],
        ];

        // Each deactivated account is loaded fresh, as the session guard does.
        foreach ([$supervisor->fresh(), $otherAdmin->fresh()] as $deactivated) {
            $this->assertFalse($deactivated->is_active);

            foreach ($requests as [$method, $uri]) {
                $this->assertSignedOutToLogin(
                    $this->actingAs($deactivated)->{$method}($uri, ['name' => 'Diubah', 'nik' => $deactivated->nik]),
                    EnsureStaffWebAccess::DEACTIVATED_MESSAGE,
                );
            }

            // Inertia visits and JSON (autocomplete) requests are redirected too.
            $version = app(HandleInertiaRequests::class)->version(Request::create('/'));
            $this->assertSignedOutToLogin($this->actingAs($deactivated)
                ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version])
                ->get('/admin/dashboard'), EnsureStaffWebAccess::DEACTIVATED_MESSAGE);
            $this->assertSignedOutToLogin(
                $this->actingAs($deactivated)->getJson('/lookup/universities'),
                EnsureStaffWebAccess::DEACTIVATED_MESSAGE,
            );

            // Nothing was changed through the deactivated session.
            $this->assertNotSame('Diubah', $deactivated->fresh()->name);
        }

        $this->assertSame('pending', $leave->fresh()->status);
    }

    public function test_remembered_session_of_deactivated_staff_is_terminated(): void
    {
        $supervisor = $this->supervisor();
        $supervisor->forceFill(['remember_token' => 'remembered-staff-token'])->save();

        /** @var SessionGuard $guard */
        $guard = Auth::guard('web');
        $recaller = $guard->getRecallerName();
        $cookie = $supervisor->id.'|remembered-staff-token|'.$supervisor->getAuthPassword();

        // While the account is active, "remember me" restores the session.
        $this->withCookie($recaller, $cookie)->get('/admin/dashboard')->assertOk();
        $this->assertAuthenticatedAs($supervisor, 'web');
        $this->app['auth']->forgetGuards();

        $supervisor->update(['is_active' => false]);

        $response = $this->withCookie($recaller, $cookie)->get('/admin/dashboard');

        $this->assertSignedOutToLogin($response, EnsureStaffWebAccess::DEACTIVATED_MESSAGE);
        $this->assertNotSame('remembered-staff-token', $supervisor->fresh()->remember_token);

        // The old remember cookie no longer restores a session, even once the
        // account is reactivated: signing in again is required.
        $supervisor->update(['is_active' => true]);
        $this->app['auth']->forgetGuards();
        $this->withCookie($recaller, $cookie)->get('/dashboard')->assertRedirect(route('login'));
        $this->assertGuest('web');
    }

    public function test_crafted_intern_web_login_is_rejected(): void
    {
        $intern = $this->intern();

        // The removed intern login mode (university + NIM).
        $this->post('/login', [
            'login_as' => 'intern', 'university_id' => $intern->university_id,
            'nim' => $intern->nim, 'password' => 'password', 'remember' => true,
        ])->assertSessionHasErrors('nik');
        $this->assertGuest();

        // An intern account that happens to have a NIK is still not staff.
        $intern->user->update(['nik' => '5005']);
        $rememberToken = $intern->user->fresh()->remember_token;
        $response = $this->post('/login', ['nik' => '5005', 'password' => 'password', 'remember' => true]);
        $response->assertSessionHasErrors(['nik' => 'NIK atau password yang Anda masukkan salah.']);
        $this->assertGuest();
        $this->assertSame($rememberToken, $intern->user->fresh()->remember_token);
    }

    public function test_leftover_intern_session_is_signed_out_on_every_web_route(): void
    {
        $intern = $this->intern();
        $user = $intern->user;
        $leave = LeaveRequest::factory()->approved()->create(['user_id' => $user->id]);

        $requests = [
            ['get', '/'],
            ['get', '/dashboard'],
            ['get', '/profile'],
            ['patch', '/profile'],
            ['put', '/password'],
            ['get', '/confirm-password'],
            ['get', "/leave-requests/{$leave->id}/pdf"],
            ['get', '/lookup/universities'],
            ['get', '/admin/dashboard'],
            ['get', '/admin/interns'],
            ['get', '/admin/attendances'],
            ['post', '/logout'],
        ];

        foreach ($requests as [$method, $uri]) {
            $this->assertSignedOutToLogin($this->actingAs($user)->{$method}($uri, [
                'name' => 'Diubah', 'email' => 'baru@example.test', 'phone' => '0899999999',
                'current_password' => 'password', 'password' => 'rahasia-baru', 'password_confirmation' => 'rahasia-baru',
            ]));
        }

        // Nothing was changed through the web.
        $this->assertNotSame('Diubah', $user->fresh()->name);
        $this->assertSame('0811111111', $intern->fresh()->phone);
        $this->assertTrue(Hash::check('password', $user->fresh()->password));

        // Inertia visits and JSON (autocomplete) requests are redirected too.
        $version = app(HandleInertiaRequests::class)->version(Request::create('/'));
        $this->assertSignedOutToLogin($this->actingAs($user)
            ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version])
            ->get('/admin/dashboard'));
        $this->assertSignedOutToLogin($this->actingAs($user)->getJson('/lookup/universities'));
    }

    public function test_remembered_intern_session_is_terminated(): void
    {
        $user = $this->intern()->user;
        $user->forceFill(['remember_token' => 'remembered-token-value'])->save();

        /** @var SessionGuard $guard */
        $guard = Auth::guard('web');
        $recaller = $guard->getRecallerName();
        $cookie = $user->id.'|remembered-token-value|'.$user->getAuthPassword();

        $response = $this->withCookie($recaller, $cookie)->get('/admin/dashboard');

        $this->assertSignedOutToLogin($response);
        $this->assertNotSame('remembered-token-value', $user->fresh()->remember_token);

        // The old remember cookie no longer restores a session.
        $this->app['auth']->forgetGuards();
        $this->withCookie($recaller, $cookie)->get('/dashboard')->assertRedirect(route('login'));
        $this->assertGuest('web');
    }

    public function test_removed_intern_routes_return_404(): void
    {
        foreach ([
            'intern.dashboard', 'intern.attendance.index', 'intern.attendance.check-in',
            'intern.attendance.check-out', 'intern.leave-requests.index', 'intern.leave-requests.create',
            'intern.leave-requests.store', 'intern.leave-requests.show',
        ] as $name) {
            $this->assertFalse(Route::has($name), $name);
        }

        $intern = $this->intern();
        $admin = $this->admin();

        foreach ([['get', '/intern/dashboard'], ['get', '/intern/attendance'], ['post', '/intern/attendance/check-in'],
            ['post', '/intern/attendance/check-out'], ['get', '/intern/leave-requests'], ['post', '/intern/leave-requests']] as [$method, $uri]) {
            $this->{$method}($uri)->assertNotFound();
            $this->actingAs($admin)->{$method}($uri)->assertNotFound();
            $this->actingAs($intern->user)->{$method}($uri)->assertNotFound();
            $this->app['auth']->forgetGuards();
        }

        $this->assertDatabaseCount('attendances', 0);
    }

    public function test_staff_profile_and_password_still_work(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->get('/profile')->assertOk();
        $this->actingAs($admin)->patch('/profile', ['name' => 'Admin Baru', 'nik' => '1001', 'phone' => '0800'])
            ->assertSessionHasNoErrors()
            ->assertRedirect('/profile');
        $this->assertSame('Admin Baru', $admin->fresh()->name);

        $this->actingAs($admin)->put('/password', [
            'current_password' => 'password', 'password' => 'rahasia-baru-123', 'password_confirmation' => 'rahasia-baru-123',
        ])->assertSessionHas('status', 'password-updated');
        $this->assertTrue(Hash::check('rahasia-baru-123', $admin->fresh()->password));
    }

    public function test_leave_pdf_web_access_follows_staff_rules(): void
    {
        $intern = $this->intern();
        $approved = LeaveRequest::factory()->approved()->create(['user_id' => $intern->user_id]);
        $pending = LeaveRequest::factory()->create(['user_id' => $intern->user_id, 'status' => 'pending']);

        $this->actingAs($this->admin())->get("/leave-requests/{$approved->id}/pdf")->assertOk();
        $this->actingAs($this->supervisor())->get("/leave-requests/{$approved->id}/pdf")->assertOk();
        $this->actingAs($this->supervisor(Division::factory()->create(), '2002'))
            ->get("/leave-requests/{$approved->id}/pdf")->assertForbidden();
        $this->actingAs($this->admin())->get("/leave-requests/{$pending->id}/pdf")->assertForbidden();

        $this->assertSignedOutToLogin($this->actingAs($intern->user)->get("/leave-requests/{$approved->id}/pdf"));
    }

    public function test_university_lookup_is_staff_only(): void
    {
        University::factory()->create(['name' => 'Universitas Uji']);

        // Guests are sent to the login page (JSON errors are only for api/*).
        $this->get('/lookup/universities?q=Uji')->assertRedirect(route('login'));
        $this->getJson('/lookup/universities?q=Uji')->assertRedirect(route('login'));

        $this->actingAs($this->admin())->getJson('/lookup/universities?q=Uji')
            ->assertOk()->assertJsonPath('0.name', 'Universitas Uji');
        $this->actingAs($this->supervisor())->getJson('/lookup/universities?q=Uji')->assertOk();
    }

    public function test_mobile_api_tokens_are_not_affected(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $intern = $this->intern();

        $token = $this->postJson('/api/v1/auth/login', [
            'university_id' => $intern->university_id, 'nim' => $intern->nim, 'password' => 'password',
        ])->assertOk()->json('token');

        // A web session for the same intern is signed out...
        $this->assertSignedOutToLogin($this->actingAs($intern->user)->get('/dashboard'));
        $this->app['auth']->forgetGuards();

        // ...while the mobile token keeps working.
        $this->withToken($token)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.intern.nim', $intern->nim);
        $this->withToken($token)->getJson('/api/v1/attendance/dashboard')->assertOk();
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }
}
