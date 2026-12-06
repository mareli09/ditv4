<?php

namespace App\Http\Controllers\CESO;

use App\Http\Controllers\Controller;
use App\Models\ActivityFeedback;
use App\Models\AuditLog;
use App\Models\NlpTopic;
use App\Models\NlpTopicSet;
use App\Models\SentimentValidation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * NLP feedback analysis (CLAUDE.md §7, §14.3). Comments are shown without author, name or user id.
 */
class FeedbackAnalysisController extends Controller
{
    public const VALIDATION_SAMPLE = 20;

    public function index(Request $request)
    {
        Gate::authorize('ml.view');

        $byProgramType = DB::table('feedback_sentiments as s')
            ->join('activity_feedback as f', 'f.id', '=', 's.activity_feedback_id')
            ->join('activities as a', 'a.id', '=', 'f.activity_id')
            ->selectRaw("COALESCE(a.program_type, 'Not set') as program_type, COUNT(*) as n, AVG(s.compound) as mean,
                SUM(CASE WHEN s.label = 'positive' THEN 1 ELSE 0 END) as positive,
                SUM(CASE WHEN s.label = 'neutral' THEN 1 ELSE 0 END) as neutral,
                SUM(CASE WHEN s.label = 'negative' THEN 1 ELSE 0 END) as negative")
            ->groupBy(DB::raw("COALESCE(a.program_type, 'Not set')"))
            ->orderByDesc('n')->get();

        $byActivity = DB::table('feedback_sentiments as s')
            ->join('activity_feedback as f', 'f.id', '=', 's.activity_feedback_id')
            ->join('activities as a', 'a.id', '=', 'f.activity_id')
            ->selectRaw('a.id, a.title, a.start_date, COUNT(*) as n, AVG(s.compound) as mean')
            ->groupBy('a.id', 'a.title', 'a.start_date')
            ->havingRaw('COUNT(*) >= 3')
            ->orderBy('mean')->limit(10)->get();

        $topicSet = NlpTopicSet::latestAnalysis();
        $topics = $topicSet ? $topicSet->topics()->withCount(['sentiments as n_comments'])->get() : collect();
        $topicNegative = DB::table('feedback_sentiments')->whereNotNull('nlp_topic_id')
            ->selectRaw("nlp_topic_id, AVG(CASE WHEN label = 'negative' THEN 1.0 ELSE 0 END) as neg")
            ->groupBy('nlp_topic_id')->pluck('neg', 'nlp_topic_id');

        // anonymized comment list (no names / ids of authors)
        $comments = ActivityFeedback::query()
            ->join('feedback_sentiments as s', 's.activity_feedback_id', '=', 'activity_feedback.id')
            ->join('activities as a', 'a.id', '=', 'activity_feedback.activity_id')
            ->when(in_array($request->input('label'), ['positive', 'neutral', 'negative'], true),
                fn ($q) => $q->where('s.label', $request->input('label')))
            ->when($request->filled('topic'), fn ($q) => $q->where('s.nlp_topic_id', (int) $request->input('topic')))
            ->select(['activity_feedback.id', 'activity_feedback.comment', 's.label', 's.compound', 's.nlp_topic_id',
                      'a.title as activity_title', 'a.program_type', 'a.is_synthetic'])
            ->orderByDesc('activity_feedback.id')
            ->paginate(15)->withQueryString();

        // sentiment validation: a stable random sample of analysed comments this user has not tagged yet
        $tagged = SentimentValidation::where('source', 'manual')->pluck('activity_feedback_id');
        $sample = ActivityFeedback::query()
            ->join('feedback_sentiments as s', 's.activity_feedback_id', '=', 'activity_feedback.id')
            ->whereNotIn('activity_feedback.id', $tagged)
            ->select(['activity_feedback.id', 'activity_feedback.comment', 's.label'])
            ->orderByRaw('(activity_feedback.id * 2654435761) % 1000003')
            ->limit(self::VALIDATION_SAMPLE)->get();

        return view('ceso.feedback_analysis', [
            'totalAnalysed' => DB::table('feedback_sentiments')->count(),
            'distribution' => DB::table('feedback_sentiments')->selectRaw('label, COUNT(*) as n')->groupBy('label')->pluck('n', 'label'),
            'meanCompound' => DB::table('feedback_sentiments')->avg('compound'),
            'byProgramType' => $byProgramType,
            'byActivity' => $byActivity,
            'topicSet' => $topicSet,
            'topics' => $topics,
            'topicNegative' => $topicNegative,
            'comments' => $comments,
            'sample' => $sample,
            'manualAgreement' => $this->agreement('manual'),
            'generatorAgreement' => $this->agreement('generator'),
            'showsSynthetic' => ActivityFeedback::where('is_synthetic', true)->exists(),
        ]);
    }

    public function updateTopic(Request $request, NlpTopic $topic)
    {
        Gate::authorize('ml.label');
        $validated = $request->validate([
            'label' => 'nullable|string|max:100',
            'concern_category' => ['nullable', Rule::in(config('ml.concern_categories'))],
        ]);
        $topic->update($validated);
        AuditLog::record('nlp.topic.update', $topic, $validated);

        return back()->with('success', 'Topic saved.');
    }

    public function validateSentiment(Request $request)
    {
        Gate::authorize('ml.label');
        $validated = $request->validate([
            'activity_feedback_id' => 'required|exists:activity_feedback,id',
            'label' => 'required|in:positive,neutral,negative',
        ]);
        SentimentValidation::updateOrCreate(
            ['activity_feedback_id' => $validated['activity_feedback_id'], 'source' => 'manual'],
            ['label' => $validated['label'], 'tagged_by' => $request->user()->id]
        );

        return back()->with('success', 'Manual sentiment tag saved.')->withFragment('validation');
    }

    /** Agreement between the lexicon label and a reference label (manual tags or the synthetic generator). */
    private function agreement(string $source): array
    {
        $row = DB::table('sentiment_validations as v')
            ->join('feedback_sentiments as s', 's.activity_feedback_id', '=', 'v.activity_feedback_id')
            ->where('v.source', $source)
            ->selectRaw('COUNT(*) as n, SUM(CASE WHEN v.label = s.label THEN 1 ELSE 0 END) as agree')
            ->first();
        $n = (int) ($row->n ?? 0);

        return ['n' => $n, 'pct' => $n ? round(100 * $row->agree / $n, 1) : null];
    }
}
