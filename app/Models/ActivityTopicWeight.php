<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ActivityTopicWeight extends Model
{
    public $timestamps = false;

    protected $fillable = ['activity_id', 'nlp_topic_id', 'weight'];

    protected $casts = ['weight' => 'float'];

    public function topic()
    {
        return $this->belongsTo(NlpTopic::class, 'nlp_topic_id');
    }
}
