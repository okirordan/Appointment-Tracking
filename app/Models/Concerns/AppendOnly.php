<?php

namespace App\Models\Concerns;

use App\Exceptions\ImmutableRecordException;

/**
 * Records that may be written once and never changed or removed, by anyone,
 * administrators included (FR-11.2). Guards both model events and query
 * builder bulk updates and deletes. Raw SQL is not guarded here; the memo
 * history hash chain detects that kind of tampering.
 */
trait AppendOnly
{
    public static function bootAppendOnly(): void
    {
        static::updating(fn ($model) => throw new ImmutableRecordException(class_basename($model).' records cannot be changed.'));
        static::deleting(fn ($model) => throw new ImmutableRecordException(class_basename($model).' records cannot be deleted.'));
    }

    public function newEloquentBuilder($query): AppendOnlyBuilder
    {
        return new AppendOnlyBuilder($query);
    }
}
