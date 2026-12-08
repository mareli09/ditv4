<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\ActivityLabelRating;
use App\Models\AuditLog;
use App\Models\MlForecast;
use App\Models\MlModel;
use App\Models\MlPrediction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * External validation on the pilot (CLAUDE.md §23 B1): completed pilot activities with a final two-rater label,
 * compared with the active classifier's predictions and the forecasts locked at registration.
 *
 * Pilot activities are validation data only (rule 7): this never trains or refits a model. Missing classifier
 * predictions are made with the active classifier; its features use research-eligible feedback only (rule 9).
 */
class PilotValidationService
{
    public const LATEST = 'pilot_results.json';
    public const CSV_COLUMNS = ['activity_code', 'institution', 'program_type', 'consensus_class', 'label_method',
        'rater_1_class', 'rater_2_class', 'classifier_class', 'forecast_status', 'forecast_class'];

    public function __construct(private MlService $ml, private PredictionService $predictions)
    {
    }

    public function latestPath(): string
    {
        return $this->ml->storageRoot(self::LATEST);
    }

    public function latest(): ?array
    {
        $path = $this->latestPath();
        $data = File::exists($path) ? json_decode(File::get($path), true) : null;

        return is_array($data) && isset($data['counts']) ? $data : null;
    }

    /** Completed pilot activities with a final label (agreement or consensus of the two raters). */
    public function activities(): Collection
    {
        return Activity::withoutGlobalScopes()->pilot()->completed()
            ->whereIn('id', \App\Models\ActivityLabel::withoutGlobalScopes()->select('activity_id'))
            ->with(['partnerInstitution:id,code', 'label' => fn ($q) => $q->withoutGlobalScopes()])
            ->orderBy('id')->get();
    }

    /** Majority class of a model's training data (the baseline never looks at the pilot labels). */
    public static function majorityClass(?MlModel $model): ?string
    {
        $dist = $model?->run?->class_distribution;
        if (!is_array($dist) || !$dist) {
            return null;
        }
        arsort($dist);

        return (string) array_key_first($dist);
    }

