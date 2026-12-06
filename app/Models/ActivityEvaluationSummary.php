<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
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

    public function activity()
    {
        return $this->belongsTo(Activity::class);
    }
}
