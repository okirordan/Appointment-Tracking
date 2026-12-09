<?php

namespace App\Models\EMemo;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MemoSavedFilter extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['filters' => 'array'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
