<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\ActivityFeedback;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;

/**
 * Builds the anonymized CSV export that Python reads (CLAUDE.md §8, §16).
 * No names, e-mails, user ids, titles, dates or IP addresses leave the database:
 * each activity is identified only by "A{id}", and comments pass the PII-stripping regex.
 */
class MlExportService
{
    public const ACTIVITY_COLUMNS = [
        'activity_code', 'institution_code', 'academic_year', 'program_type', 'partner_community_type',
        'beneficiary_group', 'previous_class', 'is_repeat', 'target_participants', 'actual_participants',
        'evaluation_responses', 'rating_scale_max', 'mean_rating', 'mean_satisfaction',
        'effectiveness_class', 'is_synthetic',
        // history keys for the early forecast (§23 A3): never model inputs (leakage guard in features.py).
        // program_code = "P{project_id}", seq = chronological rank (no dates leave the database),
        // known_class = final label, else latest prediction (only used as history for LATER activities)
        'program_code', 'seq', 'month', 'known_class',
    ];

    public static function exportCode(Activity|int $activity): string
    {
        return 'A' . ($activity instanceof Activity ? $activity->id : $activity);
    }

    public static function activityIdFromCode(string $code): ?int
    {
        return preg_match('/^A(\d+)$/', $code, $m) ? (int) $m[1] : null;
    }

