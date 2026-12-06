<?php

namespace App\Jobs;

use App\Services\NlpAnalysisService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Lexicon sentiment for consented comments. With ids: just those comments (on feedback save);
 * without: the full batch, including the feedback-analysis topic refit.
 */
class AnalyzeFeedbackSentimentJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public ?array $feedbackIds = null)
    {
        $this->timeout = config('ml.timeout') + 60;
    }

    public function handle(NlpAnalysisService $nlp): void
    {
        try {
            $nlp->analyze($this->feedbackIds);
        } catch (\Throwable $e) {
            // Saving feedback must never fail because Python is unavailable; ml:analyze-feedback can be re-run.
            Log::warning('4CESO sentiment analysis failed: ' . $e->getMessage());
        }
    }
}
