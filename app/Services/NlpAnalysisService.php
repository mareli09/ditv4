<?php

namespace App\Services;

use App\Models\ActivityFeedback;
use App\Models\ActivityTopicWeight;
use App\Models\NlpTopic;
use App\Models\NlpTopicSet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Lexicon sentiment per comment + feedback-analysis topics (CLAUDE.md §7), via ml/nlp_analyze.py.
 * Only consented / approved-import comments are analyzed.
 */
class NlpAnalysisService
{
    public function __construct(private MlService $ml)
    {
    }

    /**
     * @param  array<int>|null  $feedbackIds  null = full batch (sentiment + topic refit); ids = sentiment only
     */
    public function analyze(?array $feedbackIds = null): array
    {
        $query = ActivityFeedback::query()->researchUsable()->orderBy('id')->select(['id', 'activity_id', 'comment']);
        if ($feedbackIds !== null) {
            $query->whereIn('id', $feedbackIds);
        }

        $dir = $this->ml->storageRoot('nlp/' . Str::uuid());
        File::ensureDirectoryExists($dir, 0750);
        $in = $dir . DIRECTORY_SEPARATOR . 'comments.csv';
        $out = $dir . DIRECTORY_SEPARATOR . 'sentiments.csv';
        $topicsOut = $dir . DIRECTORY_SEPARATOR . 'topics.json';

        $fh = fopen($in, 'w');
        fputcsv($fh, ['id', 'activity_id', 'comment'], ',', '"', '');
        $n = 0;
        $query->chunk(2000, function ($rows) use ($fh, &$n) {
            foreach ($rows as $row) {
                fputcsv($fh, [$row->id, $row->activity_id, MlExportService::stripPii($row->comment)], ',', '"', '');
                $n++;
            }
        });
        fclose($fh);

        if ($n === 0) {
            File::deleteDirectory($dir);

            return ['analyzed' => 0, 'topics' => 0];
        }

        $args = ['--in', $in, '--out', $out, '--k', (string) config('ml.topics_k'), '--seed', (string) config('ml.seed')];
        $batch = $feedbackIds === null;
        if ($batch) {
            array_push($args, '--topics-out', $topicsOut);
        }
        $result = $this->ml->run('nlp_analyze.py', $args);
        if (!$result->successful()) {
            File::deleteDirectory($dir);
            throw new RuntimeException('NLP analysis failed: ' . trim($result->errorOutput() ?: $result->output()));
        }

        $topicMap = [];
        $topicCount = 0;
        if ($batch && File::exists($topicsOut)) {
            [$topicMap, $topicCount] = $this->storeTopics(json_decode(File::get($topicsOut), true) ?: []);
        }

        $analyzed = $this->storeSentiments($out, $topicMap, $batch);
        File::deleteDirectory($dir); // comments copies are not retained

        return ['analyzed' => $analyzed, 'topics' => $topicCount];
    }

    private function storeSentiments(string $path, array $topicMap, bool $batch): int
    {
        [, $rows] = OutreachImportService::readCsv($path);
        $now = now();
        $version = config('ml.lexicon_version');
        $count = 0;
        foreach (array_chunk($rows, 1000) as $chunk) {
            $records = [];
            foreach ($chunk as $r) {
                $record = [
                    'activity_feedback_id' => (int) $r['id'],
                    'compound' => round((float) $r['compound'], 4),
                    'label' => $r['label'],
                    'lexicon_version' => $version,
                    'analyzed_at' => $now,
                ];
                if ($batch) {
                    $record['nlp_topic_id'] = ($r['topic_index'] ?? '') !== '' ? ($topicMap[(int) $r['topic_index']] ?? null) : null;
                }
                $records[] = $record;
            }
            $update = ['compound', 'label', 'lexicon_version', 'analyzed_at'];
            if ($batch) {
                $update[] = 'nlp_topic_id';
            }
            DB::table('feedback_sentiments')->upsert($records, ['activity_feedback_id'], $update);
            $count += count($records);
        }

        return $count;
    }

    /**
     * New analysis topic set; CESO names/categories carry over from the previous set when the top terms overlap.
     *
     * @return array{0: array<int,int>, 1: int}
     */
    private function storeTopics(array $info): array
    {
        if (empty($info['topics'])) {
            return [[], 0];
        }

        return DB::transaction(function () use ($info) {
            $previous = NlpTopicSet::latestAnalysis()?->topics ?? collect();
            $set = NlpTopicSet::create(['ml_run_id' => null, 'k' => (int) $info['k']]);
            $map = [];
            foreach ($info['topics'] as $t) {
                $match = self::bestMatch($t['terms'], $previous);
                $topic = NlpTopic::create([
                    'nlp_topic_set_id' => $set->id,
                    'topic_index' => (int) $t['index'],
                    'top_terms' => $t['terms'],
                    'label' => $match?->label,
                    'concern_category' => $match?->concern_category,
                ]);
                $map[(int) $t['index']] = $topic->id;
            }
            $weights = [];
            foreach ($info['activity_weights'] ?? [] as $activityId => $vector) {
                foreach ($vector as $i => $w) {
                    if (isset($map[$i])) {
                        $weights[] = ['activity_id' => (int) $activityId, 'nlp_topic_id' => $map[$i], 'weight' => round((float) $w, 5)];
                    }
                }
            }
            foreach (array_chunk($weights, 1000) as $chunk) {
                ActivityTopicWeight::insert($chunk);
            }
            // keep only the newest analysis topic set (older sets' weights would be stale)
            NlpTopicSet::whereNull('ml_run_id')->where('id', '!=', $set->id)->delete();

            return [$map, count($map)];
        });
    }

    /** Previous topic whose top terms overlap the most (Jaccard >= 0.4) and that CESO has already named. */
    public static function bestMatch(array $terms, $previousTopics): ?NlpTopic
    {
        $best = null;
        $bestScore = 0.4;
        foreach ($previousTopics as $p) {
            if (!$p->label && !$p->concern_category) {
                continue;
            }
            $a = array_unique($terms);
            $b = array_unique($p->top_terms ?? []);
            $union = count(array_unique(array_merge($a, $b)));
            $score = $union ? count(array_intersect($a, $b)) / $union : 0;
            if ($score >= $bestScore) {
                $best = $p;
                $bestScore = $score;
            }
        }

        return $best;
    }
}
