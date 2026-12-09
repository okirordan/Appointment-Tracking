<?php

namespace App\Models\EMemo;

use App\Enums\EMemo\MemoType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MemoTemplate extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'type' => MemoType::class,
        'active' => 'boolean',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(MemoCategory::class, 'category_id');
    }
}
