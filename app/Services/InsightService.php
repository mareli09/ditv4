<?php

namespace App\Services;

use App\Support\Blinding;
use App\Models\Activity;
use App\Models\ActivityLabel;
use App\Models\MlModel;
use App\Models\MlModelResult;
use App\Models\MlRun;
use App\Models\NlpTopicSet;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rule-based ML Insights for the CESO dashboard (replaces the former LLM panel). CLAUDE.md §13.
 * Every item is a deterministic rule over stored ML/NLP results; no network calls.
 * Returns the keys the dashboard view expects: summary, alerts, highlights, improvements, suggestions, nextSteps.
 */
class InsightService
{
    public const MIN_TYPE_ACTIVITIES = 5;
    public const MIN_CATEGORY_COMMENTS = 5;
    public const LOW_RESPONSE_RATE = 0.30;
    public const CONCERN_RISE_POINTS = 10;

    private ?Collection $activityClasses = null;
    private ?Collection $comments = null;

    public function generate(): array
    {
        return [
            'summary' => $this->summary(),
            'alerts' => $this->alerts(),
            'highlights' => $this->highlights(),
            'improvements' => $this->improvements(),
            'suggestions' => $this->recommendations(),
            'nextSteps' => $this->nextSteps(),
        ];
    }

    // ------------------------------------------------------------------ data

    /**
     * One row per activity that has a final label or a prediction: id, title, date, program_type, class, source.
     * The final label wins over a prediction.
     */
    public function activityClasses(): Collection
    {
        if ($this->activityClasses !== null) {
            return $this->activityClasses;
        }
        $labels = ActivityLabel::pluck('final_class', 'activity_id');
        $predictions = $this->latestPredictions()->pluck('p.predicted_class', 'p.activity_id');
        $ids = $labels->keys()->merge($predictions->keys())->unique();

        $rows = collect();
        foreach ($ids->chunk(900) as $chunk) {
            $rows = $rows->merge(Activity::whereIn('id', $chunk)->get(['id', 'title', 'start_date', 'program_type', 'is_synthetic']));
        }

        return $this->activityClasses = $rows->map(fn ($a) => (object) [
            'id' => $a->id,
            'title' => $a->title,
            'date' => $a->start_date,
            'program_type' => $a->program_type,
            'class' => $labels[$a->id] ?? $predictions[$a->id],
            'source' => isset($labels[$a->id]) ? 'labeled' : 'predicted',
            'is_synthetic' => $a->is_synthetic,
        ])->values();
    }

    /** Analyzed comments with sentiment, concern category (via the analysis topic) and activity date. */
    public function comments(): Collection
    {
        if ($this->comments !== null) {
            return $this->comments;
        }

        return $this->comments = DB::table('feedback_sentiments as s')
            ->join('activity_feedback as f', 'f.id', '=', 's.activity_feedback_id')
            ->join('activities as a', 'a.id', '=', 'f.activity_id')
            ->leftJoin('nlp_topics as t', 't.id', '=', 's.nlp_topic_id')
            ->select(['f.activity_id', 's.compound', 's.label', 't.concern_category', 'a.start_date', 'f.created_at'])
            ->get()
            ->map(function ($c) {
                $c->date = Carbon::parse($c->start_date ?? $c->created_at);

                return $c;
            });
    }

    private static function quarterKey(Carbon $d): string
    {
        return $d->year . '-Q' . $d->quarter;
    }

    /** [latestQuarterKey, previousQuarterKey] of the comment data, or nulls. */
    private function lastTwoQuarters(): array
    {
        $latest = $this->comments()->max('date');
        if (!$latest) {
            return [null, null];
        }
        $latest = Carbon::parse($latest);

        return [self::quarterKey($latest), self::quarterKey($latest->copy()->subQuarterNoOverflow())];
    }

    // ------------------------------------------------------------------ sections

