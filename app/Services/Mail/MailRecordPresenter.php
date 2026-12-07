<?php

namespace App\Services\Mail;

use App\Enums\CorrespondenceLifecycleStatus;
use App\Enums\Role;
use App\Models\CorrespondenceAttachment;
use App\Models\CorrespondenceUpdate;
use App\Models\MailRecord;
use App\Models\Task;
use App\Models\TaskHistory;
use App\Models\TaskUnassignment;
use App\Models\User;
use App\Services\OrganizationalScopeService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;

class MailRecordPresenter
{
    private const LIST_RELATIONS = [
        'annotationTitle', 'recipientAnnotationTitle', 'sourceStaffUser', 'recipientStaffUser',
        'preparedOnBehalfOf', 'sourceDepartment', 'recipientDepartment', 'department', 'organizationalUnit',
        'task.department', 'routingTask.department', 'sourceMailRecord', 'correspondence.originatingMailRecord',
        'correspondence.filedOrganizationalUnit', 'correspondence.filedDepartment',
        'correspondence.recipients.forward.recipientAnnotationTitle',
        'correspondence.recipients.forward.forwardedBy', 'correspondence.recipients.forward.fromOrganizationalUnit',
        'correspondence.recipients.user', 'correspondence.recipients.organizationalUnit.department',
        'correspondence.recipients.department', 'correspondence.recipients.removedBy',
        'correspondence.recipients.receivedBy', 'correspondence.recipients.addedBy',
        'correspondence.recipients.task.workflowSteps.recipient', 'correspondence.recipients.task.currentReviewer',
        'correspondence.updates.attachments', 'correspondence.updates.toOrganizationalUnit',
        'forwardedRecords.routingTask.assignedToDepartment', 'forwardedRecords.organizationalUnit',
        'forwardedRecords.department', 'forwardedRecords.capturedBy',
    ];

    public function __construct(
        private CrossDepartmentInteractionVisibility $interactionVisibility,
        private MailAccessScope $mailAccess,
        private OrganizationalRoutingLabel $routingLabel,
        private MailPartyDisplay $partyDisplay,
        private MailProvenance $provenance,
        private MinistryShorthand $shorthand,
        private BasicMailDirectory $directory,
    ) {}

    /** @param EloquentCollection<int, MailRecord> $mails */
    public function rows(EloquentCollection $mails, ?string $mailboxDirection, User $viewer): array
    {
        if ($mails->isEmpty()) {
            return [];
        }

        $mails->loadMissing(self::LIST_RELATIONS);
        $origins = new EloquentCollection($mails->map(fn (MailRecord $mail) => $this->provenance->origin($mail))
            ->unique('id')->values()->all());
        $origins->loadMissing(self::LIST_RELATIONS);

        $originIds = $origins->modelKeys();
        $forwardedIds = $origins->flatMap(fn (MailRecord $mail) => $mail->forwardedRecords->modelKeys())
            ->unique()->values()->all();
        $crossUpdateIds = $origins->flatMap(fn (MailRecord $mail) => $mail->correspondence?->updates ?? collect())
            ->where('entry_method', 'ps_cross_department')->pluck('id')->all();

        if ($viewer->role === Role::Ps) {
            $independentIds = $originIds;
            $visibleIds = $forwardedIds;
            $visibleCrossUpdateIds = $crossUpdateIds;
        } else {
            $independentIds = $this->mailAccess->applyWithoutHistoricalInteractions(
                MailRecord::query()->whereKey($originIds), $viewer,
            )->pluck('mail_records.id')->all();
            $visibleIds = $forwardedIds === [] ? [] : $this->mailAccess->apply(
                MailRecord::query()->whereKey($forwardedIds), $viewer,
            )->pluck('mail_records.id')->all();
            $visibleCrossUpdateIds = $crossUpdateIds === [] ? [] : $this->interactionVisibility->apply(
                CorrespondenceUpdate::query()->whereKey($crossUpdateIds), $viewer,
            )->pluck('id')->all();
        }

        $access = [
            'independent' => array_fill_keys($independentIds, true),
            'visible' => array_fill_keys($visibleIds, true),
            'cross_updates' => array_fill_keys($visibleCrossUpdateIds, true),
        ];

        return $mails->map(fn (MailRecord $mail) => $this->row($mail, $mailboxDirection, $viewer, $access))->all();
    }

