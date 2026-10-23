<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * For tables whose primary key spans two columns. Eloquent only knows one key
 * column ($primaryKey, set to the first column); this trait makes save, delete,
 * refresh and is()/isNot() use every key column.
 *
 * getKey() still returns only the first column, so anything keyed by it is
 * wrong for these models: do not use find()/findMany()/whereKey(), Collection
 * find()/contains()/unique()/diff() by model, or modelKeys(). Query with an
 * explicit where() on every key column instead.
 */
trait HasCompositePrimaryKey
{
    /**
     * @return list<string>
     */
    abstract public function compositeKeyColumns(): array;

    /**
     * Same row only when every key column matches (Eloquent compares getKey() alone).
     *
     * @param  Model|null  $model
     */
    public function is($model): bool
    {
        if ($model === null
            || $this->getTable() !== $model->getTable()
            || $this->getConnectionName() !== $model->getConnectionName()) {
            return false;
        }

        foreach ($this->compositeKeyColumns() as $column) {
            if ((string) $this->getAttribute($column) !== (string) $model->getAttribute($column)) {
                return false;
            }
        }

        return true;
    }

    public function getIncrementing(): bool
    {
        return false;
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSaveQuery($query)
    {
        foreach ($this->compositeKeyColumns() as $column) {
            $query->where($column, '=', $this->original[$column] ?? $this->getAttribute($column));
        }

        return $query;
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSelectQuery($query)
    {
        return $this->setKeysForSaveQuery($query);
    }
}
