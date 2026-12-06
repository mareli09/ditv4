<?php

namespace App\Http\Controllers\CESO;

use App\Http\Controllers\Controller;
use App\Jobs\PredictActivitiesJob;
use App\Models\Activity;
use App\Models\AuditLog;
use App\Models\MlModel;
use App\Models\MlPrediction;
use App\Models\MlRun;
use App\Models\NlpTopicSet;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;

class MlDashboardController extends Controller
{
    /**
     * ML results: which models are best and why (CLAUDE.md §14.2).
     */
    public function index(Request $request)
    {
        Gate::authorize('ml.view');

        $runs = MlRun::succeeded()->task('classify')->latest('finished_at')->get(['id', 'finished_at', 'uses_synthetic', 'n_samples', 'allow_mixed']);
        $runId = $request->filled('run') ? $request->input('run') : $runs->first()?->id;
        $run = $runId ? MlRun::succeeded()->task('classify')->whereKey($runId)->firstOrFail() : null;

        $data = ['runs' => $runs, 'run' => $run, 'activeModel' => MlModel::active(),
            'forecastRun' => MlRun::succeeded()->task('forecast')->latest('finished_at')->first(),
            'sensitivity' => app(\App\Services\SensitivityService::class)->latest()];
        if ($run) {
            $results = $run->results ?? [];
            $modelResults = $run->modelResults()->get();
            $data += [
                'results' => $results,
                'modelResults' => $modelResults,
                'best' => $modelResults->firstWhere('is_best', true),
                'topicSet' => $run->topicSet()->with('topics')->first() ?? NlpTopicSet::latestAnalysis()?->load('topics'),
                'runModel' => $run->models()->first(),
            ];
        }

        return view('ceso.ml.index', $data);
    }

    /**
     * Sensitivity analysis (§23 B4): the latest sensitivity.json, or the per-condition table as CSV.
     */
    public function sensitivityDownload(Request $request, \App\Services\SensitivityService $sensitivity)
    {
        Gate::authorize('ml.view');
        $data = $sensitivity->latest();
        abort_if($data === null, 404);
        $type = $request->input('type', 'json');
        AuditLog::record('ml.download', null, ['type' => 'sensitivity_' . $type]);

        if ($type === 'csv') {
            return response()->streamDownload(function () use ($data) {
                $out = fopen('php://output', 'w');
                fputcsv($out, ['condition', 'model', 'feature_set', 'f1_macro_mean', 'f1_macro_sd', 'chance_mean', 'n_seeds']);
                foreach ($data['conditions'] as $c) {
                    foreach ($data['algorithms'] as $algo) {
                        foreach (array_merge($data['feature_sets'], $data['diagnostic_feature_sets'] ?? []) as $fs) {
                            [$m, $sd] = $data['results'][$c['key']][$algo][$fs];
                            fputcsv($out, [$c['key'], $algo, $fs, $m, $sd, $data['chance'][$c['key']][0] ?? null, count($data['seeds'])]);
                        }
                    }
                }
                fclose($out);
            }, '4ceso_sensitivity.csv', ['Content-Type' => 'text/csv']);
        }

        return response()->streamDownload(function () use ($data) {
            echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        }, '4ceso_sensitivity.json', ['Content-Type' => 'application/json']);
    }

