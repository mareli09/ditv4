<?php

namespace App\Jobs;

use App\Models\Activity;
use App\Models\MlForecast;
use App\Services\ForecastService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Lock the early forecast of a newly registered pilot activity (CLAUDE.md §23 A3).
 * When no forecast can be made (Python down, no active forecast model), the job is released with backoff until
 * the activity starts; from then on the forecast is recorded as "missed". The ml:forecast-sweep command is the
 * safety net when no queue worker ran during that period.
 */
class CreateForecastJob implements ShouldQueue
{
    use Queueable;

    /** Backoff between attempts, in seconds (the last value repeats). */
    public const BACKOFF = [60, 300, 900, 1800, 3600];

    public int $tries = 0; // bounded by retryUntil()

    public function __construct(public int $activityId)
    {
        $this->timeout = 360;
    }

    public function retryUntil(): \DateTimeInterface
    {
        $activity = $this->activity();
        $start = $activity ? app(ForecastService::class)->startsAt($activity) : null;

        return ($start && $start->isFuture()) ? $start : now()->addMinutes(5);
    }

    public function handle(ForecastService $forecasts): void
    {
        $activity = $this->activity();
        if (!$activity || !$activity->isPilot()
            || MlForecast::withoutGlobalScopes()->where('activity_id', $activity->id)->exists()) {
            return;
        }
        if ($forecasts->hasStarted($activity)) {
            $forecasts->markMissed($activity);

            return;
        }
        try {
            $forecasts->lock($activity);
        } catch (\Throwable $e) {
            Log::warning("Early forecast for activity {$activity->id} not made yet: " . $e->getMessage());
            $this->release(self::BACKOFF[min(max($this->attempts() - 1, 0), count(self::BACKOFF) - 1)]);
        }
    }

    public function failed(?\Throwable $e): void
    {
        $activity = $this->activity();
        $forecasts = app(ForecastService::class);
        if ($activity && $activity->isPilot() && $forecasts->hasStarted($activity)) {
            $forecasts->markMissed($activity);
        }
    }

    private function activity(): ?Activity
    {
        return Activity::withoutGlobalScopes()->find($this->activityId);
    }
}