    public function summary(): string
    {
        $rows = $this->activityClasses();
        $n = $rows->count();
        if ($n === 0) {
            return 'No activities have been labeled or classified yet. Label completed activities and ask IT to train a model to see ML insights.';
        }
        $pct = fn ($c) => round(100 * $rows->where('class', $c)->count() / $n);
        $sentiment = $this->comments()->avg('compound');
        $text = sprintf('%d activities analysed; %d%% HIGH, %d%% MODERATE, %d%% LOW.', $n, $pct('HIGH'), $pct('MODERATE'), $pct('LOW'));
        $text .= $sentiment !== null ? sprintf(' Average sentiment %+.2f.', $sentiment) : ' No analysed comments yet.';
        $model = MlModel::active();
        if ($model) {
            $f1 = MlModelResult::where('ml_run_id', $model->ml_run_id)->where('algorithm', $model->algorithm)->first()?->holdout_metrics['f1_macro'] ?? null;
            $text .= sprintf(' Active model: %s', $model->algorithmName()) . ($f1 !== null ? sprintf(' (macro-F1 %.2f).', $f1) : '.');
        } else {
            $text .= ' No active model.';
        }

        return $text;
    }

    public function alerts(): array
    {
        $alerts = [];

        // 1. activities predicted or labeled LOW in the last 90 days
        $since = now()->subDays(90)->startOfDay();
        $low = $this->activityClasses()->where('class', 'LOW')
            ->filter(fn ($r) => $r->date && $r->date->gte($since) && $r->date->lte(now()))->sortByDesc('date');
        foreach ($low->take(5) as $r) {
            $alerts[] = sprintf('LOW (requires intervention): "%s" on %s (%s).', $r->title, $r->date->format('M d, Y'), $r->source);
        }
        if ($low->count() > 5) {
            $alerts[] = sprintf('…and %d more LOW activities in the last 90 days.', $low->count() - 5);
        }

        // 2. a concern category whose negative share rose >= 10 points vs the previous quarter
        [$q, $prev] = $this->lastTwoQuarters();
        if ($q) {
            foreach ($this->negativeShareByCategory($q) as $cat => $now) {
                $before = $this->negativeShareByCategory($prev)[$cat] ?? null;
                if ($before !== null && ($now - $before) >= self::CONCERN_RISE_POINTS) {
                    $alerts[] = sprintf('Concern "%s": negative share rose from %d%% to %d%% (%s vs %s).', $cat, $before, $now, $q, $prev);
                }
            }
        }

        // 3. data quality: response rate < 30%
        $lowResponse = $this->responseRates()->filter(fn ($r) => $r['rate'] < self::LOW_RESPONSE_RATE);
        if ($lowResponse->isNotEmpty()) {
            $examples = $lowResponse->take(3)->map(fn ($r) => sprintf('"%s" (%d%%)', $r['title'], round(100 * $r['rate'])))->implode(', ');
            $alerts[] = sprintf('Data quality: %d completed activities have an evaluation response rate below 30%%: %s.', $lowResponse->count(), $examples);
        }

        return $alerts;
    }

    public function highlights(): array
    {
        $highlights = [];
        $byType = $this->activityClasses()->filter(fn ($r) => $r->program_type)->groupBy('program_type')
            ->filter(fn ($g) => $g->count() >= self::MIN_TYPE_ACTIVITIES)
            ->map(fn ($g) => ['rate' => $g->where('class', 'HIGH')->count() / $g->count(), 'n' => $g->count()])
            ->sortByDesc('rate');
        foreach ($byType->take(2) as $type => $s) {
            if ($s['rate'] > 0) {
                $highlights[] = sprintf('%s programs have the highest HIGH rate: %d%% of %d activities.', $type, round(100 * $s['rate']), $s['n']);
            }
        }

        [$q, $prev] = $this->lastTwoQuarters();
        if ($q) {
            $now = $this->comments()->filter(fn ($c) => self::quarterKey($c->date) === $q)->avg('compound');
            $before = $this->comments()->filter(fn ($c) => self::quarterKey($c->date) === $prev)->avg('compound');
            if ($now !== null && $before !== null && $now > $before) {
                $highlights[] = sprintf('Average sentiment improved from %+.2f to %+.2f (%s vs %s).', $before, $now, $q, $prev);
            }
        }

        return $highlights;
    }

