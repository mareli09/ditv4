<?php

namespace App\Http\Controllers\Research;

use App\Http\Controllers\Controller;
use App\Models\SentimentAnnotationItem;
use App\Models\SentimentAnnotationSet;
use App\Services\AnnotationService;
use App\Services\MlExportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Sentiment annotation /research/annotation (CLAUDE.md §23 B2).
 * Researcher and host IT manage sets, consensus and the report; the two assigned annotators (host CESO or
 * Researcher accounts) label comments blind to each other and to the lexicon.
 */
class AnnotationController extends Controller
{
    private function layout(Request $request): string
    {
        return $request->user()->role === 'IT' ? 'layouts.it' : 'layouts.ceso';
    }

    public function index(Request $request, AnnotationService $service)
    {
        Gate::authorize('research.view');
        $sets = SentimentAnnotationSet::with(['annotator1:id,name', 'annotator2:id,name'])->latest('id')->get();
        $set = $request->filled('set') ? $sets->firstWhere('id', (int) $request->query('set')) : $sets->first();

        return view('research.annotation.index', [
            'sets' => $sets,
            'set' => $set,
            'report' => $set ? $service->report($set) : null,
            'annotators' => $service->eligibleAnnotators(),
            'realPool' => $service->realPool()->count(),
            'syntheticPool' => count($service->syntheticPool()),
            'defaultSample' => (int) config('ml.annotation_sample'),
            'layout' => $this->layout($request),
        ]);
    }

    public function store(Request $request, AnnotationService $service)
    {
        Gate::authorize('research.view');
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'sample_size' => 'required|integer|min:10|max:2000',
            'annotator_1_id' => 'required|integer|exists:users,id',
            'annotator_2_id' => 'required|integer|exists:users,id|different:annotator_1_id',
            'topup' => 'nullable|boolean',
        ]);
        try {
            $set = $service->create($data + ['topup' => $request->boolean('topup')], $request->user());
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('research.annotation', ['set' => $set->id])->with('success',
            "Created \"{$set->name}\": {$set->n_real} real" . ($set->n_synthetic ? " + {$set->n_synthetic} synthetic (flagged)" : '') . ' comments.');
    }

    public function close(Request $request, SentimentAnnotationSet $set)
    {
        Gate::authorize('research.view');
        $set->update(['closed_at' => $set->closed_at ? null : now()]);
        \App\Models\AuditLog::record($set->closed_at ? 'annotation.set_closed' : 'annotation.set_reopened', $set);

        return back()->with('success', $set->closed_at ? 'Set closed: labels are frozen.' : 'Set reopened.');
    }

    /** Disagreements: both labels side by side (no lexicon label, to avoid anchoring). */
    public function consensus(Request $request, SentimentAnnotationSet $set, AnnotationService $service)
    {
        Gate::authorize('research.view');
        $rows = $service->rows($set)->where('disagree', true)->values();

        return view('research.annotation.consensus', [
            'set' => $set->load(['annotator1:id,name', 'annotator2:id,name']),
            'rows' => $rows,
            'layout' => $this->layout($request),
        ]);
    }

    public function storeConsensus(Request $request, SentimentAnnotationSet $set, SentimentAnnotationItem $item, AnnotationService $service)
    {
        Gate::authorize('research.view');
        $data = $request->validate(['label' => ['required', Rule::in(AnnotationService::LABELS)]]);
        $service->recordConsensus($set, $item, $data['label'], $request->user());

        return back()->with('success', "Consensus recorded for comment #{$item->position}.");
    }

    public function download(Request $request, SentimentAnnotationSet $set, AnnotationService $service)
    {
        Gate::authorize('research.view');
        \App\Models\AuditLog::record('annotation.download', $set, ['format' => $request->query('format', 'json')]);
        $base = 'annotation_set_' . $set->id;
        if ($request->query('format') === 'csv') {
            $rows = $service->csvRows($set);

            return response()->streamDownload(function () use ($rows) {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                foreach ($rows as $r) {
                    fputcsv($out, $r);
                }
                fclose($out);
            }, $base . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return response()->streamDownload(fn () => print(json_encode($service->report($set), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)),
            $base . '_report.json', ['Content-Type' => 'application/json']);
    }

    /** Sets assigned to the signed-in annotator. */
    public function assigned(Request $request, AnnotationService $service)
    {
        $user = $request->user();
        $sets = SentimentAnnotationSet::where('annotator_1_id', $user->id)->orWhere('annotator_2_id', $user->id)
            ->latest('id')->get()->map(fn ($s) => ['set' => $s, 'progress' => $service->progress($s)]);

        return view('research.annotation.assigned', ['sets' => $sets, 'layout' => $this->layout($request)]);
    }

    /** Blind labeling: comment text only (no lexicon label, no other annotator, no source or institution). */
    public function label(Request $request, SentimentAnnotationSet $set, AnnotationService $service)
    {
        abort_unless($set->isAnnotator($request->user()), 403);
        $item = $service->nextFor($set, $request->user());
        $progress = $service->progress($set);
        $mine = $set->annotator_1_id === $request->user()->id ? $progress['annotator_1'] : $progress['annotator_2'];

        return view('research.annotation.label', [
            'set' => $set,
            'item' => $item,
            'comment' => $item ? MlExportService::stripPii($item->feedback?->comment) : null,
            'done' => $mine,
            'total' => $progress['total'],
            'layout' => $this->layout($request),
        ]);
    }

    public function storeLabel(Request $request, SentimentAnnotationSet $set, SentimentAnnotationItem $item, AnnotationService $service)
    {
        $data = $request->validate(['label' => ['required', Rule::in(AnnotationService::LABELS)]]);
        $service->label($set, $item, $request->user(), $data['label']);

        return redirect()->route('research.annotation.label', $set);
    }
}
