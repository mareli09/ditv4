<?php

namespace App\Services;

use App\Models\ActivityFeedback;
use App\Models\AuditLog;
use App\Models\SentimentAnnotation;
use App\Models\SentimentAnnotationItem;
use App\Models\SentimentAnnotationSet;
use App\Models\User;
use App\Support\Agreement;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Sentiment annotation module (CLAUDE.md §23 B2). Replaces the generator-only lexicon agreement figure with
 * human labels of real pilot comments.
 *
 * - Sample: research-usable (rule 9) comments of pilot activities, stratified by institution (proportional,
 *   largest remainder), seeded. If fewer real comments exist than the sample size, the set may be topped up with
 *   synthetic comments; those items are flagged and reported separately.
 * - Two assigned annotators label each comment blind to each other and to the lexicon label.
 * - Final label = the shared label when both agree, else the consensus label recorded by the researcher.
 */
class AnnotationService
{
    public const LABELS = ['positive', 'neutral', 'negative'];

    /** Host users who may be assigned as annotators. */
    public function eligibleAnnotators(): Collection
    {
        return User::whereNull('partner_institution_id')->whereIn('role', ['Researcher', 'CESO'])
            ->orderBy('name')->get(['id', 'name', 'role']);
    }

    /** Research-usable comments of pilot activities: [feedback id => institution code]. */
    public function realPool(): Collection
    {
        return DB::table('activity_feedback as f')
            ->join('activities as a', 'a.id', '=', 'f.activity_id')
            ->leftJoin('partner_institutions as p', 'p.id', '=', 'a.partner_institution_id')
            ->where('a.data_source', 'pilot')
            ->where('f.is_synthetic', false)
            ->where('f.consent_research', true)->where('f.age_confirmed_18', true)
            ->whereNotNull('f.comment')->where('f.comment', '!=', '')
            ->orderBy('f.id')
            ->get(['f.id', 'p.code'])
            ->mapWithKeys(fn ($r) => [$r->id => $r->code ?? 'none']);
    }

    /** Research-usable synthetic comments (top-up pool): ids in order. */
    public function syntheticPool(): array
    {
        return ActivityFeedback::withoutGlobalScopes()->researchUsable()->where('is_synthetic', true)
            ->orderBy('id')->pluck('id')->all();
    }

    /**
     * Create a set. $data: name, sample_size, annotator_1_id, annotator_2_id, topup (bool), seed (default 42).
     * @return SentimentAnnotationSet
     */
    public function create(array $data, ?User $by = null): SentimentAnnotationSet
    {
        $size = (int) $data['sample_size'];
        $seed = (int) ($data['seed'] ?? 42);
        $a1 = User::findOrFail($data['annotator_1_id']);
        $a2 = User::findOrFail($data['annotator_2_id']);
        $eligible = $this->eligibleAnnotators()->pluck('id');
        if ($a1->id === $a2->id || !$eligible->contains($a1->id) || !$eligible->contains($a2->id)) {
            throw new \InvalidArgumentException('Choose two different host CESO or Researcher accounts as annotators.');
        }

        $randomizer = new Randomizer(new Mt19937($seed));
        $real = $this->stratifiedSample($this->realPool(), $size, $randomizer);
        $synthetic = [];
        if (!empty($data['topup']) && count($real) < $size) {
            $pool = $this->syntheticPool();
            $pool = $pool ? $randomizer->shuffleArray($pool) : [];
            $synthetic = array_slice($pool, 0, $size - count($real));
        }
        if (!$real && !$synthetic) {
            throw new \RuntimeException('No research-eligible pilot comments yet' . (empty($data['topup']) ? ' (tick "top up with synthetic comments" to test the workflow).' : ', and no synthetic comments to top up with.'));
        }

        $entries = [];
        foreach ($real as $id => $code) {
            $entries[] = ['id' => $id, 'synthetic' => false, 'stratum' => $code];
        }
        foreach ($synthetic as $id) {
            $entries[] = ['id' => $id, 'synthetic' => true, 'stratum' => 'synthetic'];
        }
        $entries = $randomizer->shuffleArray($entries);   // mixed order: annotators cannot tell real from synthetic

        return DB::transaction(function () use ($data, $size, $seed, $a1, $a2, $by, $entries, $real, $synthetic) {
            $set = SentimentAnnotationSet::create([
                'name' => $data['name'], 'sample_size' => $size, 'seed' => $seed,
                'annotator_1_id' => $a1->id, 'annotator_2_id' => $a2->id, 'created_by' => $by?->id,
                'n_real' => count($real), 'n_synthetic' => count($synthetic),
            ]);
            foreach (array_chunk($entries, 200, true) as $chunk) {
                $rows = [];
                foreach ($chunk as $pos => $e) {
                    $rows[] = ['sentiment_annotation_set_id' => $set->id, 'activity_feedback_id' => $e['id'],
                        'is_synthetic' => $e['synthetic'], 'stratum' => $e['stratum'], 'position' => $pos + 1];
                }
                SentimentAnnotationItem::insert($rows);
            }
            AuditLog::record('annotation.set_created', $set, ['n_real' => count($real), 'n_synthetic' => count($synthetic),
                'seed' => $seed, 'annotators' => [$a1->id, $a2->id]]);

            return $set;
        });
    }

