<?php

namespace App\Models\Concerns;

use App\Exceptions\ImmutableRecordException;
use Illuminate\Database\Eloquent\Builder;

/** Query builder for append-only models: bulk updates and deletes are refused. */
class AppendOnlyBuilder extends Builder
{
    public function update(array $values)
    {
        throw new ImmutableRecordException('Append-only records cannot be changed.');
    }

    public function delete()
    {
        throw new ImmutableRecordException('Append-only records cannot be deleted.');
    }

    public function forceDelete()
    {
        throw new ImmutableRecordException('Append-only records cannot be deleted.');
    }

    public function upsert(array $values, $uniqueBy, $update = null)
    {
        throw new ImmutableRecordException('Append-only records cannot be upserted.');
    }

    public function increment($column, $amount = 1, array $extra = [])
    {
        throw new ImmutableRecordException('Append-only records cannot be changed.');
    }

    public function decrement($column, $amount = 1, array $extra = [])
    {
        throw new ImmutableRecordException('Append-only records cannot be changed.');
    }
}
