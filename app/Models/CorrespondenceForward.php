<?php

namespace App\Models;

use App\Models\Concerns\RecordsDelegate;
use App\Services\Mail\MailRecordLabels;
use App\Services\Mail\OrganizationalRoutingLabel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CorrespondenceForward extends Model
{
    use RecordsDelegate;

    protected $fillable = [
        'correspondence_id', 'forwarded_by_user_id', 'on_behalf_of_user_id',
        'from_organizational_unit_id', 'origin_annotation_title_id', 'recipient_annotation_title_id',
        'origin_title_snapshot', 'recipient_title_snapshot', 'instructions', 'status', 'forwarded_at',
        'withdrawn_at', 'withdrawn_by_user_id', 'withdrawal_reason',
        'from_office_snapshot', 'forwarded_by_name_snapshot',
    ];

    protected $casts = ['display_labels' => 'array', 'forwarded_at' => 'datetime', 'withdrawn_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(function (self $forward): void {
            $forward->from_office_snapshot ??= app(OrganizationalRoutingLabel::class)->headLabel($forward->fromOrganizationalUnit)
                ?? $forward->forwardedBy?->officialOfficeName();
            $forward->forwarded_by_name_snapshot ??= $forward->forwardedBy?->full_name;
        });
        static::creating(fn (self $forward) => app(MailRecordLabels::class)->store($forward));
        static::updating(fn (self $forward) => app(MailRecordLabels::class)->store($forward));
    }

    public function correspondence(): BelongsTo
    {
        return $this->belongsTo(Correspondence::class);
    }

    public function forwardedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'forwarded_by_user_id')->withTrashed();
    }

    public function onBehalfOf(): BelongsTo
    {
        return $this->belongsTo(User::class, 'on_behalf_of_user_id')->withTrashed();
    }

    public function fromOrganizationalUnit(): BelongsTo
    {
        return $this->belongsTo(OrganizationalUnit::class, 'from_organizational_unit_id');
    }

    public function originAnnotationTitle(): BelongsTo
    {
        return $this->belongsTo(AnnotationTitle::class, 'origin_annotation_title_id');
    }

    public function recipientAnnotationTitle(): BelongsTo
    {
        return $this->belongsTo(AnnotationTitle::class, 'recipient_annotation_title_id');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(CorrespondenceRecipient::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(CorrespondenceAttachment::class);
    }
}
