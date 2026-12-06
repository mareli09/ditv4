<?php

namespace App\Support;

use App\Models\Activity;
use App\Models\User;

/**
 * Pilot blinding (CLAUDE.md §23.1): while ML_PILOT_BLIND=true, early forecasts and classifier predictions of pilot
 * activities are hidden from everyone except the Researcher and IT roles. Raters therefore score pilot activities
 * without seeing either. Set ML_PILOT_BLIND=false when the pilot closes.
 */
final class Blinding
{
    /** True when pilot forecasts/predictions must be hidden from this user. */
    public static function hidesFor(?User $user): bool
    {
        return (bool) config('ml.pilot_blind') && !($user?->isBlindingExempt() ?? false);
    }

    /** True when this activity's forecast and prediction must be hidden from this user. */
    public static function hides(?User $user, Activity $activity): bool
    {
        return $activity->isPilot() && self::hidesFor($user);
    }
}
