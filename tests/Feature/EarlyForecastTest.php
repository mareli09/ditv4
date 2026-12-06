<?php

namespace Tests\Feature;

use App\Jobs\CreateForecastJob;
use App\Models\Activity;
use App\Models\AuditLog;
use App\Models\MlForecast;
use App\Models\MlModel;
use App\Models\MlRun;
use App\Models\PartnerInstitution;
use App\Models\Project;
use App\Services\ForecastService;
use App\Services\MlExportService;
use Database\Seeders\PartnerInstitutionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * Phase 2 A3: early forecast locked at pilot registration (CLAUDE.md §23 A3, rule 8).
 */
class EarlyForecastTest extends TestCase
{
    use RefreshDatabase;

    private PartnerInstitution $phei1;
    private Project $program;
    private ?string $modelDir = null;
    /** activity codes in the activities.csv passed to predict.py, per call */
    private array $exportedCodes = [];
    private array $commands = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['ml.pilot_blind' => true, 'ml.pilot_mode' => true]);
        $this->seed(PartnerInstitutionSeeder::class);
        $this->phei1 = PartnerInstitution::where('code', 'PHEI-1')->first();
        $this->program = Project::factory()->create(['partner_institution_id' => $this->phei1->id]);
    }

    protected function tearDown(): void
    {
        if ($this->modelDir) {
            File::deleteDirectory($this->modelDir);
        }
        parent::tearDown();
    }

    private function forecastModel(bool $active = true): MlModel
    {
        $run = MlRun::create(['status' => 'succeeded', 'task' => 'forecast', 'uses_synthetic' => true, 'finished_at' => now()]);
        $this->modelDir = storage_path('app/ml/models/' . $run->id);
        File::ensureDirectoryExists($this->modelDir);
        File::put($this->modelDir . '/model.joblib', 'fake-forecast-model-' . $run->id);

        return MlModel::create(['ml_run_id' => $run->id, 'task' => 'forecast', 'algorithm' => 'svm', 'version' => '1-forecast',
            'artifact_path' => 'ml/models/' . $run->id, 'artifact_sha256' => hash_file('sha256', $this->modelDir . '/model.joblib'),
            'metadata' => ['task' => 'forecast'], 'is_active' => $active]);
    }

    private function pilot(array $attributes = []): Activity
    {
        return Activity::factory()->create(array_merge([
            'project_id' => $this->program->id, 'partner_institution_id' => $this->phei1->id, 'institution_code' => 'PHEI-1',
            'data_source' => 'pilot', 'registered_at' => now(),
            'start_date' => now()->addDays(5), 'end_date' => now()->addDays(5),
        ], $attributes));
    }

    private function earlierRun(array $attributes = []): Activity
    {
        return Activity::factory()->create(array_merge([
            'project_id' => $this->program->id, 'partner_institution_id' => $this->phei1->id, 'institution_code' => 'PHEI-1',
            'start_date' => now()->subMonths(3), 'end_date' => now()->subMonths(3),
        ], $attributes));
    }

    private function fakePredict(string $class = 'MODERATE'): void
    {
        Process::fake(function (PendingProcess $process) use ($class) {
            $cmd = $process->command;
            $this->commands[] = $cmd;
            $arg = fn (string $flag) => $cmd[array_search($flag, $cmd, true) + 1];
            $rows = array_map('str_getcsv', file($arg('--input') . '/activities.csv', FILE_IGNORE_NEW_LINES));
            $header = array_shift($rows);
            $codeCol = array_search('activity_code', $header, true);
            $targetCol = array_search('is_target', $header, true);
            $this->exportedCodes[] = array_map(fn ($r) => $r[$codeCol], $rows);
            $predictions = [];
            foreach ($rows as $r) {
                if ((string) $r[$targetCol] === '1') {
                    $predictions[] = ['activity_code' => $r[$codeCol], 'predicted_class' => $class,
                        'probabilities' => ['HIGH' => 0.3, 'MODERATE' => 0.5, 'LOW' => 0.2],
                        'features' => ['program_type' => 'Health', 'n_prev_runs' => count($rows) - 1, 'log_target' => 3.71]];
                }
            }
            File::put($arg('--out'), json_encode(['task' => 'forecast', 'predictions' => $predictions]));

            return Process::result(output: 'ok');
        });
    }

    public function test_forecast_is_locked_with_a_snapshot_hash_using_only_earlier_runs(): void
    {
        $model = $this->forecastModel();
        $earlier = $this->earlierRun();
        $otherProgram = $this->earlierRun(['project_id' => Project::factory()->create(['partner_institution_id' => $this->phei1->id])->id]);
        $otherSchool = $this->earlierRun(['institution_code' => 'SCH-A', 'partner_institution_id' => null]);
        $notYetHeld = $this->earlierRun(['start_date' => now()->addDays(2), 'end_date' => now()->addDays(2)]);
        $target = $this->pilot();
        $this->fakePredict('LOW');

        $forecast = app(ForecastService::class)->lock($target);

        $this->assertSame('locked', $forecast->status);
        $this->assertSame('LOW', $forecast->predicted_class);
        $this->assertSame($model->id, $forecast->ml_model_id);
        $this->assertSame(MlForecast::hashSnapshot($forecast->features_snapshot), $forecast->features_sha256);
        $this->assertEqualsCanonicalizing([MlExportService::exportCode($earlier), MlExportService::exportCode($target)], $this->exportedCodes[0]);
        $this->assertNotContains(MlExportService::exportCode($otherProgram), $this->exportedCodes[0]);
        $this->assertNotContains(MlExportService::exportCode($otherSchool), $this->exportedCodes[0]);
        $this->assertNotContains(MlExportService::exportCode($notYetHeld), $this->exportedCodes[0]);
        $cmd = $this->commands[0];
        $this->assertContains('predict.py', $cmd);
        $this->assertSame('forecast', $cmd[array_search('--task', $cmd, true) + 1]);
        $this->assertSame($model->artifact_sha256, $cmd[array_search('--expected-sha256', $cmd, true) + 1]);
        $this->assertTrue(AuditLog::where('action', 'forecast.lock')->where('subject_id', $forecast->id)->exists());
    }

    public function test_a_locked_forecast_is_never_regenerated_even_when_history_changes(): void
    {
        $this->forecastModel();
        $this->earlierRun();
        $target = $this->pilot();
        $this->fakePredict();
        $first = app(ForecastService::class)->lock($target);

        $this->earlierRun(['start_date' => now()->subMonth(), 'end_date' => now()->subMonth()]); // new history arrives later
        $again = app(ForecastService::class)->lock($target);

        $this->assertSame($first->id, $again->id);
        $this->assertSame($first->features_sha256, $again->features_sha256);
        $this->assertCount(1, $this->commands, 'predict.py must not run again for a locked forecast');
        $this->assertSame(1, MlForecast::withoutGlobalScopes()->where('activity_id', $target->id)->count());
    }

    public function test_update_and_delete_of_a_forecast_are_refused_and_audit_logged(): void
    {
        $this->forecastModel();
        $target = $this->pilot();
        $this->fakePredict('HIGH');
        $forecast = app(ForecastService::class)->lock($target);

        try {
            $forecast->update(['predicted_class' => 'LOW']);
            $this->fail('update was not refused');
        } catch (\LogicException) {
        }
        try {
            $forecast->delete();
            $this->fail('delete was not refused');
        } catch (\LogicException) {
        }
        try {
            MlForecast::query()->where('id', $forecast->id)->update(['predicted_class' => 'LOW']);
            $this->fail('mass update was not refused');
        } catch (\LogicException) {
        }
        try {
            MlForecast::query()->where('id', $forecast->id)->delete();
            $this->fail('mass delete was not refused');
        } catch (\LogicException) {
        }

        $this->assertSame('HIGH', MlForecast::withoutGlobalScopes()->find($forecast->id)->predicted_class);
        foreach (['forecast.update.refused', 'forecast.delete.refused', 'forecast.mass_update.refused', 'forecast.mass_delete.refused'] as $action) {
            $this->assertTrue(AuditLog::where('action', $action)->exists(), "missing audit {$action}");
        }
    }

    public function test_forecast_is_recorded_as_missed_once_the_activity_has_started(): void
    {
        $this->forecastModel();
        $target = $this->pilot(['start_date' => now()->subDay(), 'end_date' => now()->addDay()]);
        $this->fakePredict();

        $forecast = app(ForecastService::class)->lock($target);

        $this->assertSame('missed', $forecast->status);
        $this->assertNull($forecast->predicted_class);
        $this->assertCount(0, $this->commands);
        $this->assertTrue(AuditLog::where('action', 'forecast.missed')->exists());
    }

    public function test_no_active_forecast_model_means_no_forecast_and_the_job_retries(): void
    {
        $this->forecastModel(active: false);
        $target = $this->pilot();
        $this->fakePredict();

        try {
            app(ForecastService::class)->lock($target);
            $this->fail('lock without an active model must throw');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('No active early-forecast model', $e->getMessage());
        }
        $this->assertSame(0, MlForecast::withoutGlobalScopes()->count());

        $job = (new CreateForecastJob($target->id))->withFakeQueueInteractions();
        $job->handle(app(ForecastService::class));
        $job->assertReleased(CreateForecastJob::BACKOFF[0]);
        $this->assertSame(0, MlForecast::withoutGlobalScopes()->count());
        $this->assertTrue($job->retryUntil()->equalTo(app(ForecastService::class)->startsAt($target)));
    }

    public function test_tampered_model_artifact_is_refused(): void
    {
        $this->forecastModel();
        File::put($this->modelDir . '/model.joblib', 'tampered');
        $this->fakePredict();

        $this->expectExceptionMessage('SHA-256 mismatch');
        app(ForecastService::class)->lock($this->pilot());
    }

    public function test_forecast_model_never_replaces_the_active_classifier(): void
    {
        $classifierRun = MlRun::create(['status' => 'succeeded', 'task' => 'classify', 'uses_synthetic' => true]);
        $classifier = MlModel::create(['ml_run_id' => $classifierRun->id, 'task' => 'classify', 'algorithm' => 'random_forest',
            'version' => '1', 'artifact_path' => 'ml/models/x', 'artifact_sha256' => str_repeat('a', 64), 'is_active' => true]);
        $forecast = $this->forecastModel();

        $this->assertSame($classifier->id, MlModel::active()->id);
        $this->assertSame($forecast->id, MlModel::active('forecast')->id);
    }

    public function test_blinding_hides_the_forecast_from_ceso_but_not_from_researcher(): void
    {
        $this->forecastModel();
        $target = $this->pilot(['title' => 'Blinded pilot workshop']);
        $this->fakePredict('LOW');
        app(ForecastService::class)->lock($target);

        $this->actingAs($this->userWithRole('CESO'))->get("/ceso/activities/{$target->id}")->assertOk()
            ->assertSee('Blinded during the pilot')->assertDontSee('Forecast class (locked');
        $this->actingAs($this->userWithRole('CESO', ['partner_institution_id' => $this->phei1->id]))
            ->get("/ceso/activities/{$target->id}")->assertOk()->assertDontSee('Forecast class (locked');
        $this->actingAs($this->userWithRole('Researcher'))->get("/ceso/activities/{$target->id}")->assertOk()
            ->assertSee('Forecast class (locked')->assertSee(config('ml.disclaimer'))->assertDontSee('Blinded during the pilot');

        config(['ml.pilot_blind' => false]);
        $this->actingAs($this->userWithRole('CESO'))->get("/ceso/activities/{$target->id}")->assertOk()->assertSee('Forecast class (locked');
    }

    public function test_ml_results_page_shows_the_early_forecast_beside_both_baselines(): void
    {
        $model = fn (string $algo, float $f1) => ['algorithm' => $algo,
            'cv' => ['f1_macro' => [$f1, 0.04], 'accuracy' => [0.4, 0.03], 'recall_per_class' => ['LOW' => [0.3, 0.1]]],
            'holdout' => ['f1_macro' => $f1, 'accuracy' => 0.41]];
        $baseline = fn (string $name, float $f1) => ['name' => $name, 'description' => 'desc ' . $name,
            'cv' => ['f1_macro' => [$f1, 0.01], 'accuracy' => [0.46, 0.01], 'recall_per_class' => ['LOW' => [0.0, 0.0]]],
            'holdout' => ['f1_macro' => $f1, 'accuracy' => 0.46]];
        MlRun::create(['status' => 'succeeded', 'task' => 'forecast', 'uses_synthetic' => true, 'finished_at' => now(), 'n_samples' => 520,
            'results' => ['task' => 'forecast', 'warnings' => ['The early forecast is close to a baseline'], 'forecast' => [
                'label' => config('ml.forecast_label'), 'feature_list' => ['program_type', 'n_prev_runs'],
                'models' => [$model('svm', 0.364), $model('random_forest', 0.347), $model('naive_bayes', 0.324), $model('knn', 0.326)],
                'baselines' => [$baseline('majority', 0.212), $baseline('stratified_random', 0.347)],
                'stats' => ['friedman' => ['statistic' => 15.6, 'p' => 0.0014]],
                'selection' => ['best' => 'svm', 'rule_applied' => 'tie_low_recall', 'reasons' => ['Forecast reason computed']],
            ]]]);

        $this->actingAs($this->userWithRole('Researcher'))->get('/ceso/ml')->assertOk()
            ->assertSee(config('ml.forecast_label'))
            ->assertSee('Baseline: majority class')->assertSee('Baseline: stratified random')
            ->assertSee('0.364')->assertSee('0.212')
            ->assertSee('Forecast reason computed')->assertSee('close to a baseline')
            ->assertSee(config('ml.synthetic_banner'));
    }

    public function test_partner_users_cannot_open_ml_results_or_train(): void
    {
        $partner = $this->userWithRole('CESO', ['partner_institution_id' => $this->phei1->id]);
        $this->actingAs($partner)->get('/ceso/ml')->assertForbidden();
        $this->actingAs($partner)->post('/it/ml/train', ['data' => 'synthetic', 'task' => 'forecast'])->assertForbidden();
    }

    public function test_train_rejects_an_unknown_task(): void
    {
        $this->actingAs($this->userWithRole('IT'))->post('/it/ml/train', ['data' => 'synthetic', 'task' => 'bogus'])
            ->assertSessionHasErrors('task');
    }
}
