<?php

namespace App\Models\EMemo;

use App\Models\OrganizationalUnit;
use App\Models\Position;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An office whose memos pass through a gateway unit first, e.g. PS/ES via OPS (FR-4.1). */
class MemoGateway extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['active' => 'boolean'];

    public function principalPosition(): BelongsTo
    {
        return $this->belongsTo(Position::class, 'principal_position_id');
    }

    public function gatewayUnit(): BelongsTo
    {
        return $this->belongsTo(OrganizationalUnit::class, 'gateway_unit_id');
    }
}
