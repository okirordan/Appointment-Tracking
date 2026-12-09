<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Uganda public holiday, excluded from working-day clocks (FR-9.2). */
class PublicHoliday extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['date' => 'date'];
}
