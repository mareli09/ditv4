<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SentimentAnnotationItem extends Model
{
    public $timestamps = false;

    protected $fillable = ['sentiment_annotation_set_id', 'activity_feedback_id', 'is_synthetic', 'stratum', 'position',
        'consensus_label', 'consensus_by', 'consensus_at'];

    protected $casts = ['is_synthetic' => 'boolean', 'consensus_at' => 'datetime'];

    public function set()
    {
        return $this->belongsTo(SentimentAnnotationSet::class, 'sentiment_annotation_set_id');
    }

    /** Partner scoping does not apply here: annotation is a host-only research activity. */
    public function feedback()
    {
        return $this->belongsTo(ActivityFeedback::class, 'activity_feedback_id')->withoutGlobalScopes();
    }

    public function annotations()
    {
        return $this->hasMany(SentimentAnnotation::class);
    }
}
