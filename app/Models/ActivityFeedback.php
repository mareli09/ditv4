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
        'activity_id','user_id','role','source','rating','comment','consent_research','is_synthetic',
        'age_confirmed_18','encoded_by',
    ];

    protected $casts = [
        'consent_research' => 'boolean',
        'age_confirmed_18' => 'boolean',
        'is_synthetic' => 'boolean',
    ];

    protected static function booted(): void
    {
        // partner users see only feedback of their institution's activities (CLAUDE.md rule 10)
        static::addGlobalScope(new ThroughActivityScope());

        // NLP runs only on research-eligible comments (rule 9: consent AND age 18+)
        static::created(function (ActivityFeedback $feedback) {
            if ($feedback->isResearchEligible() && filled($feedback->comment) && !$feedback->is_synthetic) {
                \App\Jobs\AnalyzeFeedbackSentimentJob::dispatch([$feedback->id]);
            }
        });
    }

    public function activity()
    {
        return $this->belongsTo(Activity::class);
    }

    public function encoder()
    {
        return $this->belongsTo(User::class, 'encoded_by');
    }

    /** Rule 9: research use only with consent AND a confirmed age of 18 or older. */
    public function isResearchEligible(): bool
    {
        return (bool) $this->consent_research && (bool) $this->age_confirmed_18;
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
     * Feedback allowed into any NLP/ML export (CLAUDE.md rule 9): consent_research AND age_confirmed_18.
     * Approved imports and synthetic rows are stored with both flags set.
     */
    public function scopeResearchEligible($query)
    {
        return $query->where('consent_research', true)->where('age_confirmed_18', true);
    }

    /** Research-eligible feedback that has a comment (NLP input). */
    public function scopeResearchUsable($query)
    {
        return $query->researchEligible()->whereNotNull('comment')->where('comment', '!=', '');
    }
}