    /**
     * Proportional stratified sample without replacement. $pool: [id => stratum]. Returns [id => stratum].
     * All of the pool when it is not larger than $size.
     */
    public function stratifiedSample(Collection $pool, int $size, Randomizer $randomizer): array
    {
        if ($pool->count() <= $size) {
            return $pool->all();
        }
        $byStratum = [];
        foreach ($pool as $id => $s) {
            $byStratum[$s][] = $id;
        }
        ksort($byStratum);
        $total = $pool->count();
        $quota = [];
        $remainders = [];
        foreach ($byStratum as $s => $ids) {
            $exact = $size * count($ids) / $total;
            $quota[$s] = (int) floor($exact);
            $remainders[$s] = $exact - $quota[$s];
        }
        arsort($remainders);   // largest remainder first; ties keep stratum order (stable sort)
        foreach (array_slice(array_keys($remainders), 0, $size - array_sum($quota)) as $s) {
            $quota[$s]++;
        }
        $picked = [];
        foreach ($byStratum as $s => $ids) {
            foreach (array_slice($randomizer->shuffleArray($ids), 0, $quota[$s]) as $id) {
                $picked[$id] = $s;
            }
        }

        return $picked;
    }

    /** The next item this annotator has not labeled yet, or null when done. */
    public function nextFor(SentimentAnnotationSet $set, User $user): ?SentimentAnnotationItem
    {
        return $set->items()->whereDoesntHave('annotations', fn ($q) => $q->where('annotator_id', $user->id))
            ->with('feedback:id,comment')->first();
    }

    public function progress(SentimentAnnotationSet $set): array
    {
        $total = $set->items()->count();
        $counts = SentimentAnnotation::whereIn('sentiment_annotation_item_id', $set->items()->select('id'))
            ->selectRaw('annotator_id, COUNT(*) as n')->groupBy('annotator_id')->pluck('n', 'annotator_id');

        return ['total' => $total,
            'annotator_1' => (int) ($counts[$set->annotator_1_id] ?? 0),
            'annotator_2' => (int) ($counts[$set->annotator_2_id] ?? 0)];
    }

    public function label(SentimentAnnotationSet $set, SentimentAnnotationItem $item, User $user, string $label): void
    {
        abort_unless($set->isAnnotator($user) && $item->sentiment_annotation_set_id === $set->id, 403);
        abort_if($set->closed_at !== null, 409, 'This annotation set is closed.');
        SentimentAnnotation::updateOrCreate(
            ['sentiment_annotation_item_id' => $item->id, 'annotator_id' => $user->id], ['label' => $label]);
    }

    /** Items of a set with both annotations, the lexicon label and the final label. */
    public function rows(SentimentAnnotationSet $set): Collection
    {
        $items = $set->items()->with(['annotations', 'feedback.sentiment'])->get();

        return $items->map(function (SentimentAnnotationItem $item) use ($set) {
            $byAnnotator = $item->annotations->pluck('label', 'annotator_id');
            $l1 = $byAnnotator[$set->annotator_1_id] ?? null;
            $l2 = $byAnnotator[$set->annotator_2_id] ?? null;
            $final = ($l1 !== null && $l1 === $l2) ? $l1 : $item->consensus_label;

            return (object) [
                'item' => $item,
                'annotator_1' => $l1,
                'annotator_2' => $l2,
                'both' => $l1 !== null && $l2 !== null,
                'disagree' => $l1 !== null && $l2 !== null && $l1 !== $l2,
                'final' => ($l1 !== null && $l2 !== null) ? $final : null,
                'lexicon' => $item->feedback?->sentiment?->label,
                'compound' => $item->feedback?->sentiment?->compound,
            ];
        });
    }

