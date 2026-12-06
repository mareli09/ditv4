<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MlPrediction extends Model
{
    const UPDATED_AT = null;

    protected $fillable = ['activity_id', 'ml_model_id', 'predicted_class', 'probabilities', 'top_factors'];

    protected $casts = [
        'probabilities' => 'array',
        'top_factors' => 'array',
    ];

    public function activity()
    {
        return $this->belongsTo(Activity::class);
    }

    public function model()
    {
        return $this->belongsTo(MlModel::class, 'ml_model_id');
    }
}
