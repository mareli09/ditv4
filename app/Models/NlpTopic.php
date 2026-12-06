<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NlpTopic extends Model
{
    protected $fillable = ['nlp_topic_set_id', 'topic_index', 'top_terms', 'label', 'concern_category'];

    protected $casts = [
        'top_terms' => 'array',
    ];

    public function topicSet()
    {
        return $this->belongsTo(NlpTopicSet::class, 'nlp_topic_set_id');
    }

    public function sentiments()
    {
        return $this->hasMany(FeedbackSentiment::class);
    }

    public function displayName(): string
    {
        return $this->label ?: 'Topic ' . $this->topic_index . ': ' . implode(', ', array_slice($this->top_terms ?? [], 0, 3));
    }
}
