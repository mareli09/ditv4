<?php

namespace Database\Factories;

use App\Models\Activity;
use App\Models\ActivityFeedback;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ActivityFeedback>
 */
class ActivityFeedbackFactory extends Factory
{
    protected $model = ActivityFeedback::class;

    public function definition(): array
    {
        return [
            'activity_id' => Activity::factory(),
            'user_id' => null,
            'role' => 'Community',
            'rating' => fake()->numberBetween(1, 5),
            'comment' => fake()->sentence(),
            'consent_research' => false,
            'is_synthetic' => false,
        ];
    }

    public function consented(): static
    {
        return $this->state(fn () => ['consent_research' => true]);
    }
}
