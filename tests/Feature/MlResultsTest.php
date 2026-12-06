<?php

namespace Tests\Feature;

use App\Models\MlModel;
use App\Models\MlModelResult;
use App\Models\MlRun;
use App\Services\TrainingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class MlResultsTest extends TestCase
{
    use RefreshDatabase;

    private function importFixtureRun(array $overrides = []): MlRun
    {
        $results = array_replace_recursive(json_decode(File::get(base_path('tests/Fixtures/results.json')), true), $overrides);
        $run = MlRun::create(['status' => 'running', 'uses_synthetic' => true]);
        app(TrainingService::class)->import($run, $results, storage_path('framework/testing/no-model-' . $run->id));
        $run->update(['status' => 'succeeded', 'finished_at' => now()]);

        return $run->fresh();
    }

    public function test_results_json_is_imported_into_model_results(): void
    {
        $run = $this->importFixtureRun();
        $results = $run->results;

        $this->assertSame(4, $run->modelResults()->count());
        $best = MlModelResult::where('ml_run_id', $run->id)->where('is_best', true)->sole();
        $this->assertSame($results['selection']['best'], $best->algorithm);
        $this->assertSame(1, $best->rank);
        foreach ($run->modelResults as $m) {
            $this->assertSame($results['data']['n_holdout'], array_sum(array_map('array_sum', $m->confusion_matrix)));
        }
        $this->assertSame(count($results['topics']), $run->topicSet->topics()->count());
    }

    public function test_dashboard_shows_all_models_computed_reasons_and_banners(): void
    {
        $run = $this->importFixtureRun();
        $reasons = $run->results['selection']['reasons'];

        $response = $this->actingAs($this->userWithRole('CESO'))->get('/ceso/ml')->assertOk();
        foreach (config('ml.algorithms') as $name) {
            $response->assertSee($name);
        }
        $response->assertSee($reasons[0])
            ->assertSee(config('ml.synthetic_banner'))
            ->assertSee(config('ml.disclaimer'))
            ->assertSee('Friedman')
            ->assertSee('Ablation')
            ->assertSee('Learning curve')
            ->assertSee('Leave-one-institution-out')
            ->assertSee('Explainability (optional)');
    }

    public function test_reasons_follow_the_data_not_a_hard_coded_model(): void
    {
        // pretend KNN won: the dashboard must show what results.json says
        $run = $this->importFixtureRun(['selection' => ['best' => 'knn', 'ranking' => ['knn', 'random_forest', 'svm', 'naive_bayes'],
            'reasons' => ['Highest mean macro-F1 across 25 cross-validation folds: 0.99 ± 0.01 (runner-up Random Forest: 0.70).']]]);
        $this->assertSame('knn', MlModelResult::where('ml_run_id', $run->id)->where('is_best', true)->value('algorithm'));
        $this->actingAs($this->userWithRole('CESO'))->get('/ceso/ml')->assertOk()->assertSee('0.99 ± 0.01');
    }

    public function test_leakage_warning_is_displayed(): void
    {
        $this->importFixtureRun(['warnings' => ['possible leakage: Random Forest holdout macro-F1 is 0.990 (> 0.97).']]);
        $this->actingAs($this->userWithRole('IT'))->get('/ceso/ml')->assertOk()->assertSee('possible leakage');
    }

    public function test_downloads(): void
    {
        $run = $this->importFixtureRun();
        $ceso = $this->userWithRole('CESO');
        $json = $this->actingAs($ceso)->get("/ceso/ml/runs/{$run->id}/download?type=json")->assertOk();
        $this->assertStringContainsString('"selection"', $json->streamedContent());
        $csv = $this->actingAs($ceso)->get("/ceso/ml/runs/{$run->id}/download?type=csv")->assertOk();
        $this->assertSame(5, count(array_filter(explode("\n", $csv->streamedContent()))));
    }

    public function test_activation_refuses_a_tampered_artifact(): void
    {
        $run = MlRun::create(['status' => 'succeeded']);
        $dir = storage_path('app/ml/models/' . $run->id);
        File::ensureDirectoryExists($dir);
        File::put($dir . '/model.joblib', 'model-bytes');
        $model = MlModel::create(['ml_run_id' => $run->id, 'algorithm' => 'svm', 'version' => '1',
            'artifact_path' => 'ml/models/' . $run->id, 'artifact_sha256' => hash('sha256', 'other-bytes')]);
        $it = $this->userWithRole('IT');

        $this->actingAs($it)->post("/it/ml/models/{$model->id}/activate")->assertSessionHasErrors();
        $this->assertFalse($model->fresh()->is_active);

        $model->update(['artifact_sha256' => hash('sha256', 'model-bytes')]);
        $this->actingAs($it)->post("/it/ml/models/{$model->id}/activate")->assertSessionHasNoErrors();
        $this->assertTrue($model->fresh()->is_active);
        File::deleteDirectory($dir);
    }
}
