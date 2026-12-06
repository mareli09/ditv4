<?php

namespace App\Models;

use App\Models\Scopes\ThroughActivityScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ActivityFeedback extends Model
{
    use HasFactory;

    protected $table = 'activity_feedback';

    protected $fillable = [
        'activity_id','user_id','role','source','rating','comment','consent_research','is_synthetic'
    ];

    protected $casts = [
        'consent_research' => 'boolean',
        'is_synthetic' => 'boolean',
    ];

    protected static function booted(): void
    {
        // partner users see only feedback of their institution's activities (CLAUDE.md rule 10)
        static::addGlobalScope(new ThroughActivityScope());

        // NLP runs only on comments with research consent (imported/synthetic rows are created with consent)
        static::created(function (ActivityFeedback $feedback) {
            if ($feedback->consent_research && filled($feedback->comment) && !$feedback->is_synthetic) {
                \App\Jobs\AnalyzeFeedbackSentimentJob::dispatch([$feedback->id]);
            }
        });
    }

    public function activity()
    {
        return $this->belongsTo(Activity::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function sentiment()
    {
        return $this->hasOne(FeedbackSentiment::class);
    }

    /**
     * Comments allowed into NLP/ML: research consent given (or approved import/synthetic rows).
     */
    public function scopeResearchUsable($query)
    {
        return $query->where('consent_research', true)->whereNotNull('comment')->where('comment', '!=', '');
    }
}
