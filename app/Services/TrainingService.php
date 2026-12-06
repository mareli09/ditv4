<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\MlModel;
use App\Models\MlModelResult;
use App\Models\MlRun;
use App\Models\NlpTopic;
use App\Models\NlpTopicSet;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Export -> ml/train.py -> import results.json (CLAUDE.md §10-11).
 */
class TrainingService
{
    public function __construct(
        private MlService $ml,
        private MlExportService $exporter,
        private LabelingService $labeling,
    ) {
    }

    /**
     * Create a queued run. $synthetic: true = synthetic records only, false = real only.
     * $task: 'classify' (effectiveness classifier) or 'forecast' (early forecast, §23 A3).
     */
    public function createRun(?User $user, bool $synthetic, bool $allowMixed = false, string $task = 'classify'): MlRun
    {
        if ($synthetic && !config('ml.allow_synthetic')) {
            throw new RuntimeException('Synthetic data is disabled (ML_ALLOW_SYNTHETIC=false).');
        }
        if (!in_array($task, ['classify', 'forecast'], true)) {
            throw new RuntimeException("Unknown training task: {$task}");
        }
        $run = MlRun::create([
            'status' => 'queued',
            'task' => $task,
            'triggered_by' => $user?->id,
            'uses_synthetic' => $synthetic,
            'allow_mixed' => $allowMixed,
            'params' => [
                'seed' => config('ml.seed'),
                'k_topics' => config('ml.topics_k'),
                'min_labels_per_class' => config('ml.min_labels_per_class'),
                'enable_xai' => config('ml.enable_xai'),
                'data' => $allowMixed ? 'mixed' : ($synthetic ? 'synthetic' : 'real'),
                'task' => $task,
            ],
        ]);
        AuditLog::record('ml.train.queued', $run, ['data' => $run->params['data'], 'task' => $task]);

        return $run;
    }

    public function execute(MlRun $run): MlRun
    {
        $run->update(['status' => 'running', 'started_at' => now(), 'error' => null]);
        try {
            $selection = $run->allow_mixed ? null : $run->uses_synthetic;
            $activities = $this->exporter->trainingActivities($selection);
            $kappa = $this->labeling->kappa($selection, includePilot: false);
            $inputDir = $this->ml->runDirectory($run->id) . DIRECTORY_SEPARATOR . 'input';
            $summary = $this->exporter->write($inputDir, $activities, true, [
                'rater_kappa' => $kappa['kappa'],
                'k' => config('ml.topics_k'),
                'enable_xai' => (bool) config('ml.enable_xai'),
            ]);
            $run->update([
                'n_samples' => $summary['n'],
                'class_distribution' => $summary['class_distribution'],
                'rater_kappa' => $kappa['kappa'],
                'dataset_sha256' => $summary['dataset_sha256'],
                'uses_synthetic' => $summary['uses_synthetic'],
            ]);

            $outDir = $this->ml->modelDirectory($run->id);
            File::ensureDirectoryExists($outDir, 0750);
            $args = ['--input', $inputDir, '--out', $outDir, '--seed', (string) config('ml.seed'), '--run-id', $run->id,
                     '--min-per-class', (string) config('ml.min_labels_per_class'), '--k', (string) config('ml.topics_k')];
            if ($summary['uses_synthetic'] && !$summary['mixed']) {
                $args[] = '--synthetic';
            }
            if ($run->allow_mixed) {
                $args[] = '--allow-mixed';
            }
            if (!config('ml.enable_xai')) {
                $args[] = '--no-xai';
            }
            if ($run->isForecast()) {
                array_push($args, '--task', 'forecast');
            }

            $result = $this->ml->run('train.py', $args);
            $run->update(['log' => MlService::combinedLog($result)]);
            if (!$result->successful()) {
                $message = trim($result->errorOutput()) ?: 'train.py exited with code ' . $result->exitCode();
                throw new RuntimeException(self::lastLines($message, 6));
            }

            $resultsPath = $outDir . DIRECTORY_SEPARATOR . 'results.json';
            $results = json_decode((string) @file_get_contents($resultsPath), true);
            if (!is_array($results)) {
                throw new RuntimeException('train.py did not write a readable results.json');
            }
            $run->isForecast() ? $this->importForecast($run, $results, $outDir) : $this->import($run, $results, $outDir);
            $run->update(['status' => 'succeeded', 'finished_at' => now()]);
            AuditLog::record('ml.train.succeeded', $run, ['task' => $run->task,
                'best' => $results['selection']['best'] ?? $results['forecast']['selection']['best'] ?? null]);
        } catch (\Throwable $e) {
            $run->update(['status' => 'failed', 'error' => $e->getMessage(), 'finished_at' => now()]);
            AuditLog::record('ml.train.failed', $run, ['error' => mb_substr($e->getMessage(), 0, 500)]);
        }

        return $run->fresh();
    }

