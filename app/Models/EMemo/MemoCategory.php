<?php

namespace App\Models\EMemo;

use Illuminate\Database\Eloquent\Model;

/** Memo category with its routing rules: extra Thru stops and funds check (FR-6.3). */
class MemoCategory extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'extra_thru_position_ids' => 'array',
        'funds_check' => 'boolean',
        'active' => 'boolean',
        'sort_order' => 'integer',
    ];
}
