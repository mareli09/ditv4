<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\ActivityLabel;
use App\Models\MlForecast;
use App\Models\PartnerInstitution;
use App\Models\Project;
use App\Models\User;
use Database\Seeders\PartnerInstitutionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 2 A7: rubric rating of pilot activities (CLAUDE.md §23 A7).
 */
class PilotRatingTest extends TestCase
{
    use RefreshDatabase;

    private PartnerInstitution $phei1;
    private User $rater1;
    private User $rater2;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ml.pilot_blind' => true]);
        $this->seed(PartnerInstitutionSeeder::class);
        $this->phei1 = PartnerInstitution::where('code', 'PHEI-1')->first();
        $this->rater1 = $this->userWithRole('CESO', ['partner_institution_id' => $this->phei1->id]);
        $this->rater2 = $this->userWithRole('CESO', ['partner_institution_id' => $this->phei1->id]);
    }

    private function pilot(int $endedDaysAgo, array $attributes = []): Activity
    {
        $project = Project::factory()->create(['partner_institution_id' => $this->phei1->id]);

        return Activity::factory()->create(array_merge([
            'project_id' => $project->id, 'partner_institution_id' => $this->phei1->id, 'institution_code' => 'PHEI-1',
            'data_source' => 'pilot', 'registered_at' => now()->subDays($endedDaysAgo + 10),
            'start_date' => now()->subDays($endedDaysAgo), 'end_date' => now()->subDays($endedDaysAgo),
        ], $attributes));
    }

    private function scores(int $each): array
    {
        return ['criteria' => ['objectives' => $each, 'outcomes' => $each, 'implementation' => $each, 'sustainability' => $each]];
    }

    public function test_queue_shows_only_ended_activities_of_the_raters_institution(): void
    {
        $ended = $this->pilot(2, ['title' => 'Ended PHEI-1 session']);
        $this->pilot(0, ['title' => 'Ends today session']);
        $this->pilot(-3, ['title' => 'Upcoming PHEI-1 session']);
        $phei2 = PartnerInstitution::where('code', 'PHEI-2')->first();
        Activity::factory()->create(['title' => 'PHEI-2 session', 'data_source' => 'pilot', 'partner_institution_id' => $phei2->id,
            'institution_code' => 'PHEI-2', 'start_date' => now()->subDays(3), 'end_date' => now()->subDays(3)]);
        Activity::factory()->synthetic()->create(['title' => 'Synthetic demo session']);

        $this->actingAs($this->rater1)->get('/ceso/labeling')->assertOk()
            ->assertSee('Ended PHEI-1 session')
            ->assertDontSee('Ends today session')->assertDontSee('Upcoming PHEI-1 session')
            ->assertDontSee('PHEI-2 session')->assertDontSee('Synthetic demo session');

        // host raters never rate pilot activities
        $host = $this->userWithRole('CESO');
        $this->actingAs($host)->get('/ceso/labeling')->assertOk()->assertDontSee('Ended PHEI-1 session')->assertSee('Synthetic demo session');
        $this->actingAs($host)->get("/ceso/labeling/{$ended->id}")->assertForbidden();
        $this->actingAs($host)->post("/ceso/labeling/{$ended->id}", $this->scores(4))->assertForbidden();
    }

    public function test_two_raters_of_the_same_institution_produce_the_label_with_rubric_version(): void
    {
        $a = $this->pilot(2);
        $this->actingAs($this->rater1)->post("/ceso/labeling/{$a->id}", $this->scores(4))->assertRedirect();
        $this->assertNull($a->fresh()->label);

        // rater 2 cannot see rater 1's rating yet
        $this->actingAs($this->rater2)->get("/ceso/labeling/{$a->id}")->assertOk()->assertDontSee($this->rater1->name);

        $this->actingAs($this->rater2)->post("/ceso/labeling/{$a->id}", $this->scores(4))->assertRedirect();
        $label = ActivityLabel::withoutGlobalScopes()->where('activity_id', $a->id)->sole();
        $this->assertSame('HIGH', $label->final_class);
        $this->assertSame('agreement', $label->method);
        $this->assertSame(config('ml.rubric_version'), $label->rubric_version);

        // a third rater (even of the same institution) is refused
        $rater3 = $this->userWithRole('CESO', ['partner_institution_id' => $this->phei1->id]);
        $this->actingAs($rater3)->post("/ceso/labeling/{$a->id}", $this->scores(1))->assertSessionHasErrors();
    }

    public function test_raters_of_other_institutions_cannot_rate_and_consensus_stays_in_the_institution(): void
    {
        $a = $this->pilot(2);
        $other = $this->userWithRole('CESO', ['partner_institution_id' => PartnerInstitution::where('code', 'PHEI-2')->value('id')]);
        $this->actingAs($other)->get("/ceso/labeling/{$a->id}")->assertNotFound();
        $this->actingAs($other)->post("/ceso/labeling/{$a->id}", $this->scores(4))->assertNotFound();

        $this->actingAs($this->rater1)->post("/ceso/labeling/{$a->id}", $this->scores(4)); // HIGH
        $this->actingAs($this->rater2)->post("/ceso/labeling/{$a->id}", $this->scores(2)); // LOW
        $this->actingAs($this->userWithRole('CESO'))->post("/ceso/labeling/{$a->id}/consensus", ['final_class' => 'MODERATE'])->assertForbidden();
        $this->actingAs($this->rater1)->post("/ceso/labeling/{$a->id}/consensus", ['final_class' => 'MODERATE'])->assertRedirect();

        $label = ActivityLabel::withoutGlobalScopes()->where('activity_id', $a->id)->sole();
        $this->assertSame(['MODERATE', 'consensus', $this->rater1->id], [$label->final_class, $label->method, $label->decided_by]);
    }

    public function test_rating_form_never_shows_the_forecast_or_prediction(): void
    {
        $a = $this->pilot(2);
        MlForecast::create(['activity_id' => $a->id, 'status' => 'locked', 'predicted_class' => 'LOW',
            'probabilities' => ['HIGH' => 0.1, 'MODERATE' => 0.2, 'LOW' => 0.7], 'features_snapshot' => ['x' => 1], 'features_sha256' => str_repeat('b', 64)]);

        $page = $this->actingAs($this->rater1)->get("/ceso/labeling/{$a->id}")->assertOk()->assertSee('stay hidden');
        foreach (['Early forecast', 'Forecast class', 'Predicted', '70%'] as $text) {
            $page->assertDontSee($text);
        }
        $this->actingAs($this->rater1)->get("/ceso/activities/{$a->id}")->assertOk()
            ->assertSee('Blinded during the pilot')->assertDontSee('Forecast class (locked');
    }

    public function test_dashboard_reminds_raters_of_pending_and_overdue_ratings(): void
    {
        $late = $this->pilot(9, ['title' => 'Late rating session']);
        $this->pilot(2, ['title' => 'Fresh rating session']);
        $rated = $this->pilot(3, ['title' => 'Already rated session']);
        $this->actingAs($this->rater1)->post("/ceso/labeling/{$rated->id}", $this->scores(3));

        $page = $this->actingAs($this->rater1)->get('/ceso/dashboard')->assertOk()
            ->assertSee('Rubric ratings to do:')->assertSee('1 overdue')
            ->assertSee('Late rating session')->assertSee('Fresh rating session');
        $reminder = (string) str($page->getContent())->after('id="rating-reminder"')->before('</div>');
        $this->assertStringNotContainsString('Already rated session', $reminder);
        $this->assertTrue(now()->gt($late->ratingDueAt()));

        // the second rater still has the rated activity to do
        $this->actingAs($this->rater2)->get('/ceso/dashboard')->assertSee('Already rated session');
    }
}
