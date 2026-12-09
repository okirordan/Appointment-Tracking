<?php

namespace App\Models\EMemo;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MemoClockPause extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'paused_at' => 'datetime',
        'resumed_at' => 'datetime',
    ];

    public function clock(): BelongsTo
    {
        return $this->belongsTo(MemoClock::class, 'clock_id');
    }
}