    /** Remove URLs, e-mails, @mentions and phone numbers (same rules as ml/common/nlp.py). */
    public static function stripPii(?string $text): string
    {
        $text = (string) $text;
        $text = preg_replace('~(https?://\S+|www\.\S+)~i', ' ', $text);
        $text = preg_replace('/[\w.+-]+@[\w-]+\.[\w.-]+/u', ' ', $text);
        $text = preg_replace('/@\w+/u', ' ', $text);
        $text = preg_replace('/(\+?\d[\d\s().-]{6,}\d)/', ' ', $text);

        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Training set: non-pilot activities with a final label (a label is only given after the activity was evaluated,
     * so no date check: some historical records carry only a month/year).
     * $synthetic: true = synthetic only, false = real only, null = both (allow-mixed).
     */
    public function trainingActivities(?bool $synthetic): Collection
    {
        // pilot activities are validation data, never training data (CLAUDE.md rule 7)
        $query = Activity::query()->notPilot()->whereHas('label');
        if ($synthetic !== null) {
            $query->where('is_synthetic', $synthetic);
        }

        return $query->orderBy('id')->get();
    }

    /** Prediction set: completed activities without a final label (optionally also labeled ones, for comparison). */
    public function predictionActivities(bool $includeLabeled = false, ?bool $synthetic = null): Collection
    {
        $query = Activity::query()->completed();
        if (!$includeLabeled) {
            $query->whereDoesntHave('label');
        }
        if ($synthetic !== null) {
            $query->where('is_synthetic', $synthetic);
        }

        return $query->orderBy('id')->get();
    }

    /**
     * Write activities.csv + comments.csv (+ manifest.json) into $dir and return a summary.
     */
    public function write(string $dir, Collection $activities, bool $withLabels, array $manifest = [], ?array $targetIds = null): array
    {
        File::ensureDirectoryExists($dir, 0750);
        $rows = $this->activityRows($activities, $withLabels);
        $columns = self::ACTIVITY_COLUMNS;
        if ($targetIds !== null) {
            // early-forecast input: is_target = 1 for the activities to forecast, 0 for their history rows
            $columns[] = 'is_target';
            foreach ($rows as &$row) {
                $row['is_target'] = in_array(self::activityIdFromCode($row['activity_code']), $targetIds, true) ? 1 : 0;
            }
            unset($row);
        }

        $actPath = $dir . DIRECTORY_SEPARATOR . 'activities.csv';
        $this->writeCsv($actPath, $columns, $rows);

        $comments = [];
        ActivityFeedback::query()
            ->researchUsable()
            ->whereIn('activity_id', $activities->pluck('id'))
            ->orderBy('id')
            ->select(['id', 'activity_id', 'comment'])
            ->chunk(2000, function ($chunk) use (&$comments) {
                foreach ($chunk as $fb) {
                    $text = self::stripPii($fb->comment);
                    if ($text !== '') {
                        $comments[] = ['activity_code' => self::exportCode($fb->activity_id), 'comment' => $text];
                    }
                }
            });
        $comPath = $dir . DIRECTORY_SEPARATOR . 'comments.csv';
        $this->writeCsv($comPath, ['activity_code', 'comment'], $comments);

        if ($manifest) {
            File::put($dir . DIRECTORY_SEPARATOR . 'manifest.json', json_encode($manifest, JSON_PRETTY_PRINT));
        }

        $distribution = array_fill_keys(config('ml.classes'), 0);
        foreach ($rows as $r) {
            if (isset($distribution[$r['effectiveness_class']])) {
                $distribution[$r['effectiveness_class']]++;
            }
        }

        return [
            'n' => count($rows),
            'n_comments' => count($comments),
            'class_distribution' => $distribution,
            'uses_synthetic' => $activities->contains(fn ($a) => $a->is_synthetic),
            'mixed' => $activities->pluck('is_synthetic')->map(fn ($v) => (bool) $v)->unique()->count() > 1,
            // same byte sequence as train.py's dataset_sha256 (activities.csv then comments.csv)
            'dataset_sha256' => hash('sha256', File::get($actPath) . File::get($comPath)),
        ];
    }

    /**
     * One row per activity with the raw inputs of the feature builder (ml/common/features.py).
     */
    public function activityRows(Collection $activities, bool $withLabels): array
    {
        $activities->loadMissing(['evaluationSummary', 'label', 'latestPrediction']);
        $ids = $activities->pluck('id');
        // chronological rank by start date, then id (the order used for "earlier" activities)
        $seq = $activities->sortBy(fn ($a) => [$a->start_date?->timestamp ?? 0, $a->id])->values()
            ->mapWithKeys(fn ($a, $i) => [$a->id => $i + 1]);

        $participantCounts = \App\Models\ActivityParticipant::whereIn('activity_id', $ids)
            ->selectRaw('activity_id, COUNT(*) as n')->groupBy('activity_id')->pluck('n', 'activity_id');
        // rule 9: only research-eligible feedback (consent AND 18+) enters any export, ratings included
        $feedbackStats = ActivityFeedback::researchEligible()->whereIn('activity_id', $ids)
            ->selectRaw('activity_id, COUNT(*) as n, AVG(rating) as mean_rating')
            ->groupBy('activity_id')->get()->keyBy('activity_id');
        $history = $this->programHistory($activities);

        $rows = [];
        foreach ($activities as $activity) {
            $summary = $activity->evaluationSummary;
            if ($summary) {
                $actual = $summary->actual_participants;
                $responses = $summary->evaluation_responses;
                $scale = $summary->rating_scale_max ?: 5;
                $meanRating = $summary->mean_rating;
                $meanSatisfaction = $summary->mean_satisfaction;
            } else {
                // system-native: participants (the coordinator's attendance count overrides the participant table,
                // §23 A6), eligible feedback count and mean rating (scale 1-5)
                $actual = $activity->attendance_count !== null
                    ? (int) $activity->attendance_count
                    : (int) ($participantCounts[$activity->id] ?? 0);
                $stats = $feedbackStats->get($activity->id);
                $responses = $stats ? (int) $stats->n : 0;
                $scale = 5;
                $meanRating = $stats && $stats->mean_rating !== null ? round((float) $stats->mean_rating, 2) : null;
                $meanSatisfaction = $meanRating;
            }
            [$isRepeat, $previous] = $history[$activity->id] ?? [0, 'NONE'];

            $rows[] = [
                'activity_code' => self::exportCode($activity),
                'institution_code' => $activity->institution_code,
                'academic_year' => $activity->academic_year,
                'program_type' => $activity->program_type,
                'partner_community_type' => $activity->partner_community_type,
                'beneficiary_group' => $activity->beneficiary_group,
                'previous_class' => $previous,
                'is_repeat' => $isRepeat,
                'target_participants' => $activity->target_participants,
                'actual_participants' => $actual,
                'evaluation_responses' => $responses,
                'rating_scale_max' => $scale,
                'mean_rating' => $meanRating,
                'mean_satisfaction' => $meanSatisfaction,
                'effectiveness_class' => $withLabels ? ($activity->label?->final_class ?? '') : '',
                'is_synthetic' => $activity->is_synthetic ? 1 : 0,
                'program_code' => $activity->project_id ? 'P' . $activity->project_id : '',
                'seq' => $seq[$activity->id],
                'month' => $activity->start_date?->month,
                'known_class' => $activity->label?->final_class ?? $activity->latestPrediction?->predicted_class ?? '',
            ];
        }

        return $rows;
    }

    /**
     * previous_class / is_repeat: the final label (else latest prediction) of the previous run of the same
     * program (project_id) at the same institution, ordered by academic year, start date and id.
     *
     * @return array<int, array{0:int,1:string}>
     */
    public function programHistory(Collection $activities): array
    {
        $projectIds = $activities->pluck('project_id')->filter()->unique();
        if ($projectIds->isEmpty()) {
            return [];
        }
        $runs = Activity::query()
            ->whereIn('project_id', $projectIds)
            ->with(['label:id,activity_id,final_class', 'latestPrediction'])
            ->get(['id', 'project_id', 'institution_code', 'academic_year', 'start_date']);

        $out = [];
        $groups = $runs->groupBy(fn ($a) => $a->project_id . '|' . $a->institution_code);
        foreach ($groups as $group) {
            $sorted = $group->sort(function ($a, $b) {
                return [(string) $a->academic_year, $a->start_date?->timestamp ?? 0, $a->id]
                    <=> [(string) $b->academic_year, $b->start_date?->timestamp ?? 0, $b->id];
            })->values();
            $previous = null;
            foreach ($sorted as $run) {
                if ($previous === null) {
                    $out[$run->id] = [0, 'NONE'];
                } else {
                    $class = $previous->label?->final_class ?? $previous->latestPrediction?->predicted_class ?? 'NONE';
                    $out[$run->id] = [1, $class];
                }
                $previous = $run;
            }
        }

        return $out;
    }

    private function writeCsv(string $path, array $columns, array $rows): void
    {
        $fh = fopen($path, 'w');
        fputcsv($fh, $columns, ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($fh, array_map(fn ($c) => $row[$c] ?? '', $columns), ',', '"', '');
        }
        fclose($fh);
    }
}
