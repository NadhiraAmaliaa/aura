<?php

namespace Tests\Feature\Admin;

use App\Models\Division;
use App\Models\Intern;
use App\Models\InternProgram;
use App\Models\StudyProgram;
use App\Models\University;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Regression tests for the internship period shifting back one day on every
 * admin edit. The app runs in Asia/Jakarta (UTC+7), where a `date` cast used
 * to serialize midnight 1 Aug as `2026-07-31T17:00:00.000000Z`; the edit form
 * echoed that back and 31 Jul was stored. The timezone is pinned here so the
 * tests do not depend on the local .env.
 */
class InternDateEditTest extends TestCase
{
    use RefreshDatabase;

    private string $previousTimezone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousTimezone = date_default_timezone_get();
        config(['app.timezone' => 'Asia/Jakarta']);
        date_default_timezone_set('Asia/Jakarta');

        Carbon::setTestNow(Carbon::parse('2026-09-01 09:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        date_default_timezone_set($this->previousTimezone);

        parent::tearDown();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function registeredIntern(): Intern
    {
        return Intern::factory()->create([
            'start_date' => '2026-08-01',
            'end_date' => '2026-12-31',
        ]);
    }

    /**
     * The intern exactly as the edit page hands it to the form.
     *
     * @return array<string, mixed>
     */
    private function editProps(User $admin, Intern $intern): array
    {
        return $this->actingAs($admin)
            ->get(route('admin.interns.edit', $intern))
            ->assertOk()
            ->viewData('page')['props']['intern'];
    }

    /**
     * The payload InternForm submits, built from the edit props.
     *
     * @param  array<string, mixed>  $props
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function formPayload(array $props, array $overrides = []): array
    {
        return array_merge([
            'name' => $props['user']['name'],
            'password' => '',
            'password_confirmation' => '',
            'intern_program_id' => (string) $props['intern_program_id'],
            'university_id' => $props['university_id'],
            'study_program_id' => $props['study_program_id'],
            'division_id' => $props['division_id'],
            'nim' => $props['nim'],
            'start_date' => $props['start_date'],
            'end_date' => $props['end_date'],
            'is_active' => true,
        ], $overrides);
    }

    /**
     * The calendar dates actually stored in the database.
     *
     * @return array{0: string, 1: string}
     */
    private function storedDates(Intern $intern): array
    {
        $row = DB::table('interns')->where('id', $intern->id)->first(['start_date', 'end_date']);

        return [substr((string) $row->start_date, 0, 10), substr((string) $row->end_date, 0, 10)];
    }

    public function test_edit_form_receives_the_registered_dates_as_calendar_dates(): void
    {
        $intern = $this->registeredIntern();

        $this->actingAs($this->admin())
            ->get(route('admin.interns.edit', $intern))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/Interns/Edit')
                ->where('intern.start_date', '2026-08-01')
                ->where('intern.end_date', '2026-12-31'));
    }

    public function test_index_and_detail_pages_receive_calendar_dates(): void
    {
        $admin = $this->admin();
        $intern = $this->registeredIntern();

        $this->actingAs($admin)
            ->get(route('admin.interns.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('interns.0.start_date', '2026-08-01')
                ->where('interns.0.end_date', '2026-12-31'));

        $this->actingAs($admin)
            ->get(route('admin.interns.show', $intern))
            ->assertInertia(fn (Assert $page) => $page
                ->where('intern.start_date', '2026-08-01')
                ->where('intern.end_date', '2026-12-31'));
    }

    public function test_repeatedly_saving_untouched_dates_never_shifts_them(): void
    {
        $admin = $this->admin();
        $intern = $this->registeredIntern();

        for ($save = 1; $save <= 3; $save++) {
            $props = $this->editProps($admin, $intern);

            $this->assertSame(['2026-08-01', '2026-12-31'], [$props['start_date'], $props['end_date']]);

            $this->actingAs($admin)
                ->put(route('admin.interns.update', $intern), $this->formPayload($props, [
                    'name' => 'Nama Diubah '.$save,
                ]))
                ->assertSessionHasNoErrors()
                ->assertRedirect(route('admin.interns.index'));

            $this->assertSame(['2026-08-01', '2026-12-31'], $this->storedDates($intern), "Dates shifted after save #{$save}.");
        }

        $this->assertSame('Nama Diubah 3', $intern->user->fresh()->name);
    }

    public function test_editing_unrelated_fields_keeps_the_dates(): void
    {
        $admin = $this->admin();
        $intern = $this->registeredIntern();
        $division = Division::factory()->create(['name' => 'Divisi Baru Uji']);

        $this->actingAs($admin)
            ->put(route('admin.interns.update', $intern), $this->formPayload($this->editProps($admin, $intern), [
                'nim' => '9999999999',
                'division_id' => $division->id,
            ]))
            ->assertSessionHasNoErrors();

        $intern->refresh();
        $this->assertSame('9999999999', $intern->nim);
        $this->assertSame($division->id, $intern->division_id);
        $this->assertSame(['2026-08-01', '2026-12-31'], $this->storedDates($intern));
    }

    public function test_explicitly_selected_dates_are_saved_exactly(): void
    {
        $admin = $this->admin();
        $intern = $this->registeredIntern();

        $this->actingAs($admin)
            ->put(route('admin.interns.update', $intern), $this->formPayload($this->editProps($admin, $intern), [
                'start_date' => '2026-12-31',
                'end_date' => '2027-01-01',
            ]))
            ->assertSessionHasNoErrors();

        $this->assertSame(['2026-12-31', '2027-01-01'], $this->storedDates($intern));

        // Re-opening and saving the new dates untouched keeps them too.
        $this->actingAs($admin)
            ->put(route('admin.interns.update', $intern), $this->formPayload($this->editProps($admin, $intern)))
            ->assertSessionHasNoErrors();

        $this->assertSame(['2026-12-31', '2027-01-01'], $this->storedDates($intern));
    }

    public function test_cleared_dates_keep_the_registered_dates(): void
    {
        $admin = $this->admin();
        $intern = $this->registeredIntern();

        $this->actingAs($admin)
            ->put(route('admin.interns.update', $intern), $this->formPayload($this->editProps($admin, $intern), [
                'start_date' => '',
                'end_date' => '',
            ]))
            ->assertSessionHasNoErrors();

        $this->assertSame(['2026-08-01', '2026-12-31'], $this->storedDates($intern));
    }

    public function test_omitted_dates_keep_the_registered_dates(): void
    {
        $admin = $this->admin();
        $intern = $this->registeredIntern();

        $payload = $this->formPayload($this->editProps($admin, $intern));
        unset($payload['start_date'], $payload['end_date']);

        $this->actingAs($admin)
            ->put(route('admin.interns.update', $intern), $payload)
            ->assertSessionHasNoErrors();

        $this->assertSame(['2026-08-01', '2026-12-31'], $this->storedDates($intern));
    }

    public function test_clearing_one_date_while_selecting_the_other(): void
    {
        $admin = $this->admin();
        $intern = $this->registeredIntern();

        $this->actingAs($admin)
            ->put(route('admin.interns.update', $intern), $this->formPayload($this->editProps($admin, $intern), [
                'start_date' => '',
                'end_date' => '2027-02-28',
            ]))
            ->assertSessionHasNoErrors();

        $this->assertSame(['2026-08-01', '2027-02-28'], $this->storedDates($intern));
    }

    public function test_end_date_before_start_date_is_still_rejected(): void
    {
        $admin = $this->admin();
        $intern = $this->registeredIntern();
        $props = $this->editProps($admin, $intern);

        $this->actingAs($admin)
            ->put(route('admin.interns.update', $intern), $this->formPayload($props, [
                'start_date' => '2026-09-10',
                'end_date' => '2026-09-01',
            ]))
            ->assertSessionHasErrors('end_date');

        // A cleared start date is checked as the registered one (1 Aug).
        $this->actingAs($admin)
            ->put(route('admin.interns.update', $intern), $this->formPayload($props, [
                'start_date' => '',
                'end_date' => '2026-07-15',
            ]))
            ->assertSessionHasErrors('end_date');

        $this->assertSame(['2026-08-01', '2026-12-31'], $this->storedDates($intern));
    }

    public function test_timezone_qualified_dates_are_rejected(): void
    {
        $admin = $this->admin();
        $intern = $this->registeredIntern();

        $this->actingAs($admin)
            ->put(route('admin.interns.update', $intern), $this->formPayload($this->editProps($admin, $intern), [
                'start_date' => '2026-07-31T17:00:00.000000Z',
                'end_date' => '2026-12-30T17:00:00.000000Z',
            ]))
            ->assertSessionHasErrors([
                'start_date' => 'Format tanggal mulai tidak valid.',
                'end_date' => 'Format tanggal selesai tidak valid.',
            ]);

        $this->assertSame(['2026-08-01', '2026-12-31'], $this->storedDates($intern));
    }

    public function test_creating_an_intern_saves_the_selected_dates_exactly(): void
    {
        $admin = $this->admin();
        $university = University::factory()->create();
        $studyProgram = StudyProgram::factory()->create(['university_id' => $university->id]);

        $payload = [
            'name' => 'Peserta Baru',
            'password' => 'rahasia',
            'password_confirmation' => 'rahasia',
            'intern_program_id' => (string) InternProgram::factory()->create()->id,
            'university_id' => $university->id,
            'study_program_id' => $studyProgram->id,
            'division_id' => Division::factory()->create()->id,
            'nim' => '1234567890',
            'start_date' => '2026-08-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
        ];

        $this->actingAs($admin)
            ->post(route('admin.interns.store'), [...$payload, 'start_date' => '2026-07-31T17:00:00.000000Z'])
            ->assertSessionHasErrors('start_date');

        $this->actingAs($admin)
            ->post(route('admin.interns.store'), [...$payload, 'start_date' => ''])
            ->assertSessionHasErrors('start_date');

        $this->assertSame(0, Intern::count());

        $this->actingAs($admin)
            ->post(route('admin.interns.store'), $payload)
            ->assertSessionHasNoErrors();

        $this->assertSame(['2026-08-01', '2026-12-31'], $this->storedDates(Intern::sole()));
    }
}
