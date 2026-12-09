<?php

namespace App\Models\EMemo;

use App\Models\Task;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Links a memo to the ATS assignment created from it (FR-5.3), both ways. */
class MemoTaskLink extends Model
{
    protected $guarded = ['id'];

    public function memo(): BelongsTo
    {
        return $this->belongsTo(Memo::class);
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function minute(): BelongsTo
    {
        return $this->belongsTo(MemoMinute::class, 'minute_id');
    }
}
