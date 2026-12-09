<?php

namespace App\Models\EMemo;

use App\Enums\EMemo\MemoEventType;
use App\Models\Concerns\AppendOnly;
use App\Models\Position;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry in a memo's append-only history (FR-11.2). Written only through
 * App\Services\EMemo\MemoHistory, which maintains the sequence and hash chain.
 */
class MemoHistoryEntry extends Model
{
    use AppendOnly;

    public const UPDATED_AT = null;

    protected $table = 'memo_events';

    protected $guarded = ['id'];

    protected $casts = [
        'event' => MemoEventType::class,
        'metadata' => 'array',
        'sequence' => 'integer',
        'created_at' => 'datetime',
    ];

    public function memo(): BelongsTo
    {
        return $this->belongsTo(Memo::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id')->withTrashed();
    }

    public function onBehalfOf(): BelongsTo
    {
        return $this->belongsTo(User::class, 'on_behalf_of_user_id')->withTrashed();
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class)->withTrashed();
    }
}
