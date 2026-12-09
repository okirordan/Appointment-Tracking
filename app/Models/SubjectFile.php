<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A subject file from the MoES file plan, with its next folio and retention class (FR-8.2). */
class SubjectFile extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'next_folio' => 'integer',
        'confidential' => 'boolean',
    ];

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
