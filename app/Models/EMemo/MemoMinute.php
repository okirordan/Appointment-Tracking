<?php

namespace App\Models\EMemo;

use App\Models\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** The structured part of a minute message. Immutable, like the message. */
class MemoMinute extends Model
{
    use AppendOnly;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = [
        'create_task' => 'boolean',
        'requested_due_at' => 'datetime',
        'due_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function memo(): BelongsTo
    {
        return $this->belongsTo(Memo::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(MemoMessage::class, 'message_id');
    }

    public function phrase(): BelongsTo
    {
        return $this->belongsTo(MemoMinutePhrase::class, 'phrase_id');
    }

    public function targets(): HasMany
    {
        return $this->hasMany(MemoMinuteTarget::class, 'minute_id');
    }
}
