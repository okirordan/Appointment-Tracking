<?php

namespace App\Models\EMemo;

use App\Enums\EMemo\MemoDecisionOutcome;
use App\Models\Concerns\AppendOnly;
use App\Models\Position;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A recorded decision. Locks once recorded (FR-6.1). */
class MemoDecision extends Model
{
    use AppendOnly;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'outcome' => MemoDecisionOutcome::class,
        'recorded_at' => 'datetime',
    ];

    /** The office as it was called when the decision was recorded. */
    protected static function booted(): void
    {
        static::creating(fn (self $decision) => $decision->office_snapshot ??= $decision->decidedByPosition?->title);
    }

    public function memo(): BelongsTo
    {
        return $this->belongsTo(Memo::class);
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id')->withTrashed();
    }

    public function decidedByPosition(): BelongsTo
    {
        return $this->belongsTo(Position::class, 'decided_by_position_id')->withTrashed();
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id')->withTrashed();
    }
}
