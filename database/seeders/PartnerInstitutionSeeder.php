<?php

namespace Database\Seeders;

use App\Models\PartnerInstitution;
use Illuminate\Database\Seeder;

/**
 * The three pilot partner institutions (CLAUDE.md §21 resolution 5, §23 A1).
 * Placeholder names only: IT enters the real names on /it/partners (they never leave that page).
 */
class PartnerInstitutionSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([1, 2, 3] as $n) {
            PartnerInstitution::firstOrCreate(
                ['code' => "PHEI-{$n}"],
                ['name' => "Partner HEI {$n} (set the real name on /it/partners)", 'is_active' => true]
            );
        }
    }
}