    /**
     * Downloads for the manuscript: results.json, the comparison table (CSV), the anonymized feature-input dataset.
     */
    public function download(Request $request, MlRun $run)
    {
        Gate::authorize('ml.view');
        abort_unless($run->status === 'succeeded', 404);
        $type = $request->input('type', 'json');
        $short = substr($run->id, 0, 8);
        AuditLog::record('ml.download', $run, ['type' => $type]);

        if ($type === 'json') {
            return response()->streamDownload(function () use ($run) {
                echo json_encode($run->results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            }, "4ceso_results_{$short}.json", ['Content-Type' => 'application/json']);
        }

        if ($type === 'csv' && $run->isForecast()) {
            $fc = $run->results['forecast'] ?? [];

            return response()->streamDownload(function () use ($fc) {
                $out = fopen('php://output', 'w');
                fputcsv($out, ['model', 'is_baseline', 'cv_f1_macro_mean', 'cv_f1_macro_sd', 'cv_accuracy_mean',
                    'cv_recall_low_mean', 'holdout_f1_macro', 'holdout_accuracy']);
                foreach ([[$fc['models'] ?? [], 0, 'algorithm'], [$fc['baselines'] ?? [], 1, 'name']] as [$rows, $isBase, $key]) {
                    foreach ($rows as $m) {
                        fputcsv($out, [$m[$key], $isBase, $m['cv']['f1_macro'][0], $m['cv']['f1_macro'][1], $m['cv']['accuracy'][0],
                            $m['cv']['recall_per_class']['LOW'][0] ?? null, $m['holdout']['f1_macro'], $m['holdout']['accuracy']]);
                    }
                }
                fclose($out);
            }, "4ceso_forecast_comparison_{$short}.csv", ['Content-Type' => 'text/csv']);
        }

        if ($type === 'csv') {
            $rows = $run->modelResults()->get();

            return response()->streamDownload(function () use ($rows) {
                $out = fopen('php://output', 'w');
                fputcsv($out, ['rank', 'algorithm', 'cv_accuracy_mean', 'cv_accuracy_sd', 'cv_precision_macro_mean', 'cv_precision_macro_sd',
                    'cv_recall_macro_mean', 'cv_recall_macro_sd', 'cv_f1_macro_mean', 'cv_f1_macro_sd', 'cv_recall_low_mean',
                    'holdout_accuracy', 'holdout_precision_macro', 'holdout_recall_macro', 'holdout_f1_macro', 'fit_seconds',
                    'predict_ms_per_100', 'is_best'], ',', '"', '');
                foreach ($rows as $m) {
                    $cv = $m->cv_metrics;
                    $ho = $m->holdout_metrics;
                    fputcsv($out, [$m->rank, $m->algorithmName(), $cv['accuracy'][0], $cv['accuracy'][1], $cv['precision_macro'][0],
                        $cv['precision_macro'][1], $cv['recall_macro'][0], $cv['recall_macro'][1], $cv['f1_macro'][0], $cv['f1_macro'][1],
                        $cv['recall_per_class']['LOW'][0], $ho['accuracy'], $ho['precision_macro'], $ho['recall_macro'], $ho['f1_macro'],
                        $m->fit_seconds, $m->predict_ms, $m->is_best ? 1 : 0], ',', '"', '');
                }
                fclose($out);
            }, "4ceso_model_comparison_{$short}.csv", ['Content-Type' => 'text/csv']);
        }

        if ($type === 'dataset') {
            $path = storage_path('app/' . $run->directory() . '/input/activities.csv');
            abort_unless(File::exists($path), 404, 'The export of this run has been removed by the retention policy.');

            return response()->download($path, "4ceso_dataset_{$short}.csv", ['Content-Type' => 'text/csv']);
        }

        abort(404);
    }

    /**
     * Filterable predictions table (CLAUDE.md §14.3).
     */
    public function predictions(Request $request)
    {
        Gate::authorize('ml.view');

        $latestIds = DB::table('ml_predictions')->selectRaw('MAX(id)')->groupBy('activity_id');
        $query = MlPrediction::query()->whereIn('ml_predictions.id', $latestIds)
            ->with(['activity:id,title,program_type,start_date,is_synthetic', 'activity.label', 'model:id,algorithm,ml_run_id']);

        if (\App\Support\Blinding::hidesFor($request->user())) {
            // pilot blinding: predictions of pilot activities stay hidden until the pilot closes
            $query->whereHas('activity', fn ($q) => $q->notPilot());
        }
        if (in_array($request->input('class'), config('ml.classes'), true)) {
            $query->where('predicted_class', $request->input('class'));
        }
        if (in_array($request->input('program_type'), config('ml.program_types'), true)) {
            $query->whereHas('activity', fn ($q) => $q->where('program_type', $request->input('program_type')));
        }
        if ($request->input('labeled') === 'yes') {
            $query->whereHas('activity.label');
        } elseif ($request->input('labeled') === 'no') {
            $query->whereDoesntHave('activity.label');
        }

        $predictions = $query->latest('ml_predictions.id')->paginate(25)->withQueryString();
        $showsSynthetic = $predictions->getCollection()->contains(fn ($p) => $p->activity?->is_synthetic)
            || ($predictions->first()?->model && $predictions->first()->model->run?->uses_synthetic);

        return view('ceso.ml.predictions', [
            'predictions' => $predictions,
            'activeModel' => MlModel::active(),
            'lastPredict' => Cache::get('ml.predict.last'),
            'pending' => Activity::completed()->whereDoesntHave('label')->count(),
            'showsSynthetic' => $showsSynthetic,
        ]);
    }

    public function predict(Request $request)
    {
        Gate::authorize('ml.view');
        if (!MlModel::active()) {
            return back()->withErrors(['No trained model yet — ask IT to train and activate one.']);
        }
        PredictActivitiesJob::dispatch($request->boolean('include_labeled'));

        return back()->with('success', 'Classification started. Refresh this page in a moment to see the predictions.');
    }
}