    /** @param array<string, array<int, true>>|null $listAccess */
    public function row(MailRecord $mail, ?string $mailboxDirection = null, ?User $viewer = null, ?array $listAccess = null): array
    {
        $mail->loadMissing([
            'annotationTitle', 'recipientAnnotationTitle', 'sourceStaffUser',
            'recipientStaffUser', 'preparedOnBehalfOf', 'sourceDepartment', 'recipientDepartment',
            'correspondence.recipients.forward.recipientAnnotationTitle',
            'correspondence.recipients.user', 'correspondence.recipients.organizationalUnit.department',
            'correspondence.recipients.department',
        ]);
        [$status, $statusClass] = $this->status($mail);
        $lifecycle = $mail->correspondence?->current_status;
        $effectiveDirection = $mailboxDirection ?? $mail->direction;
        $activePrimaryRecipients = $mail->correspondence?->recipients
            ?->where('active', true)
            ->where('recipient_type', 'to')
            ->map(fn ($recipient) => $this->partyDisplay->recipient($recipient))
            ->unique()
            ->values() ?? collect();
        $addresseeDisplay = $this->partyDisplay->addressee($mail);
        $provenance = $this->provenance->summary($mail, $viewer ?? auth()->user(), $listAccess);
        $originMail = $this->provenance->origin($mail);
        $latestForward = $provenance['latest_forward'] ?? null;

        return [
            'id' => $mail->id,
            'provenance' => $provenance,
            'basic_route_display' => [
                'original_from' => $originMail->source_type === 'external'
                    ? $originMail->sender_name
                    : $this->shorthand->label($this->partyDisplay->sender($originMail)),
                'original_to' => $originMail->destination_type === 'external'
                    ? $originMail->recipient_name
                    : $this->shorthand->label($this->partyDisplay->addressee($originMail)),
                'forward_from' => $this->shorthand->label($latestForward['from'] ?? null),
                'forward_to' => collect(($latestForward['to_display'] ?? []) ?: ($latestForward['to'] ?? []))
                    ->map(fn ($office) => $this->shorthand->label($office))->filter()->values()->all(),
                'received_by' => $this->shorthand->label($provenance['received_by'] ?? null),
            ],
            'direction' => $mail->direction,
            'mailbox_direction' => $effectiveDirection,
            'register_number' => $mail->register_number,
            'sender_name' => $mail->sender_name,
            'sender_display' => $this->partyDisplay->sender($mail),
            'recipient_name' => $mail->recipient_name,
            'addressee_display' => $addresseeDisplay,
            'subject' => $mail->subject,
            'correspondence_reference' => $mail->correspondence_reference,
            'mail_date_label' => $effectiveDirection === 'outgoing' && $mail->isIncoming()
                ? $this->date($mail->correspondence?->last_activity_at)
                : $this->date($mail->isIncoming() ? $mail->received_date : $mail->sent_date),
            'activity_date_label' => $this->dateTime($mail->correspondence?->last_activity_at ?? $mail->updated_at),
            'recipient_display' => $activePrimaryRecipients->isNotEmpty()
                ? $activePrimaryRecipients->implode(', ')
                : $addresseeDisplay,
            'status' => $status,
            'status_value' => $mail->status->value,
            'lifecycle_status' => $lifecycle?->value ?? $mail->status->value,
            'status_class' => $statusClass,
            'priority' => $mail->priority->label(),
            'priority_class' => $mail->priority->badgeClass(),
            'financial_year' => $mail->financial_year,
            'department_name' => $mail->department?->name ?? $mail->task?->department?->name,
            'task_reference' => $mail->task?->reference ?? $mail->routingTask?->reference,
            'record_kind' => $effectiveDirection === 'incoming'
                ? ($lifecycle === CorrespondenceLifecycleStatus::Filed
                    ? 'Incoming · Filed'
                    : ($mail->archived_at !== null ? 'Incoming · Archived' : 'Incoming'))
                : ($mail->direction === 'incoming' || $mail->source_mail_record_id !== null
                    ? 'Outgoing · Forwarded'
                    : ($mail->archived_at !== null ? 'Outgoing · Archived' : 'Outgoing')),
            'filed_at_label' => $this->dateTime($mail->correspondence?->filed_at),
            'filed_office' => $mail->correspondence?->filedOrganizationalUnit?->name
                ?? $mail->correspondence?->filedDepartment?->name
                ?? ($lifecycle === CorrespondenceLifecycleStatus::Filed
                    ? ($mail->organizationalUnit?->name ?? $mail->department?->name)
                    : null),
            'filing_category' => $mail->correspondence?->filing_category,
        ];
    }

    /** The global search page only renders these fields; avoid loading the full case timeline. */
    public function searchRow(MailRecord $mail, string $mailboxDirection): array
    {
        [$status, $statusClass] = $this->status($mail);
        $lifecycle = $mail->correspondence?->current_status;

        return [
            'id' => $mail->id,
            'direction' => $mail->direction,
            'mailbox_direction' => $mailboxDirection,
            'register_number' => $mail->register_number,
            'sender_name' => $mail->sender_name,
            'recipient_name' => $mail->recipient_name,
            'subject' => $mail->subject,
            'correspondence_reference' => $mail->correspondence_reference,
            'mail_date_label' => $mailboxDirection === 'outgoing' && $mail->isIncoming()
                ? $this->date($mail->correspondence?->last_activity_at)
                : $this->date($mail->isIncoming() ? $mail->received_date : $mail->sent_date),
            'status' => $status,
            'status_class' => $statusClass,
            'record_kind' => $mailboxDirection === 'incoming'
                ? ($lifecycle === CorrespondenceLifecycleStatus::Filed
                    ? 'Incoming · Filed'
                    : ($mail->archived_at !== null ? 'Incoming · Archived' : 'Incoming'))
                : ($mail->direction === 'incoming' || $mail->source_mail_record_id !== null
                    ? 'Outgoing · Forwarded'
                    : ($mail->archived_at !== null ? 'Outgoing · Archived' : 'Outgoing')),
        ];
    }

