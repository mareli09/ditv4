<?php

namespace App\Jobs;

use App\Models\MlRun;
use App\Services\TrainingService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class TrainModelsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public string $runId)
    {
        $this->timeout = config('ml.timeout') + 120;
    }

    public function handle(TrainingService $training): void
    {
        $run = MlRun::find($this->runId);
        if ($run && in_array($run->status, ['queued', 'running'], true)) {
            $training->execute($run);
        }
    }

    public function failed(\Throwable $e): void
    {
        MlRun::whereKey($this->runId)->update(['status' => 'failed', 'error' => $e->getMessage(), 'finished_at' => now()]);
    }
}
