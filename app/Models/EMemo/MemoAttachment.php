<?php

namespace App\Models\EMemo;

use App\Exceptions\ImmutableRecordException;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A file on a memo. Stored on the private disk and downloaded only through an
 * authorised, logged route. Removable only from a draft that was never sent.
 */
class MemoAttachment extends Model
{
    use SoftDeletes;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $hidden = ['disk', 'path'];

    protected $casts = [
        'size_bytes' => 'integer',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::deleting(function (self $attachment) {
            $memo = $attachment->memo()->withTrashed()->first();
            if ($attachment->isForceDeleting() || $memo === null || $memo->isDispatched()) {
                throw new ImmutableRecordException('Attachments on a dispatched memo cannot be removed.');
            }
        });
    }

    public function memo(): BelongsTo
    {
        return $this->belongsTo(Memo::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(MemoMessage::class, 'message_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id')->withTrashed();
    }
}
