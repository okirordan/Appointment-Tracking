<?php

namespace App\Services\Mail;

use App\Models\MailRecord;
use App\Models\User;
use App\Services\DelegatedRecordingService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Presents origin separately from routing, including older outgoing copies. */
class MailProvenance
{
    public function __construct(
        private CrossDepartmentInteractionVisibility $visibility,
        private MailAccessScope $access,
        private MailRecordLabels $labels,
        private MinistryShorthand $shorthand,
    ) {}

    public function origin(MailRecord $mail): MailRecord
    {
        $seen = [];
        while (! isset($seen[$mail->id])) {
            $seen[$mail->id] = true;
            $parent = $mail->source_mail_record_id !== null ? $mail->sourceMailRecord : null;
            if ($parent === null && $mail->correspondence?->originating_mail_record_id !== $mail->id) {
                $parent = $mail->correspondence?->originatingMailRecord;
            }
            if ($parent === null || isset($seen[$parent->id])) {
                break;
            }
            $mail = $parent;
        }

        return $mail;
    }

    /** @param array<string, array<int, true>>|null $listAccess */
    public function summary(MailRecord $mail, ?User $viewer = null, ?array $listAccess = null): array
    {
        $origin = $this->origin($mail);
        [$recipients, $updates] = $this->visibleRecords($origin, $viewer, $listAccess);
        $primary = collect($recipients->all())->where('recipient_type', 'to');
        $latest = $primary->filter(fn ($r) => $r->forward !== null)
            ->sortByDesc(fn ($r) => [$r->forward->forwarded_at?->getTimestamp() ?? 0, $r->forward->id])->first()?->forward;
        $receivedBy = app(OrganizationalRoutingLabel::class)->headLabel($origin->organizationalUnit) ?? $origin->department?->name ?? 'Receiving office not recorded';
        $through = $primary->map(fn ($r) => $this->from($r->forward))->filter()->prepend($receivedBy)->unique()->values();
        $frontier = $primary->where('active', true)->filter(function ($recipient) use ($primary) {
            // Retained access to an earlier hop does not mean the mail is still there.
            return ! $primary->contains(fn ($later) => $later->forward !== null
                && $this->sameOffice($later->forward, $recipient)
                && [$later->forward->forwarded_at?->getTimestamp(), $later->forward->id]
                    > [($recipient->forward?->forwarded_at ?? $recipient->added_at)?->getTimestamp(), $recipient->correspondence_forward_id ?? 0]);
        });
        $current = $frontier->map(fn ($r) => $this->to($r))->unique()->values();
        $handlers = collect();
        foreach ($frontier as $recipient) {
            $task = $recipient->task;
            if ($task === null || ($viewer !== null && ! $viewer->can('view', $task))) {
                continue;
            }
            $steps = $task->workflowSteps->where('is_current', true);
            if ($steps->isNotEmpty()) {
                $current = $current->reject(fn ($office) => $office === $this->to($recipient));
                foreach ($steps as $step) {
                    $current->push($step->recipient_office_snapshot ?? $step->recipient?->officialOfficeName() ?? $this->to($recipient));
                    $handlers->push($step->recipient_name_snapshot ?? $step->recipient?->full_name);
                }
            } elseif ($task->currentReviewer !== null) {
                $current = $current->reject(fn ($office) => $office === $this->to($recipient));
                $current->push($task->currentReviewer->officialOfficeName() ?? $this->to($recipient));
                $handlers->push($task->currentReviewer->full_name);
            }
        }
        $latestUpdate = $updates->whereNotNull('to_organizational_unit_id')->sortByDesc(fn ($u) => [$u->occurred_at?->getTimestamp(), $u->id])->first();
        if ($latestUpdate !== null && ($latest === null || $latestUpdate->occurred_at?->gt($latest->forwarded_at))) {
            $current = collect([app(OrganizationalRoutingLabel::class)->headLabel($latestUpdate->toOrganizationalUnit)])->filter();
        }

        $legacy = $this->legacyRecords($origin, $viewer, $listAccess)->sortByDesc('dispatched_at')->first();
        if ($latest === null && $legacy !== null) {
            $current = collect([$legacy->routingTask?->assignedToDepartment?->name ?? $legacy->recipient_name])->filter();
        }
        if ($primary->isEmpty() && $legacy === null && $latestUpdate === null) {
            $current = collect([$receivedBy]);
        }
        if (in_array($origin->correspondence?->current_status?->value, ['closed', 'filed', 'withdrawn'], true)) {
            $current = collect();
            $handlers = collect();
        }

        return [
            'original_source' => $origin->sender_name ?: ($origin->external_source ?: 'Source not recorded'),
            'original_source_organisation' => $origin->sender_organisation,
            'original_addressee' => $origin->recipient_name ?: 'Addressee not recorded',
            'received_by' => $receivedBy,
            'received_through' => $through->all(),
            'current_locations' => $current->filter()->unique()->values()->all(),
            'current_handlers' => $handlers->filter()->unique()->values()->all(),
            'latest_forward' => $latest !== null ? [
                'from' => $this->from($latest),
                'to' => $primary->where('correspondence_forward_id', $latest->id)->map(fn ($r) => $this->to($r))->unique()->values()->all(),
                'to_display' => $primary->where('correspondence_forward_id', $latest->id)->map(fn ($r) => $this->labels->get($r, 'to'))->unique()->values()->all(),
                'from_short' => $this->labels->get($latest, 'from_short'),
                'to_short' => $primary->where('correspondence_forward_id', $latest->id)->unique(fn ($r) => $this->labels->get($r, 'to'))
                    ->map(fn ($r) => $this->labels->get($r, 'to_short'))->filter()->values()->all(),
                'by' => $latest->forwarded_by_name_snapshot ?? $latest->forwardedBy?->full_name ?? 'Officer not recorded',
                'forwarded_at' => $latest->forwarded_at?->toIso8601String(),
                'forwarded_at_label' => $latest->forwarded_at?->format('d/m/Y H:i'),
            ] : ($legacy === null ? null : [
                'from' => $legacyFrom = $legacy->organizationalUnit?->name ?? $legacy->department?->name ?? $legacy->sender_name,
                'to' => $current->values()->all(),
                'to_display' => $current->values()->all(),
                'from_short' => $this->shorthand->label($legacyFrom),
                'to_short' => $current->map(fn ($office) => $this->shorthand->label($office))->filter()->values()->all(),
                'by' => $legacy->capturedBy?->full_name ?? 'Officer not recorded',
                'forwarded_at' => $legacy->dispatched_at?->toIso8601String(),
                'forwarded_at_label' => $legacy->dispatched_at?->format('d/m/Y H:i'),
            ]),
        ];
    }