    /** Improvement insights: recurring concerns, ranked by negative share. */
    public function improvements(): array
    {
        $out = [];
        foreach (array_slice($this->negativeShareByCategory(null), 0, 3, true) as $cat => $share) {
            $out[] = sprintf('Recurring concern "%s": %d%% of its comments are negative.', $cat, $share);
        }

        return $out;
    }

    /**
     * For each LOW/MODERATE activity, its most negative concern category -> fixed recommendation, grouped.
     */
    public function recommendations(): array
    {
        $targets = $this->activityClasses()->whereIn('class', ['LOW', 'MODERATE'])->keyBy('id');
        if ($targets->isEmpty()) {
            return [];
        }
        $byCategory = [];
        $negative = $this->comments()->where('label', 'negative')->whereNotNull('concern_category')
            ->filter(fn ($c) => $targets->has($c->activity_id))->groupBy('activity_id');
        foreach ($negative as $activityId => $rows) {
            $top = $rows->countBy('concern_category')->sortDesc()->keys()->first();
            $byCategory[$top][] = $targets[$activityId];
        }
        uasort($byCategory, fn ($a, $b) => count($b) <=> count($a));

        $out = [];
        foreach ($byCategory as $cat => $activities) {
            $text = config('ml.recommendations.' . $cat);
            if (!$text) {
                continue;
            }
            $examples = collect($activities)->sortByDesc('date')->take(2)->pluck('title')->map(fn ($t) => '"' . $t . '"')->implode(', ');
            $out[] = sprintf('%s — main %s concern in %d LOW/MODERATE activities (e.g., %s).', $text, $cat, count($activities), $examples);
        }

        return $out;
    }

    public function nextSteps(): array
    {
        $steps = [];
        $needLabels = Activity::completed()->whereDoesntHave('label')->count();
        if ($needLabels > 0) {
            $steps[] = sprintf('%d completed activities need labels (Labeling queue).', $needLabels);
        }
        $lastRun = MlRun::succeeded()->task('classify')->latest('finished_at')->first();
        $newLabels = $lastRun ? ActivityLabel::where('updated_at', '>', $lastRun->finished_at)->count() : ActivityLabel::count();
        if ($newLabels > 0) {
            $steps[] = sprintf('%d new labels since the last training — retrain recommended (IT).', $newLabels);
        }
        $unnamed = NlpTopicSet::latestAnalysis()?->topics()->whereNull('label')->count() ?? 0;
        if ($unnamed > 0) {
            $steps[] = sprintf('Name %d unnamed NLP topics (Feedback Analysis).', $unnamed);
        }

        return $steps;
    }

    // ------------------------------------------------------------------ helpers & chart data

    /** % negative comments per concern category (min 5 comments), optionally within one quarter. */
    public function negativeShareByCategory(?string $quarter): array
    {
        $rows = $this->comments()->whereNotNull('concern_category');
        if ($quarter) {
            $rows = $rows->filter(fn ($c) => self::quarterKey($c->date) === $quarter);
        }
        $out = [];
        foreach ($rows->groupBy('concern_category') as $cat => $g) {
            if ($g->count() >= self::MIN_CATEGORY_COMMENTS) {
                $out[$cat] = (int) round(100 * $g->where('label', 'negative')->count() / $g->count());
            }
        }
        arsort($out);

        return $out;
    }

    /** Evaluation response rate of completed activities (summary data, else feedback ÷ participants). */
    public function responseRates(): Collection
    {
        $summaries = DB::table('activity_evaluation_summaries as s')->join('activities as a', 'a.id', '=', 's.activity_id')
            ->where('s.actual_participants', '>', 0)
            ->select(['a.id', 'a.title', 'a.start_date', 's.actual_participants as actual', 's.evaluation_responses as responses'])->get();
        $system = Activity::completed()->whereDoesntHave('evaluationSummary')->withCount(['participants', 'feedback'])
            ->get()->filter(fn ($a) => $a->participants_count > 0);
        $rows = $summaries->map(fn ($r) => ['id' => $r->id, 'title' => $r->title, 'date' => $r->start_date, 'rate' => $r->responses / $r->actual])
            ->merge($system->map(fn ($a) => ['id' => $a->id, 'title' => $a->title, 'date' => $a->start_date?->toDateString(),
                'rate' => $a->feedback_count / $a->participants_count]));

        return $rows->sortByDesc('date')->values();
    }

