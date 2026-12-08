<?php

use App\Models\MlRun;
use App\Services\MlExportService;
use App\Services\MlService;
use App\Services\NlpAnalysisService;
use App\Services\OutreachImportService;
use App\Services\PredictionService;
use App\Services\TrainingService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| 4CESO machine-learning decision support
|--------------------------------------------------------------------------
*/

Artisan::command('ml:health', function (MlService $ml) {
    $report = $ml->health();
    if (!$report['ok']) {
        $this->error($report['error'] ?? implode('; ', $report['errors'] ?? ['Python check failed']));
        return 1;
    }
    $this->info('Python ' . $report['python'] . ' (' . $report['executable'] . ')');
    $this->table(['Library', 'Version'], collect($report['libraries'])->map(fn ($v, $k) => [$k, $v ?? 'MISSING'])->values());
    return 0;
})->purpose('Check the Python interpreter and ML libraries');

Artisan::command('ml:import-synthetic', function (OutreachImportService $import) {
    try {
        $r = $import->importSynthetic();
    } catch (\Throwable $e) {
        $this->error($e->getMessage());
        return 1;
    }
    $this->info("Imported {$r['activities']} synthetic activities, {$r['projects']} programs, {$r['comments']} comments (with two simulated rater labels each).");
    $this->warn(config('ml.synthetic_banner'));
    return 0;
})->purpose('Load the synthetic demonstration data (ML_ALLOW_SYNTHETIC=true only)');

Artisan::command('ml:purge-synthetic', function (OutreachImportService $import) {
    $r = $import->purgeSynthetic();
    $this->info("Deleted {$r['activities']} synthetic activities, {$r['comments']} comments, {$r['projects']} programs, {$r['runs']} synthetic training runs.");
    return 0;
})->purpose('Delete every synthetic record (for switching to real data)');

Artisan::command('ml:import {activities : Path to activities.csv} {comments? : Path to comments.csv}', function (OutreachImportService $import) {
    $v = $import->validate($this->argument('activities'), $this->argument('comments'));
    foreach ($v['header_errors'] as $e) {
        $this->error($e);
    }
    foreach (['errors' => 'activities.csv', 'comment_errors' => 'comments.csv'] as $key => $file) {
        foreach (array_slice($v[$key], 0, 50, true) as $line => $msgs) {
            $this->error("{$file} line {$line}: " . implode('; ', $msgs));
        }
    }
    if ($v['header_errors'] || $v['errors'] || $v['comment_errors']) {
        $this->error('Nothing was imported.');
        return 1;
    }
    $r = $import->commit($v);
    \App\Models\AuditLog::record('import.historical', null, $r);
    $this->info("Imported {$r['activities']} activities, {$r['projects']} programs, {$r['comments']} comments. Label them in the Labeling module.");
    return 0;
})->purpose('Import historical outreach activities (and comments) from CSV');

Artisan::command('ml:analyze-feedback', function (NlpAnalysisService $nlp) {
    try {
        $r = $nlp->analyze();
    } catch (\Throwable $e) {
        $this->error($e->getMessage());
        return 1;
    }
    $this->info("Analyzed {$r['analyzed']} consented comments; {$r['topics']} topics extracted.");
    return 0;
})->purpose('Lexicon sentiment + topic extraction for all consented comments');

Artisan::command('ml:export {run? : Existing run id} {--synthetic : Synthetic records only}', function (MlExportService $exporter, MlService $ml) {
    $synthetic = (bool) $this->option('synthetic');
    $dir = $this->argument('run')
        ? $ml->runDirectory(MlRun::findOrFail($this->argument('run'))->id) . '/input'
        : $ml->storageRoot('exports/' . now()->format('Ymd_His'));
    $summary = $exporter->write($dir, $exporter->trainingActivities($synthetic), true);
    $this->info("Exported {$summary['n']} labeled activities and {$summary['n_comments']} comments to {$dir}");
    $this->line('SHA-256: ' . $summary['dataset_sha256']);
    return 0;
})->purpose('Write the anonymized feature-input export');

