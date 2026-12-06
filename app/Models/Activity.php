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
        // Phase 2 pilot (set by the app, never taken from request input)
        'partner_institution_id','registered_at','attendance_count','attendance_entered_at','attendance_entered_by',
        'feedback_token','feedback_open_until',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'attachments' => 'array',
        'archived_at' => 'datetime',
        'is_synthetic' => 'boolean',
        'registered_at' => 'datetime',
        'attendance_entered_at' => 'datetime',
        'feedback_open_until' => 'datetime',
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

    /** Pilot activity of a partner institution: validation data, never training data (rule 7). */
    public function isPilot(): bool
    {
        return $this->data_source === 'pilot';
    }

    /** Unguessable token for the public feedback form /f/{token} (A4). */
    public static function generateFeedbackToken(): string
    {
        do {
            $token = \Illuminate\Support\Str::random(40);
        } while (static::withoutGlobalScopes()->where('feedback_token', $token)->exists());

        return $token;
    }

    /** The public feedback form closes ML_FEEDBACK_WINDOW_DAYS after the activity ends. */
    public function feedbackWindowEnd(): ?\Illuminate\Support\Carbon
    {
        $last = $this->end_date ?? $this->start_date;

        return $last ? $last->copy()->endOfDay()->addDays(config('ml.feedback_window_days')) : null;
    }

    /** Last day of the activity (end date, else start date). */
    public function lastDay(): ?\Illuminate\Support\Carbon
    {
        return $this->end_date ?? $this->start_date;
    }

    /** A6: attendance can be entered from the activity's last day on. */
    public function attendanceOpen(): bool
    {
        $last = $this->lastDay();

        return $last !== null && $last->copy()->startOfDay()->lte(now());
    }

    /** A6: attendance is due ML_ATTENDANCE_DUE_DAYS (default 3) after the last day. */
    public function attendanceDueAt(): ?\Illuminate\Support\Carbon
    {
        $last = $this->lastDay();

        return $last ? $last->copy()->endOfDay()->addDays((int) config('ml.attendance_due_days')) : null;
    }

    public function attendanceOverdue(): bool
    {
        return $this->attendance_count === null && ($due = $this->attendanceDueAt()) !== null && now()->gt($due);
    }

    /** A7: both rubric ratings are due ML_RATING_DUE_DAYS (default 7) after the last day. */
    public function ratingDueAt(): ?\Illuminate\Support\Carbon
    {
        $last = $this->lastDay();

        return $last ? $last->copy()->endOfDay()->addDays((int) config('ml.rating_due_days')) : null;
    }

    public function attendanceEnteredBy()
    {
        return $this->belongsTo(User::class, 'attendance_entered_by');
    }

    public function scopePilot($query)
    {
        return $query->where('data_source', 'pilot');
    }

    /** Training and model-development data: everything except pilot activities (CLAUDE.md rule 7). */
    public function scopeNotPilot($query)
    {
        return $query->where('data_source', '!=', 'pilot');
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
