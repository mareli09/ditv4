<?php

namespace App\Models;

use App\Models\Scopes\PartnerInstitutionScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Activity extends Model
{
    use HasFactory;

    protected $fillable = [
        'title','venue','start_date','end_date','start_time','end_time',
        'conducted_by','fee','description','attachments','created_by','archived_at',
        'entry_code','requires_entry_code',
        // 4CESO outreach record fields
        'project_id','activity_code','institution_code','college','program_type','partner_community_type',
        'beneficiary_group','city','academic_year','target_participants','objectives_achieved',
        'data_source','is_synthetic',
        // Phase 2 pilot
        'partner_institution_id',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'attachments' => 'array',
        'archived_at' => 'datetime',
        'is_synthetic' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(new PartnerInstitutionScope());
    }

    public function partnerInstitution()
    {
        return $this->belongsTo(PartnerInstitution::class);
    }

    public function feedback()
    {
        return $this->hasMany(ActivityFeedback::class);
    }

    public function participants()
    {
        return $this->hasMany(ActivityParticipant::class);
    }

    public function hasParticipant(User $user): bool
    {
        return $this->participants()->where('user_id', $user->id)->exists();
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function evaluationSummary()
    {
        return $this->hasOne(ActivityEvaluationSummary::class);
    }

    public function labelRatings()
    {
        return $this->hasMany(ActivityLabelRating::class);
    }

    public function label()
    {
        return $this->hasOne(ActivityLabel::class);
    }

    public function predictions()
    {
        return $this->hasMany(MlPrediction::class);
    }

    public function latestPrediction()
    {
        return $this->hasOne(MlPrediction::class)->latestOfMany();
    }

    public function topicWeights()
    {
        return $this->hasMany(ActivityTopicWeight::class);
    }

    /**
     * Generate a unique entry code for the activity
     */
    public static function generateEntryCode()
    {
        do {
            $code = strtoupper(substr(str_shuffle('ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789'), 0, 6));
        } while (self::where('entry_code', $code)->exists());

        return $code;
    }

    /**
     * Scope to get only active (not archived) activities
     */
    public function scopeActive($query)
    {
        return $query->whereNull('archived_at');
    }

    /**
     * Completed activities: the (end or start) date is already in the past.
     */
    public function scopeCompleted($query)
    {
        $today = now()->toDateString();

        return $query->where(function ($q) use ($today) {
            $q->where('end_date', '<', $today)
              ->orWhere(function ($q2) use ($today) {
                  $q2->whereNull('end_date')->where('start_date', '<', $today);
              });
        });
    }

    public function isCompleted(): bool
    {
        $date = $this->end_date ?? $this->start_date;

        return $date !== null && $date->lt(now()->startOfDay());
    }
}
