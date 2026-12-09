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
        'reached_at' => 'datetime',
        'current_since' => 'datetime',
    ];

    /**
     * The memo reaches an office when it first becomes the holder (or is
     * done, for the originator). Until then the office cannot open it:
     * a Thru officer further down the chain waits for the one before.
     */
    protected static function booted(): void
    {
        static::saving(function (MemoParty $party) {
            $state = $party->state instanceof MemoPartyState ? $party->state : MemoPartyState::tryFrom((string) $party->state);
            if (in_array($state, [MemoPartyState::Current, MemoPartyState::Done], true) && $party->reached_at === null) {
                $party->reached_at = now();
            }
            if ($state === MemoPartyState::Current && (! $party->exists || $party->isDirty('state') || $party->current_since === null)) {
                $party->current_since = now();
            }
        });
    }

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
