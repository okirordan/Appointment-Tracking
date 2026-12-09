<?php

namespace App\Models\EMemo;

use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Models\Position;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An office (position) or a named officer on a memo, with its place in the route. */
class MemoParty extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'role' => MemoPartyRole::class,
        'state' => MemoPartyState::class,
        'sequence' => 'integer',
        'first_opened_at' => 'datetime',
        'acknowledged_at' => 'datetime',
    ];

    public function memo(): BelongsTo
    {
        return $this->belongsTo(Memo::class);
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class)->withTrashed();
    }

    public function acknowledgedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by_user_id')->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
