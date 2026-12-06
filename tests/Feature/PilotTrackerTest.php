<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\ActivityFeedback;
use App\Models\ActivityLabel;
use App\Models\ActivityLabelRating;
use App\Models\MlForecast;
use App\Models\PartnerInstitution;
use App\Models\Project;
use App\Models\User;
use App\Services\PilotTrackerService;
use Database\Seeders\PartnerInstitutionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 2 A8: pilot tracker (CLAUDE.md §23 A8). Counts must match a seeded test pilot.
 */
class PilotTrackerTest extends TestCase
{
    use RefreshDatabase;

    private PartnerInstitution $phei1;
    private PartnerInstitution $phei2;
    private User $r1;
    private User $r2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PartnerInstitutionSeeder::class);
        $this->phei1 = PartnerInstitution::where('code', 'PHEI-1')->first();
        $this->phei2 = PartnerInstitution::where('code', 'PHEI-2')->first();
        $this->r1 = $this->userWithRole('CESO', ['partner_institution_id' => $this->phei1->id]);
        $this->r2 = $this->userWithRole('CESO', ['partner_institution_id' => $this->phei1->id]);
        $this->seedPilot();
    }

    private function pilot(PartnerInstitution $inst, int $endedDaysAgo, array $attributes = []): Activity
    {
        $project = Project::factory()->create(['partner_institution_id' => $inst->id]);

        return Activity::factory()->create(array_merge([
            'project_id' => $project->id, 'partner_institution_id' => $inst->id, 'institution_code' => $inst->code,
            'data_source' => 'pilot', 'registered_at' => now()->subDays($endedDaysAgo + 10), 'program_type' => 'Health',
            'start_date' => now()->subDays($endedDaysAgo), 'end_date' => now()->subDays($endedDaysAgo),
        ], $attributes));
    }

    private function rate(Activity $a, User $rater, string $class): void
    {
        ActivityLabelRating::create(['activity_id' => $a->id, 'rater_id' => $rater->id, 'class' => $class,
            'criteria' => ['objectives' => 3, 'outcomes' => 3, 'implementation' => 3, 'sustainability' => 3], 'total_score' => 12]);
    }

    private function feedback(Activity $a, bool $consent, bool $adult): void
    {
        ActivityFeedback::create(['activity_id' => $a->id, 'source' => 'qr', 'rating' => 4, 'comment' => 'ok',
            'consent_research' => $consent, 'age_confirmed_18' => $adult]);
    }

    /**
     * PHEI-1: 4 activities (3 completed, 1 upcoming); forecasts 3 locked + 1 missed; attendance on 2 of 3 completed;
     * feedback 5 (2 eligible); A agreed (HIGH/HIGH), B disagreed → consensus, C disagreed and pending, D (upcoming).
     * PHEI-2: 1 Literacy activity, upcoming, with a locked forecast. Plus a host and a synthetic activity (never counted).
     */
    private function seedPilot(): void
    {
        $a = $this->pilot($this->phei1, 10, ['attendance_count' => 30]);
        $b = $this->pilot($this->phei1, 8, ['attendance_count' => 25, 'program_type' => 'Livelihood']);
        $c = $this->pilot($this->phei1, 2);
        $d = $this->pilot($this->phei1, -4);
        $e = $this->pilot($this->phei2, -6, ['program_type' => 'Literacy']);
        Activity::factory()->create(['program_type' => 'Health']);           // host activity
        Activity::factory()->synthetic()->create(['program_type' => 'Health']);

        foreach ([[$a, 'locked'], [$b, 'locked'], [$c, 'missed'], [$d, 'locked'], [$e, 'locked']] as [$act, $status]) {
            MlForecast::create(['activity_id' => $act->id, 'status' => $status,
                'predicted_class' => $status === 'locked' ? 'MODERATE' : null]);
        }
        foreach ([[true, true], [true, true], [true, false], [false, true], [false, false]] as [$consent, $adult]) {
            $this->feedback($a, $consent, $adult);
        }
        $this->rate($a, $this->r1, 'HIGH');
        $this->rate($a, $this->r2, 'HIGH');
        ActivityLabel::create(['activity_id' => $a->id, 'final_class' => 'HIGH', 'method' => 'agreement', 'rubric_version' => 'v1']);
        $this->rate($b, $this->r1, 'LOW');
        $this->rate($b, $this->r2, 'MODERATE');
        ActivityLabel::create(['activity_id' => $b->id, 'final_class' => 'MODERATE', 'method' => 'consensus',
            'decided_by' => $this->r1->id, 'rubric_version' => 'v1']);
        $this->rate($c, $this->r1, 'HIGH');
        $this->rate($c, $this->r2, 'LOW');
    }

    public function test_tracker_counts_match_the_seeded_pilot(): void
    {
        $rows = app(PilotTrackerService::class)->rows()->keyBy('code');
        $this->assertSame(['PHEI-1', 'PHEI-2', 'PHEI-3'], $rows->keys()->all());

        $p1 = $rows['PHEI-1'];
        $expected = ['registered' => 4, 'completed' => 3, 'forecasts_locked' => 3, 'forecasts_missed' => 1,
            'attendance_entered' => 2, 'attendance_missing' => 1, 'feedback_total' => 5, 'feedback_eligible' => 2,
            'ratings_complete' => 3, 'ratings_partial' => 0, 'labels_agreement' => 1, 'consensus_done' => 1,
            'consensus_pending' => 1, 'labelled' => 2];
        foreach ($expected as $key => $value) {
            $this->assertSame($value, $p1[$key], "PHEI-1 {$key}");
        }
        $this->assertSame(3, $p1['kappa']['n']);
        $this->assertSame(1, $rows['PHEI-2']['registered']);
        $this->assertSame(1, $rows['PHEI-2']['forecasts_locked']);
        $this->assertSame(0, $rows['PHEI-3']['registered']);

        $totals = app(PilotTrackerService::class)->totals($rows->values());
        $this->assertSame(5, $totals['registered']);
        $this->assertSame(2, $totals['labelled']);
        $this->assertSame((int) round(100 * 2 / config('ml.pilot_min_activities')), $totals['progress_pct']);

        $types = app(PilotTrackerService::class)->programTypes();
        $this->assertSame(['Health' => ['PHEI-1' => 3], 'Literacy' => ['PHEI-2' => 1], 'Livelihood' => ['PHEI-1' => 1]], $types);
    }

    public function test_researcher_and_it_see_all_institutions_without_real_names(): void
    {
        foreach ([$this->userWithRole('Researcher'), $this->userWithRole('IT')] as $user) {
            $page = $this->actingAs($user)->get('/research/pilot')->assertOk()
                ->assertSee('PHEI-1')->assertSee('PHEI-2')->assertSee('PHEI-3')
                ->assertSee('Completed and rated activities: 2 / ' . config('ml.pilot_min_activities'));
            foreach (PartnerInstitution::pluck('name') as $name) {
                $page->assertDontSee($name);
            }
        }
    }

    public function test_coordinators_see_only_their_own_row_and_others_are_refused(): void
    {
        $this->actingAs($this->r1)->get('/research/pilot')->assertOk()
            ->assertSee('data-code="PHEI-1"', false)->assertDontSee('data-code="PHEI-2"', false)->assertDontSee('PHEI-2')
            ->assertDontSee('Literacy');

        $this->actingAs($this->userWithRole('CESO'))->get('/research/pilot')->assertForbidden();   // host CESO staff
        $this->actingAs($this->userWithRole('Community'))->get('/research/pilot')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->get('/research/pilot')->assertRedirect('/login');
    }

    public function test_researcher_login_lands_on_the_tracker(): void
    {
        $researcher = $this->userWithRole('Researcher', ['password' => bcrypt('researcher-pass-1')]);
        $this->post('/login', ['email' => $researcher->email, 'password' => 'researcher-pass-1'])->assertRedirect(route('research.pilot'));
    }
}
