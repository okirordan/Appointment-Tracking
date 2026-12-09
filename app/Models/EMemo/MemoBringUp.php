<?php

namespace App\Models\EMemo;

use App\Models\Position;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Bring-up (BU): the memo returns to Needs my action on a set date (FR-5.5). */
class MemoBringUp extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'bring_up_on' => 'date',
        'pauses_clock' => 'boolean',
        'fired_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function memo(): BelongsTo
    {
        return $this->belongsTo(Memo::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class)->withTrashed();
    }

    public function clock(): BelongsTo
    {
        return $this->belongsTo(MemoClock::class, 'clock_id');
    }
}
