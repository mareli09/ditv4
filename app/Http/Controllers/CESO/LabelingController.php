<?php

namespace App\Http\Controllers\CESO;

use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\ActivityLabelRating;
use App\Models\User;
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

        // Queue: completed, no final label, fewer than two ratings, not yet rated by me. Pilot activities are rated
        // only by raters of their own institution (§23 A7): partner raters see only theirs (Activity scope), host
        // raters never see pilot activities.
        $queue = Activity::completed()
            ->when(!$user->isPartner(), fn ($q) => $q->notPilot())
            ->whereDoesntHave('label')
            ->whereNotIn('id', $ratingCounts)
            ->whereDoesntHave('labelRatings', fn ($q) => $q->where('rater_id', $user->id))
            ->withCount('labelRatings')
            ->orderByDesc('start_date');

        $disagreements = Activity::whereDoesntHave('label')
            ->when(!$user->isPartner(), fn ($q) => $q->notPilot())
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
        $this->ensureSameInstitution($user, $activity);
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
            'ratingDue' => $activity->isPilot() ? $activity->ratingDueAt() : null,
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
        $this->ensureSameInstitution($user, $activity);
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
        $this->ensureSameInstitution($request->user(), $activity);
        $validated = $request->validate(['final_class' => 'required|in:HIGH,MODERATE,LOW']);
        $ratings = $activity->labelRatings()->take(2)->get();
        if ($ratings->count() < 2 || $ratings[0]->class === $ratings[1]->class) {
            return back()->withErrors(['A consensus decision is only needed when two raters disagree.']);
        }
        $this->labeling->recordConsensus($activity, $request->user(), $validated['final_class']);

        return redirect()->route('ceso.labeling.index', ['tab' => 'disagreements'])
            ->with('success', "Consensus label recorded: {$validated['final_class']}.");
    }

    /**
     * §23 A7: a pilot activity is rated (and its consensus recorded) only by users of the same partner institution,
     * so its two raters are always different users of that institution.
     */
    private function ensureSameInstitution(User $user, Activity $activity): void
    {
        if ($activity->isPilot()) {
            abort_unless($user->partner_institution_id !== null
                && (int) $user->partner_institution_id === (int) $activity->partner_institution_id, 403,
                'Pilot activities are rated by the two raters of their own institution.');
        }
    }
}