    public function timeline(MailRecord $mail, ?User $viewer = null): array
    {
        $origin = $this->origin($mail);
        [$recipients, $updates] = $this->visibleRecords($origin, $viewer);
        $office = app(OrganizationalRoutingLabel::class)->headLabel($origin->organizationalUnit) ?? $origin->department?->name ?? 'Receiving office not recorded';
        $events = collect([[...$this->event('origin-'.$origin->id, 'registered', $origin->received_date ?? $origin->sent_date ?? $origin->created_at,
            $origin->sender_name, $office, $origin->capturedBy?->full_name, null),
            'recorded_by' => $this->recordedBy($origin->recorded_by_name_snapshot, $origin->captured_by_user_id, $origin->capturedBy?->full_name),
        ]]);
        if ($origin->received_date !== null) {
            $events = $events->map(fn ($event) => [...$event,
                'at_label' => $origin->received_date->format('d/m/Y').' (receipt date)',
                'instructions' => 'Registered on '.$origin->created_at?->format('d/m/Y H:i').'.',
            ]);
        }
        foreach ($recipients as $recipient) {
            $forward = $recipient->forward;
            $from = $this->from($forward) ?? $office;
            $to = $this->to($recipient);
            $by = $forward?->forwarded_by_name_snapshot ?? $forward?->forwardedBy?->full_name ?? $recipient->addedBy?->full_name;
            $forwardUpdate = $forward === null ? null : $updates->where('type', 'forwarded')->firstWhere('correspondence_forward_id', $forward->id);
            $events->push([
                ...$this->event('forward-'.$recipient->id, $forward === null ? 'original_addressee' : ($recipient->recipient_type === 'cc' ? 'copied' : 'forwarded'),
                    $forward?->forwarded_at ?? $recipient->added_at, $from, $to, $by, $forward?->instructions),
                'recipient_name' => $recipient->recipient_name_snapshot,
                'recipient_title' => $recipient->recipient_title_snapshot,
                'recorded_by' => $this->recordedBy($forward?->recorded_by_name_snapshot, $forward?->forwarded_by_user_id, $by),
                'purpose' => $recipient->purpose,
                'due_at_label' => $recipient->due_date?->format('d/m/Y'),
                'status_from' => $forwardUpdate?->status_from,
                'status_to' => $forwardUpdate?->status_to,
                'attachments' => $forwardUpdate?->attachments->where('status', 'active')->map(fn ($attachment) => ['filename' => $attachment->original_filename])->values()->all() ?? [],
            ]);
            if ($recipient->received_at !== null) {
                $events->push([...$this->event('receipt-'.$recipient->id, 'received', $recipient->received_at, $from, $to,
                    $recipient->received_by_user_id === null ? 'System' : $recipient->receivedBy?->full_name,
                    $recipient->received_by_user_id === null ? 'Receipt recorded by the system; no officer acknowledgement recorded.' : null),
                    'automatic_receipt' => $recipient->received_by_user_id === null,
                ]);
            }
            if ($recipient->removed_at !== null) {
                $events->push($this->event('removed-'.$recipient->id, 'recipient_removed', $recipient->removed_at, $to, null, $recipient->removedBy?->full_name, $recipient->removal_reason));
            }
        }
        foreach ($updates as $update) {
            // Routing is represented above; retain every other status change and annotation.
            if ($update->type === 'forwarded' && $recipients->contains('correspondence_forward_id', $update->correspondence_forward_id)) {
                continue;
            }
            $events->push([...$this->event('update-'.$update->id, $update->type, $update->occurred_at ?? $update->created_at,
                app(OrganizationalRoutingLabel::class)->headLabel($update->fromOrganizationalUnit, $update->fromOrganizationalUnit === null ? $update->performed_by_office_snapshot : null),
                app(OrganizationalRoutingLabel::class)->headLabel($update->toOrganizationalUnit), $update->performed_by_name_snapshot, $update->body),
                'actor_title' => $update->performed_by_title_snapshot,
                'actor_office' => $update->performed_by_office_snapshot,
                'recorded_by' => $this->recordedBy($update->recorded_by_name_snapshot, $update->performed_by_user_id, $update->performed_by_name_snapshot),
                'status_from' => $update->status_from,
                'status_to' => $update->status_to,
                'recorded_at_label' => $update->recorded_at?->format('d/m/Y H:i'),
                'attachments' => $update->attachments->where('status', 'active')->map(fn ($attachment) => ['filename' => $attachment->original_filename])->values()->all(),
            ]);
        }
        foreach ($this->legacyRecords($origin, $viewer) as $legacy) {
            $events->push($this->event('legacy-'.$legacy->id, 'forwarded', $legacy->dispatched_at ?? $legacy->created_at,
                $legacy->organizationalUnit?->name ?? $legacy->sender_name, $legacy->recipient_name,
                $legacy->capturedBy?->full_name, $legacy->details));
        }
        $tasks = collect([$origin->task, $origin->routingTask])
            ->merge($recipients->map(fn ($r) => $r->task))
            ->merge($origin->forwardedRecords->map(fn ($r) => $r->routingTask))->filter()->unique('id');
        foreach ($tasks as $task) {
            if ($viewer !== null && ! $viewer->can('view', $task)) {
                continue;
            }
            $task->loadMissing(['workflowSteps.sender', 'workflowSteps.recipient', 'histories.evidence']);
            foreach ($task->workflowSteps as $step) {
                $events->push([...$this->event('assignment-step-'.$step->id, 'assigned', $step->assigned_at,
                    $step->sender_office_snapshot ?? $step->sender?->officialOfficeName(),
                    $step->recipient_name_snapshot ?? $step->recipient?->full_name,
                    $step->sender_name_snapshot ?? $step->sender?->full_name, $step->instructions),
                    'reference' => $task->reference,
                    'recipient_title' => $step->recipient_title_snapshot,
                    'recipient_office' => $step->recipient_office_snapshot,
                    'due_at_label' => $step->due_at?->format('d/m/Y H:i'),
                    'responsibility_status' => $step->status,
                    'is_current' => (bool) $step->is_current,
                ]);
            }
            foreach ($task->histories as $history) {
                $events->push([...$this->event('task-history-'.$history->id, $history->action_type, $history->created_at,
                    $history->performed_by_office_snapshot, $history->annotation_recipient_snapshot,
                    $history->performed_by_name_snapshot, $history->note),
                    'reference' => $task->reference,
                    'actor_title' => $history->performed_by_title_snapshot,
                    'actor_office' => $history->performed_by_office_snapshot,
                    'recorded_by' => $this->recordedBy($history->recorded_by_name_snapshot, $history->performed_by_user_id, $history->performed_by_name_snapshot),
                    'status_to' => $history->status,
                    'progress' => $history->progress_percent,
                    'attachments' => $history->evidence->map(fn ($attachment) => ['filename' => $attachment->original_filename])->values()->all(),
                ]);
            }
        }

        return $events->sortBy('at')->values()->all();
    }

