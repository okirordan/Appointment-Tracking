<?php

namespace App\Models\EMemo;

use App\Enums\EMemo\MemoAction;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPriority;
use App\Enums\EMemo\MemoStatus;
use App\Enums\EMemo\MemoTag;
use App\Enums\EMemo\MemoType;
use App\Exceptions\ImmutableRecordException;
use App\Models\Department;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\RetentionClass;
use App\Models\SubjectFile;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * An e-Memo. Addressed to offices (positions), not people. Once dispatched a
 * memo is never deleted (BR-18); soft delete exists only to discard drafts.
 */
class Memo extends Model
{
    use SoftDeletes;

    protected $guarded = ['id', 'uuid', 'reference', 'reference_number', 'reference_series_id', 'history_count'];

    protected $casts = [
        'type' => MemoType::class,
        'action_required' => MemoAction::class,
        'priority' => MemoPriority::class,
        'status' => MemoStatus::class,
        'current_tag' => MemoTag::class,
        'confidential' => 'boolean',
        'allow_cc_comment' => 'boolean',
        'require_acknowledgement' => 'boolean',
        'paper_origin' => 'boolean',
        'lock_version' => 'integer',
        'history_count' => 'integer',
        'reference_number' => 'integer',
        'folio_number' => 'integer',
        'reopen_count' => 'integer',
        'signed_at' => 'datetime',
        'dispatched_at' => 'datetime',
        'last_submitted_at' => 'datetime',
        'version' => 'integer',
        'due_at' => 'datetime',
        'requested_due_on' => 'date:Y-m-d',
        'tag_changed_at' => 'datetime',
        'filed_at' => 'datetime',
        'closed_at' => 'datetime',
        'returned_to_originator_at' => 'datetime',
        'received_at' => 'datetime',
        'reopened_at' => 'datetime',
        'disposed_at' => 'datetime',
        'original_date' => 'date',
    ];

    protected $attributes = [
        'status' => 'draft',
        'priority' => 'normal',
        'current_tag' => 'grey',
        'routing_mode' => 'parallel',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $memo) {
            $memo->uuid ??= (string) Str::uuid();
        });
        static::deleting(function (self $memo) {
            if ($memo->isForceDeleting() || $memo->dispatched_at !== null || ! $memo->status->isPreDispatch()) {
                throw new ImmutableRecordException('Dispatched memos are never deleted. Use an approved disposal list (BR-18).');
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function isDispatched(): bool
    {
        return $this->dispatched_at !== null;
    }

    /** The memo type in words: the writer's own when it is a custom one. */
    public function typeLabel(): string
    {
        return $this->type === MemoType::Custom && filled($this->custom_type) ? (string) $this->custom_type : $this->type->label();
    }

    /** The type as printed above the address block. */
    public function typeHeading(): string
    {
        return $this->type === MemoType::Custom && filled($this->custom_type) ? mb_strtoupper((string) $this->custom_type) : $this->type->printedHeading();
    }

    /** Written by someone who holds no office: the memo is from them, not from an office. */
    public function isPersonal(): bool
    {
        return $this->origin_position_id === null && $this->signatory_position_id === null;
    }

    /** Who the memo is from: its writer, or the principal a delegate wrote it for. */
    public function authorId(): ?int
    {
        return $this->created_on_behalf_of_user_id ?? $this->created_by_user_id;
    }

    /** The originator, as named in minutes, alerts and the status tracker. */
    public function originLabel(): string
    {
        return (string) ($this->origin_label ?: $this->originator_name ?: 'the originator');
    }

    public function clarifications(): HasMany
    {
        return $this->hasMany(MemoClarification::class)->orderBy('id');
    }

    /** The clarification the memo is waiting for, if it is away for one. */
    public function openClarification(): HasOne
    {
        return $this->hasOne(MemoClarification::class)->whereNull('ended_at')->latest('id');
    }

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by_user_id')->withTrashed();
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_user_id')->withTrashed();
    }

    public function parties(): HasMany
    {
        return $this->hasMany(MemoParty::class)->orderBy('role')->orderBy('sequence');
    }

    public function partiesWithRole(MemoPartyRole $role): HasMany
    {
        return $this->hasMany(MemoParty::class)->where('role', $role->value)->orderBy('sequence');
    }

    public function clocks(): HasMany
    {
        return $this->hasMany(MemoClock::class);
    }

    public function openClocks(): HasMany
    {
        return $this->hasMany(MemoClock::class)->whereNull('completed_at');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(MemoMessage::class)->orderBy('id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(MemoAttachment::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(MemoVersion::class)->orderBy('version');
    }

    /** The minutes officers wrote on the memo, oldest first. */
    public function endorsements(): HasMany
    {
        return $this->hasMany(MemoEndorsement::class)->orderBy('sequence');
    }

    public function history(): HasMany
    {
        return $this->hasMany(MemoHistoryEntry::class)->orderBy('sequence');
    }

    public function decisions(): HasMany
    {
        return $this->hasMany(MemoDecision::class);
    }

    public function reads(): HasMany
    {
        return $this->hasMany(MemoRead::class);
    }

    public function bringUps(): HasMany
    {
        return $this->hasMany(MemoBringUp::class);
    }

    public function taskLinks(): HasMany
    {
        return $this->hasMany(MemoTaskLink::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(MemoCategory::class, 'category_id');
    }

    public function letterhead(): BelongsTo
    {
        return $this->belongsTo(MemoLetterhead::class, 'letterhead_id');
    }

    public function originPosition(): BelongsTo
    {
        return $this->belongsTo(Position::class, 'origin_position_id')->withTrashed();
    }

    public function originUnit(): BelongsTo
    {
        return $this->belongsTo(OrganizationalUnit::class, 'origin_unit_id')->withTrashed();
    }

    public function originDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'origin_department_id')->withTrashed();
    }

    public function signatoryPosition(): BelongsTo
    {
        return $this->belongsTo(Position::class, 'signatory_position_id')->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id')->withTrashed();
    }

    public function signer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by_user_id')->withTrashed();
    }

    public function referenceSeries(): BelongsTo
    {
        return $this->belongsTo(MemoReferenceSeries::class, 'reference_series_id');
    }

    public function subjectFile(): BelongsTo
    {
        return $this->belongsTo(SubjectFile::class);
    }

    public function retentionClass(): BelongsTo
    {
        return $this->belongsTo(RetentionClass::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_memo_id');
    }
}
