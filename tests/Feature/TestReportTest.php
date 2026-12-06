<?php

namespace Tests\Feature;

use App\Services\TestReportService;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * Phase 2 B6: ml:test-report runs PHPUnit + pytest and writes test-report.json (CLAUDE.md §23 B6).
 * The suites are faked here (the real command would run this very test suite again).
 */
class TestReportTest extends TestCase
{
    private string $fakePython;
    private ?string $previousReport = null;
    private array $existingWorkDirs = [];
    /** @var PendingProcess[] */
    private array $ran = [];

    protected function setUp(): void
    {
        parent::setUp();
        $report = storage_path('app/ml/' . TestReportService::REPORT);
        $this->previousReport = File::exists($report) ? File::get($report) : null;
        File::ensureDirectoryExists(storage_path('app/ml/test-report'));
        $this->existingWorkDirs = File::directories(storage_path('app/ml/test-report'));

        $this->fakePython = storage_path('framework/testing/fake-python' . (PHP_OS_FAMILY === 'Windows' ? '.exe' : ''));
        File::ensureDirectoryExists(dirname($this->fakePython));
        File::put($this->fakePython, '');
        config(['ml.python_bin' => $this->fakePython]);
    }

    protected function tearDown(): void
    {
        $report = storage_path('app/ml/' . TestReportService::REPORT);
        $this->previousReport !== null ? File::put($report, $this->previousReport) : File::delete($report);
        // only the folders made by this test: a real ml:test-report run may be writing its log next to them
        foreach (array_diff(File::directories(storage_path('app/ml/test-report')), $this->existingWorkDirs) as $dir) {
            File::deleteDirectory($dir);
        }
        File::delete($this->fakePython);
        parent::tearDown();
    }

    private const PHPUNIT_PASS = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<testsuites>
  <testsuite name="/app/phpunit.xml" tests="120" assertions="400" errors="0" failures="0" skipped="2" time="61.5">
    <testsuite name="Unit" tests="20" assertions="50" errors="0" failures="0" skipped="0" time="1.5"/>
    <testsuite name="Feature" tests="100" assertions="350" errors="0" failures="0" skipped="2" time="60.0"/>
  </testsuite>
</testsuites>
XML;

    private const PYTEST_FAIL = <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<testsuites name="pytest tests"><testsuite name="pytest" errors="0" failures="1" skipped="0" tests="30" time="95.25">
  <testcase classname="tests.test_train" name="test_schema" time="1.0"/>
  <testcase classname="tests.test_train" name="test_no_leakage" time="1.0"><failure message="boom">trace</failure></testcase>
</testsuite></testsuites>
XML;

    private const PYTEST_PASS = <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<testsuites name="pytest tests"><testsuite name="pytest" errors="0" failures="0" skipped="1" tests="30" time="95.25"></testsuite></testsuites>
XML;

    private function fakeSuites(string $pytestXml, int $pytestExit = 0): void
    {
        Process::fake(function (PendingProcess $process) use ($pytestXml, $pytestExit) {
            $this->ran[] = $process;
            $command = $process->command;
            if (in_array('healthcheck.py', $command, true)) {
                return Process::result(json_encode(['python' => '3.12.1', 'executable' => 'py',
                    'libraries' => ['scikit-learn' => '1.5.0'], 'ok' => true]));
            }
            if (in_array('rev-parse', $command, true)) {
                return Process::result("abc1234\n");
            }
            foreach (['--log-junit' => self::PHPUNIT_PASS, '--junitxml' => $pytestXml] as $flag => $xml) {
                $i = array_search($flag, $command, true);
                if ($i !== false) {
                    File::put($command[$i + 1], $xml);

                    return Process::result('done', '', $flag === '--junitxml' ? $pytestExit : 0);
                }
            }

            return Process::result('');
        });
    }

