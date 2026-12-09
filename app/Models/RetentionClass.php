<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RetentionClass extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'retention_years' => 'integer',
        'active' => 'boolean',
    ];
}