    public function recordConsensus(SentimentAnnotationSet $set, SentimentAnnotationItem $item, string $label, User $by): void
    {
        abort_unless($item->sentiment_annotation_set_id === $set->id, 404);
        $row = $this->rows($set)->first(fn ($r) => $r->item->id === $item->id);
        abort_unless($row && $row->disagree, 422, 'Consensus is recorded only for items the two annotators labeled differently.');
        $item->update(['consensus_label' => $label, 'consensus_by' => $by->id, 'consensus_at' => now()]);
        AuditLog::record('annotation.consensus', $item, ['set' => $set->id, 'label' => $label,
            'annotator_labels' => [$row->annotator_1, $row->annotator_2]]);
    }

    /**
     * Report: annotator agreement (Cohen's κ) and lexicon vs final label, separately for real and synthetic comments.
     */
    public function report(SentimentAnnotationSet $set): array
    {
        $rows = $this->rows($set);
        $groups = ['real' => $rows->where('item.is_synthetic', false), 'synthetic' => $rows->where('item.is_synthetic', true)];
        $out = [
            'set' => ['id' => $set->id, 'name' => $set->name, 'seed' => $set->seed, 'sample_size' => $set->sample_size,
                'n_real' => $set->n_real, 'n_synthetic' => $set->n_synthetic, 'created_at' => $set->created_at?->toIso8601String()],
            'progress' => $this->progress($set),
            'labels' => self::LABELS,
            'strata' => $rows->where('item.is_synthetic', false)->countBy(fn ($r) => $r->item->stratum)->sortKeys()->all(),
            'lexicon_version' => $rows->map(fn ($r) => $r->item->feedback?->sentiment?->lexicon_version)->filter()->unique()->values()->all(),
            'groups' => [],
        ];
        foreach ($groups as $name => $g) {
            $both = $g->where('both', true);
            $final = $both->whereNotNull('final');
            $withLexicon = $final->whereNotNull('lexicon');
            $kappa = Agreement::cohenKappa($both->pluck('annotator_1')->all(), $both->pluck('annotator_2')->all(), self::LABELS);
            $out['groups'][$name] = [
                'n_items' => $g->count(),
                'n_double_labeled' => $both->count(),
                'n_disagreements' => $both->where('disagree', true)->count(),
                'n_consensus_pending' => $both->where('disagree', true)->whereNull('final')->count(),
                'n_final' => $final->count(),
                'n_without_lexicon' => $final->whereNull('lexicon')->count(),
                'annotator_kappa' => $kappa,
                'annotator_kappa_band' => Agreement::band($kappa),
                'annotator_agreement' => $both->count() ? round($both->where('disagree', false)->count() / $both->count(), 4) : null,
                'final_distribution' => array_merge(array_fill_keys(self::LABELS, 0), $final->countBy('final')->all()),
                'lexicon_vs_final' => $withLexicon->isEmpty() ? null : Agreement::metrics(
                    $withLexicon->pluck('final')->all(), $withLexicon->pluck('lexicon')->all(), self::LABELS),
            ];
        }
        $out['warnings'] = [];
        if ($out['groups']['real']['n_final'] < 50) {
            $out['warnings'][] = 'Fewer than 50 real comments with a final label: lexicon accuracy on real comments is descriptive only.';
        }
        if ($set->n_synthetic > 0) {
            $out['warnings'][] = 'Synthetic comments were added to reach the sample size; they are reported separately and are not real outreach feedback.';
        }

        return $out;
    }

    /** One CSV row per item (no names, no user ids; comment text PII-stripped). */
    public function csvRows(SentimentAnnotationSet $set): array
    {
        $out = [['position', 'type', 'stratum', 'comment', 'annotator_1', 'annotator_2', 'consensus', 'final', 'lexicon', 'compound']];
        foreach ($this->rows($set) as $r) {
            $out[] = [$r->item->position, $r->item->is_synthetic ? 'synthetic' : 'real', $r->item->stratum,
                MlExportService::stripPii($r->item->feedback?->comment), $r->annotator_1, $r->annotator_2,
                $r->item->consensus_label, $r->final, $r->lexicon, $r->compound];
        }

        return $out;
    }
}
