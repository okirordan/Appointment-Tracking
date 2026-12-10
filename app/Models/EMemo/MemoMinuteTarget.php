<?php

namespace App\Models\EMemo;

use App\Models\Position;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MemoMinuteTarget extends Model
{
    protected $guarded = ['id'];

    /** Who was minuted, as named at the time. */
    protected static function booted(): void
    {
        static::creating(fn (self $target) => $target->label_snapshot ??= $target->user?->full_name ?? $target->position?->title);
    }

    public function minute(): BelongsTo
    {
        return $this->belongsTo(MemoMinute::class, 'minute_id');
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function clock(): BelongsTo
    {
        return $this->belongsTo(MemoClock::class, 'clock_id');
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }
}
