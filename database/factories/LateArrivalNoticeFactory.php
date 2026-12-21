<?php

namespace Database\Factories;

use App\Models\LateArrivalNotice;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<LateArrivalNotice>
 */
class LateArrivalNoticeFactory extends Factory
{
    /**
     * Define the model's default state: a notice for today without an
     * attachment.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->state(['role' => 'intern']),
            'notice_date' => Carbon::today()->toDateString(),
            'reason' => fake()->sentence(),
            'attachment_path' => null,
            'attachment_name' => null,
        ];
    }
}
