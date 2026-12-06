<?php

namespace Database\Seeders;

use App\Services\OutreachImportService;
use Illuminate\Database\Seeder;

/**
 * Loads the 4CESO synthetic demonstration data (520 activities, ~6,300 comments, two simulated raters).
 * Called from DatabaseSeeder only when ML_ALLOW_SYNTHETIC=true.
 */
class SyntheticOutreachSeeder extends Seeder
{
    public function run(OutreachImportService $import): void
    {
        if (!config('ml.allow_synthetic')) {
            $this->command?->warn('Skipped synthetic data (ML_ALLOW_SYNTHETIC=false).');

            return;
        }
        if ($import->syntheticLoaded()) {
            $this->command?->info('Synthetic data already loaded.');

            return;
        }
        $result = $import->importSynthetic();
        $this->command?->info("Synthetic demo: {$result['activities']} activities, {$result['comments']} comments. " . config('ml.synthetic_banner'));
        $this->command?->line('Next: php artisan ml:analyze-feedback && php artisan ml:train --synthetic');
    }
}