    public function detail(MailRecord $mail, ?string $mailboxDirection = null, ?User $viewer = null): array
    {
        $mail->loadMissing([
            'correspondence.currentHolderOrganizationalUnit', 'correspondence.forwards.fromOrganizationalUnit', 'correspondence.forwards.forwardedBy', 'correspondence.forwards.recipients.user', 'correspondence.recipients.task', 'correspondence.updates.performedBy', 'correspondence.updates.forward', 'correspondence.updates.fromOrganizationalUnit.department', 'correspondence.updates.toOrganizationalUnit.department', 'correspondence.updates.representedOrganizationalUnit.department', 'correspondence.updates.responsibleUser', 'correspondence.updates.attachments.uploadedBy', 'correspondence.attachments.uploadedBy',
            'correspondence.filedBy', 'correspondence.filedOrganizationalUnit', 'correspondence.filedDepartment',
            'department', 'task.department', 'task.assignedTo', 'routingTask.department', 'routingTask.assignedTo', 'capturedBy', 'attachments.uploadedBy',
            'officeSupervisor', 'organizationalUnit', 'preparedOnBehalfOf', 'lastProcessedBy',
            'reviewedBy', 'approvedBy', 'annotationTitle', 'sourceMailRecord.attachments.uploadedBy', 'forwardedRecords.routingTask',
        ]);

        $linkedTask = $mail->task ?? $mail->routingTask;
        $hasIndependentAccess = $viewer === null
            || $this->mailAccess->allowsWithoutHistoricalInteractions($viewer, $mail);
        if ($viewer !== null && $linkedTask !== null && ! $viewer->can('view', $linkedTask)) {
            $linkedTask = null;
        }
        // A fully unassigned task is released from the mail record but stays
        // reachable through the outgoing forwarding record, so the drawer can
        // still present the withdrawn assignment for accountability.
        $assignmentTask = $linkedTask ?? $mail->forwardedRecords
            ->map(fn (MailRecord $forwarded) => $forwarded->routingTask)
            ->filter()
            ->sortByDesc('id')
            ->first()
            ?? $mail->correspondence?->recipients
                ?->map(fn ($recipient) => $recipient->task)
                ->filter()
                ->sortByDesc('id')
                ->first();
        if ($viewer !== null && $assignmentTask !== null && ! $viewer->can('view', $assignmentTask)) {
            $assignmentTask = null;
        }
        $attachmentSource = $mail->attachments->isNotEmpty() ? $mail : $mail->sourceMailRecord;
        $visibleInteractions = $mail->correspondence === null
            ? collect()
            : $this->interactionVisibility->visible($mail->correspondence, $viewer);
        $allCrossUpdateIds = collect($mail->correspondence?->updates ?? [])
            ->where('entry_method', 'ps_cross_department')
            ->pluck('id');
        $visibleCrossUpdateIds = $visibleInteractions->pluck('id');
        $correspondenceAttachments = ($mail->correspondence?->attachments ?? collect())
            ->where('status', 'active')
            ->filter(function (CorrespondenceAttachment $attachment) use ($allCrossUpdateIds, $visibleCrossUpdateIds, $hasIndependentAccess): bool {
                if ($allCrossUpdateIds->contains($attachment->correspondence_update_id)) {
                    return $visibleCrossUpdateIds->contains($attachment->correspondence_update_id);
                }

                return $hasIndependentAccess;
            });
        $allCrossForwardIds = collect($mail->correspondence?->updates ?? [])
            ->where('entry_method', 'ps_cross_department')
            ->pluck('correspondence_forward_id')
            ->filter();
        $visibleCrossForwardIds = $visibleInteractions->pluck('correspondence_forward_id')->filter();
        $recipientIsVisible = function ($recipient) use ($allCrossForwardIds, $visibleCrossForwardIds, $hasIndependentAccess): bool {
            if ($allCrossForwardIds->contains($recipient->correspondence_forward_id)) {
                return $visibleCrossForwardIds->contains($recipient->correspondence_forward_id);
            }

            return $hasIndependentAccess;
        };
        // The detail view already loaded every recipient for provenance and
        // access checks. Reuse that collection for both visible projections.
        $allRecipients = $mail->correspondence?->recipients ?? new EloquentCollection;
        $allRecipients->loadMissing([
            'forward.fromOrganizationalUnit', 'forward.forwardedBy', 'user',
            'organizationalUnit', 'department', 'receivedBy', 'addedBy',
        ]);
        $recipients = $allRecipients->where('active', true)->filter($recipientIsVisible)
            ->sortBy([['recipient_type', 'asc'], ['id', 'asc']])->values();
        $movementRecipients = $allRecipients->filter($recipientIsVisible)
            ->sortBy([['added_at', 'asc'], ['id', 'asc']])->values();

        return [
            ...$this->row($mail, $mailboxDirection, $viewer),
            'movement_timeline' => $this->provenance->timeline($mail, $viewer),
            'sender_organisation' => $mail->sender_organisation,
            'forward_origin_title' => $mail->annotationTitle === null ? null : [
                'id' => (int) $mail->annotationTitle->id,
                'shorthand' => $mail->annotationTitle->shorthand,
                'full_title' => $mail->annotationTitle->full_title,
                'label' => "{$mail->annotationTitle->shorthand} — {$mail->annotationTitle->full_title}",
            ],
            'details' => $mail->details,
            'letter_date_label' => $this->date($mail->letter_date),
            'basic_source_key' => $this->directory->key($mail, true),
            'basic_recipient_key' => $this->directory->key($mail, false),
            'edit_values' => [
                'sender_name' => $mail->sender_name,
                'sender_organisation' => $mail->sender_organisation ?? '',
                'recipient_name' => $mail->recipient_name,
                'subject' => $mail->subject,
                'details' => $mail->details ?? '',
                'correspondence_reference' => $mail->correspondence_reference ?? '',
                'letter_date' => $mail->letter_date?->toDateString() ?? '',
                'received_date' => $mail->received_date?->toDateString() ?? '',
                'sent_date' => $mail->sent_date?->toDateString() ?? '',
                'receipt_method' => $mail->receipt_method ?? '',
                'confidentiality' => $mail->confidentiality,
                'registry_file_number' => $mail->registry_file_number ?? '',
                'priority' => $mail->priority->value,
            ],
            'receipt_method' => $mail->receipt_method === null ? null : ucfirst($mail->receipt_method),
            'confidentiality' => ucfirst($mail->confidentiality),
            'registry_file_number' => $mail->registry_file_number,
            'captured_by' => $mail->capturedBy?->full_name ?? 'Unknown',
            'captured_at_label' => $mail->created_at?->format('d/m/Y H:i'),
            'office_name' => $mail->organizationalUnit?->name
                ?? $mail->department?->name
                ?? 'Office of the Permanent Secretary',
            'basic_office_name' => $this->shorthand->unit($mail->organizationalUnit)
                ?? $this->shorthand->label($mail->department?->name)
                ?? 'PS/ES',
            'office_supervisor_name' => $mail->officeSupervisor?->full_name,
            'prepared_on_behalf_of' => $mail->preparedOnBehalfOf?->full_name,
            'last_processed_by' => $mail->lastProcessedBy?->full_name,
            'priority' => $mail->priority->label(),
            'priority_class' => $mail->priority->badgeClass(),
            'financial_year' => $mail->financial_year,
            'dispatch_method' => $mail->dispatch_method,
            'dispatch_reference' => $mail->dispatch_reference,
            'dispatched_at_label' => $mail->dispatched_at?->format('d/m/Y H:i'),
            'reviewed_by' => $mail->reviewedBy?->full_name,
            'review_notes' => $mail->review_notes,
            'approved_by' => $mail->approvedBy?->full_name,
            'assigned_to_name' => $linkedTask?->assigned_to_name_snapshot,
            'task_id' => $linkedTask?->id,
            'task_url' => $linkedTask === null ? null : route('tasks.show', $linkedTask),
            'assignment' => $this->assignment($assignmentTask),
            'action_points' => collect([$mail->task, $mail->routingTask])
                ->merge($mail->forwardedRecords->map(fn (MailRecord $forwarded) => $forwarded->routingTask))
                ->merge($mail->correspondence?->recipients?->map(fn ($recipient) => $recipient->task) ?? [])
                ->filter()
                ->unique('id')
                ->filter(fn (Task $task) => $viewer === null || $viewer->can('view', $task))
                ->sortByDesc('id')
                ->map(fn (Task $task) => $this->assignment($task))
                ->values()
                ->all(),
            'correspondence_id' => $mail->correspondence_id,
            'correspondence_status' => $mail->correspondence?->current_status?->label() ?? $mail->status->label(),
            'current_holder' => $mail->correspondence?->currentHolderOrganizationalUnit?->name
                ?? (in_array($mail->correspondence?->current_status, [CorrespondenceLifecycleStatus::Closed, CorrespondenceLifecycleStatus::Filed], true)
                    ? $mail->correspondence?->current_status?->label()
                    : 'Not recorded'),
            'interaction_history' => $visibleInteractions->map(fn (CorrespondenceUpdate $entry) => [
                'id' => $entry->id,
                'action_type' => str($entry->type)->replace('_', ' ')->title()->toString(),
                'from' => $entry->fromOrganizationalUnit?->name ?? 'Office not recorded',
                'to' => $entry->toOrganizationalUnit?->name ?? 'Office not recorded',
                'represented_office' => $entry->representedOrganizationalUnit?->name ?? 'Office not recorded',
                'recorded_by' => $entry->performed_by_name_snapshot,
                'recorded_by_title' => $entry->performed_by_title_snapshot,
                // "Recorded by … for …" when a delegate keyed this movement in.
                'recorded_by_label' => app(\App\Services\DelegatedRecordingService::class)
                    ->label($entry->recorded_by_name_snapshot, $entry->performed_by_user_id, $entry->performed_by_name_snapshot),
                'entry_method' => $entry->entry_method,
                'annotation' => $entry->body,
                'occurred_at_label' => $this->dateTime($entry->occurred_at),
                'recorded_at_label' => $this->dateTime($entry->recorded_at),
                'previous_status' => str((string) $entry->status_from)->replace('_', ' ')->title()->toString(),
                'new_status' => str((string) $entry->status_to)->replace('_', ' ')->title()->toString(),
                'responsible_officer' => $entry->responsibleUser?->full_name,
                'task_id' => $entry->task_id,
                'attachments' => $entry->attachments->where('status', 'active')->map(fn (CorrespondenceAttachment $attachment) => [
                    'filename' => $attachment->original_filename,
                    'download_url' => route('correspondence.attachments.download', $attachment),
                ])->values()->all(),
            ])->values()->all(),
            'movement_count' => $movementRecipients->where('recipient_type', 'to')->count(),
            'direct_action_count' => $hasIndependentAccess
                ? collect($mail->correspondence?->updates ?? [])->where('entry_method', '!=', 'ps_cross_department')->count()
                : 0,
            'reconstructed_action_count' => $visibleInteractions->count(),
            'previously_handled_departments' => $visibleInteractions
                ->flatMap(fn (CorrespondenceUpdate $entry) => [
                    $entry->fromOrganizationalUnit?->name,
                    $entry->toOrganizationalUnit?->name,
                ])
                ->filter(fn (?string $name) => $name !== null && $name !== 'Office of the Permanent Secretary')
                ->unique()
                ->values()
                ->all(),
            'filing' => $mail->correspondence?->filed_at === null ? null : [
                'filed_by' => $mail->correspondence->filedBy?->full_name ?? 'Unknown',
                'filed_at_label' => $this->dateTime($mail->correspondence->filed_at),
                'office' => $mail->correspondence->filedOrganizationalUnit?->name
                    ?? $mail->correspondence->filedDepartment?->name
                    ?? $mail->organizationalUnit?->name
                    ?? $mail->department?->name
                    ?? 'Office not recorded',
                'category' => $mail->correspondence->filing_category,
                'note' => $mail->correspondence->filing_note,
                'is_current' => $mail->correspondence->current_status === CorrespondenceLifecycleStatus::Filed,
            ],
            'primary_recipients' => $recipients->where('recipient_type', 'to')->map(fn ($recipient) => [
                'id' => $recipient->id,
                'name' => $recipient->recipient_name_snapshot,
                'title' => $recipient->recipient_title_snapshot,
                'purpose' => $recipient->purpose,
                'due_date_label' => $this->date($recipient->due_date),
                'task_id' => $recipient->task_id,
                'routing_status' => str($recipient->routing_status)->replace('_', ' ')->title()->toString(),
                'received_at_label' => $this->dateTime($recipient->received_at),
            ])->values()->all(),
            'cc_recipients' => $recipients->where('recipient_type', 'cc')->map(fn ($recipient) => [
                'id' => $recipient->id,
                'name' => $recipient->recipient_name_snapshot,
                'title' => $recipient->recipient_title_snapshot,
                'purpose' => 'information',
                'routing_status' => str($recipient->routing_status)->replace('_', ' ')->title()->toString(),
                'received_at_label' => $this->dateTime($recipient->received_at),
            ])->values()->all(),
            'movement_history' => $movementRecipients->map(fn ($recipient) => [
                'id' => $recipient->id,
                'recipient_type' => $recipient->recipient_type,
                'purpose' => $recipient->purpose,
                'from' => $this->routingLabel->headLabel($recipient->forward?->fromOrganizationalUnit, $recipient->forward?->from_office_snapshot)
                    ?? $mail->organizationalUnit?->name
                    ?? $mail->department?->name
                    ?? 'Sender not recorded',
                'to' => $this->routingLabel->headLabel($recipient->organizationalUnit, $recipient->office_snapshot)
                    ?? $recipient->department?->name
                    ?? $recipient->user?->officialOfficeName()
                    ?? $recipient->recipient_name_snapshot,
                'recipient_name' => $recipient->recipient_name_snapshot,
                'sent_by' => $recipient->forward?->forwarded_by_name_snapshot
                    ?? $recipient->forward?->forwardedBy?->full_name
                    ?? $recipient->addedBy?->full_name
                    ?? 'System',
                'sent_at_label' => $this->dateTime($recipient->forward?->forwarded_at ?? $recipient->added_at),
                'routing_status' => str($recipient->routing_status)->replace('_', ' ')->title()->toString(),
                'received_at_label' => $this->dateTime($recipient->received_at),
                'received_by' => $recipient->receivedBy?->full_name,
                'active' => (bool) $recipient->active,
            ])->values()->all(),
            'source_mail' => $mail->sourceMailRecord === null ? null : [
                'id' => $mail->sourceMailRecord->id,
                'register_number' => $mail->sourceMailRecord->register_number,
                'url' => route('mail.show', $mail->sourceMailRecord),
            ],
            'forwarded_records' => $mail->forwardedRecords->map(fn (MailRecord $forwarded) => [
                'id' => $forwarded->id,
                'register_number' => $forwarded->register_number,
                'task_reference' => $forwarded->routingTask?->reference,
                'url' => route('mail.show', $forwarded),
            ])->values()->all(),
            'attachments_linked_from_source' => $mail->attachments->isEmpty() && $mail->sourceMailRecord?->attachments->isNotEmpty(),
            'attachments' => collect($attachmentSource?->attachments ?? [])->map(fn ($attachment) => [
                'id' => $attachment->id,
                'filename' => $attachment->original_filename,
                'mime_type' => $attachment->mime_type,
                'size_label' => $this->fileSize($attachment->size_bytes),
                'preview_kind' => $attachment->previewKind(),
                'preview_url' => $attachment->previewKind() === 'none' ? null : route('mail.attachments.preview', $attachment),
                'download_url' => route('mail.attachments.download', $attachment),
                'uploaded_by' => $attachment->uploadedBy?->full_name ?? 'Unknown',
                'uploaded_at_label' => $this->dateTime($attachment->uploaded_at),
                'correspondence_attachment_id' => null,
                'version_number' => 1,
            ])->concat($correspondenceAttachments->map(fn (CorrespondenceAttachment $attachment) => [
                'id' => 'correspondence-'.$attachment->id,
                'filename' => $attachment->original_filename,
                'mime_type' => $attachment->mime_type,
                'size_label' => $this->fileSize($attachment->size_bytes),
                'preview_kind' => $attachment->previewKind(),
                'preview_url' => $attachment->previewKind() === 'none' ? null : route('correspondence.attachments.preview', $attachment),
                'download_url' => route('correspondence.attachments.download', $attachment),
                'uploaded_by' => $attachment->uploadedBy?->full_name ?? 'Unknown',
                'uploaded_at_label' => $this->dateTime($attachment->uploaded_at),
                'correspondence_attachment_id' => $attachment->id,
                'version_number' => $attachment->version_number,
            ]))->values()->all(),
            'activity_history' => $this->activityTimeline($mail, $viewer, $hasIndependentAccess),
            'basic_correspondences' => collect($mail->correspondence?->updates?->loadMissing(['destinationTitle', 'destinationUser', 'destinationDepartment', 'destinationAlias', 'forward.fromOrganizationalUnit', 'forward.originAnnotationTitle', 'forward.recipientAnnotationTitle', 'forward.recipients']) ?? [])
                ->filter(fn (CorrespondenceUpdate $entry) => $this->basicCorrespondenceVisibleTo($entry, $viewer, $hasIndependentAccess)
                    && ($entry->entry_method === 'basic_correspondence'
                        || $entry->entry_method === 'task_annotation'
                        || in_array($entry->entry_method, ['excel_register_20260924', 'imported_register'], true)
                        // Forwarding instructions are the annotation written by
                        // the sending office (e.g. a Minister's secretary routing
                        // a letter to the PS), so Basic Mode shows them too.
                        || ($entry->entry_method === 'normal' && filled($entry->body) && in_array($entry->type, [
                            'note', 'annotation', 'progress', 'response', 'clarification', 'recommendation', 'decision',
                            'forwarded', 'assigned',
                        ], true))))
                ->sortBy([['occurred_at', 'desc'], ['id', 'desc']])
                ->map(fn (CorrespondenceUpdate $entry) => [
                    'id' => $entry->id,
                    'text' => $entry->body,
                    'from_office' => $this->basicCorrespondenceOrigin($entry),
                    'destination_office' => $this->directory->correspondenceDisplay($entry)
                        ?? $this->basicForwardDestination($entry),
                    'recorded_by' => app(\App\Services\DelegatedRecordingService::class)
                        ->label($entry->recorded_by_name_snapshot, $entry->performed_by_user_id, $entry->performed_by_name_snapshot),
                    'logged_date' => $this->date($entry->occurred_at ?? $entry->created_at),
                ])
                ->values()->all(),
        ];
    }

