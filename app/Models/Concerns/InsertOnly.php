<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * Makes a model insert-only: saving an existing row, deleting it, or running
 * update/delete style queries through its Eloquent builder throws.
 *
 * This is a guard rail, not the real protection: DB::table() and toBase()
 * still bypass it. The MySQL grants (php artisan db:grants) give the app user
 * only SELECT, INSERT on these tables.
 */
trait InsertOnly
{
    /**
     * Refuse before fill(), so a guarded model reports insert-only rather than mass assignment.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $options
     */
    public function update(array $attributes = [], array $options = []): never
    {
        throw new LogicException(static::class.' rows are insert-only and cannot be updated.');
    }

    /**
     * @param  Builder<static>  $query
     */
    protected function performUpdate(Builder $query): never
    {
        throw new LogicException(static::class.' rows are insert-only and cannot be updated.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException(static::class.' rows are insert-only and cannot be deleted.');
    }

    /**
     * @param  \Illuminate\Database\Query\Builder  $query
     * @return InsertOnlyBuilder<$this>
     */
    public function newEloquentBuilder($query): InsertOnlyBuilder
    {
        return (new InsertOnlyBuilder($query))->setModel($this);
    }
}
