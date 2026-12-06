<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

/**
 * Partner isolation (CLAUDE.md rule 10, §23.1): when the signed-in user belongs to a partner institution,
 * only that institution's rows are visible. Synthetic, imported and host records have no
 * partner_institution_id, so they are never visible to partner users. Route-model binding goes through
 * this scope, so another institution's record is a 404.
 *
 * Applied to models that carry partner_institution_id themselves (Activity, Project).
 * Queue jobs and console commands have no signed-in user and are not scoped.
 */
class PartnerInstitutionScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $institutionId = self::currentInstitutionId();
        if ($institutionId !== null) {
            $builder->where($model->qualifyColumn('partner_institution_id'), $institutionId);
        }
    }

    public static function currentInstitutionId(): ?int
    {
        $user = Auth::user();

        return $user?->partner_institution_id ? (int) $user->partner_institution_id : null;
    }
}
