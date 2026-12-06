<?php

namespace App\Http\Controllers\CESO;

use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\ActivityLabelRating;
use App\Services\LabelingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Rubric v1 two-rater labeling: Queue / My ratings / Disagreements (CLAUDE.md §9).
 */
class LabelingController extends Controller
{
    public function __construct(private LabelingService $labeling)
    {
    }

    public function index(Request $request)
    {
        Gate::authorize('ml.label');
        $user = $request->user();
        $tab = in_array($request->input('tab'), ['queue', 'mine', 'disagreements'], true) ? $request->input('tab') : 'queue';

        $ratingCounts = DB::table('activity_label_ratings')->selectRaw('activity_id')->groupBy('activity_id')->havingRaw('COUNT(*) >= 2');

        // Queue: completed, no final label, fewer than two ratings, not yet rated by me
        $queue = Activity::completed()
            ->whereDoesntHave('label')
            ->whereNotIn('id', $ratingCounts)
            ->whereDoesntHave('labelRatings', fn ($q) => $q->where('rater_id', $user->id))
            ->withCount('labelRatings')
            ->orderByDesc('start_date');

        $disagreements = Activity::whereDoesntHave('label')
            ->whereIn('id', $ratingCounts)
            ->with(['labelRatings.rater:id,name'])
            ->orderByDesc('start_date');

        $data = [
            'tab' => $tab,
            'counts' => [
                'queue' => (clone $queue)->count(),
                'mine' => ActivityLabelRating::where('rater_id', $user->id)->count(),
                'disagreements' => (clone $disagreements)->count(),
            ],
            'kappaReal' => $this->labeling->kappa(false),
            'kappaSynthetic' => $this->labeling->kappa(true),
        ];

        $data['items'] = match ($tab) {
            'queue' => $queue->paginate(20)->withQueryString(),
            'mine' => ActivityLabelRating::where('rater_id', $user->id)->with('activity.label')->latest('updated_at')->paginate(20)->withQueryString(),
            'disagreements' => $disagreements->paginate(20)->withQueryString(),
        };

        return view('ceso.labeling.index', $data);
    }

    public function show(Request $request, Activity $activity)
    {
        Gate::authorize('ml.label');
        $user = $request->user();
        $ratings = $activity->labelRatings()->with('rater:id,name')->orderBy('created_at')->orderBy('id')->get();
        $mine = $ratings->firstWhere('rater_id', $user->id);
        $bothSubmitted = $ratings->count() >= 2;

        return view('ceso.labeling.show', [
            'activity' => $activity->load(['evaluationSummary', 'project', 'label']),
            'mine' => $mine,
            // a rater cannot see the other's rating until both have submitted
            'others' => $bothSubmitted ? $ratings->where('rater_id', '!=', $user->id)->values() : collect(),
            'bothSubmitted' => $bothSubmitted,
            'canRate' => $mine !== null || $ratings->count() < 2,
            'feedbackCount' => $activity->feedback()->count(),
            'avgRating' => $activity->feedback()->avg('rating'),
        ]);
    }

    public function store(Request $request, Activity $activity)
    {
        Gate::authorize('ml.label');
        $rules = ['notes' => 'nullable|string|max:2000'];
        foreach (LabelingService::CRITERIA as $c) {
            $rules["criteria.{$c}"] = 'required|integer|min:1|max:4';
        }
        $validated = $request->validate($rules);

        $user = $request->user();
        $existing = $activity->labelRatings()->count();
        $isMine = $activity->labelRatings()->where('rater_id', $user->id)->exists();
        if (!$isMine && $existing >= 2) {
            return back()->withErrors(['This activity already has two independent ratings.']);
        }
        if (!$activity->isCompleted()) {
            return back()->withErrors(['Only completed activities can be labeled.']);
        }
        if ($activity->label?->method === 'consensus') {
            return back()->withErrors(['A consensus label has already been recorded for this activity.']);
        }

        $rating = $this->labeling->rate($activity, $user, $validated['criteria'], $validated['notes'] ?? null);
        $activity->refresh();
        $message = "Rating saved: total {$rating->total_score}/16 → {$rating->class}.";
        if ($activity->label) {
            $message .= ' Both raters agree; the final label is ' . $activity->label->final_class . '.';
        } elseif ($activity->labelRatings()->count() >= 2) {
            $message .= ' The raters disagree; the activity moved to the Disagreements tab for a consensus decision.';
        } else {
            $message .= ' Waiting for a second, independent rater.';
        }

        return redirect()->route('ceso.labeling.index')->with('success', $message);
    }

    public function consensus(Request $request, Activity $activity)
    {
        Gate::authorize('ml.label');
        $validated = $request->validate(['final_class' => 'required|in:HIGH,MODERATE,LOW']);
        $ratings = $activity->labelRatings()->take(2)->get();
        if ($ratings->count() < 2 || $ratings[0]->class === $ratings[1]->class) {
            return back()->withErrors(['A consensus decision is only needed when two raters disagree.']);
        }
        $this->labeling->recordConsensus($activity, $request->user(), $validated['final_class']);

        return redirect()->route('ceso.labeling.index', ['tab' => 'disagreements'])
            ->with('success', "Consensus label recorded: {$validated['final_class']}.");
    }
}
