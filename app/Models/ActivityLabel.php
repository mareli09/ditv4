<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ActivityLabel extends Model
{
    protected $fillable = ['activity_id', 'final_class', 'method', 'decided_by', 'rubric_version'];

    public function activity()
    {
        return $this->belongsTo(Activity::class);
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
