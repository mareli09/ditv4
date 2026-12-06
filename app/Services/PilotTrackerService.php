<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\ActivityFeedback;
use App\Models\ActivityLabel;
use App\Models\ActivityLabelRating;
use App\Models\MlForecast;
use App\Models\PartnerInstitution;
use Illuminate\Support\Collection;

/**
 * Pilot tracker (CLAUDE.md §23 A8): progress per partner institution. Institutions appear by code only (rule 10).
 * Counts are computed without global scopes; callers decide which institutions a user may see.
 */
class PilotTrackerService
{
    /** @param int[]|null $institutionIds null = all institutions */
    public function rows(?array $institutionIds = null): Collection
    {
        return PartnerInstitution::query()
            ->when($institutionIds !== null, fn ($q) => $q->whereIn('id', $institutionIds))
            ->orderBy('code')->get()
            ->map(fn (PartnerInstitution $inst) => $this->row($inst));
    }

    public function row(PartnerInstitution $inst): array
    {
        $activities = Activity::withoutGlobalScopes()->pilot()->where('partner_institution_id', $inst->id)
            ->get(['id', 'start_date', 'end_date', 'attendance_count', 'program_type']);
        $ids = $activities->pluck('id');
        $completed = $activities->filter->isCompleted();

        $forecasts = MlForecast::withoutGlobalScopes()->whereIn('activity_id', $ids)
            ->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');
        $feedback = ActivityFeedback::withoutGlobalScopes()->whereIn('activity_id', $ids);
        $ratingsPerActivity = ActivityLabelRating::withoutGlobalScopes()->whereIn('activity_id', $ids)
            ->selectRaw('activity_id, COUNT(*) as n')->groupBy('activity_id')->pluck('n', 'activity_id');
        $labels = ActivityLabel::withoutGlobalScopes()->whereIn('activity_id', $ids)
            ->selectRaw('method, COUNT(*) as n')->groupBy('method')->pluck('n', 'method');
        $doubleRated = $ratingsPerActivity->filter(fn ($n) => $n >= 2)->keys();
        $labelled = ActivityLabel::withoutGlobalScopes()->whereIn('activity_id', $ids)->pluck('activity_id');

        return [
            'institution_id' => $inst->id,
            'code' => $inst->code,
            'is_active' => (bool) $inst->is_active,
            'registered' => $activities->count(),
            'completed' => $completed->count(),
            'forecasts_locked' => (int) ($forecasts['locked'] ?? 0),
            'forecasts_missed' => (int) ($forecasts['missed'] ?? 0),
            'attendance_entered' => $activities->whereNotNull('attendance_count')->count(),
            'attendance_missing' => $completed->whereNull('attendance_count')->count(),
            'feedback_total' => (clone $feedback)->count(),
            'feedback_eligible' => (clone $feedback)->researchEligible()->count(),
            'ratings_complete' => $doubleRated->count(),
            'ratings_partial' => $ratingsPerActivity->filter(fn ($n) => $n === 1)->count(),
            'labels_agreement' => (int) ($labels['agreement'] ?? 0),
            'consensus_done' => (int) ($labels['consensus'] ?? 0),
            'consensus_pending' => $doubleRated->diff($labelled)->count(),
            'labelled' => $labelled->count(),
            'kappa' => $this->kappa($ids),
        ];
    }

    /** Program types of the pilot activities, per institution code (shows seasonal concentration). */
    public function programTypes(?array $institutionIds = null): array
    {
        $rows = Activity::withoutGlobalScopes()->pilot()
            ->join('partner_institutions', 'partner_institutions.id', '=', 'activities.partner_institution_id')
            ->when($institutionIds !== null, fn ($q) => $q->whereIn('activities.partner_institution_id', $institutionIds))
            ->selectRaw("COALESCE(activities.program_type, 'Not set') as program_type, partner_institutions.code as code, COUNT(*) as n")
            ->groupBy('program_type', 'partner_institutions.code')
            ->get();

        $table = [];
        foreach ($rows as $r) {
            $table[$r->program_type][$r->code] = (int) $r->n;
        }
        ksort($table);

        return $table;
    }

    /** Totals over the given rows, with progress toward ML_PILOT_MIN_ACTIVITIES completed and rated activities. */
    public function totals(Collection $rows): array
    {
        $keys = ['registered', 'completed', 'forecasts_locked', 'forecasts_missed', 'attendance_entered', 'attendance_missing',
            'feedback_total', 'feedback_eligible', 'ratings_complete', 'ratings_partial', 'labels_agreement',
            'consensus_done', 'consensus_pending', 'labelled'];
        $totals = [];
        foreach ($keys as $k) {
            $totals[$k] = (int) $rows->sum($k);
        }
        $target = max(1, (int) config('ml.pilot_min_activities'));
        $totals['target'] = $target;
        $totals['progress_pct'] = min(100, (int) round(100 * $totals['labelled'] / $target));

        return $totals;
    }

    private function kappa(Collection $activityIds): array
    {
        $pairs = [];
        $ratings = ActivityLabelRating::withoutGlobalScopes()->whereIn('activity_id', $activityIds)
            ->orderBy('activity_id')->orderBy('created_at')->orderBy('id')->get(['activity_id', 'class']);
        foreach ($ratings->groupBy('activity_id') as $rows) {
            if ($rows->count() >= 2) {
                $pairs[] = [$rows[0]->class, $rows[1]->class];
            }
        }
        $k = LabelingService::cohenKappa($pairs);

        return ['kappa' => $k, 'n' => count($pairs), 'band' => LabelingService::kappaBand($k)];
    }
}
