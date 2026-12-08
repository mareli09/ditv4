<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One expert's rubric rating of one validation profile (CLAUDE.md §23 B3). */
class ExpertRating extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'validation_profile_id', 'expert_code', 'criteria', 'total_score', 'class', 'notes', 'imported_by', 'imported_at',
    ];

    protected $casts = [
        'criteria' => 'array',
        'imported_at' => 'datetime',
    ];

    public function profile()
    {
        return $this->belongsTo(ValidationProfile::class, 'validation_profile_id');
    }
}
