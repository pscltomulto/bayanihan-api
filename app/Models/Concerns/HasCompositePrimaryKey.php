<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * For tables whose primary key spans two columns. Eloquent only knows one key
 * column ($primaryKey, set to the first column); this trait makes save, delete
 * and refresh target the row by every key column.
 */
trait HasCompositePrimaryKey
{
    /**
     * @return list<string>
     */
    abstract public function compositeKeyColumns(): array;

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
