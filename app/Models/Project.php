<?php

namespace App\Models;

use App\Models\Scopes\PartnerInstitutionScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Project extends Model
{
    use HasFactory;

    protected $fillable = [
        'title',
        'description',
        'conducted_by',
        'target_audience',
        'start_date',
        'end_date',
        'status',
        'remarks',
        'is_archived',
        'partner_institution_id',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
    ];

    protected static function booted(): void
    {
        // partner coordinators see only their institution's programs (never synthetic or host programs)
        static::addGlobalScope(new PartnerInstitutionScope());
    }

    public function scopeActive($query)
    {
        return $query->where('is_archived', false);
    }

    public function scopeArchived($query)
    {
        return $query->where('is_archived', true);
    }

    /**
     * Relationship with users
     */
    public function users()
    {
        return $this->belongsToMany(User::class, 'project_user')->withTimestamps();
    }

    /**
     * Activities (runs) of this outreach program
     */
    public function activities()
    {
        return $this->hasMany(Activity::class);
    }
}