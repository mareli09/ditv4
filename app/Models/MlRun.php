<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class MlRun extends Model
{
    use HasUuids;

    protected $fillable = [
        'status', 'triggered_by', 'uses_synthetic', 'allow_mixed', 'n_samples', 'class_distribution',
        'rater_kappa', 'dataset_sha256', 'feature_list', 'params', 'results', 'log', 'error',
        'started_at', 'finished_at', 'task',
    ];

    protected $casts = [
        'uses_synthetic' => 'boolean',
        'allow_mixed' => 'boolean',
        'class_distribution' => 'array',
        'feature_list' => 'array',
        'params' => 'array',
        'results' => 'array',
        'rater_kappa' => 'float',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function modelResults()
    {
        return $this->hasMany(MlModelResult::class)->orderBy('rank');
    }

    public function models()
    {
        return $this->hasMany(MlModel::class);
    }

    public function topicSet()
    {
        return $this->hasOne(NlpTopicSet::class);
    }

    public function trigger()
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }

    public function scopeSucceeded($query)
    {
        return $query->where('status', 'succeeded');
    }

    /** 'classify' = effectiveness classifier runs; 'forecast' = early-forecast runs (§23 A3). */
    public function scopeTask($query, string $task)
    {
        return $query->where('task', $task);
    }

    public function isForecast(): bool
    {
        return $this->task === 'forecast';
    }

    /** Directory (relative to storage/app) holding this run's input export and outputs. */
    public function directory(): string
    {
        return 'ml/runs/' . $this->id;
    }
}
