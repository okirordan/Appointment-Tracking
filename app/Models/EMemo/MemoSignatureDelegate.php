<?php

namespace App\Models\EMemo;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MemoSignatureDelegate extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'starts_on' => 'date',
        'ends_on' => 'date',
    ];

    public function scopeCurrent(Builder $query): Builder
    {
        return $query->whereDate('starts_on', '<=', today())
            ->where(fn (Builder $period) => $period->whereNull('ends_on')->orWhereDate('ends_on', '>=', today()));
    }

    public function signature(): BelongsTo
    {
        return $this->belongsTo(MemoSignature::class, 'signature_id');
    }

    public function delegate(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delegate_user_id');
    }
}