    /**
     * Latest prediction per activity. While pilot blinding is on, predictions of pilot activities are left out for
     * users who are not exempt (CLAUDE.md §23.1).
     */
    private function latestPredictions()
    {
        $query = DB::table('ml_predictions as p')
            ->whereIn('p.id', DB::table('ml_predictions')->selectRaw('MAX(id)')->groupBy('activity_id'));
        if (Blinding::hidesFor(auth()->user())) {
            $query->whereNotIn('p.activity_id', DB::table('activities')->where('data_source', 'pilot')->select('id'));
        }

        return $query;
    }

    public function charts(): array
    {
        $classes = config('ml.classes');
        $labels = ActivityLabel::selectRaw('final_class, COUNT(*) as n')->groupBy('final_class')->pluck('n', 'final_class');
        $latestPredictions = $this->latestPredictions()
            ->selectRaw('p.predicted_class, COUNT(*) as n')->groupBy('p.predicted_class')->pluck('n', 'predicted_class');

        // participation trend: participants and attendance rate by month (last 24 months with data)
        $participation = DB::table('activities as a')
            ->leftJoin('activity_evaluation_summaries as s', 's.activity_id', '=', 'a.id')
            ->whereNotNull('a.start_date')
            ->select(['a.id', 'a.start_date', 'a.target_participants', 's.actual_participants'])->get();
        $systemCounts = DB::table('activity_participants')->selectRaw('activity_id, COUNT(*) as n')->groupBy('activity_id')->pluck('n', 'activity_id');
        $byMonth = [];
        foreach ($participation as $p) {
            $m = Carbon::parse($p->start_date)->format('Y-m');
            $actual = $p->actual_participants ?? ($systemCounts[$p->id] ?? 0);
            $byMonth[$m]['participants'] = ($byMonth[$m]['participants'] ?? 0) + $actual;
            if ($p->target_participants) {
                $byMonth[$m]['actual_t'] = ($byMonth[$m]['actual_t'] ?? 0) + $actual;
                $byMonth[$m]['target'] = ($byMonth[$m]['target'] ?? 0) + $p->target_participants;
            }
        }
        ksort($byMonth);
        $byMonth = array_slice($byMonth, -24, null, true);

        $sentiment = [];
        foreach ($this->comments() as $c) {
            $m = $c->date->format('Y-m');
            $sentiment[$m][$c->label] = ($sentiment[$m][$c->label] ?? 0) + 1;
        }
        ksort($sentiment);
        $sentiment = array_slice($sentiment, -24, null, true);

        $concerns = $this->negativeShareByCategory(null);

        return [
            'classDistribution' => [
                'labels' => $classes,
                'final' => array_map(fn ($c) => (int) ($labels[$c] ?? 0), $classes),
                'predicted' => array_map(fn ($c) => (int) ($latestPredictions[$c] ?? 0), $classes),
            ],
            'participation' => [
                'months' => array_keys($byMonth),
                'participants' => array_map(fn ($r) => $r['participants'] ?? 0, array_values($byMonth)),
                'attendance' => array_map(fn ($r) => isset($r['target']) && $r['target'] > 0 ? round(100 * $r['actual_t'] / $r['target'], 1) : null, array_values($byMonth)),
            ],
            'sentiment' => [
                'months' => array_keys($sentiment),
                'positive' => array_map(fn ($r) => $r['positive'] ?? 0, array_values($sentiment)),
                'neutral' => array_map(fn ($r) => $r['neutral'] ?? 0, array_values($sentiment)),
                'negative' => array_map(fn ($r) => $r['negative'] ?? 0, array_values($sentiment)),
            ],
            'concerns' => ['categories' => array_keys($concerns), 'negativeShare' => array_values($concerns)],
        ];
    }

    /** LOW activities (labeled or predicted), newest first. */
    public function interventionList(int $limit = 10): Collection
    {
        return $this->activityClasses()->where('class', 'LOW')->sortByDesc(fn ($r) => $r->date?->timestamp ?? 0)->take($limit)->values();
    }
}
