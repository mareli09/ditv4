<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\MlRun;
use App\Models\SentimentAnnotationSet;
use App\Models\ValidationProfile;
use Illuminate\Support\Facades\File;
use RuntimeException;
use ZipArchive;

/**
 * Validation exports for the manuscript (CLAUDE.md §23 B5): one dated ZIP with the latest results of every
 * validation step and a manifest of SHA-256 hashes. Aggregates and codes only: no names, user ids or raw comments
 * (annotation item CSVs contain PII-stripped comment text and are included only as the per-item record).
 */
class ValidationBundleService
{
    public function __construct(
        private MlService $ml,
        private SensitivityService $sensitivity,
        private PilotValidationService $pilot,
        private TestReportService $tests,
        private AnnotationService $annotation,
        private ExpertValidationService $experts,
    ) {
    }

    /** @return array{path: string, name: string, manifest: array} */
    public function build(): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('The PHP zip extension is not installed (php-zip).');
        }

        $files = [];   // name => [content, source]
        $missing = [];
        $json = fn ($data) => json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        foreach (['classify' => 'classifier_results.json', 'forecast' => 'forecast_results.json'] as $task => $name) {
            $run = MlRun::succeeded()->task($task)->latest('finished_at')->first();
            if ($run && is_array($run->results)) {
                $files[$name] = [$json($run->results), "ml_runs {$run->id} (" . ($run->uses_synthetic ? 'synthetic' : 'real') . " data, finished {$run->finished_at?->toIso8601String()})"];
            } else {
                $missing[] = $name;
            }
        }

        foreach ([
            'sensitivity.json' => [$this->sensitivity->latestPath(), 'ml:sensitivity (B4)'],
            'pilot_results.json' => [$this->pilot->latestPath(), 'ml:evaluate-pilot (B1)'],
            'test-report.json' => [$this->tests->reportPath(), 'ml:test-report (B6)'],
        ] as $name => [$path, $source]) {
            if (File::exists($path)) {
                $files[$name] = [File::get($path), $source];
            } else {
                $missing[] = $name;
            }
        }

        $sets = SentimentAnnotationSet::orderBy('id')->get();
        foreach ($sets as $set) {
            $files["annotation/set_{$set->id}_report.json"] = [$json($this->annotation->report($set)), "sentiment annotation set {$set->id} (B2)"];
            $files["annotation/set_{$set->id}_items.csv"] = [$this->csv($this->annotation->csvRows($set)), "sentiment annotation set {$set->id}, one row per comment (PII-stripped)"];
        }
        if ($sets->isEmpty()) {
            $missing[] = 'annotation/';
        }

        if (ValidationProfile::exists()) {
            $files['expert_report.json'] = [$json($this->experts->report()), 'expert validation profiles (B3)'];
        } else {
            $missing[] = 'expert_report.json';
        }

        $stamp = now()->format('Ymd_His');
        $manifest = [
            'bundle' => "4ceso_validation_{$stamp}",
            'generated_at' => now()->toIso8601String(),
            'app' => config('app.name'),
            'environment' => app()->environment(),
            'files' => [],
            'missing' => $missing,
            'notes' => [
                'SHA-256 of each file is listed below; verify with sha256sum / Get-FileHash.',
                'Pilot activities are validation data only; they never train a model.',
                'Synthetic results are demonstration results, not real outreach records.',
            ],
        ];
        foreach ($files as $name => [$content, $source]) {
            $manifest['files'][] = ['name' => $name, 'sha256' => hash('sha256', $content), 'bytes' => strlen($content), 'source' => $source];
        }

        $dir = $this->ml->storageRoot('bundles');
        File::ensureDirectoryExists($dir, 0750);
        $path = $dir . DIRECTORY_SEPARATOR . $manifest['bundle'] . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the ZIP file.');
        }
        foreach ($files as $name => [$content]) {
            $zip->addFromString($name, $content);
        }
        $zip->addFromString('manifest.json', $json($manifest));
        $zip->close();

        AuditLog::record('validation.bundle', null, ['bundle' => $manifest['bundle'], 'files' => count($files), 'missing' => $missing,
            'sha256' => hash_file('sha256', $path)]);

        return ['path' => $path, 'name' => $manifest['bundle'] . '.zip', 'manifest' => $manifest];
    }

    private function csv(array $rows): string
    {
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, "\xEF\xBB\xBF");
        foreach ($rows as $r) {
            fputcsv($fh, $r);
        }
        rewind($fh);
        $out = stream_get_contents($fh);
        fclose($fh);

        return $out;
    }
}