    /**
     * Annotations are visible to every office, not just the PS office: a
     * viewer without independent register access still sees the entries they
     * wrote and any annotation routed to them, their office or department.
     */
    private function basicCorrespondenceVisibleTo(CorrespondenceUpdate $entry, ?User $viewer, bool $hasIndependentAccess): bool
    {
        if ($hasIndependentAccess || $viewer === null) {
            return true;
        }
        if ($entry->performed_by_user_id === $viewer->id || $entry->destination_user_id === $viewer->id) {
            return true;
        }

        $organizations = app(OrganizationalScopeService::class);
        $officeIds = array_map('intval', $organizations->unitIds($viewer));
        $departmentIds = array_map('intval', $organizations->recipientDepartmentIds($viewer));
        if (in_array((int) $entry->to_organizational_unit_id, $officeIds, true)
            || in_array((int) $entry->destination_department_id, $departmentIds, true)) {
            return true;
        }

        return (bool) $entry->forward?->recipients->contains(fn ($recipient) => (int) $recipient->user_id === $viewer->id
            || ($recipient->organizational_unit_id !== null && in_array((int) $recipient->organizational_unit_id, $officeIds, true))
            || ($recipient->target_type === 'department' && in_array((int) $recipient->department_id, $departmentIds, true)));
    }

