<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FeedbackSentiment extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'activity_feedback_id', 'compound', 'label', 'nlp_topic_id', 'lexicon_version', 'analyzed_at',
    ];

    protected $casts = [
        'compound' => 'float',
        'analyzed_at' => 'datetime',
    ];

    public function feedback()
    {
        return $this->belongsTo(ActivityFeedback::class, 'activity_feedback_id');
    }

    public function topic()
    {
        return $this->belongsTo(NlpTopic::class, 'nlp_topic_id');
    }
}