    /**
     * Import results.json exactly as written by train.py.
     */
    public function import(MlRun $run, array $results, string $outDir): void
    {
        DB::transaction(function () use ($run, $results, $outDir) {
            $run->modelResults()->delete();
            $selection = $results['selection'] ?? [];
            $ranking = $selection['ranking'] ?? [];
            foreach ($results['models'] ?? [] as $m) {
                $algo = $m['algorithm'];
                $isBest = $algo === ($selection['best'] ?? null);
                MlModelResult::create([
                    'ml_run_id' => $run->id,
                    'algorithm' => $algo,
                    'rank' => array_search($algo, $ranking, true) !== false ? array_search($algo, $ranking, true) + 1 : null,
                    'is_best' => $isBest,
                    'cv_metrics' => collect($m['cv'])->except('fold_f1')->all(),
                    'fold_f1' => $m['cv']['fold_f1'] ?? [],
                    'holdout_metrics' => collect($m['holdout'])->except('confusion_matrix')->all(),
                    'confusion_matrix' => $m['holdout']['confusion_matrix'] ?? null,
                    'best_params' => $m['best_params'] ?? [],
                    'fit_seconds' => $m['fit_seconds'] ?? null,
                    'predict_ms' => $m['predict_ms_per_100'] ?? null,
                    'selection_reason' => $isBest
                        ? implode("\n", $selection['reasons'] ?? [])
                        : ($selection['others'][$algo] ?? null),
                ]);
            }

            $run->update([
                'results' => $results,
                'n_samples' => $results['data']['n'] ?? $run->n_samples,
                'class_distribution' => $results['data']['class_distribution'] ?? $run->class_distribution,
                'feature_list' => $results['data']['feature_list'] ?? null,
                'uses_synthetic' => (bool) ($results['uses_synthetic'] ?? $run->uses_synthetic),
            ]);

            // topics of this run (fitted on training comments); names carry over from the analysis topic set
            $run->topicSet()?->delete();
            if (!empty($results['topics'])) {
                $previous = NlpTopicSet::latestAnalysis()?->topics ?? collect();
                $set = NlpTopicSet::create(['ml_run_id' => $run->id, 'k' => $results['data']['k_topics'] ?? count($results['topics'])]);
                foreach ($results['topics'] as $t) {
                    $match = NlpAnalysisService::bestMatch($t['terms'], $previous);
                    NlpTopic::create([
                        'nlp_topic_set_id' => $set->id, 'topic_index' => $t['index'], 'top_terms' => $t['terms'],
                        'label' => $match?->label, 'concern_category' => $match?->concern_category,
                    ]);
                }
            }

            $this->registerModel($run, $outDir, $selection['best'] ?? 'unknown', 'classify');
        });
    }

    /**
     * Import an early-forecast run (results.json with a "forecast" section, §23 A3). The four models and the two
     * baselines stay in results.json; the deployed artifact becomes an ml_models row with task = forecast.
     */
    public function importForecast(MlRun $run, array $results, string $outDir): void
    {
        if (($results['task'] ?? null) !== 'forecast' || empty($results['forecast']['models'])) {
            throw new RuntimeException('results.json is not an early-forecast result.');
        }
        DB::transaction(function () use ($run, $results, $outDir) {
            $run->update([
                'results' => $results,
                'n_samples' => $results['data']['n'] ?? $run->n_samples,
                'class_distribution' => $results['data']['class_distribution'] ?? $run->class_distribution,
                'feature_list' => $results['forecast']['feature_list'] ?? null,
                'uses_synthetic' => (bool) ($results['uses_synthetic'] ?? $run->uses_synthetic),
            ]);
            $this->registerModel($run, $outDir, $results['forecast']['selection']['best'] ?? 'unknown', 'forecast');
        });
    }

    private function registerModel(MlRun $run, string $outDir, string $best, string $task): void
    {
        $modelPath = $outDir . DIRECTORY_SEPARATOR . 'model.joblib';
        $metaPath = $outDir . DIRECTORY_SEPARATOR . 'meta.json';
        if (!File::exists($modelPath) || !File::exists($metaPath)) {
            return;
        }
        $meta = json_decode(File::get($metaPath), true) ?: [];
        if (($meta['task'] ?? 'classify') !== $task) {
            throw new RuntimeException("meta.json describes a '" . ($meta['task'] ?? 'classify') . "' model, expected '{$task}'.");
        }
        MlModel::create([
            'ml_run_id' => $run->id,
            'task' => $task,
            'algorithm' => $meta['algorithm'] ?? $best,
            'version' => $meta['version'] ?? '1',
            'artifact_path' => 'ml/models/' . $run->id,
            'artifact_sha256' => hash_file('sha256', $modelPath),
            'metadata' => $meta,
            'is_active' => false,
        ]);
    }

    public function activate(MlModel $model, User $user): void
    {
        $dir = storage_path('app/' . $model->artifact_path);
        if (!$this->ml->isInsideModelsRoot($dir) || !File::exists($dir . '/model.joblib')) {
            throw new RuntimeException('Model artifact not found in storage/app/ml/models.');
        }
        if (!hash_equals($model->artifact_sha256, hash_file('sha256', $dir . '/model.joblib'))) {
            throw new RuntimeException('Model artifact integrity check failed (SHA-256 mismatch).');
        }
        DB::transaction(function () use ($model, $user) {
            // one active model per task (classify | forecast)
            MlModel::where('task', $model->task)->where('is_active', true)->update(['is_active' => false]);
            $model->update(['is_active' => true, 'activated_by' => $user->id, 'activated_at' => now()]);
        });
        AuditLog::record('ml.model.activate', $model, ['algorithm' => $model->algorithm, 'run' => $model->ml_run_id]);
    }

    public function deleteRun(MlRun $run): void
    {
        if ($run->models()->where('is_active', true)->exists()) {
            throw new RuntimeException('This run holds the active model. Activate another model first.');
        }
        if (\App\Models\MlForecast::withoutGlobalScopes()->whereIn('ml_model_id', $run->models()->pluck('id'))->exists()) {
            throw new RuntimeException('This run made locked early forecasts; it is kept for the pilot record (forecasts are immutable).');
        }
        File::deleteDirectory($this->ml->runDirectory($run->id));
        File::deleteDirectory($this->ml->modelDirectory($run->id));
        AuditLog::record('ml.run.delete', $run);
        $run->delete();
    }

    private static function lastLines(string $text, int $n): string
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $text))));

        return implode("\n", array_slice($lines, -$n));
    }
}
