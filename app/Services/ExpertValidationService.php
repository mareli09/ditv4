<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\AuditLog;
use App\Models\ExpertRating;
use App\Models\MlRun;
use App\Models\User;
use App\Models\ValidationProfile;
use App\Support\Agreement;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

/**
 * Expert validation on synthetic HOLDOUT profiles (CLAUDE.md §23 B3).
 *
 * 45 activities (15 per simulated class, seed 42) are drawn from the holdout set of the latest synthetic classifier
 * run, so the model never saw them in training: model-vs-expert results are out-of-sample. Each becomes a readable
 * profile card WITHOUT the simulated class, the model prediction or rater labels. Experts score the four rubric
 * criteria; the report gives Fleiss' kappa among experts, expert consensus vs simulated labels and expert
 * consensus vs model predictions. Rubric content validity (I-CVI, S-CVI/Ave) is computed by the researcher in a
 * spreadsheet (no app feature).
 */
class ExpertValidationService
{
    public const SHEET_COLUMNS = ['expert_code', 'profile_code', 'objectives', 'outcomes', 'implementation', 'sustainability', 'notes'];

    public function expertCodes(): array
    {
        return config('ml.expert_codes', ['E1', 'E2', 'E3']);
    }

    /** Latest succeeded synthetic classifier run that recorded out-of-sample holdout predictions. */
    public function sourceRun(): ?MlRun
    {
        return MlRun::succeeded()->task('classify')->where('uses_synthetic', true)->latest('finished_at')->get()
            ->first(fn (MlRun $run) => !empty($run->results['holdout_predictions']['items']));
    }

    /**
     * Select and store the profiles. Refuses to replace profiles that already have expert ratings unless $force.
     */
    public function make(bool $force = false, ?int $perClass = null, int $seed = 42): array
    {
        $perClass ??= (int) config('ml.profiles_per_class', 15);
        if (!$force && ExpertRating::exists()) {
            throw new RuntimeException('Expert ratings have already been imported for the current profiles. '
                . 'Rebuilding would delete them; use --force only if that is intended.');
        }
        $run = $this->sourceRun();
        if (!$run) {
            throw new RuntimeException('No synthetic classifier run with holdout predictions yet. Train on the synthetic data '
                . '(IT → ML → Train, or php artisan ml:train --synthetic) and try again.');
        }

        $hp = $run->results['holdout_predictions'];
        $items = collect($hp['items'])->keyBy(fn ($it) => MlExportService::activityIdFromCode($it['activity_code']));
        $activities = Activity::query()->whereIn('id', $items->keys()->filter())->where('is_synthetic', true)
            ->with(['evaluationSummary', 'topicWeights.topic', 'feedback' => fn ($q) => $q->researchUsable()->with('sentiment')])
            ->orderBy('id')->get();

        $randomizer = new Randomizer(new Mt19937($seed));
        $selected = collect();
        $shortfall = [];
        foreach (config('ml.classes') as $class) {
            $pool = $activities->filter(fn (Activity $a) => $items[$a->id]['actual'] === $class)->values()->all();
            $pool = $randomizer->shuffleArray($pool);
            if (count($pool) < $perClass) {
                $shortfall[$class] = count($pool);
            }
            $selected = $selected->merge(array_slice($pool, 0, $perClass));
        }
        if ($selected->isEmpty()) {
            throw new RuntimeException('The holdout activities of run ' . $run->id . ' are no longer in the database '
                . '(synthetic data purged or re-imported). Retrain on the synthetic data and try again.');
        }
        // profile codes in random order, so a code never reveals the class
        $selected = collect($randomizer->shuffleArray($selected->all()));

        $created = DB::transaction(function () use ($selected, $items, $run, $hp) {
            ValidationProfile::query()->delete();
            $n = 0;
            foreach ($selected->values() as $i => $activity) {
                $item = $items[$activity->id];
                ValidationProfile::create([
                    'profile_code' => sprintf('VP-%02d', $i + 1),
                    'activity_id' => $activity->id,
                    'source_activity_code' => $activity->activity_code,
                    'ml_run_id' => $run->id,
                    'profile' => $this->buildProfile($activity),
                    'simulated_class' => $item['actual'],
                    'model_prediction' => ['algorithm' => $hp['algorithm'], 'predicted_class' => $item['predicted'],
                        'probabilities' => $item['probabilities'] ?? null, 'run_id' => $run->id, 'out_of_sample' => true],
                ]);
                $n++;
            }

            return $n;
        });

        $summary = ['profiles' => $created, 'run_id' => $run->id, 'algorithm' => $hp['algorithm'], 'per_class' => $perClass,
            'seed' => $seed, 'shortfall' => $shortfall];
        AuditLog::record('validation.profiles', $run, $summary);

        return $summary;
    }

