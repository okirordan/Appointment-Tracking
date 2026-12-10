<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** How long a file's records are kept, and what happens to them then (FR-8.6). */
class RetentionClass extends Model
{
    public const ACTIONS = [
        'review' => 'Review',
        'destroy' => 'Destroy',
        'transfer_to_archives' => 'Transfer to archives',
        'permanent' => 'Keep permanently',
    ];

    protected $guarded = ['id'];

    protected $casts = [
        'retention_years' => 'integer',
        'active' => 'boolean',
    ];

    public function actionLabel(): string
    {
        return self::ACTIONS[$this->disposal_action] ?? $this->disposal_action;
    }

    /** "7 years, then review", or "Permanent". */
    public function summary(): string
    {
        if ($this->disposal_action === 'permanent' || $this->retention_years === null) {
            return 'Permanent';
        }

        return $this->retention_years.($this->retention_years === 1 ? ' year' : ' years').', then '.lcfirst($this->actionLabel());
    }
}
