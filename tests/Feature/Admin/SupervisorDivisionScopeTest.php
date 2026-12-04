<?php

namespace Tests\Feature\Admin;

use App\Http\Middleware\EnsureUserHasRole;
use App\Models\Division;
use App\Models\Intern;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A supervisor's view is scoped to the division they manage. The controllers
 * apply that scope only when a division is set, so a supervisor without one
 * (for example after their division was deleted, which sets
 * `users.division_id` to NULL) must be refused instead of seeing every
 * division. Administrators are never tied to a division and are unaffected.
 */
class SupervisorDivisionScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_supervisor_whose_division_was_deleted_is_refused_instead_of_seeing_all_divisions(): void
    {
        // Another division's intern and pending leave request.
        $otherDivision = Division::factory()->create();
        $intern = Intern::factory()->create(['division_id' => $otherDivision->id]);
        $leave = LeaveRequest::factory()->create(['user_id' => $intern->user_id, 'status' => 'pending']);

        // The supervisor's own division has no interns, so it could be deleted
        // directly; the foreign key then clears the supervisor's division.
        $ownDivision = Division::factory()->create();
        $supervisor = User::factory()->create([
            'role' => 'supervisor', 'division_id' => $ownDivision->id, 'email' => 'mentor@example.test',
        ]);
        $ownDivision->delete();
        $supervisor = $supervisor->fresh();
        $this->assertNull($supervisor->division_id);

        $pages = [
            route('admin.dashboard'),
            route('admin.interns.index'),
            route('admin.interns.show', $intern),
            route('admin.attendances.index'),
            route('admin.attendances.export'),
            route('admin.leave-requests.index'),
            route('admin.leave-requests.show', $leave),
            route('lookup.universities'),
        ];

        foreach ($pages as $url) {
            $this->actingAs($supervisor)->get($url)
                ->assertForbidden()
                ->assertSee(EnsureUserHasRole::SUPERVISOR_WITHOUT_DIVISION_MESSAGE);
        }

        // The autocomplete (JSON) request is refused as well. JSON error bodies
        // are only rendered for api/*, so the web error page carries the text.
        $this->actingAs($supervisor)->getJson(route('lookup.universities'))
            ->assertForbidden()
            ->assertSee(EnsureUserHasRole::SUPERVISOR_WITHOUT_DIVISION_MESSAGE);

        // Leave decisions stay refused and nothing changes.
        $this->actingAs($supervisor)->patch(route('admin.leave-requests.approve', $leave))->assertForbidden();
        $this->actingAs($supervisor)->patch(route('admin.leave-requests.reject', $leave))->assertForbidden();
        $this->assertSame('pending', $leave->fresh()->status);

        // The account itself still works (own profile), and the general
        // dashboard entry point leads to the refusal above, not to data.
        $this->actingAs($supervisor)->get('/profile')->assertOk();
        $this->actingAs($supervisor)->get('/dashboard')->assertRedirect(route('admin.dashboard'));
    }

    public function test_supervisor_with_a_division_and_administrators_are_unaffected(): void
    {
        $division = Division::factory()->create();
        $intern = Intern::factory()->create(['division_id' => $division->id]);
        $leave = LeaveRequest::factory()->create(['user_id' => $intern->user_id, 'status' => 'pending']);

        $supervisor = User::factory()->create([
            'role' => 'supervisor', 'division_id' => $division->id, 'email' => 'mentor@example.test',
        ]);
        // Administrators have no division by design.
        $admin = User::factory()->create(['role' => 'admin']);
        $this->assertNull($admin->fresh()->division_id);

        foreach ([$supervisor, $admin] as $user) {
            foreach ([
                route('admin.dashboard'),
                route('admin.interns.index'),
                route('admin.interns.show', $intern),
                route('admin.attendances.index'),
                route('admin.leave-requests.index'),
                route('admin.leave-requests.show', $leave),
            ] as $url) {
                $this->actingAs($user)->get($url)->assertOk();
            }

            $this->actingAs($user)->get(route('admin.attendances.export'))->assertOk();
            $this->actingAs($user)->getJson(route('lookup.universities'))->assertOk();
        }

        // The supervisor of the intern's division can still decide.
        $this->actingAs($supervisor)->patch(route('admin.leave-requests.approve', $leave))
            ->assertSessionHasNoErrors();
        $this->assertSame('approved', $leave->fresh()->status);
    }

    public function test_division_with_an_assigned_supervisor_cannot_be_deleted(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        foreach ([true, false] as $active) {
            $division = Division::factory()->create();
            $supervisor = User::factory()->create([
                'role' => 'supervisor', 'division_id' => $division->id, 'is_active' => $active,
                'email' => 'mentor'.$division->id.'@example.test',
            ]);

            $this->actingAs($admin)->delete(route('admin.divisions.destroy', $division))
                ->assertRedirect(route('admin.divisions.index'))
                ->assertSessionHas('error', 'Divisi tidak dapat dihapus karena masih memiliki Mentor. Nonaktifkan divisi jika tidak digunakan lagi.');

            $this->assertModelExists($division);
            $this->assertSame($division->id, $supervisor->fresh()->division_id);
        }
    }

    public function test_existing_division_deletion_rules_are_unchanged(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        // A division with interns is still refused with the existing message.
        $withInterns = Division::factory()->create();
        Intern::factory()->create(['division_id' => $withInterns->id]);

        $this->actingAs($admin)->delete(route('admin.divisions.destroy', $withInterns))
            ->assertRedirect(route('admin.divisions.index'))
            ->assertSessionHas('error', 'Divisi tidak dapat dihapus karena masih memiliki peserta. Nonaktifkan divisi jika tidak digunakan lagi.');
        $this->assertModelExists($withInterns);

        // An unused division can still be deleted.
        $unused = Division::factory()->create();

        $this->actingAs($admin)->delete(route('admin.divisions.destroy', $unused))
            ->assertRedirect(route('admin.divisions.index'))
            ->assertSessionHas('status', 'Divisi berhasil dihapus.');
        $this->assertModelMissing($unused);
    }
}
