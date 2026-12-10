<?php

namespace App\Models\EMemo;

use Illuminate\Database\Eloquent\Model;

/** A one-time code for one person to sign one memo. */
class MemoSigningCode extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $hidden = ['code_hash'];

    protected $casts = [
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
        'created_at' => 'datetime',
    ];
}
