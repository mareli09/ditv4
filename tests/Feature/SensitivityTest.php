<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\MlRun;
use App\Models\PartnerInstitution;
use App\Models\User;
use App\Services\SensitivityService;
use Database\Seeders\PartnerInstitutionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * Phase 2 B4: sensitivity analysis — command, stored result, ML Results section 18, downloads (CLAUDE.md §23 B4).
 * sensitivity.py itself is tested with pytest (ml/tests/test_sensitivity.py).
 */
class SensitivityTest extends TestCase
{
    use RefreshDatabase;

    private ?string $previous = null;
    private array $existingDirs = [];
    /** @var PendingProcess[] */
    private array $ran = [];

    protected function setUp(): void
    {
        parent::setUp();
        $latest = storage_path('app/ml/' . SensitivityService::LATEST);
        $this->previous = File::exists($latest) ? File::get($latest) : null;
        File::delete($latest);
        File::ensureDirectoryExists(storage_path('app/ml/sensitivity'));
        $this->existingDirs = File::directories(storage_path('app/ml/sensitivity'));
    }

    protected function tearDown(): void
    {
        $latest = storage_path('app/ml/' . SensitivityService::LATEST);
        $this->previous !== null ? File::put($latest, $this->previous) : File::delete($latest);
        foreach (array_diff(File::directories(storage_path('app/ml/sensitivity')), $this->existingDirs) as $dir) {
            File::deleteDirectory($dir);
        }
        parent::tearDown();
    }

    private function sample(array $overrides = []): array
    {
        $res = fn ($s, $n, $c, $t = 0.33) => ['structured_only' => [$s, 0.02], 'nlp_only' => [$n, 0.03], 'combined' => [$c, 0.02],
            'nlp_text_only' => [$t, 0.04]];

        return array_replace([
            'generated_at' => '2026-12-07T01:00:00+00:00', 'seeds' => [42, 43, 44, 45, 46], 'n' => 520, 'k_topics' => 6, 'quick' => false,
            'conditions' => [
                ['key' => 'standard', 'label' => 'Standard', 'comment_signal' => 'on', 'label_noise' => 1.0],
                ['key' => 'null_signal', 'label' => 'Null signal (comments unrelated to quality)', 'comment_signal' => 'off', 'label_noise' => 1.0],
            ],
            'algorithms' => ['random_forest', 'svm'], 'feature_sets' => ['structured_only', 'nlp_only', 'combined'],
            'diagnostic_feature_sets' => ['nlp_text_only'],
            'reference_algorithm' => 'random_forest',
            'params' => [], 'params_source' => ['run_id' => 'abcdef12-0000', 'per_algorithm' => []],
            'protocol' => ['cv' => 'RepeatedStratifiedKFold(n_splits=5, n_repeats=5)'],
            'results' => [
                'standard' => ['random_forest' => $res(0.631, 0.671, 0.702), 'svm' => $res(0.611, 0.641, 0.672)],
                'null_signal' => ['random_forest' => $res(0.631, 0.337, 0.625, 0.352), 'svm' => $res(0.611, 0.321, 0.604)],
            ],
            'chance' => ['standard' => [0.331, 0.01], 'null_signal' => [0.331, 0.01]],
            'diagnostics' => ['standard' => ['rater_kappa' => [0.69, 0.02], 'sentiment_gap_high_low' => [0.62, 0.03]],
                'null_signal' => ['rater_kappa' => [0.69, 0.02], 'sentiment_gap_high_low' => [0.01, 0.02]]],
            'per_seed' => [],
            'readings' => ['Null-signal control (Random Forest): NLP-only macro-F1 0.34 ± 0.03 against chance 0.33 ± 0.01 — about chance.'],
            'warnings' => [], 'elapsed_seconds' => 900.5,
        ], $overrides);
    }

    private function fakePython(?array $output = null, int $exit = 0): void
    {
        Process::fake(function (PendingProcess $process) use ($output, $exit) {
            $this->ran[] = $process;
            $command = $process->command;
            $i = array_search('--out', $command, true);
            if ($i !== false && $output !== null) {
                File::ensureDirectoryExists($command[$i + 1]);
                File::put($command[$i + 1] . '/sensitivity.json', json_encode($output));
            }

            return Process::result('done', $exit ? 'boom: generator failed' : '', $exit);
        });
    }

    private function mainRun(): MlRun
    {
        return MlRun::create(['status' => 'succeeded', 'task' => 'classify', 'uses_synthetic' => true, 'finished_at' => now(),
            'results' => ['run_id' => 'main', 'selection' => ['best' => 'svm'],
                'models' => [['algorithm' => 'svm', 'best_params' => ['C' => 0.1, 'gamma' => 'scale']]]]]);
    }