Artisan::command('ml:train {--synthetic : Train on the synthetic demonstration records} {--allow-mixed : Allow synthetic and real records in one run} {--task=classify : classify (effectiveness classifier) or forecast (early forecast, pre-activity)}', function (TrainingService $training) {
    try {
        $run = $training->createRun(null, (bool) $this->option('synthetic'), (bool) $this->option('allow-mixed'), (string) $this->option('task'));
    } catch (\Throwable $e) {
        $this->error($e->getMessage());
        return 1;
    }
    $this->info("Run {$run->id} ({$run->task}): training (this can take several minutes)...");
    $run = $training->execute($run);
    if ($run->status !== 'succeeded') {
        $this->error('Training failed: ' . $run->error);
        return 1;
    }
    $r = $run->results;
    if ($run->isForecast()) {
        $fc = $r['forecast'];
        $this->comment($fc['label']);
        foreach ($fc['models'] as $i => $m) {
            $this->line(sprintf('  %d. %-24s CV macro-F1 %.3f ± %.3f   holdout macro-F1 %.3f', $i + 1,
                config('ml.algorithms.' . $m['algorithm']), $m['cv']['f1_macro'][0], $m['cv']['f1_macro'][1], $m['holdout']['f1_macro']));
        }
        foreach ($fc['baselines'] as $b) {
            $this->line(sprintf('     baseline %-15s CV macro-F1 %.3f ± %.3f   holdout macro-F1 %.3f', $b['name'],
                $b['cv']['f1_macro'][0], $b['cv']['f1_macro'][1], $b['holdout']['f1_macro']));
        }
        $this->info('Best: ' . config('ml.algorithms.' . $fc['selection']['best']) . ' (' . $fc['selection']['rule_applied'] . ')');
        foreach ($r['warnings'] ?? [] as $w) {
            $this->warn($w);
        }
        $this->line('Activate the forecast model on /it/ml before pilot activities are registered.');
        return 0;
    }
    foreach ($run->modelResults as $m) {
        $this->line(sprintf('  %d. %-24s CV macro-F1 %.3f ± %.3f   holdout macro-F1 %.3f', $m->rank, $m->algorithmName(),
            $m->cv_metrics['f1_macro'][0], $m->cv_metrics['f1_macro'][1], $m->holdout_metrics['f1_macro']));
    }
    $this->info('Best: ' . config('ml.algorithms.' . $r['selection']['best']) . ' (' . $r['selection']['rule_applied'] . ')');
    foreach ($r['warnings'] ?? [] as $w) {
        $this->warn($w);
    }
    $this->line('Activate the model on /it/ml to use it for predictions.');
    return 0;
})->purpose('Train and compare RF, SVM, Naive Bayes and KNN');

Artisan::command('ml:predict {--include-labeled : Also classify labeled activities (actual vs predicted)}', function (PredictionService $predictions) {
    try {
        $r = $predictions->predict((bool) $this->option('include-labeled'));
    } catch (\Throwable $e) {
        $this->error($e->getMessage());
        return 1;
    }
    $this->info("Stored {$r['predicted']} predictions ({$r['model']}).");
    $this->comment(config('ml.disclaimer'));
    return 0;
})->purpose('Classify completed activities with the active model');

Artisan::command('ml:cleanup', function (MlService $ml) {
    $cutoff = now()->subDays(config('ml.retention_days'))->getTimestamp();
    $removed = 0;
    foreach (['runs/*/input', 'exports/*', 'predictions/*', 'nlp/*', 'imports/*'] as $pattern) {
        foreach (File::glob($ml->storageRoot($pattern)) as $path) {
            if (File::isDirectory($path) && File::lastModified($path) < $cutoff) {
                File::deleteDirectory($path);
                $removed++;
            }
        }
    }
    $this->info("Removed {$removed} export folders older than " . config('ml.retention_days') . ' days.');
    return 0;
})->purpose('Delete ML exports older than ML_RETENTION_DAYS');

Schedule::command('ml:cleanup')->daily();

