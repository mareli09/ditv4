<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\ActivityEvaluationSummary;
use App\Models\ActivityFeedback;
use App\Models\ActivityLabel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PublicPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_landing_page_shows_aggregates_only(): void
    {
        Queue::fake();
        $real = Activity::factory()->create(['city' => 'Manila']);
        ActivityEvaluationSummary::create(['activity_id' => $real->id, 'actual_participants' => 37, 'evaluation_responses' => 20]);
        ActivityLabel::create(['activity_id' => $real->id, 'final_class' => 'LOW', 'method' => 'agreement']);
        ActivityFeedback::factory()->consented()->create(['activity_id' => $real->id, 'comment' => 'A very private remark']);
        $synthetic = Activity::factory()->synthetic()->create(['city' => 'Pasay City']);
        ActivityEvaluationSummary::create(['activity_id' => $synthetic->id, 'actual_participants' => 500, 'evaluation_responses' => 20]);

        $this->get('/')->assertOk()
            ->assertSee('Outreach activities held')
            ->assertSee('Participants served')
            ->assertSee('Communities reached')
            ->assertSee('37')
            ->assertDontSee('537')
            ->assertDontSee('Requires Intervention')
            ->assertDontSee('MODERATE')
            ->assertDontSee('A very private remark')
            ->assertSee('RA 10173');
    }

    public function test_public_announcements_work_for_guests(): void
    {
        $this->get('/announcements')->assertOk()->assertSee('Login');
    }

    public function test_setup_routes_need_it(): void
    {
        $this->get('/setup')->assertRedirect('/login');
        $this->actingAs($this->userWithRole('Community'))->get('/setup')->assertForbidden();
        $this->actingAs($this->userWithRole('Community'))->get('/create-test-table')->assertForbidden();
    }
}
