<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\ActivityEvaluationSummary;
use App\Models\ActivityLabel;
use App\Models\ActivityLabelRating;
use App\Models\AuditLog;
use App\Models\MlRun;
use App\Models\Project;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Historical CSV import (CLAUDE.md §18) and the synthetic demonstration data (§15).
 */
class OutreachImportService
{
    public const ACTIVITY_HEADERS = [
        'activity_code', 'institution_code', 'college', 'program_title', 'program_type', 'academic_year', 'month',
        'year', 'partner_community_type', 'city', 'beneficiary_group', 'target_participants', 'actual_participants',
        'evaluation_responses', 'rating_scale_max', 'mean_rating', 'mean_satisfaction', 'objectives_achieved',
    ];

    /** Extra columns accepted only in the synthetic file (generator/rater columns). */
    public const SYNTHETIC_EXTRA_HEADERS = [
        'is_repeat', 'previous_class', 'label_rater_1', 'label_rater_2', 'effectiveness_class', 'is_synthetic',
    ];

    public const COMMENT_HEADERS = ['activity_code', 'comment'];

    public const SYNTHETIC_COMMENT_EXTRA = ['generator_topic', 'generator_polarity', 'is_synthetic'];

    public const SYNTHETIC_PROJECT_REMARK = '[4CESO synthetic demonstration data]';

    public const RATER_EMAILS = ['rater1@example.com', 'rater2@example.com'];

    // ------------------------------------------------------------------ parsing & validation

