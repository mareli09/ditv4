<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\ActivityEvaluationSummary;
use App\Models\ActivityFeedback;
use App\Models\AuditLog;
use App\Models\ExpertRating;
use App\Models\FeedbackSentiment;
use App\Models\MlRun;
use App\Models\PartnerInstitution;
use App\Models\User;
use App\Models\ValidationProfile;
use App\Services\ExpertValidationService;
use App\Support\Agreement;
use Database\Seeders\PartnerInstitutionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Phase 2 B3: expert validation profiles from the synthetic holdout set (CLAUDE.md §23 B3).
 */
class ExpertValidationTest extends TestCase
{
    use RefreshDatabase;

    private MlRun $run;
    /** activity id => [actual, predicted] */
    private array $holdout = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $items = [];
        foreach (['HIGH' => 'HIGH', 'MODERATE' => 'LOW', 'LOW' => 'LOW'] as $actual => $wrongPrediction) {
            for ($i = 0; $i < 18; $i++) {
                $a = Activity::factory()->synthetic()->create([
                    'activity_code' => "SCH-A-2024-{$actual}{$i}", 'objectives_achieved' => $actual === 'HIGH' ? 'Fully' : 'Partly',
                ]);
                ActivityEvaluationSummary::create(['activity_id' => $a->id, 'actual_participants' => 30, 'evaluation_responses' => 20,
                    'rating_scale_max' => 5, 'mean_rating' => 4.2, 'mean_satisfaction' => 4.4]);
                foreach (['Very helpful and well organized', 'Okay lang', 'The venue was too hot'] as $j => $text) {
                    $fb = ActivityFeedback::create(['activity_id' => $a->id, 'rating' => 4, 'comment' => $text . ' call 0917 123 4567',
                        'consent_research' => true, 'age_confirmed_18' => true, 'is_synthetic' => true, 'source' => 'import']);
                    FeedbackSentiment::create(['activity_feedback_id' => $fb->id, 'compound' => [0.8, 0.0, -0.6][$j],
                        'label' => ['positive', 'neutral', 'negative'][$j], 'lexicon_version' => 'test', 'analyzed_at' => now()]);
                }
                $predicted = $i < 12 ? $actual : $wrongPrediction;
                $this->holdout[$a->id] = [$actual, $predicted];
                $items[] = ['activity_code' => 'A' . $a->id, 'actual' => $actual, 'predicted' => $predicted,
                    'probabilities' => ['HIGH' => 0.5, 'MODERATE' => 0.3, 'LOW' => 0.2]];
            }
        }
        $this->run = MlRun::create(['status' => 'succeeded', 'task' => 'classify', 'uses_synthetic' => true, 'finished_at' => now(),
            'results' => ['holdout_predictions' => ['algorithm' => 'random_forest', 'items' => $items]]]);
    }

    private function researcher(): User
    {
        return $this->userWithRole('Researcher');
    }

    private function sheet(string $rows): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('sheet.csv',
            "\xEF\xBB\xBFexpert_code,profile_code,objectives,outcomes,implementation,sustainability,notes\n" . $rows);
    }

    public function test_command_builds_45_profiles_15_per_class_from_the_holdout_set(): void
    {
        $this->artisan('ml:make-profiles')->expectsOutputToContain('Created 45 profiles')->assertExitCode(0);

        $profiles = ValidationProfile::orderBy('profile_code')->get();
        $this->assertCount(45, $profiles);
        $this->assertSame('VP-01', $profiles->first()->profile_code);
        $this->assertSame('VP-45', $profiles->last()->profile_code);
        foreach (['HIGH', 'MODERATE', 'LOW'] as $c) {
            $this->assertSame(15, $profiles->where('simulated_class', $c)->count());
        }
        foreach ($profiles as $p) {
            $this->assertArrayHasKey($p->activity_id, $this->holdout);             // only holdout activities
            [$actual, $predicted] = $this->holdout[$p->activity_id];
            $this->assertSame($actual, $p->simulated_class);
            $this->assertSame($predicted, $p->model_prediction['predicted_class']);
            $this->assertTrue($p->model_prediction['out_of_sample']);
            $this->assertCount(3, $p->profile['comments']);
            $this->assertStringNotContainsString('0917', implode(' ', $p->profile['comments']));   // PII stripped
            $this->assertSame(['n' => 3, 'positive' => 33, 'neutral' => 33, 'negative' => 33], $p->profile['sentiment']);
            $this->assertSame(75, $p->profile['attendance_rate_pct']);
        }
        // codes do not follow the class order
        $this->assertNotSame(array_fill(0, 15, 'HIGH'), $profiles->take(15)->pluck('simulated_class')->all());
        $this->assertTrue(AuditLog::where('action', 'validation.profiles')->exists());

        // same seed, same selection
        $first = $profiles->pluck('activity_id', 'profile_code')->all();
        $this->artisan('ml:make-profiles')->assertExitCode(0);
        $this->assertSame($first, ValidationProfile::orderBy('profile_code')->pluck('activity_id', 'profile_code')->all());
    }

    public function test_cards_and_sheets_never_show_the_class_or_prediction(): void
    {
        app(ExpertValidationService::class)->make();
        $researcher = $this->researcher();

        $cards = $this->actingAs($researcher)->get('/research/profiles/cards')->assertOk()->getContent();
        $this->assertStringContainsString('VP-45', $cards);
        $this->assertStringContainsString('From the activity report', $cards);
        foreach (['HIGH', 'MODERATE', 'LOW', 'Random Forest', 'random_forest', 'SCH-A', 'predicted'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $cards, "cards must not contain {$hidden}");
        }

        $csv = $this->actingAs($researcher)->get('/research/profiles/sheet?expert=E2')->assertOk()->streamedContent();
        $lines = array_values(array_filter(explode("\n", trim($csv))));
        $this->assertCount(46, $lines);
        $this->assertStringContainsString('expert_code,profile_code,objectives,outcomes,implementation,sustainability,notes', $lines[0]);
        $this->assertSame('E2,VP-01,,,,,', trim($lines[1]));
        $this->actingAs($researcher)->get('/research/profiles/sheet?expert=E9')->assertNotFound();
    }

    public function test_import_validates_everything_before_saving(): void
    {
        app(ExpertValidationService::class)->make();
        $researcher = $this->researcher();

        $this->actingAs($researcher)->post('/research/profiles/import', ['sheet' => $this->sheet(
            "E1,VP-01,4,4,4,4,\nE1,VP-02,5,4,4,4,\nE7,VP-03,1,1,1,1,\nE1,VP-99,2,2,2,2,\nE1,VP-01,3,3,3,3,\n")])
            ->assertSessionHas('import_errors', fn ($e) => isset($e[3], $e[4], $e[5], $e[6]) && !isset($e[2]));
        $this->assertSame(0, ExpertRating::count());

        $this->actingAs($researcher)->post('/research/profiles/import', ['sheet' => $this->sheet("E1,vp-01,4,4,4,3,good\nE2,VP-01,2,2,3,2,\n")])
            ->assertSessionHas('success');
        $this->assertSame('HIGH', ExpertRating::where('expert_code', 'E1')->value('class'));       // 15 -> HIGH
        $this->assertSame('MODERATE', ExpertRating::where('expert_code', 'E2')->value('class'));   // 9 -> MODERATE
        $this->assertTrue(AuditLog::where('action', 'validation.expert_import')->exists());

        // rebuilding profiles now needs --force
        $this->artisan('ml:make-profiles')->expectsOutputToContain('already been imported')->assertExitCode(1);
        $this->assertSame(2, ExpertRating::count());
    }

    public function test_report_fleiss_kappa_consensus_and_model_comparison(): void
    {
        app(ExpertValidationService::class)->make();
        $scores = ['HIGH' => 15, 'MODERATE' => 10, 'LOW' => 6];
        $rows = '';
        foreach (ValidationProfile::orderBy('profile_code')->get() as $i => $p) {
            foreach (['E1', 'E2', 'E3'] as $e) {
                // E1 and E2 always rate the simulated class; E3 disagrees on every 5th profile
                $class = ($e === 'E3' && $i % 5 === 0) ? ($p->simulated_class === 'LOW' ? 'HIGH' : 'LOW') : $p->simulated_class;
                $t = $scores[$class];
                $parts = [intdiv($t, 4) + ($t % 4 > 0 ? 1 : 0), intdiv($t, 4) + ($t % 4 > 1 ? 1 : 0), intdiv($t, 4) + ($t % 4 > 2 ? 1 : 0), intdiv($t, 4)];
                $rows .= "{$e},{$p->profile_code}," . implode(',', $parts) . ",\n";
            }
        }
        $this->actingAs($this->researcher())->post('/research/profiles/import', ['sheet' => $this->sheet($rows)])->assertSessionHas('success');

        $r = app(ExpertValidationService::class)->report();
        $this->assertSame(45, $r['n_rated']);
        $this->assertSame(45, $r['n_complete']);
        $this->assertSame(['E1', 'E2', 'E3'], $r['experts']);
        $this->assertGreaterThan(0.7, $r['fleiss_kappa']);
        $this->assertLessThan(1.0, $r['fleiss_kappa']);
        // majority (E1+E2) always equals the simulated class
        $this->assertSame(1.0, $r['consensus_vs_simulated']['accuracy']);
        // the model is wrong on 3 of 15 per class in the selection's proportion: compare with a direct computation
        $profiles = ValidationProfile::all();
        $expected = Agreement::metrics($profiles->pluck('simulated_class')->all(),
            $profiles->map(fn ($p) => $p->model_prediction['predicted_class'])->all(), config('ml.classes'));
        $this->assertSame($expected['f1_macro'], $r['model_vs_consensus']['f1_macro']);
        $this->assertSame(45, array_sum(array_map('array_sum', $r['model_vs_consensus']['confusion_matrix'])));

        $this->actingAs($this->researcher())->get('/research/profiles')->assertOk()
            ->assertSee('id="fleiss-kappa"', false)->assertSee('Model vs expert consensus (out-of-sample)');
        $json = $this->actingAs($this->researcher())->get('/research/profiles/report')->assertOk()->streamedContent();
        $this->assertSame(45, json_decode($json, true)['n_rated']);
    }

    public function test_agreement_helpers(): void
    {
        $l = ['A', 'B', 'C'];
        $this->assertSame(1.0, Agreement::cohenKappa(['A', 'B', 'C'], ['A', 'B', 'C'], $l));
        $this->assertSame(1.0, Agreement::fleissKappa([['A', 'A', 'A'], ['B', 'B', 'B'], ['C', 'C', 'C']], $l));
        // Fleiss (1971) style check: two raters, systematic disagreement -> negative
        $this->assertLessThan(0, Agreement::fleissKappa([['A', 'B'], ['B', 'A'], ['A', 'B'], ['B', 'A']], $l));
        $m = Agreement::metrics(['A', 'A', 'B', 'C'], ['A', 'B', 'B', 'C'], $l);
        $this->assertSame(0.75, $m['accuracy']);
        $this->assertSame([[1, 1, 0], [0, 1, 0], [0, 0, 1]], $m['confusion_matrix']);
        $this->assertSame(0.5, $m['per_label']['A']['recall']);
        $consensus = app(ExpertValidationService::class)->consensus(collect([
            (object) ['class' => 'HIGH', 'total_score' => 13], (object) ['class' => 'MODERATE', 'total_score' => 11],
            (object) ['class' => 'LOW', 'total_score' => 6]]));
        $this->assertSame('MODERATE', $consensus);   // no majority -> median total 11
    }

    public function test_access_is_researcher_and_host_it_only(): void
    {
        $this->get('/research/profiles')->assertRedirect();
        $this->actingAs($this->userWithRole('IT'))->get('/research/profiles')->assertOk();
        foreach (['CESO', 'Community', 'User'] as $role) {
            $this->actingAs($this->userWithRole($role))->get('/research/profiles')->assertForbidden();
        }
        $this->seed(PartnerInstitutionSeeder::class);
        $partnerIt = $this->userWithRole('IT', ['partner_institution_id' => PartnerInstitution::value('id')]);
        $this->actingAs($partnerIt)->get('/research/profiles')->assertForbidden();
        $this->actingAs($this->userWithRole('CESO'))->post('/research/profiles')->assertForbidden();
        $this->assertSame(0, ValidationProfile::count());
    }
}
