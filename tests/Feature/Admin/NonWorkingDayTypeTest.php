<?php

namespace Tests\Feature\Admin;

use App\Models\Attendance;
use App\Models\LeaveRequest;
use App\Models\NonWorkingDay;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Covers the supported holiday types (Hari Libur): only Hari Libur Nasional and
 * Cuti Bersama may be registered, and both keep blocking attendance and
 * working-day counts the same way.
 */
class NonWorkingDayTypeTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    public function test_only_national_holiday_and_collective_leave_are_supported(): void
    {
        $this->assertSame(
            [
                NonWorkingDay::TYPE_NATIONAL_HOLIDAY => 'Hari Libur Nasional',
                NonWorkingDay::TYPE_COLLECTIVE_LEAVE => 'Cuti Bersama',
            ],
            NonWorkingDay::typeLabels()
        );
    }

    public function test_admin_can_create_each_supported_type(): void
    {
        $admin = $this->admin();

        $cases = [
            '2026-08-17' => NonWorkingDay::TYPE_NATIONAL_HOLIDAY,
            '2026-12-24' => NonWorkingDay::TYPE_COLLECTIVE_LEAVE,
        ];

        foreach ($cases as $date => $type) {
            $this->actingAs($admin)
                ->post(route('admin.non-working-days.store'), [
                    'date' => $date,
                    'name' => 'Libur '.$type,
                    'type' => $type,
                ])
                ->assertSessionHasNoErrors()
                ->assertRedirect(route('admin.non-working-days.index'));

            $this->assertTrue(
                NonWorkingDay::onDate($date)->where('type', $type)->exists(),
                "Expected a {$type} on {$date}."
            );
        }
    }

    public function test_admin_cannot_create_a_company_holiday(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.non-working-days.store'), [
                'date' => '2026-08-18',
                'name' => 'Libur Perusahaan',
                'type' => 'company_holiday',
            ])
            ->assertSessionHasErrors(['type' => 'Jenis hari libur tidak valid.']);

        $this->assertSame(0, NonWorkingDay::count());
    }

    public function test_admin_cannot_change_a_holiday_to_a_company_holiday(): void
    {
        $day = NonWorkingDay::factory()->create([
            'date' => '2026-08-17',
            'name' => 'Hari Kemerdekaan',
            'type' => NonWorkingDay::TYPE_NATIONAL_HOLIDAY,
        ]);

        $this->actingAs($this->admin())
            ->put(route('admin.non-working-days.update', $day), [
                'date' => '2026-08-17',
                'name' => 'Hari Kemerdekaan',
                'type' => 'company_holiday',
            ])
            ->assertSessionHasErrors(['type' => 'Jenis hari libur tidak valid.']);

        $this->assertSame(NonWorkingDay::TYPE_NATIONAL_HOLIDAY, $day->fresh()->type);
    }

    public function test_admin_can_switch_between_supported_types(): void
    {
        $day = NonWorkingDay::factory()->create([
            'date' => '2026-12-24',
            'name' => 'Cuti Bersama Natal',
            'type' => NonWorkingDay::TYPE_NATIONAL_HOLIDAY,
        ]);

        $this->actingAs($this->admin())
            ->put(route('admin.non-working-days.update', $day), [
                'date' => '2026-12-24',
                'name' => 'Cuti Bersama Natal',
                'type' => NonWorkingDay::TYPE_COLLECTIVE_LEAVE,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.non-working-days.index'));

        $this->assertSame(NonWorkingDay::TYPE_COLLECTIVE_LEAVE, $day->fresh()->type);
    }

    public function test_both_supported_types_are_non_working_days(): void
    {
        NonWorkingDay::factory()->create([
            'date' => '2026-12-24', // Thursday
            'type' => NonWorkingDay::TYPE_COLLECTIVE_LEAVE,
        ]);
        NonWorkingDay::factory()->create([
            'date' => '2026-12-25', // Friday
            'type' => NonWorkingDay::TYPE_NATIONAL_HOLIDAY,
        ]);

        $this->assertFalse(Attendance::isNonWorkingDay(Carbon::parse('2026-12-23')));
        $this->assertTrue(Attendance::isNonWorkingDay(Carbon::parse('2026-12-24')));
        $this->assertTrue(Attendance::isNonWorkingDay(Carbon::parse('2026-12-25')));

        // Mon 21 – Mon 28 Dec: both holidays and the weekend are skipped. The
        // range deliberately does not end on a holiday: SQLite stores date
        // casts as datetime text, so a holiday on the end bound would be missed
        // here (but not on SQL Server).
        $this->assertSame(4, LeaveRequest::calculateWorkingDays(
            Carbon::parse('2026-12-21'),
            Carbon::parse('2026-12-28'),
        ));
    }
}
