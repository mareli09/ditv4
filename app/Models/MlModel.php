<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MlModel extends Model
{
    protected $fillable = [
        'ml_run_id', 'algorithm', 'version', 'artifact_path', 'artifact_sha256', 'metadata',
        'is_active', 'activated_by', 'activated_at',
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

    public static function active(): ?self
    {
        return static::where('is_active', true)->latest('activated_at')->first();
    }

    public function algorithmName(): string
    {
        return config('ml.algorithms.' . $this->algorithm, $this->algorithm);
    }
}
