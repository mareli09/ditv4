<?php

namespace App\Jobs;

use App\Services\PredictionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class PredictActivitiesJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public bool $includeLabeled = false)
    {
        $this->timeout = config('ml.timeout') + 60;
    }

    public function handle(PredictionService $predictions): void
    {
        try {
            $result = $predictions->predict($this->includeLabeled);
            Cache::put('ml.predict.last', ['ok' => true, 'at' => now()->toDateTimeString()] + $result, now()->addDay());
        } catch (\Throwable $e) {
            Cache::put('ml.predict.last', ['ok' => false, 'at' => now()->toDateTimeString(), 'error' => $e->getMessage()], now()->addDay());
        }
    }
}
