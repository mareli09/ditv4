<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ActivityLabelRating extends Model
{
    protected $fillable = ['activity_id', 'rater_id', 'criteria', 'total_score', 'class', 'notes'];

    protected $casts = [
        'criteria' => 'array',
    ];

    public function activity()
    {
        return $this->belongsTo(Activity::class);
    }

    public function rater()
    {
        return $this->belongsTo(User::class, 'rater_id');
    }
}
