<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\MlModel;
use App\Models\MlPrediction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Classifies completed activities with the active model via ml/predict.py (CLAUDE.md §12).
 */
class PredictionService
{
    public function __construct(private MlService $ml, private MlExportService $exporter)
    {
    }

    public function predict(bool $includeLabeled = false): array
    {
        $model = MlModel::active();
        if (!$model) {
            throw new RuntimeException('No active model — ask IT to train and activate one.');
        }
        $activities = $this->exporter->predictionActivities($includeLabeled);
        $count = $this->predictActivities($activities, $model);
        AuditLog::record('ml.predict', $model, ['predicted' => $count, 'include_labeled' => $includeLabeled]);

        return ['predicted' => $count, 'model' => $model->algorithm];
    }

    /**
     * Classify the given activities with $model and store one ml_predictions row each. Returns the number stored.
     * The export uses research-eligible feedback only (rule 9), as for every other export.
     */
    public function predictActivities(Collection $activities, MlModel $model): int
    {
        $modelDir = storage_path('app/' . $model->artifact_path);
        if (!$this->ml->isInsideModelsRoot($modelDir)) {
            throw new RuntimeException('Model artifacts may only be loaded from storage/app/ml/models.');
        }
        $artifact = $modelDir . DIRECTORY_SEPARATOR . 'model.joblib';
        if (!File::exists($artifact) || !hash_equals($model->artifact_sha256, hash_file('sha256', $artifact))) {
            throw new RuntimeException('Model artifact integrity check failed (SHA-256 mismatch); prediction refused.');
        }

        if ($activities->isEmpty()) {
            return 0;
        }

        $dir = $this->ml->storageRoot('predictions/' . Str::uuid());
        $inputDir = $dir . DIRECTORY_SEPARATOR . 'input';
        $this->exporter->write($inputDir, $activities, false);
        $out = $dir . DIRECTORY_SEPARATOR . 'predictions.json';
        $args = ['--model', $modelDir, '--input', $inputDir, '--out', $out, '--expected-sha256', $model->artifact_sha256];
        if (config('ml.enable_xai')) {
            $args[] = '--xai';
        }
        $result = $this->ml->run('predict.py', $args);
        if (!$result->successful()) {
            File::deleteDirectory($dir);
            throw new RuntimeException('Prediction failed: ' . trim($result->errorOutput() ?: $result->output()));
        }
        $payload = json_decode((string) File::get($out), true);
        File::deleteDirectory($dir);

        return DB::transaction(function () use ($payload, $model) {
            $n = 0;
            foreach ($payload['predictions'] ?? [] as $p) {
                $activityId = MlExportService::activityIdFromCode($p['activity_code']);
                if (!$activityId || !in_array($p['predicted_class'], config('ml.classes'), true)) {
                    continue;
                }
                MlPrediction::create([
                    'activity_id' => $activityId,
                    'ml_model_id' => $model->id,
                    'predicted_class' => $p['predicted_class'],
                    'probabilities' => $p['probabilities'],
                    'top_factors' => $p['top_factors'] ?? null,
                ]);
                $n++;
            }

            return $n;
        });
    }
}
