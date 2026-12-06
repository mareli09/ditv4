<?php

namespace Database\Factories;

use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Project>
 */
class ProjectFactory extends Factory
{
    protected $model = Project::class;

    public function definition(): array
    {
        return [
            'title' => fake()->sentence(3),
            'description' => fake()->paragraph(),
            'conducted_by' => 'College of Education',
            'target_audience' => 'Youth',
            'start_date' => now()->subYear(),
            'end_date' => now()->addMonth(),
            'status' => 'Ongoing',
            'is_archived' => false,
        ];
    }
}
