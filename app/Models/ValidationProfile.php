<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Synthetic holdout profile for expert labeling (CLAUDE.md §23 B3). simulated_class and model_prediction
 * are hidden from the experts (never on the printable cards or the rating sheet).
 */
class ValidationProfile extends Model
{
    protected $fillable = [
        'profile_code', 'activity_id', 'source_activity_code', 'ml_run_id', 'profile', 'simulated_class', 'model_prediction',
    ];

    protected $casts = [
        'profile' => 'array',
        'model_prediction' => 'array',
    ];

    public function activity()
    {
        return $this->belongsTo(Activity::class);
    }

    public function ratings()
    {
        return $this->hasMany(ExpertRating::class);
    }
}