    public static function readCsv(string $path): array
    {
        if (!File::exists($path)) {
            throw new RuntimeException("File not found: {$path}");
        }
        $fh = fopen($path, 'r');
        $header = fgetcsv($fh, 0, ',', '"', '');
        if ($header === false) {
            fclose($fh);

            return [[], []];
        }
        $header = array_map(fn ($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $header);
        $rows = [];
        while (($data = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            if ($data === [null] || (count($data) === 1 && trim((string) $data[0]) === '')) {
                continue;
            }
            $rows[] = array_combine($header, array_pad(array_slice($data, 0, count($header)), count($header), ''));
        }
        fclose($fh);

        return [$header, $rows];
    }

    /**
     * Validate both files (header whitelist, types, enums, ranges) without writing anything.
     *
     * @return array{activities: array, comments: array, errors: array, comment_errors: array, header_errors: array}
     */
    public function validate(string $activitiesPath, ?string $commentsPath, bool $synthetic = false): array
    {
        [$header, $rows] = self::readCsv($activitiesPath);
        $headerErrors = [];
        $allowed = $synthetic ? array_merge(self::ACTIVITY_HEADERS, self::SYNTHETIC_EXTRA_HEADERS) : self::ACTIVITY_HEADERS;
        if ($missing = array_diff(self::ACTIVITY_HEADERS, $header)) {
            $headerErrors[] = 'activities.csv is missing columns: ' . implode(', ', $missing);
        }
        if ($unknown = array_diff($header, $allowed)) {
            $headerErrors[] = 'activities.csv has columns that are not allowed: ' . implode(', ', $unknown)
                . ($synthetic ? '' : ' (labels are produced in the Labeling module, not imported)');
        }

        $errors = [];
        $codes = [];
        $existing = Activity::whereNotNull('activity_code')->pluck('activity_code')->flip();
        foreach ($rows as $i => $row) {
            $line = $i + 2;
            $rowErrors = $headerErrors ? [] : $this->validateActivityRow($row, $synthetic);
            $code = trim($row['activity_code'] ?? '');
            if ($code !== '' && isset($codes[$code])) {
                $rowErrors[] = "duplicate activity_code {$code} (also on line {$codes[$code]})";
            }
            if ($code !== '' && isset($existing[$code])) {
                $rowErrors[] = "activity_code {$code} already exists in the database";
            }
            $codes[$code] = $line;
            if ($rowErrors) {
                $errors[$line] = $rowErrors;
            }
        }

        $comments = [];
        $commentErrors = [];
        if ($commentsPath) {
            [$cHeader, $cRows] = self::readCsv($commentsPath);
            $cAllowed = $synthetic ? array_merge(self::COMMENT_HEADERS, self::SYNTHETIC_COMMENT_EXTRA) : self::COMMENT_HEADERS;
            if (array_diff(self::COMMENT_HEADERS, $cHeader) || array_diff($cHeader, $cAllowed)) {
                $headerErrors[] = 'comments.csv must have exactly the columns: ' . implode(', ', self::COMMENT_HEADERS);
            } else {
                foreach ($cRows as $i => $row) {
                    $code = trim($row['activity_code']);
                    $text = trim((string) $row['comment']);
                    if (!isset($codes[$code])) {
                        $commentErrors[$i + 2][] = "activity_code {$code} is not in activities.csv";
                    } elseif ($text === '' || mb_strlen($text) > 2000) {
                        $commentErrors[$i + 2][] = 'comment must be 1-2000 characters';
                    }
                }
                $comments = $cRows;
            }
        }

        return [
            'activities' => $rows,
            'comments' => $comments,
            'errors' => $errors,
            'comment_errors' => $commentErrors,
            'header_errors' => $headerErrors,
        ];
    }

    private function validateActivityRow(array $row, bool $synthetic): array
    {
        $e = [];
        $req = fn ($k) => trim((string) ($row[$k] ?? ''));
        if (!preg_match('/^[A-Za-z0-9_-]{1,40}$/', $req('activity_code'))) {
            $e[] = 'activity_code must be 1-40 letters, digits, - or _';
        }
        if (!preg_match('/^[A-Za-z0-9-]{1,10}$/', $req('institution_code'))) {
            $e[] = 'institution_code must be 1-10 letters, digits or -';
        }
        if ($req('program_title') === '' || mb_strlen($req('program_title')) > 200) {
            $e[] = 'program_title is required (max 200 characters)';
        }
        foreach (['program_type' => 'ml.program_types', 'partner_community_type' => 'ml.partner_community_types',
                  'beneficiary_group' => 'ml.beneficiary_groups', 'objectives_achieved' => 'ml.objectives_achieved'] as $k => $cfg) {
            if ($req($k) !== '' && !in_array($req($k), config($cfg), true)) {
                $e[] = "{$k} '{$req($k)}' is not one of: " . implode(', ', config($cfg));
            }
        }
        foreach (['program_type', 'partner_community_type', 'beneficiary_group'] as $k) {
            if ($req($k) === '') {
                $e[] = "{$k} is required";
            }
        }
        if (!preg_match('/^(\d{4})-(\d{4})$/', $req('academic_year'), $m) || (int) $m[2] !== (int) $m[1] + 1) {
            $e[] = 'academic_year must look like 2024-2025';
        }
        $int = function ($k, $min, $max, $required = true) use ($req, &$e) {
            $v = $req($k);
            if ($v === '' && !$required) {
                return null;
            }
            if (!preg_match('/^\d+$/', $v) || (int) $v < $min || (int) $v > $max) {
                $e[] = "{$k} must be a whole number from {$min} to {$max}";

                return null;
            }

            return (int) $v;
        };
        $int('month', 1, 12);
        $int('year', 2000, 2100);
        $target = $int('target_participants', 1, 100000);
        $actual = $int('actual_participants', 0, 100000);
        $responses = $int('evaluation_responses', 0, 100000);
        $scale = $int('rating_scale_max', 2, 10);
        if ($actual !== null && $responses !== null && $responses > $actual) {
            $e[] = 'evaluation_responses cannot exceed actual_participants';
        }
        foreach (['mean_rating', 'mean_satisfaction'] as $k) {
            $v = $req($k);
            if ($v === '' ) {
                continue;
            }
            if (!is_numeric($v) || (float) $v < 1 || ($scale !== null && (float) $v > $scale)) {
                $e[] = "{$k} must be a number from 1 to rating_scale_max";
            }
        }
        if ($req('city') !== '' && (mb_strlen($req('city')) > 100 || preg_match('/\d/', $req('city')))) {
            $e[] = 'city must be a city name only (no street address)';
        }
        if ($synthetic) {
            foreach (['label_rater_1', 'label_rater_2', 'effectiveness_class'] as $k) {
                if (!in_array($req($k), config('ml.classes'), true)) {
                    $e[] = "{$k} must be HIGH, MODERATE or LOW";
                }
            }
        }

        return $e;
    }

    // ------------------------------------------------------------------ commit

    /**
     * Import validated rows. Imported (real) comments count as approved import: the institution attests consent and
     * adult respondents, so they are stored research-eligible (consent_research = age_confirmed_18 = true, rule 9).
     */
    public function commit(array $validated, bool $synthetic = false): array
    {
        if ($validated['header_errors'] || $validated['errors'] || $validated['comment_errors']) {
            throw new RuntimeException('Fix the validation errors before importing.');
        }
        $source = $synthetic ? 'synthetic' : 'import';
        $raters = $synthetic ? $this->raterAccounts() : [];

        return DB::transaction(function () use ($validated, $synthetic, $source, $raters) {
            $projects = [];
            $idByCode = [];
            $now = now();
            foreach ($validated['activities'] as $row) {
                $inst = trim($row['institution_code']);
                $title = trim($row['program_title']);
                $key = $inst . '|' . $title;
                $date = Carbon::create((int) $row['year'], (int) $row['month'], 15);
                if (!isset($projects[$key])) {
                    $projects[$key] = Project::firstOrCreate(
                        ['title' => "{$title} ({$inst})", 'remarks' => $synthetic ? self::SYNTHETIC_PROJECT_REMARK : '[4CESO historical import]'],
                        [
                            'description' => "{$row['program_type']} outreach program imported from " . ($synthetic ? 'synthetic demonstration data' : 'historical records') . '.',
                            'conducted_by' => trim($row['college']) ?: $inst,
                            'target_audience' => $row['beneficiary_group'],
                            'start_date' => $date,
                            'end_date' => $date,
                            'status' => 'Completed',
                        ]
                    );
                }
                $project = $projects[$key];
                if ($date->lt($project->start_date)) {
                    $project->start_date = $date;
                }
                if ($date->gt($project->end_date)) {
                    $project->end_date = $date;
                }

                $activity = Activity::create([
                    'title' => $title,
                    'venue' => trim($row['city']) ?: null,
                    'start_date' => $date,
                    'end_date' => $date,
                    'conducted_by' => trim($row['college']) ?: null,
                    'description' => "Imported outreach activity ({$row['program_type']}, {$row['beneficiary_group']}).",
                    'entry_code' => Activity::generateEntryCode(),
                    'requires_entry_code' => true,
                    'project_id' => $project->id,
                    'activity_code' => trim($row['activity_code']),
                    'institution_code' => $inst,
                    'college' => trim($row['college']) ?: null,
                    'program_type' => $row['program_type'],
                    'partner_community_type' => $row['partner_community_type'],
                    'beneficiary_group' => $row['beneficiary_group'],
                    'city' => trim($row['city']) ?: null,
                    'academic_year' => $row['academic_year'],
                    'target_participants' => (int) $row['target_participants'],
                    'objectives_achieved' => trim($row['objectives_achieved']) ?: null,
                    'data_source' => $source,
                    'is_synthetic' => $synthetic,
                ]);
                ActivityEvaluationSummary::create([
                    'activity_id' => $activity->id,
                    'actual_participants' => (int) $row['actual_participants'],
                    'evaluation_responses' => (int) $row['evaluation_responses'],
                    'rating_scale_max' => (int) $row['rating_scale_max'],
                    'mean_rating' => $row['mean_rating'] !== '' ? (float) $row['mean_rating'] : null,
                    'mean_satisfaction' => $row['mean_satisfaction'] !== '' ? (float) $row['mean_satisfaction'] : null,
                ]);
                $idByCode[$activity->activity_code] = $activity->id;

                if ($synthetic) {
                    // two simulated expert ratings (class only) + the final label
                    // rater 1 is inserted first, so it stays "rater 1" in the kappa ordering (created_at, id)
                    foreach ([$row['label_rater_1'], $row['label_rater_2']] as $i => $class) {
                        ActivityLabelRating::create([
                            'activity_id' => $activity->id, 'rater_id' => $raters[$i]->id, 'class' => $class,
                            'notes' => 'Simulated rater (synthetic data)',
                        ]);
                    }
                    ActivityLabel::create([
                        'activity_id' => $activity->id,
                        'final_class' => $row['effectiveness_class'],
                        'method' => $row['label_rater_1'] === $row['label_rater_2'] ? 'agreement' : 'consensus',
                        'decided_by' => null,
                        'rubric_version' => config('ml.rubric_version'),
                    ]);
                }
            }
            foreach ($projects as $project) {
                $project->save();
            }

            $nComments = $this->insertComments($validated['comments'], $idByCode, $synthetic);

            return ['activities' => count($idByCode), 'projects' => count($projects), 'comments' => $nComments];
        });
    }

    /** Bulk insert (no model events); generator polarity is kept as a sentiment-validation reference. */
    private function insertComments(array $comments, array $idByCode, bool $synthetic): int
    {
        $now = now();
        $polarity = ['pos' => 'positive', 'neg' => 'negative', 'neu' => 'neutral'];
        $count = 0;
        foreach (array_chunk($comments, 500) as $chunk) {
            $rows = [];
            $labels = [];
            foreach ($chunk as $c) {
                $activityId = $idByCode[trim($c['activity_code'])] ?? null;
                if (!$activityId) {
                    continue;
                }
                $rows[] = [
                    'activity_id' => $activityId, 'user_id' => null, 'role' => 'Community',
                    'source' => $synthetic ? 'synthetic' : 'import', 'rating' => null,
                    'comment' => MlExportService::stripPii($c['comment']), 'consent_research' => true,
                    'age_confirmed_18' => true, 'is_synthetic' => $synthetic, 'created_at' => $now, 'updated_at' => $now,
                ];
                $labels[] = $synthetic ? ($polarity[$c['generator_polarity'] ?? ''] ?? null) : null;
            }
            if (!$rows) {
                continue;
            }
            DB::table('activity_feedback')->insert($rows);
            $count += count($rows);
            if ($synthetic) {
                $ids = DB::table('activity_feedback')->orderByDesc('id')->limit(count($rows))->pluck('id')->reverse()->values();
                $validations = [];
                foreach ($ids as $i => $id) {
                    if ($labels[$i]) {
                        $validations[] = ['activity_feedback_id' => $id, 'source' => 'generator', 'label' => $labels[$i],
                                          'tagged_by' => null, 'created_at' => $now, 'updated_at' => $now];
                    }
                }
                if ($validations) {
                    DB::table('sentiment_validations')->insert($validations);
                }
            }
        }

        return $count;
    }

    /** The two seeded CESO rater accounts used by the synthetic labels. */
    public function raterAccounts(): array
    {
        return array_map(fn ($email, $i) => User::firstOrCreate(
            ['email' => $email],
            ['name' => 'Demo Rater ' . ($i + 1), 'first_name' => 'Demo', 'last_name' => 'Rater ' . ($i + 1),
             'password' => Hash::make(Str::random(32)), 'role' => 'CESO', 'is_active' => 1]
        ), self::RATER_EMAILS, array_keys(self::RATER_EMAILS));
    }

    // ------------------------------------------------------------------ synthetic demo

    public function syntheticLoaded(): bool
    {
        return Activity::where('is_synthetic', true)->exists();
    }

    public function importSynthetic(): array
    {
        if (!config('ml.allow_synthetic')) {
            throw new RuntimeException('Synthetic data is disabled (ML_ALLOW_SYNTHETIC=false).');
        }
        if ($this->syntheticLoaded()) {
            throw new RuntimeException('Synthetic demonstration data is already loaded. Purge it first to reload.');
        }
        $dir = app(MlService::class)->mlPath() . DIRECTORY_SEPARATOR . 'data';
        $validated = $this->validate($dir . DIRECTORY_SEPARATOR . 'synthetic_activities.csv',
            $dir . DIRECTORY_SEPARATOR . 'synthetic_comments.csv', true);
        $result = $this->commit($validated, true);
        AuditLog::record('synthetic.import', null, $result);

        return $result;
    }

    public function purgeSynthetic(): array
    {
        return DB::transaction(function () {
            $activityIds = Activity::where('is_synthetic', true)->pluck('id');
            // runs whose model made locked pilot forecasts are kept with their artifacts (rule 8: the forecast
            // record and the model that produced it stay verifiable)
            $kept = MlRun::where('uses_synthetic', true)
                ->whereHas('models', fn ($q) => $q->whereIn('id', DB::table('ml_forecasts')->whereNotNull('ml_model_id')->select('ml_model_id')))
                ->pluck('id');
            $runs = MlRun::where('uses_synthetic', true)->whereNotIn('id', $kept)->get();
            foreach ($runs as $run) {
                File::deleteDirectory(app(MlService::class)->runDirectory($run->id));
                File::deleteDirectory(app(MlService::class)->modelDirectory($run->id));
            }
            $nRuns = $runs->count();
            MlRun::whereIn('id', $runs->pluck('id'))->delete();

            $nFeedback = 0;
            foreach ($activityIds->chunk(500) as $chunk) {
                $nFeedback += DB::table('activity_feedback')->whereIn('activity_id', $chunk)->delete();
                Activity::whereIn('id', $chunk)->delete();
            }
            $projects = Project::where('remarks', self::SYNTHETIC_PROJECT_REMARK)->whereDoesntHave('activities')->delete();

            $result = ['activities' => $activityIds->count(), 'comments' => $nFeedback, 'projects' => $projects, 'runs' => $nRuns,
                'runs_kept_for_forecasts' => $kept->count()];
            AuditLog::record('synthetic.purge', null, $result);

            return $result;
        });
    }
}