    /** @param array<string, array<int, true>>|null $listAccess */
    private function visibleRecords(MailRecord $mail, ?User $viewer, ?array $listAccess = null): array
    {
        $mail->loadMissing(['correspondence.recipients.forward.forwardedBy', 'correspondence.recipients.forward.fromOrganizationalUnit',
            'correspondence.recipients.forward.recipientAnnotationTitle',
            'correspondence.recipients.removedBy', 'correspondence.recipients.receivedBy', 'correspondence.recipients.addedBy', 'correspondence.updates.attachments',
            'correspondence.recipients.organizationalUnit', 'correspondence.recipients.department', 'correspondence.recipients.user',
            'correspondence.updates', 'forwardedRecords.routingTask', 'organizationalUnit', 'department']);
        $updates = $mail->correspondence?->updates ?? collect();
        $recipients = $mail->correspondence?->recipients ?? collect();
        if ($viewer === null) {
            return [$recipients, $updates];
        }
        $general = $listAccess === null
            ? $this->access->allowsWithoutHistoricalInteractions($viewer, $mail)
            : isset($listAccess['independent'][$mail->id]);
        $cross = $updates->where('entry_method', 'ps_cross_department');
        $visibleIds = $cross->isEmpty() ? collect() : ($listAccess === null
            ? $this->visibility->visible($mail->correspondence, $viewer)->pluck('id')
            : $cross->filter(fn ($update) => isset($listAccess['cross_updates'][$update->id]))->pluck('id'));
        $crossForwardIds = $cross->pluck('correspondence_forward_id')->filter();
        $visibleForwardIds = $cross->whereIn('id', $visibleIds)->pluck('correspondence_forward_id')->filter();

        return [
            $recipients->filter(fn ($r) => $crossForwardIds->contains($r->correspondence_forward_id)
                ? $visibleForwardIds->contains($r->correspondence_forward_id) : $general),
            $updates->filter(fn ($u) => $u->entry_method === 'ps_cross_department' ? $visibleIds->contains($u->id) : $general),
        ];
    }

