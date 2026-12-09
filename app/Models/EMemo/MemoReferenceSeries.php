<?php

namespace App\Models\EMemo;

use Illuminate\Database\Eloquent\Model;

/** Counter row for one reference series (FR-8.1). Written only by MemoReferenceService. */
class MemoReferenceSeries extends Model
{
    protected $table = 'memo_reference_series';

    protected $guarded = ['id'];

    protected $casts = [
        'year' => 'integer',
        'last_number' => 'integer',
        'last_issued_at' => 'datetime',
    ];
}