    private function basicForwardDestination(CorrespondenceUpdate $entry): ?string
    {
        $forward = $entry->forward;
        if ($forward === null) {
            return null;
        }
        if ($forward->recipientAnnotationTitle !== null) {
            return $forward->recipientAnnotationTitle->shorthand;
        }
        $names = $forward->recipients
            ->where('recipient_type', 'to')
            ->map(fn ($recipient) => $this->shorthand->label($recipient->recipient_name_snapshot) ?? $recipient->recipient_name_snapshot)
            ->filter()->unique()->implode(', ');

        return $names !== '' ? $names : null;
    }

    private function basicCorrespondenceOrigin(CorrespondenceUpdate $entry): ?string
    {
        if ($entry->forward?->originAnnotationTitle !== null) {
            return $entry->forward->originAnnotationTitle->shorthand;
        }
        $office = $entry->forward?->from_office_snapshot
            ?: ($entry->entry_method === 'task_annotation' ? $entry->source_name_snapshot : null)
            ?: $entry->performed_by_office_snapshot;

        return $this->shorthand->unit($entry->forward?->fromOrganizationalUnit)
            ?? $this->shorthand->label($office);
    }

    /**
     * The drawer's Assignment Information block: current or withdrawn
     * assignment details plus the immutable unassignment history.
     *
     * @return array<string, mixed>|null
     */
    private function assignment(?Task $task): ?array
    {
        if ($task === null) {
            return null;
        }

        $task->loadMissing(['assignedBy', 'currentAssignee', 'workflowSteps.recipient', 'unassignments']);
        $isWithdrawn = $task->execution_status === 'unassigned';

        $activeAssignees = $task->workflowSteps
            ->where('is_current', true)
            ->filter(fn ($step) => $step->recipient_user_id !== null)
            ->map(fn ($step) => [
                'user_id' => (int) $step->recipient_user_id,
                'name' => $step->recipient_name_snapshot ?? $step->recipient?->full_name ?? 'Former / unavailable user',
                'title' => $step->recipient_title_snapshot,
                'office' => $step->recipient_office_snapshot,
                'assigned_at_label' => $this->dateTime($step->assigned_at),
            ])
            ->unique('user_id')
            ->values();
        if ($activeAssignees->isEmpty() && $task->current_assignee_user_id !== null) {
            $activeAssignees->push([
                'user_id' => (int) $task->current_assignee_user_id,
                'name' => $task->currentAssignee?->full_name ?? $task->assigned_to_name_snapshot,
                'title' => $task->currentAssignee?->title,
                'assigned_at_label' => $this->dateTime($task->created_at),
            ]);
        }

        return [
            'task_id' => $task->id,
            'reference' => $task->reference,
            'url' => route('tasks.show', $task),
            'is_withdrawn' => $isWithdrawn,
            'status' => $isWithdrawn ? 'Withdrawn' : $task->workflow_status->label(),
            'status_class' => $isWithdrawn ? 'st-archived' : $task->workflow_status->badgeClass(),
            'execution_status' => str($task->execution_status)->replace('_', ' ')->title()->toString(),
            'progress_percent' => (int) $task->progress_percent,
            'assigned_officer' => $isWithdrawn
                ? 'Unassigned'
                : ($task->currentAssignee?->full_name ?? $task->assigned_to_name_snapshot),
            'active_assignees' => $activeAssignees->all(),
            'assigned_by' => $task->assignedBy?->full_name ?? 'Unknown',
            'priority' => $task->priority->label(),
            'priority_class' => $task->priority->badgeClass(),
            'instructions' => $task->initial_instruction,
            'assigned_at_label' => $this->dateTime($task->created_at),
            'due_date_label' => $task->due_date === null ? null : $this->date($task->due_date),
            'is_overdue' => (bool) $task->overdue,
            'completed_at_label' => $this->dateTime($task->completed_at),
            'unassignments' => $task->unassignments->map(fn (TaskUnassignment $record) => [
                'id' => $record->id,
                'officer' => $record->assigned_user_name_snapshot,
                'unassigned_by' => $record->unassigned_by_name_snapshot,
                'reason' => $record->reason,
                'unassigned_at_label' => $this->dateTime($record->unassigned_at),
                'originally_assigned_at_label' => $this->dateTime($record->original_assignment_at),
            ])->values()->all(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function activityTimeline(MailRecord $mail, ?User $viewer = null, bool $includeGeneralActivity = true): array
    {
        $assignmentMessages = collect([$mail->task, $mail->routingTask])
            ->merge($mail->forwardedRecords->map(fn (MailRecord $forwarded) => $forwarded->routingTask))
            ->merge($mail->correspondence?->recipients?->map(fn ($recipient) => $recipient->task) ?? [])
            ->filter()
            ->filter(fn (Task $task) => $viewer === null || $viewer->can('view', $task))
            ->unique('id')
            ->flatMap(function (Task $task) use ($mail) {
                $task->loadMissing(['histories.evidence', 'histories.performedBy']);

                return $task->histories
                    ->filter(fn (TaskHistory $entry) => filled($entry->note) && $this->isCommunicationHistory($entry))
                    ->map(fn (TaskHistory $entry) => [
                        'id' => 'task-'.$entry->id,
                        'message' => trim((string) $entry->note),
                        'origin_title' => $entry->annotation_origin_snapshot,
                        'recipient_title' => $entry->annotation_recipient_snapshot,
                        'author_name' => $entry->performed_by_name_snapshot,
                        'recorded_by' => app(\App\Services\DelegatedRecordingService::class)
                            ->label($entry->recorded_by_name_snapshot, $entry->performed_by_user_id, $entry->performed_by_name_snapshot),
                        'author_title' => $entry->performed_by_title_snapshot
                            ?? $entry->performedBy?->officialTitle()
                            ?? $entry->performed_by_role,
                        'author_office' => $entry->performed_by_office_snapshot
                            ?? $entry->performedBy?->officialOfficeName()
                            ?? $this->mailOffice($mail),
                        'recorded_at_label' => $entry->created_at?->format('d/m/Y H:i'),
                        'attachments' => $entry->evidence->map(fn ($attachment) => [
                            'filename' => $attachment->original_filename,
                            'download_url' => route('evidence.download', $attachment),
                        ])->values()->all(),
                        'sort' => $entry->created_at?->getTimestamp() ?? 0,
                        'sequence' => $entry->id,
                        'dedupe' => $this->messageDedupeKey(
                            (string) $entry->note,
                            $entry->performed_by_user_id,
                            $entry->created_at,
                        ),
                    ]);
            });

        $visibleInteractionIds = $mail->correspondence === null
            ? collect()
            : $this->interactionVisibility->visible($mail->correspondence, $viewer)->pluck('id');
        $correspondenceMessages = collect($mail->correspondence?->updates ?? [])
            ->filter(fn (CorrespondenceUpdate $entry) => $entry->entry_method === 'ps_cross_department'
                ? $visibleInteractionIds->contains($entry->id)
                : $includeGeneralActivity)
            ->filter(fn (CorrespondenceUpdate $entry) => $entry->entry_method === 'ps_cross_department'
                || (filled($entry->body) && $this->isCommunicationUpdate($entry)))
            ->map(function (CorrespondenceUpdate $entry) use ($mail) {
                $isCrossDepartment = $entry->entry_method === 'ps_cross_department';

                return [
                    'id' => 'correspondence-'.$entry->id,
                    'message' => filled($entry->body)
                        ? trim((string) $entry->body)
                        : str($entry->type)->replace('_', ' ')->ucfirst()->toString(),
                    'origin_title' => $isCrossDepartment
                        ? $this->routingLabel->for($entry->fromOrganizationalUnit)
                        : $entry->forward?->origin_title_snapshot,
                    'recipient_title' => $isCrossDepartment
                        ? $this->routingLabel->for($entry->toOrganizationalUnit)
                        : $entry->forward?->recipient_title_snapshot,
                    'author_name' => $entry->performed_by_name_snapshot,
                    'recorded_by' => app(\App\Services\DelegatedRecordingService::class)
                        ->label($entry->recorded_by_name_snapshot, $entry->performed_by_user_id, $entry->performed_by_name_snapshot),
                    'author_title' => $entry->performed_by_title_snapshot
                        ?? $entry->performedBy?->officialTitle()
                        ?? $entry->performed_by_role_snapshot
                        ?? 'Officer',
                    'author_office' => $entry->performed_by_office_snapshot
                        ?? $entry->performedBy?->officialOfficeName()
                        ?? $this->mailOffice($mail),
                    'kind' => $isCrossDepartment ? 'Department interaction' : 'Correspondence note',
                    'occurred_at_label' => $isCrossDepartment ? $this->dateTime($entry->occurred_at) : null,
                    'recorded_at_label' => $entry->created_at?->format('d/m/Y H:i'),
                    'attachments' => $entry->attachments
                        ->where('status', 'active')
                        ->map(fn (CorrespondenceAttachment $attachment) => [
                            'filename' => $attachment->original_filename,
                            'download_url' => route('correspondence.attachments.download', $attachment),
                        ])->values()->all(),
                    'sort' => ($isCrossDepartment ? $entry->occurred_at : $entry->created_at)?->getTimestamp() ?? 0,
                    'sequence' => $entry->id,
                    'dedupe' => $this->messageDedupeKey(
                        (string) $entry->body,
                        $entry->performed_by_user_id,
                        $entry->created_at,
                    ),
                ];
            });

        return $correspondenceMessages
            ->concat($assignmentMessages)
            ->unique('dedupe')
            ->sortBy([['sort', 'asc'], ['sequence', 'asc']])
            ->values()
            ->map(fn (array $entry) => collect($entry)->except(['sort', 'sequence', 'dedupe'])->all())
            ->all();
    }

    private function isCommunicationUpdate(CorrespondenceUpdate $entry): bool
    {
        return in_array($entry->type, [
            'note',
            'annotation',
            'progress',
            'response',
            'clarification',
            'recommendation',
            'decision',
            'forwarded',
            'assigned',
            'filed',
            'reopened',
        ], true);
    }

    private function isCommunicationHistory(TaskHistory $entry): bool
    {
        return in_array($entry->action_type, [
            'Annotated',
            'Progress Updated',
            'Completed',
            'Submitted for Review',
            'Review Approve',
            'Review Reject',
            'Review Return',
            'Review Request Information',
            'Delegated',
            'Direct Assignment',
        ], true);
    }

    private function messageDedupeKey(string $message, ?int $authorId, ?Carbon $recordedAt): string
    {
        $normalized = mb_strtolower(preg_replace('/\s+/u', ' ', trim($message)) ?? trim($message));

        return implode('|', [$authorId ?? 0, $recordedAt?->format('Y-m-d H:i:s') ?? '', $normalized]);
    }

    private function mailOffice(MailRecord $mail): string
    {
        return $mail->organizationalUnit?->name
            ?? $mail->department?->name
            ?? 'Office not recorded';
    }

    private function dateTime(?Carbon $moment): ?string
    {
        return $moment?->format('d/m/Y H:i');
    }

    private function status(MailRecord $mail): array
    {
        $assignment = $mail->task ?? $mail->routingTask;
        if ($mail->direction === 'outgoing' && $assignment !== null) {
            return [$assignment->workflow_status->label(), $assignment->workflow_status->badgeClass()];
        }

        if ($mail->correspondence?->current_status !== null) {
            $status = $mail->correspondence->current_status;
            $class = match ($status->value) {
                'incoming', 'under_review' => 'st-received',
                'forwarded', 'awaiting_response' => 'info',
                'action_required' => 'st-assigned',
                'responded', 'closed' => 'st-completed',
                'filed', 'withdrawn' => 'st-archived',
                default => 'muted',
            };

            return [$status->label(), $class];
        }

        return [$mail->status->label(), $mail->status->badgeClass()];
    }

    private function date(?Carbon $date): string
    {
        return $date?->format('d/m/Y') ?? '—';
    }

    private function fileSize(int $bytes): string
    {
        return $bytes < 1024 * 1024
            ? number_format($bytes / 1024, 1).' KB'
            : number_format($bytes / (1024 * 1024), 1).' MB';
    }
}
