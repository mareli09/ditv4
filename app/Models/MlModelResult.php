<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MlModelResult extends Model
{
    protected $fillable = [
        'ml_run_id', 'algorithm', 'rank', 'is_best', 'cv_metrics', 'fold_f1', 'holdout_metrics',
        'confusion_matrix', 'best_params', 'fit_seconds', 'predict_ms', 'selection_reason',
    ];

    protected $casts = [
        'is_best' => 'boolean',
        'cv_metrics' => 'array',
        'fold_f1' => 'array',
        'holdout_metrics' => 'array',
        'confusion_matrix' => 'array',
        'best_params' => 'array',
        'fit_seconds' => 'float',
        'predict_ms' => 'float',
    ];

    public function run()
    {
        return $this->belongsTo(MlRun::class, 'ml_run_id');
    }

    public function algorithmName(): string
    {
        return config('ml.algorithms.' . $this->algorithm, $this->algorithm);
    }
}
