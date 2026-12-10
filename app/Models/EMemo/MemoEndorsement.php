<?php

namespace App\Models\EMemo;

use App\Enums\EMemo\MemoEndorsementAction;
use App\Enums\EMemo\MemoPartyRole;
use App\Models\Concerns\AppendOnly;
use App\Models\Position;
use App\Models\User;
use App\Services\EMemo\MemoShortTitle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One minute on the memo, as an officer writes, signs and dates it on a
 * paper memo before passing it on. Append-only: once written it cannot be
 * edited or deleted, by anyone. Written only through MemoEndorsementService.
 */
class MemoEndorsement extends Model
{
    use AppendOnly;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = [
        'action' => MemoEndorsementAction::class,
        'role' => MemoPartyRole::class,
        'sequence' => 'integer',
        'memo_version' => 'integer',
        'created_at' => 'datetime',
    ];

    /** The short title beside the officer's name, as it was when they signed. */
    protected static function booted(): void
    {
        static::creating(fn (self $minute) => $minute->officer_abbreviation ??= MemoShortTitle::for($minute->officer_title));
    }

    public function memo(): BelongsTo
    {
        return $this->belongsTo(Memo::class);
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(MemoParty::class, 'party_id');
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class)->withTrashed();
    }

    public function officer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'officer_user_id')->withTrashed();
    }

    public function signature(): BelongsTo
    {
        return $this->belongsTo(MemoSignature::class, 'signature_id');
    }
}