Artisan::command('ml:forecast-sweep', function (\App\Services\ForecastService $forecasts) {
    // Safety net for §23 A3: lock forecasts the queue could not make, and record "missed" once an activity started.
    $pending = \App\Models\Activity::withoutGlobalScopes()->pilot()
        ->whereNotIn('id', \Illuminate\Support\Facades\DB::table('ml_forecasts')->select('activity_id'))->get();
    $locked = $missed = $failed = 0;
    foreach ($pending as $activity) {
        try {
            $forecast = $forecasts->lock($activity);
            $forecast->isLocked() ? $locked++ : $missed++;
        } catch (\Throwable $e) {
            $failed++;
            $this->warn("Activity {$activity->id}: " . $e->getMessage());
        }
    }
    $this->info("Pilot activities without a forecast: {$pending->count()} — locked {$locked}, missed {$missed}, still pending {$failed}.");
    return 0;
})->purpose('Lock pending early forecasts; mark them missed once the activity has started');

Schedule::command('ml:forecast-sweep')->everyFifteenMinutes()->withoutOverlapping();

Artisan::command('ml:sensitivity {--seeds=42-46 : Seeds, e.g. 42-46 or 42,43} {--quick : Tiny protocol for testing the setup (not for reporting)}',
    function (\App\Services\SensitivityService $sensitivity) {
        // CLAUDE.md §23 B4: null-signal and label-noise controls on the synthetic generator
        $main = $sensitivity->parameterRun();
        $this->info('Sensitivity analysis: seeds ' . $this->option('seeds') . ' × 6 conditions × RF and SVM (15–30 minutes)...');
        $this->line($main ? 'Hyperparameters from synthetic classifier run ' . $main->id . '.'
            : 'No synthetic classifier run yet: default hyperparameters are used (run ml:train --synthetic first for reported results).');
        try {
            $r = $sensitivity->run(['seeds' => (string) $this->option('seeds'), 'quick' => (bool) $this->option('quick')]);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return 1;
        }
        $names = config('ml.algorithms');
        $rows = [];
        foreach ($r['conditions'] as $c) {
            foreach ($r['algorithms'] as $algo) {
                $res = $r['results'][$c['key']][$algo];
                $rows[] = [$c['label'], $names[$algo] ?? $algo,
                    ...array_map(fn ($fs) => sprintf('%.3f ± %.3f', $res[$fs][0], $res[$fs][1]), $r['feature_sets']),
                    sprintf('%.3f', $r['chance'][$c['key']][0])];
            }
        }
        $this->table(['Condition', 'Model', 'Structured only', 'NLP only', 'Combined', 'Chance'], $rows);
        foreach ($r['readings'] as $line) {
            $this->line('• ' . $line);
        }
        foreach ($r['warnings'] ?? [] as $w) {
            $this->warn($w);
        }
        $this->comment(config('ml.synthetic_banner'));
        $this->line('Written to ' . $sensitivity->latestPath() . ' (ML Results, section 18).');
        return 0;
    })->purpose('Null-signal and label-noise sensitivity analysis on synthetic data (CLAUDE.md §23 B4)');

Artisan::command('ml:make-profiles {--force : Replace profiles that already have expert ratings (deletes those ratings)}',
    function (\App\Services\ExpertValidationService $service) {
        // CLAUDE.md §23 B3: 45 holdout profiles (15 per simulated class, seed 42) for expert labeling
        try {
            $r = $service->make((bool) $this->option('force'));
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return 1;
        }
        $this->info("Created {$r['profiles']} profiles from the holdout set of run {$r['run_id']} ({$r['algorithm']}).");
        foreach ($r['shortfall'] as $class => $n) {
            $this->warn("Only {$n} holdout activities of class {$class} (target {$r['per_class']}).");
        }
        $this->line('Print the cards and rating sheets on /research/profiles.');
        return 0;
    })->purpose('Build the 45 expert-validation profiles from the synthetic holdout set (CLAUDE.md §23 B3)');

