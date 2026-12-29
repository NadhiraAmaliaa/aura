<?php

namespace Database\Factories;

use App\Models\InstitutionType;
use App\Models\University;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<University>
 */
class UniversityFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Universitas '.fake()->unique()->city(),
            'institution_type' => University::TYPE_PERGURUAN_TINGGI,
            'lldikti' => (string) fake()->numberBetween(1, 16),
        ];
    }

    /**
     * A school (Sekolah), which has no LLDikti.
     */
    public function school(): static
    {
        return $this->state(fn (): array => [
            'name' => 'SMK Negeri '.fake()->unique()->numberBetween(1, 99999).' '.fake()->city(),
            'institution_type' => University::TYPE_SEKOLAH,
            'lldikti' => null,
        ]);
    }

    /**
     * An institution of an administrator-made type, which has no LLDikti.
     */
    public function ofType(InstitutionType $type): static
    {
        return $this->state(fn (): array => [
            'institution_type' => $type->code,
            'lldikti' => null,
        ]);
    }
}
