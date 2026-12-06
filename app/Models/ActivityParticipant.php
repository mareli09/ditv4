<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Scopes\ThroughActivityScope;
use Illuminate\Database\Eloquent\Model;

class ActivityParticipant extends Model
{
    use HasFactory;

    protected $fillable = ['activity_id', 'user_id', 'participant_type', 'name'];

    protected static function booted(): void
    {
        // partner users see only rows of their institution's activities (CLAUDE.md rule 10)
        static::addGlobalScope(new ThroughActivityScope());
    }

    public function activity()
    {
        return $this->belongsTo(Activity::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
