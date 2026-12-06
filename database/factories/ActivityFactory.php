<?php

namespace Database\Factories;

use App\Models\Activity;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Activity>
 */
class ActivityFactory extends Factory
{
    public function definition(): array
    {
        $date = fake()->dateTimeBetween('-1 year', '-1 week');

        return [
            'title' => fake()->sentence(3),
            'venue' => fake()->city(),
            'start_date' => $date,
            'end_date' => $date,
            'description' => fake()->paragraph(),
            'entry_code' => strtoupper(fake()->unique()->bothify('??##??')),
            'requires_entry_code' => true,
            'institution_code' => 'SCH-A',
            'program_type' => fake()->randomElement(config('ml.program_types')),
            'partner_community_type' => fake()->randomElement(config('ml.partner_community_types')),
            'beneficiary_group' => fake()->randomElement(config('ml.beneficiary_groups')),
            'academic_year' => '2025-2026',
            'target_participants' => 40,
            'data_source' => 'system',
            'is_synthetic' => false,
        ];
    }

    public function upcoming(): static
    {
        return $this->state(fn () => ['start_date' => now()->addWeek(), 'end_date' => now()->addWeek()]);
    }

    public function synthetic(): static
    {
        return $this->state(fn () => ['data_source' => 'synthetic', 'is_synthetic' => true]);
    }
}
