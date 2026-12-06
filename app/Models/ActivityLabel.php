<?php

namespace App\Models;

use App\Models\Scopes\ThroughActivityScope;
use Illuminate\Database\Eloquent\Model;

class ActivityLabel extends Model
{
    protected $fillable = ['activity_id', 'final_class', 'method', 'decided_by', 'rubric_version'];

    protected static function booted(): void
    {
        // partner users see only rows of their institution's activities (CLAUDE.md rule 10)
        static::addGlobalScope(new ThroughActivityScope());
    }

    public function activity()
    {
        return $this->belongsTo(Activity::class);
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
