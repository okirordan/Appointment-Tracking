<?php

namespace App\Models\EMemo;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A stored signature image. Applied only by its owner or a named delegate. */
class MemoSignature extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['disk', 'path'];

    protected $casts = [
        'active' => 'boolean',
        'revoked_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function delegates(): HasMany
    {
        return $this->hasMany(MemoSignatureDelegate::class, 'signature_id');
    }
}
