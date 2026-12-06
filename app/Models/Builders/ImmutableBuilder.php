<?php

namespace App\Models\Builders;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * Eloquent builder for immutable records (locked forecasts, rule 8): mass updates and deletes such as
 * MlForecast::where(...)->update([...]) bypass model events, so they are refused here as well.
 */
class ImmutableBuilder extends Builder
{
    public function update(array $values)
    {
        $this->refuse('update', array_keys($values));
    }

    public function delete()
    {
        $this->refuse('delete');
    }

    public function forceDelete()
    {
        $this->refuse('delete');
    }

    public function increment($column, $amount = 1, array $extra = [])
    {
        $this->refuse('update', [$column]);
    }

    public function decrement($column, $amount = 1, array $extra = [])
    {
        $this->refuse('update', [$column]);
    }

    private function refuse(string $what, array $columns = []): never
    {
        $table = $this->getModel()->getTable();
        AuditLog::record("forecast.mass_{$what}.refused", null, ['table' => $table, 'columns' => $columns ?: null]);

        throw new LogicException("Records in {$table} are immutable: the {$what} was refused and audit-logged.");
    }
}
