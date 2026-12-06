<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeFeedbackSentimentJob;
use App\Models\Activity;
use App\Models\ActivityFeedback;
use App\Models\AuditLog;
use App\Models\PartnerInstitution;
use App\Models\Project;
use App\Models\User;
use Database\Seeders\PartnerInstitutionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

/**
 * Phase 2 A5: paper-form encoding (CLAUDE.md §23 A5).
 */
class PaperFeedbackTest extends TestCase
{
    use RefreshDatabase;

    private PartnerInstitution $phei1;
    private User $coordinator;
    private Activity $activity;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PartnerInstitutionSeeder::class);
        $this->phei1 = PartnerInstitution::where('code', 'PHEI-1')->first();
        $this->coordinator = $this->userWithRole('CESO', ['partner_institution_id' => $this->phei1->id]);
        $this->activity = $this->pilot();
    }

    private function pilot(array $attributes = []): Activity
    {
        $project = Project::factory()->create(['partner_institution_id' => $this->phei1->id]);

        return Activity::factory()->create(array_merge([
            'project_id' => $project->id, 'partner_institution_id' => $this->phei1->id, 'institution_code' => 'PHEI-1',
            'data_source' => 'pilot', 'registered_at' => now()->subDays(5),
            'start_date' => now()->subDays(2), 'end_date' => now()->subDays(2),
            'feedback_token' => Activity::generateFeedbackToken(), 'feedback_open_until' => now()->addDays(12),
        ], $attributes));
    }

    public function test_coordinator_encodes_paper_forms_with_source_encoder_and_audit(): void
    {
        Bus::fake([AnalyzeFeedbackSentimentJob::class]);

        $this->actingAs($this->coordinator)->get("/ceso/activities/{$this->activity->id}/paper-feedback")->assertOk()
            ->assertSee(__('pilot.consent.age'))->assertSee('No paper forms encoded yet');

        $this->actingAs($this->coordinator)->post("/ceso/activities/{$this->activity->id}/paper-feedback", ['rows' => [
            ['rating' => 5, 'comment' => 'Salamat po, napakaganda', 'age_confirmed_18' => '1', 'consent_research' => '1'],
            ['rating' => 3, 'comment' => 'Medyo mainit sa venue', 'consent_research' => '1'],
            ['rating' => '', 'comment' => ''], // empty row skipped
            ['rating' => 4],
        ]])->assertRedirect("/ceso/activities/{$this->activity->id}/paper-feedback")->assertSessionHas('success');

        $rows = ActivityFeedback::withoutGlobalScopes()->orderBy('id')->get();
        $this->assertCount(3, $rows);
        $this->assertTrue($rows->every(fn ($f) => $f->source === 'paper' && $f->encoded_by === $this->coordinator->id && $f->user_id === null));
        $this->assertSame([true, false, false], $rows->map->isResearchEligible()->all());
        $this->assertSame(3, AuditLog::where('action', 'pilot.paper_feedback')->where('user_id', $this->coordinator->id)->count());
        Bus::assertDispatchedTimes(AnalyzeFeedbackSentimentJob::class, 1); // only the eligible, commented row

        $this->actingAs($this->coordinator)->get("/ceso/activities/{$this->activity->id}/paper-feedback")->assertOk()
            ->assertSee('Encoded paper forms (3)')->assertSee('Medyo mainit sa venue');
    }

    public function test_paper_forms_need_content_valid_ratings_and_a_started_activity(): void
    {
        $url = "/ceso/activities/{$this->activity->id}/paper-feedback";
        $this->actingAs($this->coordinator)->post($url, ['rows' => [['rating' => '', 'comment' => '  ']]])->assertSessionHasErrors('rows');
        $this->actingAs($this->coordinator)->post($url, ['rows' => [['rating' => 7]]])->assertSessionHasErrors('rows.0.rating');
        $this->actingAs($this->coordinator)->post($url, ['rows' => [['comment' => str_repeat('x', 2001)]]])->assertSessionHasErrors('rows.0.comment');

        $upcoming = $this->pilot(['start_date' => now()->addDays(3), 'end_date' => now()->addDays(3)]);
        $this->actingAs($this->coordinator)->post("/ceso/activities/{$upcoming->id}/paper-feedback", ['rows' => [['rating' => 5]]])
            ->assertSessionHasErrors('rows');
        $this->assertSame(0, ActivityFeedback::withoutGlobalScopes()->count());
    }

    public function test_other_institutions_and_non_ceso_users_cannot_encode(): void
    {
        $phei2 = PartnerInstitution::where('code', 'PHEI-2')->first();
        $other = $this->userWithRole('CESO', ['partner_institution_id' => $phei2->id]);
        $url = "/ceso/activities/{$this->activity->id}/paper-feedback";

        $this->actingAs($other)->get($url)->assertNotFound();
        $this->actingAs($other)->post($url, ['rows' => [['rating' => 5]]])->assertNotFound();
        $this->actingAs($this->userWithRole('Community'))->post($url, ['rows' => [['rating' => 5]]])->assertForbidden();
        $this->assertSame(0, ActivityFeedback::withoutGlobalScopes()->count());

        $hostActivity = Activity::factory()->create(); // not a pilot activity
        $this->actingAs($this->userWithRole('CESO'))->get("/ceso/activities/{$hostActivity->id}/paper-feedback")->assertNotFound();
    }
}
