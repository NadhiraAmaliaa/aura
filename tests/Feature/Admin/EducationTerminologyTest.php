<?php

namespace Tests\Feature\Admin;

use App\Models\Intern;
use App\Models\LeaveRequest;
use App\Models\StudyProgram;
use App\Models\University;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Listings say NIM/NISN, Institusi Pendidikan and Program Studi/Jurusan; a
 * single participant's pages name the identifier and the study program after
 * their institution, so those pages receive the institution type. Access and
 * archive behaviour are unchanged.
 */
class EducationTerminologyTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    private function student(string $nisn = '0012345678'): Intern
    {
        $school = University::factory()->school()->create(['name' => 'SMK Istilah']);

        return Intern::factory()->create([
            'university_id' => $school->id,
            'study_program_id' => StudyProgram::factory()->create(['university_id' => $school->id, 'name' => 'Akuntansi'])->id,
            'nim' => $nisn,
            'start_date' => now()->subMonths(2)->toDateString(),
            'end_date' => now()->subDay()->toDateString(),
        ]);
    }

    public function test_participant_pages_carry_the_institution_type(): void
    {
        $student = $this->student();

        $this->actingAs($this->admin)
            ->get(route('admin.interns.show', $student))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/Interns/Show')
                ->where('intern.nim', '0012345678')
                ->where('intern.university_ref.name', 'SMK Istilah')
                ->where('intern.university_ref.institution_type', University::TYPE_SEKOLAH)
                ->where('intern.study_program.name', 'Akuntansi'));

        $this->actingAs($this->admin)
            ->get(route('admin.interns.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('interns.0.nim', '0012345678')
                ->where('interns.0.university_ref.institution_type', University::TYPE_SEKOLAH));
    }

    public function test_archived_students_stay_in_the_archive_tab(): void
    {
        $student = $this->student();
        $this->actingAs($this->admin)->delete(route('admin.interns.destroy', $student))
            ->assertSessionHas('status', 'Peserta magang berhasil diarsipkan.');

        $this->actingAs($this->admin)
            ->get(route('admin.interns.index', ['tab' => 'arsip']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('tab', 'arsip')
                ->where('tabCounts.arsip', 1)
                ->has('interns', 1)
                ->where('interns.0.nim', '0012345678')
                ->where('interns.0.university_ref.institution_type', University::TYPE_SEKOLAH));

        $this->actingAs($this->admin)
            ->patch(route('admin.interns.restore', $student))
            ->assertSessionHas('status', 'Peserta magang berhasil dipulihkan.');
        $this->assertFalse($student->fresh()->trashed());
    }

    public function test_the_leave_detail_carries_the_institution_type_and_keeps_its_access_rules(): void
    {
        $student = $this->student();
        $leaveRequest = LeaveRequest::factory()->for($student->user)->create();

        $this->actingAs($this->admin)
            ->get(route('admin.leave-requests.show', $leaveRequest))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/LeaveRequests/Show')
                ->where('leaveRequest.user.intern.nim', '0012345678')
                ->where('leaveRequest.user.intern.university_ref.institution_type', University::TYPE_SEKOLAH));

        $mentor = User::factory()->create(['role' => 'supervisor', 'division_id' => $student->division_id]);
        $this->actingAs($mentor)
            ->get(route('admin.leave-requests.show', $leaveRequest))
            ->assertOk();

        $otherMentor = User::factory()->create([
            'role' => 'supervisor',
            'division_id' => Intern::factory()->create()->division_id,
        ]);
        $this->actingAs($otherMentor)
            ->get(route('admin.leave-requests.show', $leaveRequest))
            ->assertForbidden();
    }
}
