<?php

namespace App\Models\EMemo;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Disposal happens only through an approved list; rows are never deleted (BR-18). */
class MemoDisposalList extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['approved_at' => 'datetime'];

    public function isApproved(): bool
    {
        return $this->status === 'approved' && $this->approved_at !== null;
    }

    public function items(): HasMany
    {
        return $this->hasMany(MemoDisposalListItem::class, 'disposal_list_id');
    }
}
