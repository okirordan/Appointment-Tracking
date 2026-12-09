<?php

namespace App\Models\EMemo;

use App\Models\OrganizationalUnit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MemoLetterhead extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['active' => 'boolean'];

    public function organizationalUnit(): BelongsTo
    {
        return $this->belongsTo(OrganizationalUnit::class);
    }
}