    public function test_command_runs_sensitivity_py_with_the_main_runs_hyperparameters(): void
    {
        $run = $this->mainRun();
        $this->fakePython($this->sample());

        $this->artisan('ml:sensitivity')
            ->expectsOutputToContain('Null-signal control')
            ->assertExitCode(0);

        $command = $this->ran[0]->command;
        $this->assertSame('sensitivity.py', $command[1]);
        $this->assertContains('--seeds', $command);
        $this->assertSame('42-46', $command[array_search('--seeds', $command, true) + 1]);
        $params = $command[array_search('--params', $command, true) + 1];
        $this->assertSame('svm', json_decode(File::get($params), true)['models'][0]['algorithm']);

        $latest = app(SensitivityService::class)->latest();
        $this->assertSame($run->id, $latest['main_run_id']);
        $this->assertSame(0.337, $latest['results']['null_signal']['random_forest']['nlp_only'][0]);
        $this->assertTrue(AuditLog::where('action', 'ml.sensitivity')->where('subject_id', $run->id)->exists());
    }

    public function test_without_a_synthetic_run_no_params_file_is_passed(): void
    {
        MlRun::create(['status' => 'succeeded', 'task' => 'classify', 'uses_synthetic' => false, 'finished_at' => now(),
            'results' => ['models' => []]]);
        $this->fakePython($this->sample());

        $this->artisan('ml:sensitivity --seeds=42 --quick')->assertExitCode(0);

        $this->assertNotContains('--params', $this->ran[0]->command);
        $this->assertContains('--quick', $this->ran[0]->command);
    }

    public function test_failure_keeps_the_previous_result(): void
    {
        File::put(storage_path('app/ml/sensitivity.json'), json_encode($this->sample(['elapsed_seconds' => 7.5])));
        $this->fakePython(null, 2);

        $this->artisan('ml:sensitivity')->expectsOutputToContain('Sensitivity analysis failed')->assertExitCode(1);

        $this->assertSame(7.5, app(SensitivityService::class)->latest()['elapsed_seconds']);
    }

    public function test_invalid_seeds_are_refused_before_python_runs(): void
    {
        $this->fakePython($this->sample());

        $this->artisan('ml:sensitivity', ['--seeds' => '42; rm -rf /'])->assertExitCode(1);

        $this->assertEmpty($this->ran);
    }

    public function test_ml_results_page_shows_section_18_or_an_empty_state(): void
    {
        $ceso = $this->userWithRole('CESO');
        $this->actingAs($ceso)->get('/ceso/ml')->assertOk()
            ->assertSee('Sensitivity analysis')->assertSee('php artisan ml:sensitivity');

        File::put(storage_path('app/ml/sensitivity.json'), json_encode($this->sample()));
        $this->actingAs($ceso)->get('/ceso/ml')->assertOk()
            ->assertSee('id="sensitivity-table"', false)
            ->assertSee('Null signal (comments unrelated to quality)')
            ->assertSee('0.337 ± 0.030')
            ->assertSee('about chance')
            ->assertSee('NLP text only*')
            ->assertSee('0.352 ± 0.040')
            ->assertSee(config('ml.synthetic_banner'))
            ->assertSee('sensitivityChart');
    }

    public function test_downloads_for_host_users_only(): void
    {
        File::put(storage_path('app/ml/sensitivity.json'), json_encode($this->sample()));

        $json = $this->actingAs($this->userWithRole('Researcher'))->get('/ceso/ml/sensitivity/download')->assertOk();
        $this->assertSame([42, 43, 44, 45, 46], json_decode($json->streamedContent(), true)['seeds']);
        $csv = $this->actingAs($this->userWithRole('IT'))->get('/ceso/ml/sensitivity/download?type=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('null_signal,random_forest,nlp_only,0.337,0.03,0.331,5', $csv);
        $this->assertStringContainsString('null_signal,random_forest,nlp_text_only,0.352,0.04,0.331,5', $csv);

        $this->seed(PartnerInstitutionSeeder::class);
        $partner = User::factory()->create(['role' => 'CESO', 'email_verified_at' => now(),
            'partner_institution_id' => PartnerInstitution::where('code', 'PHEI-1')->value('id')]);
        $this->actingAs($partner)->get('/ceso/ml/sensitivity/download')->assertForbidden();
        $this->actingAs($this->userWithRole('Community'))->get('/ceso/ml/sensitivity/download')->assertForbidden();
    }
}