Artisan::command('ml:test-report', function (\App\Services\TestReportService $reports) {
    // CLAUDE.md §23 B6: the manuscript reports these pass/fail counts, not test counts alone.
    $this->info('Running PHPUnit and pytest (several minutes)...');
    try {
        $r = $reports->run();
    } catch (\Throwable $e) {
        $this->error($e->getMessage());
        return 1;
    }
    $rows = [];
    foreach ($r['suites'] as $name => $s) {
        $rows[] = [$name, $s['status'], $s['tests'], $s['passed'], $s['failures'], $s['errors'], $s['skipped'], $s['time_seconds'] . ' s'];
    }
    $t = $r['totals'];
    $rows[] = ['total', $r['all_passed'] ? 'passed' : 'NOT all passed', $t['tests'], $t['passed'], $t['failures'], $t['errors'], $t['skipped'], $r['duration_seconds'] . ' s'];
    $this->table(['Suite', 'Status', 'Tests', 'Passed', 'Failed', 'Errors', 'Skipped', 'Time'], $rows);
    foreach ($r['suites'] as $name => $s) {
        if (!empty($s['reason'])) {
            $this->warn("{$name}: {$s['reason']}");
        }
        foreach ($s['failed_tests'] as $case) {
            $this->error("{$name} failed: {$case}");
        }
    }
    $env = $r['environment'];
    $this->line("PHP {$env['php']}, Laravel {$env['laravel']}, PHPUnit " . ($env['phpunit'] ?? '?') . ', Python ' . ($env['python'] ?? '?')
        . ($env['code_version'] ? ", code {$env['code_version']}" : ''));
    $this->line('Written to ' . $reports->reportPath());
    return $r['all_passed'] ? 0 : 1;
})->purpose('Run PHPUnit + pytest and write storage/app/ml/test-report.json (manuscript test record)');

/*
|--------------------------------------------------------------------------
| Emergency access (works without email; run over SSH on the server)
|--------------------------------------------------------------------------
*/

Artisan::command('access:recover {--link : Email a one-time link to RECOVERY_EMAIL instead of printing a password}',
    function (\App\Services\EmergencyAccessService $access) {
        if ($this->option('link')) {
            if (!$access->isConfigured()) {
                $this->error('RECOVERY_EMAIL is not set in .env.');
                return 1;
            }
            $access->sendLink();
            $this->info('One-time link sent to ' . $access->maskedEmail() . ' (check storage/logs if MAIL_MAILER=log).');
            return 0;
        }

        $password = \Illuminate\Support\Str::password(16, symbols: false);
        $user = $access->restoreAccount($password, 'console');
        $this->info('Recovery IT account restored. Log in, fix the locked accounts, then deactivate it.');
        $this->line("  Email:    {$user->email}");
        $this->line("  Password: {$password}");
        return 0;
    })->purpose('Restore an IT recovery account when nobody can log in');

Artisan::command('ml:evaluate-pilot', function (\App\Services\PilotValidationService $validation) {
    // CLAUDE.md §23 B1: external validation on completed, two-rater-labeled pilot activities (never training data)
    try {
        $r = $validation->run();
    } catch (\Throwable $e) {
        $this->error($e->getMessage());
        return 1;
    }
    $this->info("Evaluated {$r['counts']['n']} pilot activities" . ($r['newly_predicted'] ? " ({$r['newly_predicted']} newly classified)" : '') . '.');
    $fmt = fn ($m, $k) => $m[$k] === null ? '—' : number_format($m[$k], 2) . (isset($m['ci95'][$k]) ? ' [' . implode(', ', array_map(fn ($v) => number_format($v, 2), $m['ci95'][$k])) . ']' : '');
    $rows = [];
    foreach (['classifier' => 'Classifier', 'forecast' => 'Early forecast'] as $key => $name) {
        if ($m = $r[$key]) {
            $rows[] = [$name, $m['n'], $fmt($m, 'accuracy'), $fmt($m, 'f1_macro'), $m['baseline']['class'] . ' ' . number_format($m['baseline']['f1_macro'], 2)];
        }
    }
    $this->table(['vs consensus', 'n', 'Agreement [95% CI]', 'Macro-F1 [95% CI]', 'Majority baseline F1'], $rows);
    $ra = $r['rater_agreement']['overall'];
    $this->line("Rater Cohen's κ: " . ($ra['kappa'] === null ? '—' : number_format($ra['kappa'], 2)) . " ({$ra['band']}, n = {$ra['n']}).");
    foreach ($r['warnings'] as $w) {
        $this->warn($w);
    }
    $this->line('Saved: ' . $validation->latestPath());
    return 0;
})->purpose('External validation of the classifier and early forecast on the pilot (CLAUDE.md §23 B1)');
