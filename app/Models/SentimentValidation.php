<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SentimentValidation extends Model
{
    protected $fillable = ['activity_feedback_id', 'source', 'label', 'tagged_by'];

    public function feedback()
    {
        return $this->belongsTo(ActivityFeedback::class, 'activity_feedback_id');
    }
}
