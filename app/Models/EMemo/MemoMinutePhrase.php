<?php

namespace App\Models\EMemo;

use Illuminate\Database\Eloquent\Model;

class MemoMinutePhrase extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'active' => 'boolean',
        'sort_order' => 'integer',
    ];
}
