<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MlModel extends Model
{
    protected $fillable = [
        'ml_run_id', 'algorithm', 'version', 'artifact_path', 'artifact_sha256', 'metadata',
        'is_active', 'activated_by', 'activated_at', 'task',
    ];

    protected $casts = [
        'metadata' => 'array',
        'is_active' => 'boolean',
        'activated_at' => 'datetime',
    ];

    public function run()
    {
        return $this->belongsTo(MlRun::class, 'ml_run_id');
    }

    public function predictions()
    {
        return $this->hasMany(MlPrediction::class);
    }

    /** The active model of a task: 'classify' (effectiveness classifier) or 'forecast' (early forecast, §23 A3). */
    public static function active(string $task = 'classify'): ?self
    {
        return static::where('task', $task)->where('is_active', true)->latest('activated_at')->first();
    }

    public function forecasts()
    {
        return $this->hasMany(MlForecast::class);
    }

    public function algorithmName(): string
    {
        return config('ml.algorithms.' . $this->algorithm, $this->algorithm);
    }
}
