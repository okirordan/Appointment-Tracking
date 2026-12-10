<?php

namespace App\Models\EMemo;

use App\Exceptions\ImmutableRecordException;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Disposal happens only through an approved list; rows are never deleted (BR-18). */
class MemoDisposalList extends Model
{
    protected $guarded = ['id'];

    public const STATUSES = [
        'draft' => 'Waiting for approval',
        'approved' => 'Approved',
        'carried_out' => 'Carried out',
        'cancelled' => 'Cancelled',
    ];

    protected $casts = ['approved_at' => 'datetime', 'carried_out_at' => 'datetime'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new ImmutableRecordException('Disposal lists are never deleted. Cancel the list instead (BR-18).'));
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id')->withTrashed();
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id')->withTrashed();
    }

    public function carriedOutBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'carried_out_by_user_id')->withTrashed();
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved' && $this->approved_at !== null;
    }

    public function items(): HasMany
    {
        return $this->hasMany(MemoDisposalListItem::class, 'disposal_list_id');
    }
}
