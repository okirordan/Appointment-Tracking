<?php

namespace App\Models\EMemo;

use App\Enums\EMemo\MemoClockKind;
use App\Enums\EMemo\MemoTag;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** The clock on one step of a memo: holder, Thru, gateway, assignee, queried office… */
class MemoClock extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'kind' => MemoClockKind::class,
        'tag' => MemoTag::class,
        'budget_minutes' => 'integer',
        'paused_minutes' => 'integer',
        'started_at' => 'datetime',
        'due_at' => 'datetime',
        'paused_at' => 'datetime',
        'completed_at' => 'datetime',
        'orange_at' => 'datetime',
        'red_at' => 'datetime',
        'escalated_at' => 'datetime',
        'second_escalated_at' => 'datetime',
        'last_reminded_at' => 'datetime',
    ];

    public function isOpen(): bool
    {
        return $this->completed_at === null;
    }

    public function isPaused(): bool
    {
        return $this->paused_at !== null;
    }

    public function memo(): BelongsTo
    {
        return $this->belongsTo(Memo::class);
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(MemoParty::class);
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function organizationalUnit(): BelongsTo
    {
        return $this->belongsTo(OrganizationalUnit::class)->withTrashed();
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function pauses(): HasMany
    {
        return $this->hasMany(MemoClockPause::class, 'clock_id');
    }
}
