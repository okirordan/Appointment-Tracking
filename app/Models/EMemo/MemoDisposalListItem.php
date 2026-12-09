<?php

namespace App\Models\EMemo;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MemoDisposalListItem extends Model
{
    protected $guarded = ['id'];

    public function list(): BelongsTo
    {
        return $this->belongsTo(MemoDisposalList::class, 'disposal_list_id');
    }

    public function memo(): BelongsTo
    {
        return $this->belongsTo(Memo::class);
    }
}
