<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SentimentAnnotationSet extends Model
{
    protected $fillable = ['name', 'sample_size', 'seed', 'annotator_1_id', 'annotator_2_id', 'created_by',
        'n_real', 'n_synthetic', 'closed_at'];

    protected $casts = ['closed_at' => 'datetime'];

    public function items()
    {
        return $this->hasMany(SentimentAnnotationItem::class)->orderBy('position');
    }

    public function annotator1()
    {
        return $this->belongsTo(User::class, 'annotator_1_id');
    }

    public function annotator2()
    {
        return $this->belongsTo(User::class, 'annotator_2_id');
    }

    public function isAnnotator(User $user): bool
    {
        return in_array($user->id, [$this->annotator_1_id, $this->annotator_2_id], true);
    }
}