    /** @param array<string, array<int, true>>|null $listAccess */
    private function legacyRecords(MailRecord $origin, ?User $viewer, ?array $listAccess = null): Collection
    {
        if ($viewer !== null && ! ($listAccess === null
            ? $this->access->allowsWithoutHistoricalInteractions($viewer, $origin)
            : isset($listAccess['independent'][$origin->id]))) {
            return collect();
        }

        return $origin->forwardedRecords->filter(fn ($record) => $viewer === null || ($listAccess === null
            ? $viewer->can('view', $record)
            : isset($listAccess['visible'][$record->id])));
    }

    private function from($forward): ?string
    {
        return app(OrganizationalRoutingLabel::class)->headLabel($forward?->fromOrganizationalUnit, $forward?->from_office_snapshot)
            ?? $forward?->origin_title_snapshot;
    }

    private function sameOffice($forward, $recipient): bool
    {
        if ($recipient->organizational_unit_id !== null) {
            return $forward->from_organizational_unit_id === $recipient->organizational_unit_id;
        }
        if ($recipient->department_id !== null && $forward->fromOrganizationalUnit?->department_id !== null) {
            return $forward->fromOrganizationalUnit->department_id === $recipient->department_id;
        }

        return $this->from($forward) === $this->to($recipient);
    }

    private function to($recipient): string
    {
        return app(OrganizationalRoutingLabel::class)->headLabel($recipient->organizationalUnit, $recipient->office_snapshot) ?? $recipient->department?->name
            ?? $recipient->recipient_name_snapshot ?? 'Recipient not recorded';
    }

    /** The muted "Recorded by … for …" line for an action keyed in by a delegate. */
    private function recordedBy(?string $delegateName, ?int $principalId, ?string $principalName): ?string
    {
        return app(DelegatedRecordingService::class)->label($delegateName, $principalId, $principalName);
    }

    private function event(string $id, string $type, $at, ?string $from, ?string $to, ?string $by, ?string $instructions): array
    {
        $date = $at === null ? null : Carbon::parse($at);

        return ['id' => $id, 'type' => $type, 'at' => $date?->toIso8601String(), 'at_label' => $date?->format('d/m/Y H:i'),
            'from' => $from, 'to' => $to, 'by' => $by, 'instructions' => $instructions];
    }
}
