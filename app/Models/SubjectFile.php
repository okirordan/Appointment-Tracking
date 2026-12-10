<?php

namespace App\Models;

use App\Exceptions\ImmutableRecordException;
use App\Models\EMemo\Memo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A subject file from the MoES file plan, with its next folio and retention class (FR-8.2). */
class SubjectFile extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'next_folio' => 'integer',
        'confidential' => 'boolean',
    ];

    /** Deleting a file would unfile its memos. Records closes it instead. */
    protected static function booted(): void
    {
        static::deleting(fn () => throw new ImmutableRecordException('Subject files are never deleted. Close the file instead (BR-18).'));
    }

    public function memos(): HasMany
    {
        return $this->hasMany(Memo::class);
    }

    public function organizationalUnit(): BelongsTo
    {
        return $this->belongsTo(OrganizationalUnit::class);
    }

    public function retentionClass(): BelongsTo
    {
        return $this->belongsTo(RetentionClass::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }
}
