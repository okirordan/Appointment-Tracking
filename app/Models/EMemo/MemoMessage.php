<?php

namespace App\Models\EMemo;

use App\Enums\EMemo\MemoMessageKind;
use App\Models\Concerns\AppendOnly;
use App\Models\Position;
use App\Models\User;
use App\Services\EMemo\MemoShortTitle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** A thread message. Immutable: mistakes are fixed with a Correction (FR-5.2). */
class MemoMessage extends Model
{
    use AppendOnly;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = [
        'kind' => MemoMessageKind::class,
        'created_at' => 'datetime',
    ];

    /** The author's and the addressed office's titles, as they were when it was posted. */
    protected static function booted(): void
    {
        static::creating(function (self $message): void {
            $message->author_abbreviation ??= MemoShortTitle::for(($message->acting_label !== null ? 'Ag. ' : '').$message->author_label_snapshot);
            $message->direct_label_snapshot ??= $message->directPosition?->title;
        });
    }

    public function memo(): BelongsTo
    {
        return $this->belongsTo(Memo::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id')->withTrashed();
    }

    public function authorPosition(): BelongsTo
    {
        return $this->belongsTo(Position::class, 'author_position_id')->withTrashed();
    }

    public function directPosition(): BelongsTo
    {
        return $this->belongsTo(Position::class, 'direct_position_id')->withTrashed();
    }

    public function quoted(): BelongsTo
    {
        return $this->belongsTo(self::class, 'quoted_message_id');
    }

    public function corrects(): BelongsTo
    {
        return $this->belongsTo(self::class, 'corrects_message_id');
    }

    public function answers(): BelongsTo
    {
        return $this->belongsTo(self::class, 'answers_message_id');
    }

    /** Files posted with this message. */
    public function attachments(): HasMany
    {
        return $this->hasMany(MemoAttachment::class, 'message_id');
    }

    public function minute(): HasOne
    {
        return $this->hasOne(MemoMinute::class, 'message_id');
    }
}
