<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\MlRun;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Sensitivity analysis (CLAUDE.md §23 B4): runs ml/sensitivity.py with the hyperparameters of the latest
 * synthetic classifier run and keeps the newest sensitivity.json at storage/app/ml/sensitivity.json
 * (ML Results section 18, the export bundle). Synthetic data only, by construction.
 */
class SensitivityService
{
    public const LATEST = 'sensitivity.json';

    public function __construct(private MlService $ml)
    {
    }

    public function latestPath(): string
    {
        return $this->ml->storageRoot(self::LATEST);
    }

    public function latest(): ?array
    {
        $path = $this->latestPath();
        $data = File::exists($path) ? json_decode(File::get($path), true) : null;

        return is_array($data) && isset($data['results']) ? $data : null;
    }

    /** The main run whose hyperparameters are reused: latest succeeded synthetic classifier run. */
    public function parameterRun(): ?MlRun
    {
        return MlRun::succeeded()->task('classify')->where('uses_synthetic', true)->latest('finished_at')->first();
    }

    /**
     * @param  array{seeds?: string, quick?: bool, n?: int}  $options
     */
    public function run(array $options = []): array
    {
        $seeds = $options['seeds'] ?? '42-46';
        if (!preg_match('/^\d{1,6}(-\d{1,6})?(,\d{1,6}(-\d{1,6})?)*$/', $seeds)) {
            throw new RuntimeException('Seeds must look like "42-46" or "42,43,44".');
        }

        $dir = $this->ml->storageRoot('sensitivity/' . now()->format('Ymd_His'));
        File::ensureDirectoryExists($dir);

        $args = ['--out', $dir, '--seeds', $seeds];
        $paramRun = $this->parameterRun();
        if ($paramRun && is_array($paramRun->results) && isset($paramRun->results['models'])) {
            $paramsFile = $dir . '/main_run_results.json';
            File::put($paramsFile, json_encode($paramRun->results, JSON_UNESCAPED_UNICODE));
            $args = array_merge($args, ['--params', $paramsFile]);
        }
        if (!empty($options['n'])) {
            $args = array_merge($args, ['--n', (int) $options['n']]);
        }
        if (!empty($options['quick'])) {
            $args[] = '--quick';
        }

        $result = $this->ml->run('sensitivity.py', $args, (int) config('ml.sensitivity_timeout', 3600));
        File::put($dir . '/log.txt', MlService::combinedLog($result));
        $output = $dir . '/sensitivity.json';
        if (!$result->successful() || !File::exists($output)) {
            throw new RuntimeException('Sensitivity analysis failed: ' . mb_substr(trim($result->errorOutput() ?: $result->output()), -1000));
        }

        $data = json_decode(File::get($output), true);
        if (!is_array($data) || !isset($data['results'])) {
            throw new RuntimeException('sensitivity.json is not in the expected format.');
        }
        $data['main_run_id'] = $paramRun?->id;
        File::put($this->latestPath(), json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        AuditLog::record('ml.sensitivity', $paramRun, [
            'seeds' => $data['seeds'] ?? null, 'conditions' => array_column($data['conditions'] ?? [], 'key'),
            'quick' => (bool) ($data['quick'] ?? false), 'main_run_id' => $paramRun?->id,
        ]);

        return $data;
    }
}
