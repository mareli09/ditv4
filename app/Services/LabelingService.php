<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\ActivityLabel;
use App\Models\ActivityLabelRating;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Rubric v1 two-rater labeling (CLAUDE.md §9).
 * Total 4-16 -> HIGH 13-16, MODERATE 9-12, LOW 4-8.
 */
class LabelingService
{
    public const CRITERIA = ['objectives', 'outcomes', 'implementation', 'sustainability'];

    public static function classForScore(int $total): string
    {
        if ($total >= 13) {
            return 'HIGH';
        }

        return $total >= 9 ? 'MODERATE' : 'LOW';
    }

    /**
     * Save (or update) one rater's rubric scores and finalize the label when both raters have rated.
     */
    public function rate(Activity $activity, User $rater, array $criteria, ?string $notes = null): ActivityLabelRating
    {
        $scores = [];
        foreach (self::CRITERIA as $key) {
            $scores[$key] = (int) $criteria[$key];
        }
        $total = array_sum($scores);

        return DB::transaction(function () use ($activity, $rater, $scores, $total, $notes) {
            $rating = ActivityLabelRating::updateOrCreate(
                ['activity_id' => $activity->id, 'rater_id' => $rater->id],
                [
                    'criteria' => $scores,
                    'total_score' => $total,
                    'class' => self::classForScore($total),
                    'notes' => $notes,
                ]
            );

            AuditLog::record('label.rate', $activity, ['class' => $rating->class, 'total' => $total]);
            $this->finalizeIfAgreed($activity);

            return $rating;
        });
    }

    /**
     * Two ratings that agree -> final label (method = agreement). Disagreements wait for consensus.
     */
    public function finalizeIfAgreed(Activity $activity): ?ActivityLabel
    {
        $ratings = $activity->labelRatings()->orderBy('created_at')->orderBy('id')->take(2)->get();
        if ($ratings->count() < 2) {
            return null;
        }
        $existing = $activity->label;
        if ($existing && $existing->method === 'consensus') {
            return $existing;
        }
        if ($ratings[0]->class !== $ratings[1]->class) {
            // a rater changed their rating after an agreement: the old agreement no longer holds
            if ($existing) {
                $existing->delete();
            }

            return null;
        }

        return ActivityLabel::updateOrCreate(
            ['activity_id' => $activity->id],
            ['final_class' => $ratings[0]->class, 'method' => 'agreement', 'decided_by' => null,
             'rubric_version' => config('ml.rubric_version')]
        );
    }

    public function recordConsensus(Activity $activity, User $decider, string $class): ActivityLabel
    {
        $label = ActivityLabel::updateOrCreate(
            ['activity_id' => $activity->id],
            ['final_class' => $class, 'method' => 'consensus', 'decided_by' => $decider->id,
             'rubric_version' => config('ml.rubric_version')]
        );
        AuditLog::record('label.consensus', $activity, ['class' => $class]);

        return $label;
    }

    /**
     * Cohen's kappa between rater 1 and rater 2 (first and second rating per activity) over all
     * double-rated activities, optionally restricted to synthetic or real records (and without pilot records,
     * which are never training data).
     */
    public function kappa(?bool $synthetic = null, bool $includePilot = true): array
    {
        $query = ActivityLabelRating::query()
            ->join('activities', 'activities.id', '=', 'activity_label_ratings.activity_id')
            ->select('activity_label_ratings.activity_id', 'activity_label_ratings.class')
            ->orderBy('activity_label_ratings.activity_id')
            ->orderBy('activity_label_ratings.created_at')
            ->orderBy('activity_label_ratings.id');
        if ($synthetic !== null) {
            $query->where('activities.is_synthetic', $synthetic);
        }
        if (!$includePilot) {
            $query->where('activities.data_source', '!=', 'pilot');
        }

        $pairs = [];
        foreach ($query->get()->groupBy('activity_id') as $rows) {
            if ($rows->count() >= 2) {
                $pairs[] = [$rows[0]->class, $rows[1]->class];
            }
        }

        $kappa = self::cohenKappa($pairs);

        return ['kappa' => $kappa, 'n' => count($pairs), 'band' => self::kappaBand($kappa)];
    }

    public static function cohenKappa(array $pairs): ?float
    {
        $n = count($pairs);
        if ($n === 0) {
            return null;
        }
        $classes = config('ml.classes');
        $agree = 0;
        $c1 = array_fill_keys($classes, 0);
        $c2 = array_fill_keys($classes, 0);
        foreach ($pairs as [$a, $b]) {
            $agree += $a === $b ? 1 : 0;
            $c1[$a]++;
            $c2[$b]++;
        }
        $po = $agree / $n;
        $pe = 0.0;
        foreach ($classes as $c) {
            $pe += ($c1[$c] / $n) * ($c2[$c] / $n);
        }
        if ($pe >= 1.0) {
            return 1.0;
        }

        return round(($po - $pe) / (1 - $pe), 4);
    }

    /** Landis & Koch interpretation band. */
    public static function kappaBand(?float $k): string
    {
        return match (true) {
            $k === null => 'not available',
            $k < 0 => 'poor',
            $k <= 0.20 => 'slight',
            $k <= 0.40 => 'fair',
            $k <= 0.60 => 'moderate',
            $k <= 0.80 => 'substantial',
            default => 'almost perfect',
        };
    }
}
