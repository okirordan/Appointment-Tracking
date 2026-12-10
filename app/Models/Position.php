<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A post in the ministry's structure, whoever holds it. The one source for
 * its title and abbreviation; `user_positions` says who holds it and when.
 */
class Position extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'organizational_unit_id', 'role_id', 'supervisor_position_id', 'title', 'official_title', 'abbreviation',
        'hierarchy_level', 'is_head', 'capacity', 'workflow_capabilities', 'active', 'merged_into_position_id',
    ];

    protected $casts = [
        'workflow_capabilities' => 'array', 'hierarchy_level' => 'integer', 'is_head' => 'boolean',
        'capacity' => 'integer', 'active' => 'boolean',
    ];

    /** The title its holder uses on documents; most posts use their own name. */
    public function officialTitle(): string
    {
        return $this->official_title ?: $this->title;
    }

    public function organizationalUnit(): BelongsTo
    {
        return $this->belongsTo(OrganizationalUnit::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function supervisorPosition(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supervisor_position_id');
    }

    public function subordinatePositions(): HasMany
    {
        return $this->hasMany(self::class, 'supervisor_position_id');
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(UserPosition::class);
    }

    /** The post this duplicate was merged into. Its row is kept so old records still resolve. */
    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(self::class, 'merged_into_position_id')->withTrashed();
    }
}
