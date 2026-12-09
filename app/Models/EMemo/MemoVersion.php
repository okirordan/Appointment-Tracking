<?php

namespace App\Models\EMemo;

use App\Models\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The text of one submitted version of a memo. Append-only: earlier versions stay as they were sent. */
class MemoVersion extends Model
{
    use AppendOnly;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = [
        'version' => 'integer',
        'attachment_names' => 'array',
        'submitted_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function memo(): BelongsTo
    {
        return $this->belongsTo(Memo::class);
    }
}