    public function test_command_writes_the_report_with_counts_per_suite(): void
    {
        $this->fakeSuites(self::PYTEST_PASS);

        $this->artisan('ml:test-report')->assertExitCode(0);

        $report = json_decode(File::get(storage_path('app/ml/test-report.json')), true);
        $this->assertTrue($report['all_passed']);
        $this->assertSame(['tests' => 120, 'failures' => 0, 'errors' => 0, 'skipped' => 2], array_intersect_key($report['suites']['phpunit'], array_flip(['tests', 'failures', 'errors', 'skipped'])));
        $this->assertSame(118, $report['suites']['phpunit']['passed']);
        $this->assertSame('passed', $report['suites']['pytest']['status']);
        $this->assertSame(29, $report['suites']['pytest']['passed']);
        $this->assertSame(150, $report['totals']['tests']);
        $this->assertSame(147, $report['totals']['passed']);
        $this->assertSame(PHP_VERSION, $report['environment']['php']);
        $this->assertSame('3.12.1', $report['environment']['python']);
        $this->assertSame('1.5.0', $report['environment']['libraries']['scikit-learn']);
        $this->assertSame('abc1234', $report['environment']['code_version']);
        $this->assertNotEmpty($report['generated_at']);
    }

    public function test_failures_are_reported_by_name_and_fail_the_command(): void
    {
        $this->fakeSuites(self::PYTEST_FAIL, 1);

        $this->artisan('ml:test-report')
            ->expectsOutputToContain('tests.test_train::test_no_leakage')
            ->assertExitCode(1);

        $report = json_decode(File::get(storage_path('app/ml/test-report.json')), true);
        $this->assertFalse($report['all_passed']);
        $this->assertSame('failed', $report['suites']['pytest']['status']);
        $this->assertSame(1, $report['suites']['pytest']['failures']);
        $this->assertSame(['tests.test_train::test_no_leakage'], $report['suites']['pytest']['failed_tests']);
        $this->assertSame('passed', $report['suites']['phpunit']['status']);
    }

    public function test_phpunit_child_process_never_gets_the_real_database(): void
    {
        $this->fakeSuites(self::PYTEST_PASS);

        $this->artisan('ml:test-report')->assertExitCode(0);

        $phpunit = collect($this->ran)->first(fn (PendingProcess $p) => in_array('--log-junit', $p->command, true));
        $this->assertNotNull($phpunit);
        $env = $phpunit->environment;
        $this->assertSame('sqlite', $env['DB_CONNECTION']);
        $this->assertSame(':memory:', $env['DB_DATABASE']);
        $this->assertSame('testing', $env['APP_ENV']);
        $this->assertStringEndsWith('no-config-cache.php', $env['APP_CONFIG_CACHE']);
        if (File::exists(base_path('.env'))) {
            // every other key from .env is removed from the child's environment (false = unset)
            $keys = array_diff(array_keys(\Dotenv\Dotenv::parse(File::get(base_path('.env')))),
                ['APP_ENV', 'DB_CONNECTION', 'DB_DATABASE']);
            $this->assertNotEmpty($keys);
            foreach ($keys as $key) {
                $this->assertFalse($env[$key], "{$key} from .env must not reach the PHPUnit process");
            }
        }
    }

    public function test_refuses_to_run_in_production(): void
    {
        $this->fakeSuites(self::PYTEST_PASS);
        $this->app['env'] = 'production';

        $this->artisan('ml:test-report')
            ->expectsOutputToContain('does not run in production')
            ->assertExitCode(1);

        $this->assertEmpty(collect($this->ran)->filter(fn (PendingProcess $p) => in_array('--log-junit', $p->command, true)));
    }

    public function test_missing_python_is_reported_as_not_run(): void
    {
        $this->fakeSuites(self::PYTEST_PASS);
        config(['ml.python_bin' => storage_path('framework/testing/no-such-python')]);

        $this->artisan('ml:test-report')->assertExitCode(1);

        $report = json_decode(File::get(storage_path('app/ml/test-report.json')), true);
        $this->assertSame('not_run', $report['suites']['pytest']['status']);
        $this->assertStringContainsString('Python interpreter not found', $report['suites']['pytest']['reason']);
    }
}