    /** Display fields of one profile card (no class, no prediction, no rater labels, no institution). */
    public function buildProfile(Activity $activity): array
    {
        $s = $activity->evaluationSummary;
        $target = (int) $activity->target_participants;
        $actual = (int) ($s?->actual_participants ?? $activity->attendance_count ?? 0);
        $responses = (int) ($s?->evaluation_responses ?? 0);
        $scale = (int) ($s?->rating_scale_max ?: 5);
        $rating = $s?->mean_rating;
        $satisfaction = $s?->mean_satisfaction;
        $attendance = $target > 0 ? min(1, $actual / $target) : null;
        $responseRate = $actual > 0 ? min(1, $responses / $actual) : null;
        $scaled = fn ($v) => $v !== null && $scale > 1 ? round(max(0, min(1, ($v - 1) / ($scale - 1))) * 100) : null;

        $comments = $activity->feedback
            ->map(fn ($f) => ['text' => MlExportService::stripPii($f->comment), 'label' => $f->sentiment?->label,
                'compound' => $f->sentiment?->compound])
            ->filter(fn ($c) => $c['text'] !== '')->values();
        $analyzed = $comments->filter(fn ($c) => $c['label'] !== null);
        $sentiment = null;
        if ($analyzed->isNotEmpty()) {
            $count = $analyzed->count();
            $sentiment = ['n' => $count] + collect(['positive', 'neutral', 'negative'])
                ->mapWithKeys(fn ($l) => [$l => (int) round(100 * $analyzed->where('label', $l)->count() / $count)])->all();
        }

        $concerns = $activity->topicWeights->sortByDesc('weight')->take(3)
            ->filter(fn ($w) => $w->topic)->map(fn ($w) => $w->topic->displayName())->values()->all();

        [$prior, $later] = $this->programHistory($activity);
        $pct = fn (?float $v) => $v === null ? null : (int) round($v * 100);

        return [
            'program_type' => $activity->program_type,
            'partner_community_type' => $activity->partner_community_type,
            'beneficiary_group' => $activity->beneficiary_group,
            'academic_year' => $activity->academic_year,
            'target_participants' => $target,
            'actual_participants' => $actual,
            'attendance_rate_pct' => $pct($attendance),
            'evaluation_responses' => $responses,
            'response_rate_pct' => $pct($responseRate),
            'rating_scale_max' => $scale,
            'mean_rating' => $rating,
            'mean_satisfaction' => $satisfaction,
            'rating_pct' => $scaled($rating),
            'satisfaction_pct' => $scaled($satisfaction),
            'sentiment' => $sentiment,
            'concerns' => $concerns,
            'comments' => $this->representativeComments($comments),
            'objectives_achieved' => $activity->objectives_achieved,
            'statements' => [
                'outcomes' => $this->outcomeStatement($activity->objectives_achieved, $satisfaction, $scale),
                'implementation' => $this->implementationStatement($actual, $target, $attendance, $responseRate),
                'sustainability' => $this->sustainabilityStatement($prior, $later),
            ],
        ];
    }

    /** Most positive, most negative and most typical comment (by lexicon score); else the first three. */
    private function representativeComments(Collection $comments): array
    {
        $scored = $comments->filter(fn ($c) => $c['compound'] !== null)->sortBy('compound')->values();
        if ($scored->count() < 3) {
            return $comments->take(3)->pluck('text')->all();
        }
        $median = $scored[intdiv($scored->count(), 2)];

        return collect([$scored->last(), $median, $scored->first()])->pluck('text')->unique()->values()->all();
    }

    private function programHistory(Activity $activity): array
    {
        if (!$activity->project_id) {
            return [0, false];
        }
        $siblings = Activity::query()->where('project_id', $activity->project_id)->where('id', '!=', $activity->id)
            ->get(['id', 'start_date']);
        $key = fn ($a) => [optional($a->start_date)->format('Y-m-d') ?? '', $a->id];
        $mine = $key($activity);
        $prior = $siblings->filter(fn ($a) => $key($a) < $mine)->count();

        return [$prior, $siblings->count() > $prior];
    }

    private function outcomeStatement(?string $objectives, ?float $satisfaction, int $scale): string
    {
        $text = match ($objectives) {
            'Fully' => 'The activity report states that all planned objectives were met.',
            'Partly' => 'The activity report states that some of the planned objectives were met.',
            'Not' => 'The activity report states that the planned objectives were not met.',
            default => 'The activity report does not state whether the objectives were met.',
        };

        return $satisfaction !== null
            ? $text . sprintf(' Participants rated their satisfaction %.2f out of %d.', $satisfaction, $scale)
            : $text;
    }

