<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Scopes\ThroughActivityScope;
use Illuminate\Database\Eloquent\Model;

class ActivityEvaluationSummary extends Model
{
    use HasFactory;

    protected $fillable = [
        'activity_id', 'actual_participants', 'evaluation_responses',
        'rating_scale_max', 'mean_rating', 'mean_satisfaction',
    ];

    protected $casts = [
        'mean_rating' => 'float',
        'mean_satisfaction' => 'float',
    ];

    protected static function booted(): void
    {
        // partner users see only rows of their institution's activities (CLAUDE.md rule 10)
        static::addGlobalScope(new ThroughActivityScope());
    }

    public function activity()
    {
        return $this->belongsTo(Activity::class);
    }
}
