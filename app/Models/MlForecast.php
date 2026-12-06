<?php

namespace App\Models;

use App\Models\Builders\ImmutableBuilder;
use App\Models\Scopes\ThroughActivityScope;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Early forecast locked at pilot registration (CLAUDE.md §23 A3, rule 8).
 * Immutable: an update or delete attempt throws and is audit-logged. There are no routes that change forecasts.
 * status = missed when no forecast could be made before the activity started.
 */
class MlForecast extends Model
{
    const UPDATED_AT = null;

    protected $fillable = [
        'activity_id', 'ml_model_id', 'status', 'predicted_class', 'probabilities', 'features_snapshot',
        'features_sha256',
    ];

    protected $casts = [
        'probabilities' => 'array',
        'features_snapshot' => 'array',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(new ThroughActivityScope());

        static::updating(function (MlForecast $forecast) {
            self::refuse('update', $forecast);
        });
        static::deleting(function (MlForecast $forecast) {
            self::refuse('delete', $forecast);
        });
    }

    private static function refuse(string $what, MlForecast $forecast): never
    {
        AuditLog::record("forecast.{$what}.refused", $forecast, [
            'activity_id' => $forecast->activity_id,
            'attempted' => $what === 'update' ? array_keys($forecast->getDirty()) : null,
        ]);

        throw new LogicException("Locked forecasts are immutable: the {$what} was refused and audit-logged.");
    }

    /** Mass updates/deletes are refused too (they bypass the model events). */
    public function newEloquentBuilder($query): ImmutableBuilder
    {
        return new ImmutableBuilder($query);
    }

    /** SHA-256 of the canonical JSON of a feature snapshot (keys sorted). */
    public static function hashSnapshot(array $snapshot): string
    {
        ksort($snapshot);

        return hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    public function activity()
    {
        return $this->belongsTo(Activity::class);
    }

    public function model()
    {
        return $this->belongsTo(MlModel::class, 'ml_model_id');
    }

    public function isLocked(): bool
    {
        return $this->status === 'locked';
    }
}
