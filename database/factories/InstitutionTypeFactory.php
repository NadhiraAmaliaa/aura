<?php

namespace Database\Factories;

use App\Models\InstitutionType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Administrator-made institution types. The built-in Perguruan Tinggi and
 * Sekolah come from the migration, never from this factory.
 *
 * @extends Factory<InstitutionType>
 */
class InstitutionTypeFactory extends Factory
{
    /**
     * Define the model's default state: a type without study programs.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Jenis '.fake()->unique()->numberBetween(1, 999999),
            'identifier_label' => 'Nomor Peserta',
            'uses_study_program' => false,
            'study_program_label' => null,
            'is_active' => true,
        ];
    }

    /**
     * A type whose participants have a study program under the given name.
     */
    public function withStudyProgram(string $label = 'Bidang Pelatihan'): static
    {
        return $this->state(fn (): array => [
            'uses_study_program' => true,
            'study_program_label' => $label,
        ]);
    }

    /**
     * A deactivated type.
     */
    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }
}
