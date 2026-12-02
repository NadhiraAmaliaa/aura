<?php

namespace Tests\Feature\Admin;

use App\Models\NonWorkingDay;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Regression tests for the Hari Libur edit dialog saving the holiday one day
 * earlier. The app runs in Asia/Jakarta (UTC+7), where the `date` cast used to
 * serialize midnight 17 Aug as `2026-08-16T17:00:00.000000Z`. The timezone is
 * pinned here so the tests do not depend on the local .env.
 */
class NonWorkingDayDateEditTest extends TestCase
{
    use RefreshDatabase;

    private string $previousTimezone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousTimezone = date_default_timezone_get();
        config(['app.timezone' => 'Asia/Jakarta']);
        date_default_timezone_set('Asia/Jakarta');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousTimezone);

        parent::tearDown();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function registeredHoliday(): NonWorkingDay
    {
        return NonWorkingDay::factory()->create([
            'date' => '2026-08-17',
            'name' => 'Hari Kemerdekaan',
            'type' => NonWorkingDay::TYPE_NATIONAL_HOLIDAY,
        ]);
    }

    /**
     * The holiday exactly as the index page hands it to the edit dialog.
     *
     * @return array<string, mixed>
     */
    private function listedHoliday(User $admin): array
    {
        return $this->actingAs($admin)
            ->get(route('admin.non-working-days.index'))
            ->assertOk()
            ->viewData('page')['props']['nonWorkingDays'][0];
    }

    private function storedDate(NonWorkingDay $day): string
    {
        return substr((string) DB::table('non_working_days')->where('id', $day->id)->value('date'), 0, 10);
    }

    public function test_edit_dialog_receives_the_registered_date_as_a_calendar_date(): void
    {
        $this->registeredHoliday();

        $this->actingAs($this->admin())
            ->get(route('admin.non-working-days.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/NonWorkingDays/Index')
                ->where('nonWorkingDays.0.date', '2026-08-17'));
    }

    public function test_repeatedly_saving_an_untouched_date_never_shifts_it(): void
    {
        $admin = $this->admin();
        $day = $this->registeredHoliday();

        for ($save = 1; $save <= 3; $save++) {
            $listed = $this->listedHoliday($admin);

            $this->assertSame('2026-08-17', $listed['date']);

            $this->actingAs($admin)
                ->put(route('admin.non-working-days.update', $day), [
                    'date' => $listed['date'],
                    'name' => 'Hari Kemerdekaan RI '.$save,
                    'type' => $listed['type'],
                ])
                ->assertSessionHasNoErrors()
                ->assertRedirect(route('admin.non-working-days.index'));

            $this->assertSame('2026-08-17', $this->storedDate($day), "Date shifted after save #{$save}.");
        }

        $this->assertSame('Hari Kemerdekaan RI 3', $day->fresh()->name);
    }

    public function test_explicitly_selected_date_is_saved_exactly(): void
    {
        $admin = $this->admin();
        $day = $this->registeredHoliday();

        $this->actingAs($admin)
            ->put(route('admin.non-working-days.update', $day), [
                'date' => '2027-01-01',
                'name' => 'Tahun Baru',
                'type' => NonWorkingDay::TYPE_NATIONAL_HOLIDAY,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('2027-01-01', $this->storedDate($day));
        $this->assertSame('2027-01-01', $this->listedHoliday($admin)['date']);
    }

    public function test_cleared_or_omitted_date_keeps_the_registered_date(): void
    {
        $admin = $this->admin();
        $day = $this->registeredHoliday();

        $this->actingAs($admin)
            ->put(route('admin.non-working-days.update', $day), [
                'date' => '',
                'name' => 'Dikosongkan',
                'type' => NonWorkingDay::TYPE_COLLECTIVE_LEAVE,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('2026-08-17', $this->storedDate($day));
        $this->assertSame(NonWorkingDay::TYPE_COLLECTIVE_LEAVE, $day->fresh()->type);

        $this->actingAs($admin)
            ->put(route('admin.non-working-days.update', $day), [
                'name' => 'Tanpa Tanggal',
                'type' => NonWorkingDay::TYPE_NATIONAL_HOLIDAY,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('2026-08-17', $this->storedDate($day));
        $this->assertSame('Tanpa Tanggal', $day->fresh()->name);
    }

    public function test_timezone_qualified_dates_are_rejected(): void
    {
        $admin = $this->admin();
        $day = $this->registeredHoliday();

        $this->actingAs($admin)
            ->put(route('admin.non-working-days.update', $day), [
                'date' => '2026-08-16T17:00:00.000000Z',
                'name' => 'Hari Kemerdekaan',
                'type' => NonWorkingDay::TYPE_NATIONAL_HOLIDAY,
            ])
            ->assertSessionHasErrors(['date' => 'Format tanggal tidak valid.']);

        $this->assertSame('2026-08-17', $this->storedDate($day));

        $this->actingAs($admin)
            ->post(route('admin.non-working-days.store'), [
                'date' => '2026-12-24T17:00:00.000000Z',
                'name' => 'Cuti Bersama',
                'type' => NonWorkingDay::TYPE_COLLECTIVE_LEAVE,
            ])
            ->assertSessionHasErrors(['date' => 'Format tanggal tidak valid.']);

        $this->assertSame(1, NonWorkingDay::count());
    }

    public function test_creating_a_holiday_saves_the_selected_date_exactly(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post(route('admin.non-working-days.store'), [
                'date' => '',
                'name' => 'Cuti Bersama',
                'type' => NonWorkingDay::TYPE_COLLECTIVE_LEAVE,
            ])
            ->assertSessionHasErrors(['date' => 'Tanggal wajib diisi.']);

        $this->actingAs($admin)
            ->post(route('admin.non-working-days.store'), [
                'date' => '2026-12-24',
                'name' => 'Cuti Bersama',
                'type' => NonWorkingDay::TYPE_COLLECTIVE_LEAVE,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('2026-12-24', $this->storedDate(NonWorkingDay::sole()));
    }
}
