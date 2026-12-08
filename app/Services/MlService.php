<?php

namespace App\Services;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Runs the Python NLP/ML scripts in ml/ with the Process facade.
 *
 * Arguments are always passed as an array (never a shell string), and only app-generated
 * values (UUIDs, storage paths, integers) are ever placed in them.
 */
class MlService
{
    public const SCRIPTS = ['healthcheck.py', 'nlp_analyze.py', 'train.py', 'predict.py', 'qr.py', 'sensitivity.py', 'evaluate_pilot.py'];

    public function pythonBinary(): string
    {
        $bin = config('ml.python_bin');

        return $this->isAbsolute($bin) ? $bin : base_path($bin);
    }

    public function mlPath(): string
    {
        $path = config('ml.path');

        return $this->isAbsolute($path) ? $path : base_path($path);
    }

    /** Root of all ML files written by the app (never publicly linked). */
    public function storageRoot(string $sub = ''): string
    {
        return storage_path('app/ml' . ($sub !== '' ? '/' . ltrim($sub, '/') : ''));
    }

    public function runDirectory(string $runId): string
    {
        return $this->storageRoot('runs/' . $runId);
    }

    public function modelDirectory(string $runId): string
    {
        return $this->storageRoot('models/' . $runId);
    }

    /**
     * Run one of the ml/ scripts and return the process result.
     */
    public function run(string $script, array $arguments = [], ?int $timeout = null): ProcessResult
    {
        if (!in_array($script, self::SCRIPTS, true)) {
            throw new RuntimeException("Unknown ML script: {$script}");
        }

        $command = array_merge([$this->pythonBinary(), $script], array_map('strval', $arguments));

        return Process::path($this->mlPath())
            ->timeout($timeout ?? config('ml.timeout'))
            ->env($this->processEnvironment())
            ->run($command);
    }

    /**
     * Environment for the Python process. Under a web server (unlike the CLI) Symfony Process only passes
     * variables that also appear in $_SERVER, which drops SYSTEMROOT & co. on Windows: Python's socket module
     * then fails ("WinError 10106") and scikit-learn/joblib cannot be imported. Pass them explicitly.
     */
    public function processEnvironment(): array
    {
        $env = ['PYTHONIOENCODING' => 'utf-8', 'PYTHONUTF8' => '1'];
        foreach (['SYSTEMROOT', 'WINDIR', 'PATH', 'PATHEXT', 'TEMP', 'TMP', 'COMSPEC', 'USERPROFILE', 'APPDATA',
                  'LOCALAPPDATA', 'HOMEDRIVE', 'HOMEPATH', 'PROGRAMDATA', 'NUMBER_OF_PROCESSORS',
                  'PROCESSOR_ARCHITECTURE', 'HOME', 'LANG'] as $key) {
            $value = getenv($key);
            if ($value !== false && $value !== '') {
                $env[$key] = $value;
            }
        }

        return $env;
    }

    /**
     * Python + library versions, or an error description when Python is not usable.
     */
    public function health(): array
    {
        if (!File::exists($this->pythonBinary())) {
            return ['ok' => false, 'error' => 'Python interpreter not found at ' . $this->pythonBinary()
                . '. Create the virtual environment (see README, "4CESO ML setup").'];
        }

        try {
            $result = $this->run('healthcheck.py', [], 60);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }

        $report = json_decode(trim($result->output()), true);
        if (!is_array($report)) {
            return ['ok' => false, 'error' => trim($result->errorOutput()) ?: 'Unexpected health-check output.'];
        }

        return $report + ['ok' => $result->successful()];
    }

    /** Combined stdout + stderr for ml_runs.log */
    public static function combinedLog(ProcessResult $result): string
    {
        return trim($result->output() . "\n" . $result->errorOutput());
    }

    /** True when $path resolves inside storage/app/ml/models (the only place model artifacts may be loaded from). */
    public function isInsideModelsRoot(string $path): bool
    {
        $root = realpath($this->storageRoot('models'));
        $real = realpath($path);

        return $root !== false && $real !== false && str_starts_with($real, $root . DIRECTORY_SEPARATOR);
    }

    private function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }
}
