<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\ActivityLabel;
use App\Models\ActivityLabelRating;
use App\Models\AuditLog;
use App\Models\MlForecast;
use App\Models\MlModel;
use App\Models\MlPrediction;
use App\Models\MlRun;
use App\Models\PartnerInstitution;
use App\Services\MlService;
use App\Services\PilotValidationService;
use Database\Seeders\PartnerInstitutionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\TestCase;

/**
 * Phase 2 B1: external validation report on the pilot (CLAUDE.md §23 B1).
 * predict.py is faked; evaluate_pilot.py runs for real (skipped when the ML venv is missing).
 */
class PilotValidationTest extends TestCase
{
    use RefreshDatabase;

    private array $modelDirs = [];
    private array $predictedCodes = [];
    private ?string $latestBackup = null;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->seed(PartnerInstitutionSeeder::class);
        $latest = app(PilotValidationService::class)->latestPath();
        if (File::exists($latest)) {
            $this->latestBackup = File::get($latest);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->modelDirs as $d) {
            File::deleteDirectory($d);
        }
        $latest = app(PilotValidationService::class)->latestPath();
        $this->latestBackup !== null ? File::put($latest, $this->latestBackup) : File::delete($latest);
        parent::tearDown();
    }

    private function model(string $task, array $distribution): MlModel
    {
        $run = MlRun::create(['status' => 'succeeded', 'task' => $task, 'uses_synthetic' => true, 'finished_at' => now(),
            'class_distribution' => $distribution]);
        $dir = storage_path('app/ml/models/' . $run->id);
        $this->modelDirs[] = $dir;
        File::ensureDirectoryExists($dir);
        File::put($dir . '/model.joblib', 'fake-' . $task . '-' . $run->id);

        return MlModel::create(['ml_run_id' => $run->id, 'task' => $task, 'algorithm' => 'random_forest', 'version' => '1-' . $task,
            'artifact_path' => 'ml/models/' . $run->id, 'artifact_sha256' => hash_file('sha256', $dir . '/model.joblib'),
            'metadata' => [], 'is_active' => true, 'activated_at' => now()]);
    }

    private function fakePython(): void
    {
        $python = app(MlService::class)->pythonBinary();
        if (!File::exists($python)) {
            $this->markTestSkipped('ML virtual environment not installed.');
        }
        Process::fake(function (PendingProcess $process) use ($python) {
            $cmd = $process->command;
            $arg = fn (string $flag) => $cmd[array_search($flag, $cmd, true) + 1];
            if ($cmd[1] === 'predict.py') {
                $rows = array_map('str_getcsv', file($arg('--input') . '/activities.csv', FILE_IGNORE_NEW_LINES));
                $header = array_shift($rows);
                $col = array_search('activity_code', $header, true);
                $predictions = [];
                foreach ($rows as $r) {
                    $this->predictedCodes[] = $r[$col];
                    $predictions[] = ['activity_code' => $r[$col], 'predicted_class' => 'HIGH',
                        'probabilities' => ['HIGH' => 0.6, 'MODERATE' => 0.3, 'LOW' => 0.1]];
                }
                File::put($arg('--out'), json_encode(['predictions' => $predictions]));

                return Process::result(output: 'ok');
            }
            // evaluate_pilot.py: run the real script
            $real = new SymfonyProcess([$python, ...array_slice($cmd, 1)], base_path('ml'));
            $real->setTimeout(120)->run();

            return Process::result($real->getOutput(), $real->getErrorOutput(), $real->getExitCode());
        });
    }

    /** 16 completed, labeled pilot activities (8 per institution) + activities that must be excluded. */
    private function pilotFixture(MlModel $classifier, MlModel $forecast): array
    {
        $r1 = $this->userWithRole('CESO');
        $r2 = $this->userWithRole('CESO');
        $classes = ['HIGH', 'MODERATE', 'LOW'];
        $ids = [];
        foreach (PartnerInstitution::orderBy('code')->take(2)->get() as $k => $inst) {
            for ($i = 0; $i < 8; $i++) {
                $a = Activity::factory()->create(['partner_institution_id' => $inst->id, 'institution_code' => $inst->code,
                    'data_source' => 'pilot', 'program_type' => $i % 2 ? 'Health' : 'Literacy',
                    'start_date' => now()->subDays(20), 'end_date' => now()->subDays(20)]);
                $class = $classes[$i % 3];
                $other = $i === 0 ? $classes[($i + 1) % 3] : $class;   // one disagreement per institution
                ActivityLabelRating::create(['activity_id' => $a->id, 'rater_id' => $r1->id, 'criteria' => [], 'total_score' => 12, 'class' => $class]);
                ActivityLabelRating::create(['activity_id' => $a->id, 'rater_id' => $r2->id, 'criteria' => [], 'total_score' => 12, 'class' => $other]);
                ActivityLabel::create(['activity_id' => $a->id, 'final_class' => $class, 'method' => $class === $other ? 'agreement' : 'consensus',
                    'rubric_version' => 'v1']);
                if ($i < 4) {   // already predicted by the active classifier: correct
                    MlPrediction::create(['activity_id' => $a->id, 'ml_model_id' => $classifier->id, 'predicted_class' => $class,
                        'probabilities' => ['HIGH' => 0.4, 'MODERATE' => 0.3, 'LOW' => 0.3]]);
                }
                if ($i < 5) {
                    MlForecast::create(['activity_id' => $a->id, 'ml_model_id' => $forecast->id, 'status' => 'locked',
                        'predicted_class' => 'MODERATE', 'probabilities' => [], 'features_snapshot' => [], 'features_sha256' => str_repeat('a', 64)]);
                } elseif ($i === 5) {
                    MlForecast::create(['activity_id' => $a->id, 'ml_model_id' => null, 'status' => 'missed']);
                }
                $ids[] = $a->id;
            }
        }
        $phei = PartnerInstitution::first();
        // excluded: completed but unlabeled; labeled but not yet completed; labeled non-pilot
        Activity::factory()->create(['partner_institution_id' => $phei->id, 'data_source' => 'pilot', 'end_date' => now()->subDays(3), 'start_date' => now()->subDays(3)]);
        $future = Activity::factory()->create(['partner_institution_id' => $phei->id, 'data_source' => 'pilot', 'start_date' => now()->addDays(3), 'end_date' => now()->addDays(3)]);
        ActivityLabel::create(['activity_id' => $future->id, 'final_class' => 'LOW', 'method' => 'agreement', 'rubric_version' => 'v1']);
        $host = Activity::factory()->create(['data_source' => 'system']);
        ActivityLabel::create(['activity_id' => $host->id, 'final_class' => 'LOW', 'method' => 'agreement', 'rubric_version' => 'v1']);

        return $ids;
    }

    public function test_evaluation_predicts_missing_pilot_activities_and_reports_metrics_with_cis(): void
    {
        $this->fakePython();
        $classifier = $this->model('classify', ['HIGH' => 50, 'MODERATE' => 300, 'LOW' => 40]);
        $forecast = $this->model('forecast', ['HIGH' => 300, 'MODERATE' => 50, 'LOW' => 40]);
        $ids = $this->pilotFixture($classifier, $forecast);

        $this->artisan('ml:evaluate-pilot')->expectsOutputToContain('Evaluated 16 pilot activities (8 newly classified)')->assertExitCode(0);

        // only the 8 labeled pilot activities without a prediction were sent to predict.py
        sort($this->predictedCodes);
        $expected = [];
        foreach ($ids as $n => $id) {
            if ($n % 8 >= 4) {
                $expected[] = 'A' . $id;
            }
        }
        sort($expected);
        $this->assertSame($expected, $this->predictedCodes);

        $r = app(PilotValidationService::class)->latest();
        $this->assertSame(16, $r['counts']['n']);
        $this->assertSame(['PHEI-1' => 8, 'PHEI-2' => 8], $r['counts']['by_institution']);
        $this->assertSame(['Health' => 8, 'Literacy' => 8], $r['counts']['program_type']);
        $this->assertSame(10, $r['counts']['forecast_locked']);
        $this->assertSame(2, $r['counts']['forecast_missed']);
        $this->assertSame(2000, $r['n_boot']);

        $clf = $r['classifier'];
        $this->assertSame(16, $clf['n']);
        $this->assertSame(16, array_sum(array_map('array_sum', $clf['confusion_matrix'])));
        $this->assertSame('MODERATE', $clf['baseline']['class']);           // majority of the classifier's training data
        $this->assertSame('training data', $clf['baseline']['source']);
        $this->assertCount(2, $clf['ci95']['f1_macro']);
        $this->assertSame(10, $r['forecast']['n']);
        $this->assertSame('HIGH', $r['forecast']['baseline']['class']);
        $this->assertSame(['PHEI-1', 'PHEI-2'], array_keys($r['rater_agreement']['by_institution']));
        $this->assertSame(16, $r['rater_agreement']['overall']['n']);
        $this->assertLessThan(1, $r['rater_agreement']['overall']['kappa']);
        $this->assertSame($classifier->id, $r['models']['classifier']['id']);
        // 16 activities pass the minimum (15); only 10 forecasts do not
        $this->assertCount(1, $r['warnings']);
        $this->assertStringStartsWith('Forecast: only 10 activities', $r['warnings'][0]);
        $this->assertTrue(AuditLog::where('action', 'ml.evaluate_pilot')->exists());

        // second run predicts nothing new
        $this->predictedCodes = [];
        app(PilotValidationService::class)->run();
        $this->assertSame([], $this->predictedCodes);

        $researcher = $this->userWithRole('Researcher');
        $this->actingAs($researcher)->get('/research/pilot/validation')->assertOk()
            ->assertSee('id="validation-classifier"', false)->assertSee('id="rater-agreement"', false)
            ->assertSee('Decision support only');
        $json = json_decode($this->actingAs($researcher)->get('/research/pilot/validation/download?format=json')->streamedContent(), true);
        $this->assertSame(16, $json['counts']['n']);
        $csv = $this->actingAs($researcher)->get('/research/pilot/validation/download?format=csv')->streamedContent();
        $this->assertStringContainsString('"Classifier vs consensus",16,', $csv);
        $this->assertStringContainsString('"Early forecast vs consensus",10,', $csv);
        $this->assertStringContainsString('PHEI-2,8,', $csv);
    }

    public function test_small_pilot_is_flagged_descriptive_only(): void
    {
        $this->fakePython();
        config(['ml.pilot_min_activities' => 30]);
        $classifier = $this->model('classify', ['HIGH' => 5, 'MODERATE' => 3, 'LOW' => 2]);
        $this->pilotFixture($classifier, $this->model('forecast', ['HIGH' => 1]));
        $r = app(PilotValidationService::class)->run();
        $this->assertStringContainsString('descriptive only', $r['warnings'][0]);
        $this->actingAs($this->userWithRole('IT'))->get('/research/pilot/validation')->assertOk()->assertSee('descriptive only');
    }

    public function test_no_labeled_pilot_activities_gives_a_clear_message(): void
    {
        $researcher = $this->userWithRole('Researcher');
        $this->actingAs($researcher)->get('/research/pilot/validation')->assertOk()->assertSee('No evaluation yet');
        $this->actingAs($researcher)->post('/research/pilot/validation')
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'No completed pilot activities with a final label'));
        $this->artisan('ml:evaluate-pilot')->assertExitCode(1);
    }

    public function test_access_is_researcher_and_host_it_only(): void
    {
        $this->actingAs($this->userWithRole('IT'))->get('/research/pilot/validation')->assertOk();
        foreach (['CESO', 'Community', 'User'] as $role) {
            $this->actingAs($this->userWithRole($role))->get('/research/pilot/validation')->assertForbidden();
        }
        $partner = $this->userWithRole('CESO', ['partner_institution_id' => PartnerInstitution::value('id')]);
        $this->actingAs($partner)->get('/research/pilot/validation')->assertForbidden();
        $this->actingAs($partner)->post('/research/pilot/validation')->assertForbidden();
    }
}
