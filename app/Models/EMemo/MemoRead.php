<?php

namespace App\Models\EMemo;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Per-user read receipt, unread state and flag. */
class MemoRead extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'first_read_at' => 'datetime',
        'last_read_at' => 'datetime',
        'flagged_at' => 'datetime',
    ];

    public function memo(): BelongsTo
    {
        return $this->belongsTo(Memo::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
