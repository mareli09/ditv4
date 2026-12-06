<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Partner isolation for models reached through an activity (feedback, ratings, labels, predictions,
 * forecasts, participants ...): for a partner user, a row is visible only when its activity is visible,
 * i.e. the Activity PartnerInstitutionScope applies inside whereHas().
 */
class ThroughActivityScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (PartnerInstitutionScope::currentInstitutionId() !== null) {
            $builder->whereHas('activity');
        }
    }
}
