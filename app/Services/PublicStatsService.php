<?php

namespace App\Services;

use App\Models\Activity;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Aggregate figures for the public landing page.
 *
 * Safe by design (CLAUDE.md §1, §16): only counts, sums and averages over completed activities.
 * Never ML classes, predictions, labels, sentiment of individual comments, names or single records.
 * Synthetic records are excluded unless ML_PUBLIC_DEMO_STATS=true, and then the page shows the synthetic banner.
 */
class PublicStatsService
{
    public function get(): array
    {
        $demo = config('ml.public_demo_stats') && Activity::where('is_synthetic', true)->exists();

        return Cache::remember('public.stats.' . ($demo ? 'demo' : 'real'), 600, fn () => $this->compute($demo));
    }

    private function compute(bool $demo): array
    {
        // historical (imported/synthetic) records may carry only a month/year, so they count once evaluated
        // the host's own activities only: partner-institution (pilot) activities are never on public pages
        $base = Activity::query()->withoutGlobalScopes()->whereNull('partner_institution_id')->where('is_synthetic', $demo)->where(function ($q) {
            $q->whereIn('data_source', ['import', 'synthetic'])->orWhere(fn ($q2) => $q2->completed());
        });
        $activities = (clone $base)->get(['id', 'program_type', 'academic_year', 'start_date', 'target_participants', 'city', 'venue', 'beneficiary_group']);
        $ids = $activities->pluck('id');

        $summaries = DB::table('activity_evaluation_summaries')->whereIn('activity_id', $ids)
            ->get(['activity_id', 'actual_participants', 'evaluation_responses', 'rating_scale_max', 'mean_rating'])
            ->keyBy('activity_id');
        $participantCounts = DB::table('activity_participants')->whereIn('activity_id', $ids)
            ->selectRaw('activity_id, COUNT(*) as n')->groupBy('activity_id')->pluck('n', 'activity_id');
        $feedback = DB::table('activity_feedback')->whereIn('activity_id', $ids)->whereNotNull('rating')
            ->selectRaw('activity_id, COUNT(*) as n, AVG(rating) as mean')->groupBy('activity_id')->get()->keyBy('activity_id');

        $participants = 0;
        $attendActual = 0;
        $attendTarget = 0;
        $responses = 0;
        $responseBase = 0;
        $ratingSum = 0.0;
        $ratingN = 0;
        $byYear = [];
        foreach ($activities as $a) {
            $s = $summaries->get($a->id);
            $actual = $s ? (int) $s->actual_participants : (int) ($participantCounts[$a->id] ?? 0);
            $participants += $actual;
            $year = $a->academic_year ?: ($a->start_date ? substr((string) $a->start_date, 0, 4) : 'n/a');
            $byYear[$year] = ($byYear[$year] ?? 0) + $actual;
            if ($a->target_participants) {
                $attendActual += $actual;
                $attendTarget += $a->target_participants;
            }
            $fb = $feedback->get($a->id);
            $n = $s ? (int) $s->evaluation_responses : (int) ($fb->n ?? 0);
            if ($actual > 0) {
                $responses += min($n, $actual);
                $responseBase += $actual;
            }
            // satisfaction on a common 0-100 scale (harmonizes 1-4 and 1-5 rating scales)
            $mean = $s ? $s->mean_rating : ($fb->mean ?? null);
            $max = $s ? max(2, (int) $s->rating_scale_max) : 5;
            if ($mean !== null) {
                $ratingSum += 100 * (((float) $mean) - 1) / ($max - 1);
                $ratingN++;
            }
        }
        ksort($byYear);
        $byType = $activities->groupBy(fn ($a) => $a->program_type ?: 'Other')->map->count()->sortDesc();

        return [
            'demo' => $demo,
            'activities' => $activities->count(),
            'participants' => $participants,
            'communities' => $activities->map(fn ($a) => $a->city ?: $a->venue)->filter()->unique()->count(),
            'programs' => (clone $base)->whereNotNull('project_id')->distinct('project_id')->count('project_id'),
            'beneficiaryGroups' => $activities->pluck('beneficiary_group')->filter()->unique()->count(),
            'rates' => [
                'attendance' => $attendTarget > 0 ? (int) round(100 * min(1, $attendActual / $attendTarget)) : null,
                'response' => $responseBase > 0 ? (int) round(100 * $responses / $responseBase) : null,
                'satisfaction' => $ratingN > 0 ? (int) round($ratingSum / $ratingN) : null,
            ],
            'byProgramType' => $byType->all(),
            'participantsByYear' => $byYear,
        ];
    }
}
