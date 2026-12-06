<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A pilot partner institution (CLAUDE.md §23.1). Outside the IT admin page only `code` (PHEI-1…3) is shown;
 * the real `name` never appears in exports, ML pages or public pages (rule 10).
 */
class PartnerInstitution extends Model
{
    protected $fillable = ['code', 'name', 'is_active'];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function users()
    {
        return $this->hasMany(User::class);
    }

    public function activities()
    {
        return $this->hasMany(Activity::class);
    }
}
