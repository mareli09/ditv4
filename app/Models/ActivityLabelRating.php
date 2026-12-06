<?php

namespace App\Models;

use App\Models\Scopes\ThroughActivityScope;
use Illuminate\Database\Eloquent\Model;

class ActivityLabelRating extends Model
{
    protected $fillable = ['activity_id', 'rater_id', 'criteria', 'total_score', 'class', 'notes'];

    protected $casts = [
        'criteria' => 'array',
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

    public function rater()
    {
        return $this->belongsTo(User::class, 'rater_id');
    }
}
