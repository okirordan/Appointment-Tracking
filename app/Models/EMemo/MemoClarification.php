<?php

namespace App\Models\EMemo;

use App\Enums\EMemo\MemoStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One round of clarification: an officer holding the memo asked an earlier
 * officer, and the memo is with that officer until they reply. This row only
 * tracks where the memo goes back to; the question and the reply are signed,
 * append-only minutes (MemoEndorsement).
 */
class MemoClarification extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'resume_status' => MemoStatus::class,
        'asked_originator' => 'boolean',
        'reminders' => 'integer',
        'asked_at' => 'datetime',
        'last_reminded_at' => 'datetime',
        'ended_at' => 'datetime',
    ];

    public function memo(): BelongsTo
    {
        return $this->belongsTo(Memo::class);
    }

    public function askerParty(): BelongsTo
    {
        return $this->belongsTo(MemoParty::class, 'asker_party_id');
    }

    public function askedParty(): BelongsTo
    {
        return $this->belongsTo(MemoParty::class, 'asked_party_id');
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(MemoEndorsement::class, 'question_id');
    }

    public function reply(): BelongsTo
    {
        return $this->belongsTo(MemoEndorsement::class, 'reply_id');
    }
}
