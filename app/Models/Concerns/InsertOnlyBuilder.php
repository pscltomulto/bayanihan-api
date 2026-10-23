<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Eloquent builder for insert-only models: every write other than insert throws.
 *
 * @template TModel of Model
 *
 * @extends Builder<TModel>
 */
class InsertOnlyBuilder extends Builder
{
    public function update(array $values): never
    {
        $this->refuse();
    }

    public function upsert(array $values, $uniqueBy, $update = null): never
    {
        $this->refuse();
    }

    /**
     * @param  array<int, string>|string|null  $column
     */
    public function touch($column = null): never
    {
        $this->refuse();
    }

    public function increment($column, $amount = 1, array $extra = []): never
    {
        $this->refuse();
    }

    public function decrement($column, $amount = 1, array $extra = []): never
    {
        $this->refuse();
    }

    public function incrementEach(array $columns, array $extra = []): never
    {
        $this->refuse();
    }

    public function decrementEach(array $columns, array $extra = []): never
    {
        $this->refuse();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>|callable  $values
     */
    public function updateOrInsert(array $attributes, array|callable $values = []): never
    {
        $this->refuse();
    }

    public function truncate(): never
    {
        $this->refuse();
    }

    public function delete(): never
    {
        $this->refuse();
    }

    public function forceDelete(): never
    {
        $this->refuse();
    }

    private function refuse(): never
    {
        throw new LogicException($this->model::class.' rows are insert-only.');
    }
}
