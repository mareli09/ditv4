<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\ActivityFeedback;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class FeedbackParticipationTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role, 'email_verified_at' => now()]);
    }

    public static function roles(): array
    {
        return [['Community', 'community'], ['Student', 'student'], ['Faculty', 'faculty'], ['Staff', 'staff']];
    }

    /** @dataProvider roles */
    public function test_non_participant_cannot_rate_but_participant_can(string $role, string $prefix): void
    {
        Queue::fake();
        $user = $this->user($role);
        $activity = Activity::factory()->create();
        $form = ['rating' => 5, 'comment' => 'Great'];

        $this->actingAs($user)->get("/{$prefix}/activities/{$activity->id}")->assertOk()
            ->assertSee('Only participants can give feedback')
            ->assertDontSee('name="rating"', false);
        $this->actingAs($user)->post("/{$prefix}/activities/{$activity->id}/feedback", $form)
            ->assertSessionHasErrors();
        $this->assertSame(0, ActivityFeedback::count());

        $this->actingAs($user)->post("/{$prefix}/activities/join-with-code", ['entry_code' => $activity->entry_code]);

        $this->actingAs($user)->get("/{$prefix}/activities/{$activity->id}")->assertSee('name="rating"', false);
        $this->actingAs($user)->post("/{$prefix}/activities/{$activity->id}/feedback", $form)
            ->assertSessionHasNoErrors();
        $this->assertSame(1, ActivityFeedback::where('user_id', $user->id)->count());
    }

    /** @dataProvider roles */
    public function test_cannot_join_without_the_code_and_code_is_not_listed(string $role, string $prefix): void
    {
        $user = $this->user($role);
        $activity = Activity::factory()->create(['entry_code' => 'ZQ7XK2']);

        $this->actingAs($user)->post("/{$prefix}/activities/{$activity->id}/join")->assertStatus(404);
        $this->assertFalse($activity->hasParticipant($user));
        $this->actingAs($user)->get("/{$prefix}/activities")->assertOk()->assertDontSee('ZQ7XK2');
    }

    public function test_other_feedback_routes_also_require_participation(): void
    {
        Queue::fake();
        $user = $this->user('Community');
        $activity = Activity::factory()->create();

        $this->actingAs($user)->post("/ceso/activities/{$activity->id}/feedback", ['rating' => 5, 'comment' => 'x'])
            ->assertSessionHasErrors();
        $this->actingAs($user)->post('/community/feedback', ['activity_id' => $activity->id, 'rating' => 5, 'comment' => 'x'])
            ->assertSessionHasErrors();
        $this->assertSame(0, ActivityFeedback::count());

        $activity->participants()->create(['user_id' => $user->id, 'participant_type' => 'community']);
        $this->actingAs($user)->post('/community/feedback', ['activity_id' => $activity->id, 'rating' => 5, 'comment' => 'x'])
            ->assertSessionHasNoErrors();
        $this->assertSame($user->id, ActivityFeedback::sole()->user_id);
    }
}
