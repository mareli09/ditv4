<?php

namespace App\Http\Controllers\IT;

use App\Http\Controllers\Controller;
use App\Jobs\AnalyzeFeedbackSentimentJob;
use App\Jobs\TrainModelsJob;
use App\Models\Activity;
use App\Models\ActivityFeedback;
use App\Models\ActivityLabel;
use App\Models\AuditLog;
use App\Models\MlModel;
use App\Models\MlRun;
use App\Services\MlService;
use App\Services\OutreachImportService;
use App\Services\TrainingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * IT: Python health, imports, synthetic demo, NLP batch, training, run logs, model activation (CLAUDE.md §14.3).
 */
class ITMlController extends Controller
{
    public function __construct(
        private MlService $ml,
        private OutreachImportService $import,
        private TrainingService $training,
    ) {
    }

    public function index()
    {
        Gate::authorize('ml.manage');

        return view('it.ml.index', [
            'health' => Cache::remember('ml.health', 60, fn () => $this->ml->health()),
            'stats' => [
                'activities' => Activity::count(),
                'synthetic' => Activity::where('is_synthetic', true)->count(),
                'labeled' => ActivityLabel::count(),
                'labeledReal' => ActivityLabel::whereHas('activity', fn ($q) => $q->where('is_synthetic', false))->count(),
                'comments' => ActivityFeedback::researchUsable()->count(),
                'analysed' => DB::table('feedback_sentiments')->count(),
            ],
            'runs' => MlRun::with(['models', 'trigger:id,name'])->latest()->paginate(10),
            'activeModel' => MlModel::active(),
            'activeForecastModel' => MlModel::active('forecast'),
            'allowSynthetic' => (bool) config('ml.allow_synthetic'),
            'minPerClass' => config('ml.min_labels_per_class'),
        ]);
    }

    public function health()
    {
        Gate::authorize('ml.manage');
        Cache::forget('ml.health');
        $report = $this->ml->health();
        Cache::put('ml.health', $report, 60);

        return response()->json($report);
    }

    /** Upload activities.csv (+ comments.csv) and show a validation preview before anything is written. */
    public function import(Request $request)
    {
        Gate::authorize('ml.manage');
        $request->validate([
            'activities_csv' => 'required|file|mimes:csv,txt|max:10240',
            'comments_csv' => 'nullable|file|mimes:csv,txt|max:20480',
        ]);
        $token = (string) Str::uuid();
        $dir = $this->ml->storageRoot('imports/' . $token);
        File::ensureDirectoryExists($dir, 0750);
        $request->file('activities_csv')->move($dir, 'activities.csv');
        if ($request->hasFile('comments_csv')) {
            $request->file('comments_csv')->move($dir, 'comments.csv');
        }
        $validated = $this->validateImport($dir);

        return view('it.ml.import_preview', ['token' => $token, 'v' => $validated]);
    }

    public function importCommit(string $token)
    {
        Gate::authorize('ml.manage');
        abort_unless(Str::isUuid($token), 404);
        $dir = $this->ml->storageRoot('imports/' . $token);
        abort_unless(File::isDirectory($dir), 404);
        $validated = $this->validateImport($dir);
        try {
            $result = $this->import->commit($validated);
        } catch (\Throwable $e) {
            return redirect()->route('it.ml.index')->withErrors([$e->getMessage()]);
        }
        File::deleteDirectory($dir);
        AuditLog::record('import.historical', null, $result);

        return redirect()->route('it.ml.index')->with('success',
            "Imported {$result['activities']} activities, {$result['projects']} programs and {$result['comments']} comments. Ask CESO to label them in the Labeling module.");
    }

    public function loadSynthetic()
    {
        Gate::authorize('ml.manage');
        try {
            $r = $this->import->importSynthetic();
        } catch (\Throwable $e) {
            return back()->withErrors([$e->getMessage()]);
        }

        return back()->with('success', "Loaded {$r['activities']} synthetic activities and {$r['comments']} comments. Next: Analyze feedback, then Train.");
    }

    public function purgeSynthetic()
    {
        Gate::authorize('ml.manage');
        $r = $this->import->purgeSynthetic();

        return back()->with('success', "Purged {$r['activities']} synthetic activities, {$r['comments']} comments and {$r['runs']} synthetic runs.");
    }

    public function analyzeFeedback()
    {
        Gate::authorize('ml.manage');
        AnalyzeFeedbackSentimentJob::dispatch(null);
        AuditLog::record('nlp.analyze.queued');

        return back()->with('success', 'Feedback analysis queued (sentiment + topics for every consented comment).');
    }

    public function train(Request $request)
    {
        Gate::authorize('ml.manage');
        $data = $request->validate(['data' => 'required|in:real,synthetic,mixed', 'task' => 'nullable|in:classify,forecast']);
        if (MlRun::whereIn('status', ['queued', 'running'])->exists()) {
            return back()->withErrors(['A training run is already queued or running.']);
        }
        try {
            $run = $this->training->createRun($request->user(), $data['data'] === 'synthetic', $data['data'] === 'mixed',
                $data['task'] ?? 'classify');
        } catch (\Throwable $e) {
            return back()->withErrors([$e->getMessage()]);
        }
        TrainModelsJob::dispatch($run->id);

        return redirect()->route('it.ml.index', ['watch' => $run->id])
            ->with('success', 'Training queued. Status updates every 5 seconds; a full run takes a few minutes.');
    }

    public function status(MlRun $run)
    {
        Gate::authorize('ml.manage');

        return response()->json([
            'id' => $run->id,
            'status' => $run->status,
            'error' => $run->error,
            'started_at' => $run->started_at?->toDateTimeString(),
            'finished_at' => $run->finished_at?->toDateTimeString(),
            'log' => mb_substr((string) $run->log, -6000),
        ]);
    }

    public function activate(Request $request, MlModel $model)
    {
        Gate::authorize('ml.manage');
        try {
            $this->training->activate($model, $request->user());
        } catch (\Throwable $e) {
            return back()->withErrors([$e->getMessage()]);
        }

        return back()->with('success', "Activated {$model->algorithmName()} from run " . substr($model->ml_run_id, 0, 8) . '.');
    }

    public function destroyRun(MlRun $run)
    {
        Gate::authorize('ml.manage');
        if (in_array($run->status, ['queued', 'running'], true)) {
            return back()->withErrors(['A queued or running run cannot be deleted.']);
        }
        try {
            $this->training->deleteRun($run);
        } catch (\Throwable $e) {
            return back()->withErrors([$e->getMessage()]);
        }

        return back()->with('success', 'Run deleted.');
    }

    private function validateImport(string $dir): array
    {
        $comments = $dir . DIRECTORY_SEPARATOR . 'comments.csv';

        return $this->import->validate($dir . DIRECTORY_SEPARATOR . 'activities.csv', File::exists($comments) ? $comments : null);
    }
}
