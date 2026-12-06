<?php

namespace App\Services;

use Dotenv\Dotenv;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Test-run record for the manuscript (CLAUDE.md §23 B6).
 *
 * Runs the PHPUnit suite and the pytest suite, reads their JUnit XML logs and writes
 * storage/app/ml/test-report.json: date, environment, PHP / Laravel / Python / library versions, and
 * passed / failed / errors / skipped per suite. The manuscript reports these numbers, not test counts alone.
 *
 * Safety: the PHPUnit run must never touch a real database. The child process gets the testing database
 * (in-memory SQLite) explicitly, every variable read from .env is removed from its environment, and the
 * config/route/event caches are bypassed. The command also refuses to run in production (the live server
 * is installed without dev dependencies, so PHPUnit is not there anyway).
 */
class TestReportService
{
    public const REPORT = 'test-report.json';

    public function __construct(private MlService $ml)
    {
    }

    public function reportPath(): string
    {
        return $this->ml->storageRoot(self::REPORT);
    }

    /** Last written report, or null. */
    public function latest(): ?array
    {
        $path = $this->reportPath();
        $data = File::exists($path) ? json_decode(File::get($path), true) : null;

        return is_array($data) ? $data : null;
    }

    public function run(int $timeout = 1800): array
    {
        if (app()->environment('production')) {
            throw new RuntimeException('ml:test-report does not run in production: run it on a development copy '
                . '(the server is installed without PHPUnit, and tests must never run against the live database).');
        }

        $work = $this->ml->storageRoot('test-report/' . now()->format('Ymd_His'));
        File::ensureDirectoryExists($work);

        $started = microtime(true);
        $suites = [
            'phpunit' => $this->runPhpUnit($work, $timeout),
            'pytest' => $this->runPytest($work, $timeout),
        ];

        $totals = ['tests' => 0, 'passed' => 0, 'failures' => 0, 'errors' => 0, 'skipped' => 0];
        foreach ($suites as $suite) {
            foreach ($totals as $key => $_) {
                $totals[$key] += $suite[$key] ?? 0;
            }
        }

        $health = $this->ml->health();
        $report = [
            'generated_at' => now()->toIso8601String(),
            'duration_seconds' => round(microtime(true) - $started, 1),
            'environment' => [
                'app' => config('app.name'),
                'app_env' => app()->environment(),
                'code_version' => $this->codeVersion(),
                'os' => PHP_OS_FAMILY . ' ' . php_uname('r') . ' (' . php_uname('m') . ')',
                'php' => PHP_VERSION,
                'laravel' => app()->version(),
                'phpunit' => $this->composerPackageVersion('phpunit/phpunit'),
                'python' => $health['python'] ?? null,
                'libraries' => $health['libraries'] ?? [],
            ],
            'suites' => $suites,
            'totals' => $totals,
            'all_passed' => collect($suites)->every(fn ($s) => $s['status'] === 'passed'),
            'notes' => [
                'PHPUnit runs on an in-memory SQLite database; pytest runs the ML pipeline tests (feature builder, '
                . 'no-leakage check, results.json schema, forecast features).',
                'Tests reported by PHPUnit as deprecated or risky are counted as passed.',
            ],
        ];

        File::put($this->reportPath(), json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        File::put($work . '/' . self::REPORT, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $report;
    }

    private function runPhpUnit(string $work, int $timeout): array
    {
        $phpunit = base_path('vendor/phpunit/phpunit/phpunit');
        if (!File::exists($phpunit)) {
            return $this->notRun('PHPUnit is not installed (composer install without --no-dev).');
        }

        $junit = $work . '/phpunit.xml';
        $result = Process::path(base_path())
            ->timeout($timeout)
            ->env($this->phpUnitEnvironment($work))
            ->run([PHP_BINARY, $phpunit, '--log-junit', $junit, '--no-progress']);

        return $this->summarize($junit, $result->exitCode(), $result->output() . "\n" . $result->errorOutput());
    }

    private function runPytest(string $work, int $timeout): array
    {
        if (!File::exists($this->ml->pythonBinary())) {
            return $this->notRun('Python interpreter not found at ' . $this->ml->pythonBinary() . '.');
        }

        $junit = $work . '/pytest.xml';
        $result = Process::path($this->ml->mlPath())
            ->timeout($timeout)
            ->env($this->ml->processEnvironment())
            ->run([$this->ml->pythonBinary(), '-m', 'pytest', '-q', 'tests', '--junitxml', $junit, '-p', 'no:cacheprovider']);

        return $this->summarize($junit, $result->exitCode(), $result->output() . "\n" . $result->errorOutput());
    }

    /**
     * Environment for the PHPUnit child process: no inherited .env values (Laravel exports them with putenv),
     * the testing database forced, and no cached config / routes / events.
     */
    private function phpUnitEnvironment(string $work): array
    {
        $env = $this->ml->processEnvironment();
        $envFile = base_path('.env');
        if (File::exists($envFile)) {
            foreach (array_keys(Dotenv::parse(File::get($envFile))) as $key) {
                $env[$key] = false; // false = remove from the child's environment (Symfony Process)
            }
        }

        return array_merge($env, [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'APP_CONFIG_CACHE' => $work . '/no-config-cache.php',
            'APP_ROUTES_CACHE' => $work . '/no-routes-cache.php',
            'APP_EVENTS_CACHE' => $work . '/no-events-cache.php',
        ]);
    }

    private function summarize(string $junit, ?int $exitCode, string $output): array
    {
        if (!File::exists($junit)) {
            return $this->notRun('The suite did not produce a result log (exit code ' . ($exitCode ?? '?') . '). '
                . 'Last output: ' . mb_substr(trim($output), -800), $exitCode);
        }

        $counts = self::parseJunit(File::get($junit));
        $passed = $counts['failures'] === 0 && $counts['errors'] === 0 && $exitCode === 0 && $counts['tests'] > 0;

        return $counts + ['status' => $passed ? 'passed' : 'failed', 'exit_code' => $exitCode];
    }

    private function notRun(string $reason, ?int $exitCode = null): array
    {
        return ['status' => 'not_run', 'reason' => $reason, 'exit_code' => $exitCode,
            'tests' => 0, 'passed' => 0, 'failures' => 0, 'errors' => 0, 'skipped' => 0, 'time_seconds' => 0, 'failed_tests' => []];
    }

    /**
     * Counts from a JUnit XML log (PHPUnit and pytest both write one). Totals are taken from the top-level
     * <testsuite> elements; failing test names are collected from <testcase> elements.
     */
    public static function parseJunit(string $xml): array
    {
        $previous = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml);
        libxml_use_internal_errors($previous);
        if ($doc === false) {
            throw new RuntimeException('Unreadable JUnit log.');
        }

        $suites = $doc->getName() === 'testsuite' ? [$doc] : iterator_to_array($doc->testsuite, false);
        $counts = ['tests' => 0, 'failures' => 0, 'errors' => 0, 'skipped' => 0, 'time_seconds' => 0.0];
        foreach ($suites as $suite) {
            $counts['tests'] += (int) $suite['tests'];
            $counts['failures'] += (int) $suite['failures'];
            $counts['errors'] += (int) $suite['errors'];
            $counts['skipped'] += (int) $suite['skipped'];
            $counts['time_seconds'] += (float) $suite['time'];
        }
        $counts['time_seconds'] = round($counts['time_seconds'], 1);
        $counts['passed'] = max(0, $counts['tests'] - $counts['failures'] - $counts['errors'] - $counts['skipped']);

        $failed = [];
        foreach ($doc->xpath('//testcase[failure or error]') ?: [] as $case) {
            $failed[] = trim(($case['class'] ?: $case['classname']) . '::' . $case['name'], ':');
        }
        $counts['failed_tests'] = array_slice($failed, 0, 50);

        return $counts;
    }

    private function codeVersion(): ?string
    {
        try {
            $result = Process::path(base_path())->timeout(15)->run(['git', 'rev-parse', '--short', 'HEAD']);
        } catch (\Throwable) {
            return null;
        }

        return $result->successful() ? trim($result->output()) : null;
    }

    private function composerPackageVersion(string $package): ?string
    {
        $installed = base_path('vendor/composer/installed.json');
        if (!File::exists($installed)) {
            return null;
        }
        $data = json_decode(File::get($installed), true);
        foreach ($data['packages'] ?? $data ?? [] as $p) {
            if (($p['name'] ?? null) === $package) {
                return ltrim($p['version'] ?? '', 'v') ?: null;
            }
        }

        return null;
    }
}
