<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\AuditLog;
use App\Models\MlForecast;
use App\Models\MlModel;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Early forecast for pilot activities (CLAUDE.md §23 A3, rule 8).
 *
 * At registration the pre-activity features are built from the database (this activity plus EARLIER, completed
 * runs of the same program at the same institution), ml/predict.py --task forecast runs with the active,
 * hash-checked forecast model, and the result is stored once in ml_forecasts with its feature snapshot and the
 * snapshot's SHA-256. A forecast is never regenerated. If none can be made before the activity starts, the
 * forecast is recorded as "missed".
 */
class ForecastService
{
    public function __construct(private MlService $ml, private MlExportService $exporter)
    {
    }

    /** Lock the forecast of a pilot activity, or return the one already stored. */
    public function lock(Activity $activity): MlForecast
    {
        if ($existing = $this->existing($activity)) {
            return $existing;
        }
        if (!$activity->isPilot()) {
            throw new RuntimeException('Early forecasts are made only for pilot activities.');
        }
        if ($this->hasStarted($activity)) {
            return $this->markMissed($activity);
        }

        $model = MlModel::active('forecast');
        if (!$model) {
            throw new RuntimeException('No active early-forecast model — ask IT to train and activate one.');
        }
        $modelDir = $this->verifiedModelDirectory($model);

        $history = $this->history($activity);
        $dir = $this->ml->storageRoot('forecasts/' . Str::uuid());
        $inputDir = $dir . DIRECTORY_SEPARATOR . 'input';
        $out = $dir . DIRECTORY_SEPARATOR . 'forecast.json';
        try {
            $this->exporter->write($inputDir, $history->push($activity), false, [], [$activity->id]);
            $result = $this->ml->run('predict.py', ['--task', 'forecast', '--model', $modelDir, '--input', $inputDir,
                '--out', $out, '--expected-sha256', $model->artifact_sha256], 300);
            if (!$result->successful()) {
                throw new RuntimeException('Forecast failed: ' . trim($result->errorOutput() ?: $result->output()));
            }
            $payload = json_decode((string) @file_get_contents($out), true);
        } finally {
            File::deleteDirectory($dir);
        }

        $code = MlExportService::exportCode($activity);
        $p = collect($payload['predictions'] ?? [])->firstWhere('activity_code', $code);
        if (!$p || !in_array($p['predicted_class'] ?? null, config('ml.classes'), true) || !is_array($p['features'] ?? null)) {
            throw new RuntimeException('predict.py did not return a forecast for this activity.');
        }
        if ($this->hasStarted($activity)) {
            // Python was too slow: the activity has started, so this would no longer be a forecast
            return $this->markMissed($activity);
        }

        return $this->store($activity, [
            'ml_model_id' => $model->id,
            'status' => 'locked',
            'predicted_class' => $p['predicted_class'],
            'probabilities' => $p['probabilities'],
            'features_snapshot' => $p['features'],
            'features_sha256' => MlForecast::hashSnapshot($p['features']),
        ]);
    }

    /** No forecast could be made before the activity started. */
    public function markMissed(Activity $activity): MlForecast
    {
        return $this->existing($activity) ?? $this->store($activity, ['status' => 'missed']);
    }

    /**
     * Earlier runs of the same program at the same institution that had already taken place (their outcomes are
     * known at registration). Later or not-yet-held runs are never part of a forecast.
     */
    public function history(Activity $activity): Collection
    {
        if (!$activity->project_id || !$activity->start_date) {
            return new \Illuminate\Database\Eloquent\Collection(); // write() needs an Eloquent collection
        }
        $start = $activity->start_date->toDateString();

        return Activity::withoutGlobalScopes()
            ->where('project_id', $activity->project_id)
            ->where('institution_code', $activity->institution_code)
            ->whereKeyNot($activity->id)
            ->completed()
            ->where(function ($q) use ($activity, $start) {
                $q->where('start_date', '<', $start)
                  ->orWhere(fn ($q2) => $q2->where('start_date', $start)->where('id', '<', $activity->id));
            })
            ->orderBy('start_date')->orderBy('id')
            ->get();
    }

    /** The activity has started (start date + start time, or the start of the start date). */
    public function hasStarted(Activity $activity): bool
    {
        $start = $this->startsAt($activity);

        return $start !== null && now()->gte($start);
    }

    public function startsAt(Activity $activity): ?Carbon
    {
        if (!$activity->start_date) {
            return null;
        }
        $time = $activity->start_time ? Carbon::parse($activity->start_time)->format('H:i:s') : '00:00:00';

        return Carbon::parse($activity->start_date->toDateString() . ' ' . $time);
    }

    private function existing(Activity $activity): ?MlForecast
    {
        return MlForecast::withoutGlobalScopes()->where('activity_id', $activity->id)->first();
    }

    private function store(Activity $activity, array $attributes): MlForecast
    {
        try {
            $forecast = MlForecast::create(['activity_id' => $activity->id] + $attributes);
        } catch (UniqueConstraintViolationException) {
            return $this->existing($activity); // another worker locked it first
        }
        AuditLog::record($forecast->isLocked() ? 'forecast.lock' : 'forecast.missed', $forecast, [
            'activity_id' => $activity->id,
            'class' => $forecast->predicted_class,
            'features_sha256' => $forecast->features_sha256,
        ]);

        return $forecast;
    }

    private function verifiedModelDirectory(MlModel $model): string
    {
        $dir = storage_path('app/' . $model->artifact_path);
        if (!$this->ml->isInsideModelsRoot($dir)) {
            throw new RuntimeException('Model artifacts may only be loaded from storage/app/ml/models.');
        }
        $artifact = $dir . DIRECTORY_SEPARATOR . 'model.joblib';
        if (!File::exists($artifact) || !hash_equals($model->artifact_sha256, hash_file('sha256', $artifact))) {
            throw new RuntimeException('Forecast model integrity check failed (SHA-256 mismatch); forecast refused.');
        }

        return $dir;
    }
}
