<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NlpTopicSet extends Model
{
    const UPDATED_AT = null;

    protected $fillable = ['ml_run_id', 'k'];

    public function topics()
    {
        return $this->hasMany(NlpTopic::class)->orderBy('topic_index');
    }

    public function run()
    {
        return $this->belongsTo(MlRun::class, 'ml_run_id');
    }

    /**
     * The topic set fitted by the latest feedback-analysis batch (not tied to a training run).
     */
    public static function latestAnalysis(): ?self
    {
        return static::whereNull('ml_run_id')->latest('id')->first();
    }
}
