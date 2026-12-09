<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An officer allowed to record actions for a principal (e.g. a PA for the
 * PS). Rows are deactivated, never deleted, so history stays traceable.
 */
class PrincipalDelegate extends Model
{
    protected $fillable = [
        'principal_user_id', 'delegate_user_id', 'active', 'starts_on', 'assigned_by_user_id',
        'deactivated_at', 'deactivated_by_user_id', 'note', 'memo_scopes',
    ];

    /** e-Memo inbox delegation scopes (FR-7.3). Confidential access is off unless listed. */
    public const MEMO_SCOPES = ['view', 'draft', 'dispatch_for', 'manage_gateway', 'confidential'];

    protected $casts = [
        'active' => 'boolean',
        'starts_on' => 'date',
        'deactivated_at' => 'datetime',
        'memo_scopes' => 'array',
    ];

    public function principal(): BelongsTo
    {
        return $this->belongsTo(User::class, 'principal_user_id')->withTrashed();
    }

    public function delegate(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delegate_user_id')->withTrashed();
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by_user_id')->withTrashed();
    }

    public function deactivatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deactivated_by_user_id')->withTrashed();
    }

    /** Active assignments that have started. */
    public function scopeCurrent(Builder $query): Builder
    {
        return $query->where('active', true)->whereDate('starts_on', '<=', today());
    }
}