    public function run(): array
    {
        $activities = $this->activities();
        if ($activities->isEmpty()) {
            throw new RuntimeException('No completed pilot activities with a final label yet: both raters must rate them first (and a consensus be recorded for disagreements).');
        }
        $ids = $activities->pluck('id');

        // classifier: the active model's latest prediction per activity; predict the missing ones now
        $classifier = MlModel::active('classify');
        $newlyPredicted = 0;
        $predicted = collect();
        if ($classifier) {
            $latest = fn () => MlPrediction::withoutGlobalScopes()->where('ml_model_id', $classifier->id)->whereIn('activity_id', $ids)
                ->orderBy('id')->get()->keyBy('activity_id');
            $predicted = $latest();
            $missing = $activities->reject(fn ($a) => $predicted->has($a->id))->values();
            if ($missing->isNotEmpty()) {
                $newlyPredicted = $this->predictions->predictActivities($missing, $classifier);
                $predicted = $latest();
            }
        }

        $forecasts = MlForecast::withoutGlobalScopes()->whereIn('activity_id', $ids)->orderBy('id')->get()->keyBy('activity_id');
        $forecastModelId = $forecasts->where('status', 'locked')->countBy('ml_model_id')->sortDesc()->keys()->first();
        $forecastModel = $forecastModelId ? MlModel::find($forecastModelId) : MlModel::active('forecast');

        $ratings = ActivityLabelRating::withoutGlobalScopes()->whereIn('activity_id', $ids)
            ->orderBy('created_at')->orderBy('id')->get(['activity_id', 'class'])->groupBy('activity_id');

        $rows = [];
        foreach ($activities as $a) {
            $r = $ratings->get($a->id, collect())->values();
            $f = $forecasts->get($a->id);
            $rows[] = [
                'activity_code' => MlExportService::exportCode($a),
                'institution' => $a->partnerInstitution?->code ?? ($a->institution_code ?: 'none'),
                'program_type' => $a->program_type ?? '',
                'consensus_class' => $a->label->final_class,
                'label_method' => $a->label->method,
                'rater_1_class' => $r[0]->class ?? '',
                'rater_2_class' => $r[1]->class ?? '',
                'classifier_class' => $predicted->get($a->id)?->predicted_class ?? '',
                'forecast_status' => $f?->status ?? '',
                'forecast_class' => $f && $f->status === 'locked' ? (string) $f->predicted_class : '',
            ];
        }

        $dir = $this->ml->storageRoot('pilot/' . now()->format('Ymd_His'));
        File::ensureDirectoryExists($dir, 0750);
        $input = $dir . DIRECTORY_SEPARATOR . 'pilot.csv';
        $fh = fopen($input, 'w');
        fputcsv($fh, self::CSV_COLUMNS);
        foreach ($rows as $row) {
            fputcsv($fh, array_values($row));
        }
        fclose($fh);
        $out = $dir . DIRECTORY_SEPARATOR . 'pilot_results.json';

        $result = $this->ml->run('evaluate_pilot.py', [
            '--input', $input, '--out', $out, '--seed', 42, '--n-boot', (int) config('ml.pilot_bootstrap', 2000),
            '--min-n', (int) config('ml.pilot_min_activities', 15),
            '--classifier-majority', self::majorityClass($classifier) ?? '',
            '--forecast-majority', self::majorityClass($forecastModel) ?? '',
        ]);
        File::put($dir . DIRECTORY_SEPARATOR . 'log.txt', MlService::combinedLog($result));
        if (!$result->successful() || !File::exists($out)) {
            throw new RuntimeException('Pilot evaluation failed: ' . trim($result->errorOutput() ?: $result->output()));
        }

        $data = json_decode(File::get($out), true);
        $data['input_sha256'] = hash_file('sha256', $input);
        $data['models'] = [
            'classifier' => $classifier ? ['id' => $classifier->id, 'algorithm' => $classifier->algorithm, 'version' => $classifier->version,
                'run_id' => $classifier->ml_run_id, 'uses_synthetic' => (bool) $classifier->run?->uses_synthetic] : null,
            'forecast' => $forecastModel ? ['id' => $forecastModel->id, 'algorithm' => $forecastModel->algorithm,
                'version' => $forecastModel->version, 'run_id' => $forecastModel->ml_run_id] : null,
        ];
        $data['newly_predicted'] = $newlyPredicted;
        if (!$classifier) {
            $data['warnings'][] = 'No active classifier: only the locked forecasts are evaluated.';
        }
        File::put($out, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        File::copy($out, $this->latestPath());
        AuditLog::record('ml.evaluate_pilot', null, ['n' => $data['counts']['n'], 'newly_predicted' => $newlyPredicted,
            'classifier_model' => $classifier?->id, 'forecast_model' => $forecastModel?->id, 'input_sha256' => $data['input_sha256']]);

        return $data;
    }

    /** Summary table for the CSV download: one row per comparison. */
    public static function csvRows(array $data): array
    {
        $out = [['comparison', 'n', 'accuracy', 'accuracy_ci_low', 'accuracy_ci_high', 'f1_macro', 'f1_ci_low', 'f1_ci_high',
            'recall_HIGH', 'recall_MODERATE', 'recall_LOW', 'baseline_class', 'baseline_f1_macro', 'f1_gain_over_baseline']];
        foreach (['classifier' => 'Classifier vs consensus', 'forecast' => 'Early forecast vs consensus'] as $key => $name) {
            $m = $data[$key] ?? null;
            if (!$m) {
                continue;
            }
            $out[] = [$name, $m['n'], $m['accuracy'], $m['ci95']['accuracy'][0] ?? null, $m['ci95']['accuracy'][1] ?? null,
                $m['f1_macro'], $m['ci95']['f1_macro'][0] ?? null, $m['ci95']['f1_macro'][1] ?? null,
                $m['recall_per_class']['HIGH'], $m['recall_per_class']['MODERATE'], $m['recall_per_class']['LOW'],
                $m['baseline']['class'], $m['baseline']['f1_macro'], $m['f1_gain_over_baseline']];
        }
        $out[] = [];
        $out[] = ['rater agreement', 'n', 'kappa', 'band'];
        $ra = $data['rater_agreement'] ?? [];
        if (isset($ra['overall'])) {
            $out[] = ['Overall', $ra['overall']['n'], $ra['overall']['kappa'], $ra['overall']['band']];
        }
        foreach ($ra['by_institution'] ?? [] as $code => $r) {
            $out[] = [$code, $r['n'], $r['kappa'], $r['band']];
        }

        return $out;
    }
}