    private function implementationStatement(int $actual, int $target, ?float $attendance, ?float $responseRate): string
    {
        $pct = $attendance === null ? null : (int) round($attendance * 100);
        $text = match (true) {
            $attendance === null => "{$actual} participants attended (no target recorded).",
            $attendance >= 0.85 => "The activity ran as planned: {$actual} of {$target} target participants attended ({$pct}%).",
            $attendance >= 0.60 => "The activity ran with a smaller turnout than planned: {$actual} of {$target} target participants attended ({$pct}%).",
            default => "Turnout fell well below plan: {$actual} of {$target} target participants attended ({$pct}%).",
        };

        return $responseRate !== null
            ? $text . sprintf(' %d%% of attendees returned an evaluation form.', (int) round($responseRate * 100))
            : $text;
    }

    private function sustainabilityStatement(int $prior, bool $later): string
    {
        $run = $prior === 0 ? 'This is the first recorded run of this program at the institution.'
            : 'This is run ' . ($prior + 1) . ' of this program at the institution.';

        return $run . ($later ? ' A later run of the same program is recorded.' : ' No later run of the same program is recorded.');
    }

    // ------------------------------------------------------------------------------------------------ rating sheets

    /** Validate a completed rating sheet (CSV). Returns ['rows' => [...], 'errors' => [line => [msgs]]]. */
    public function validateSheet(string $path): array
    {
        $handle = fopen($path, 'r');
        if ($handle === false) {
            return ['rows' => [], 'errors' => [0 => ['The file could not be read.']]];
        }
        $header = fgetcsv($handle);
        $header = array_map(fn ($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $header ?: []);
        $missing = array_diff(array_slice(self::SHEET_COLUMNS, 0, 6), $header);
        if ($missing) {
            fclose($handle);

            return ['rows' => [], 'errors' => [1 => ['Missing column(s): ' . implode(', ', $missing)
                . '. Use the rating sheet downloaded from this page.']]];
        }

        $profiles = ValidationProfile::pluck('id', 'profile_code');
        $codes = $this->expertCodes();
        $rows = $errors = $seen = [];
        $line = 1;
        while (($data = fgetcsv($handle)) !== false) {
            $line++;
            if (count(array_filter($data, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            $row = array_combine($header, array_pad(array_slice($data, 0, count($header)), count($header), ''));
            $msgs = [];
            $expert = strtoupper(trim($row['expert_code']));
            $profile = strtoupper(trim($row['profile_code']));
            if (!in_array($expert, $codes, true)) {
                $msgs[] = "expert_code must be one of " . implode(', ', $codes);
            }
            if (!$profiles->has($profile)) {
                $msgs[] = "unknown profile_code {$profile}";
            }
            $criteria = [];
            foreach (LabelingService::CRITERIA as $c) {
                $v = trim((string) $row[$c]);
                if (!preg_match('/^[1-4]$/', $v)) {
                    $msgs[] = "{$c} must be a whole number from 1 to 4";
                } else {
                    $criteria[$c] = (int) $v;
                }
            }
            $key = $expert . '|' . $profile;
            if (isset($seen[$key])) {
                $msgs[] = "duplicate row for {$expert} / {$profile} (also on line {$seen[$key]})";
            }
            $seen[$key] = $line;
            if ($msgs) {
                $errors[$line] = $msgs;
                continue;
            }
            $rows[] = ['profile_id' => $profiles[$profile], 'expert_code' => $expert, 'criteria' => $criteria,
                'notes' => mb_substr(trim((string) ($row['notes'] ?? '')), 0, 1000) ?: null];
        }
        fclose($handle);
        if (!$rows && !$errors) {
            $errors[0] = ['The sheet has no rating rows.'];
        }

        return ['rows' => $rows, 'errors' => $errors];
    }

    /** Import a validated sheet: all rows or nothing. */
    public function import(string $path, ?User $user = null): array
    {
        $v = $this->validateSheet($path);
        if ($v['errors']) {
            return ['imported' => 0, 'errors' => $v['errors']];
        }
        DB::transaction(function () use ($v, $user) {
            foreach ($v['rows'] as $r) {
                $total = array_sum($r['criteria']);
                ExpertRating::updateOrCreate(
                    ['validation_profile_id' => $r['profile_id'], 'expert_code' => $r['expert_code']],
                    ['criteria' => $r['criteria'], 'total_score' => $total, 'class' => LabelingService::classForScore($total),
                        'notes' => $r['notes'], 'imported_by' => $user?->id, 'imported_at' => now()]
                );
            }
        });
        $experts = array_values(array_unique(array_column($v['rows'], 'expert_code')));
        AuditLog::record('validation.expert_import', null, ['rows' => count($v['rows']), 'experts' => $experts]);

        return ['imported' => count($v['rows']), 'experts' => $experts, 'errors' => []];
    }

    // ------------------------------------------------------------------------------------------------------ report

    public function report(): array
    {
        $classes = config('ml.classes');
        $profiles = ValidationProfile::with('ratings')->orderBy('profile_code')->get();
        $experts = $profiles->flatMap->ratings->pluck('expert_code')->unique()->sort()->values()->all();
        $perExpert = collect($experts)->mapWithKeys(fn ($e) => [$e => $profiles->filter(
            fn ($p) => $p->ratings->contains('expert_code', $e))->count()])->all();

        $complete = $profiles->filter(fn ($p) => count($experts) >= 2 && $p->ratings->pluck('expert_code')->unique()->count() === count($experts));
        $fleiss = $complete->isNotEmpty()
            ? Agreement::fleissKappa($complete->map(fn ($p) => $p->ratings->sortBy('expert_code')->pluck('class')->all())->values()->all(), $classes)
            : null;

        $pairwise = [];
        foreach ($experts as $i => $a) {
            foreach (array_slice($experts, $i + 1) as $b) {
                $both = $profiles->filter(fn ($p) => $p->ratings->contains('expert_code', $a) && $p->ratings->contains('expert_code', $b));
                $k = Agreement::cohenKappa($both->map(fn ($p) => $p->ratings->firstWhere('expert_code', $a)->class)->all(),
                    $both->map(fn ($p) => $p->ratings->firstWhere('expert_code', $b)->class)->all(), $classes);
                $pairwise[] = ['a' => $a, 'b' => $b, 'n' => $both->count(), 'kappa' => $k, 'band' => Agreement::band($k)];
            }
        }

        $rated = $profiles->filter(fn ($p) => $p->ratings->isNotEmpty())->values();
        $consensus = $rated->map(fn ($p) => $this->consensus($p->ratings))->all();
        $simulated = $rated->pluck('simulated_class')->all();
        $predicted = $rated->map(fn ($p) => $p->model_prediction['predicted_class'] ?? null)->all();

        $meanBySimulated = [];
        foreach ($classes as $c) {
            $scores = $rated->where('simulated_class', $c)->flatMap->ratings->pluck('total_score');
            $meanBySimulated[$c] = $scores->isNotEmpty() ? round($scores->avg(), 2) : null;
        }

        return [
            'n_profiles' => $profiles->count(),
            'n_rated' => $rated->count(),
            'experts' => $experts,
            'ratings_per_expert' => $perExpert,
            'n_complete' => $complete->count(),
            'source_run_id' => $profiles->first()?->ml_run_id,
            'model_algorithm' => $profiles->first()?->model_prediction['algorithm'] ?? null,
            'simulated_distribution' => collect($classes)->mapWithKeys(fn ($c) => [$c => $profiles->where('simulated_class', $c)->count()])->all(),
            'fleiss_kappa' => $fleiss, 'fleiss_band' => Agreement::band($fleiss),
            'pairwise' => $pairwise,
            'consensus_rule' => 'majority class among the experts; without a majority, the class of the median total score',
            // reference first: simulated label as reference for the experts; expert consensus as reference for the model
            'consensus_vs_simulated' => $rated->isNotEmpty() ? Agreement::metrics($simulated, $consensus, $classes) : null,
            'model_vs_consensus' => $rated->isNotEmpty() ? Agreement::metrics($consensus, $predicted, $classes) : null,
            'model_vs_simulated' => $rated->isNotEmpty() ? Agreement::metrics($simulated, $predicted, $classes) : null,
            'mean_total_by_simulated_class' => $meanBySimulated,
            'out_of_sample' => true,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /** Majority class among the experts' ratings; without a majority, the class of the median total score. */
    public function consensus(Collection $ratings): string
    {
        $counts = $ratings->countBy('class')->sortDesc();
        if ($counts->first() > $ratings->count() / 2) {
            return $counts->keys()->first();
        }
        $totals = $ratings->pluck('total_score')->sort()->values();
        $n = $totals->count();
        $median = $n % 2 ? $totals[intdiv($n, 2)] : ($totals[$n / 2 - 1] + $totals[$n / 2]) / 2;

        return LabelingService::classForScore((int) round($median));
    }
}
