<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoClockKind;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoStatus;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoAttachment;
use App\Models\EMemo\MemoClock;
use App\Models\EMemo\MemoHistoryEntry;
use App\Models\EMemo\MemoParty;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Gate;

/**
 * Shapes a memo for the memo page, the official print layout and the PDF.
 * Only call it for a memo the viewer may open (MemoPolicy::view).
 */
class MemoPresenter
{
    public function __construct(private MemoRoutingService $routing) {}

    /** @return array<string, mixed> */
    public function detail(Memo $memo, User $viewer): array
    {
        $memo->loadMissing(['parties.position', 'attachments.uploader', 'letterhead', 'originUnit', 'originDepartment', 'signer', 'parent', 'category']);
        $parties = $memo->parties->sortBy([['role', 'asc'], ['sequence', 'asc']]);
        $byRole = fn (MemoPartyRole $role, bool $withSkipped = false) => $parties
            ->where('role', $role)
            ->filter(fn (MemoParty $party) => $withSkipped || $party->state !== MemoPartyState::Skipped)
            ->sortBy('sequence')->values();

        $signedFor = $memo->signed_for_user_id ? User::withTrashed()->find($memo->signed_for_user_id) : null;
        $gate = Gate::forUser($viewer);

        return [
            'uuid' => $memo->uuid,
            'reference' => $memo->reference,
            'type' => ['value' => $memo->type->value, 'label' => $memo->type->label(), 'heading' => $memo->type->printedHeading()],
            'category' => $memo->category?->name,
            'status' => ['value' => $memo->status->value, 'label' => $memo->status->label()],
            'tag' => ['value' => $memo->current_tag->value, 'label' => $memo->current_tag->label()],
            'priority' => ['value' => $memo->priority->value, 'label' => $memo->priority->label()],
            'action' => ['value' => $memo->action_required->value, 'label' => $memo->action_required->label()],
            'confidential' => $memo->confidential,
            'subject' => $memo->subject,
            'body_html' => $memo->body_html ?? '',
            'date' => $this->date($memo->dispatched_at),
            'due' => $this->date($memo->due_at),
            'closed_at' => $this->date($memo->closed_at),
            'awaiting' => $this->awaiting($memo, $parties),
            'letterhead' => [
                'line_1' => $memo->letterhead?->line_1 ?? config('ats.ministry_full_name'),
                'line_2' => $memo->letterhead?->line_2 ?? $memo->originDepartment?->name ?? $memo->originUnit?->name,
                'address' => $memo->letterhead?->address ?? config('ememo.letterhead_address'),
            ],
            'address' => [
                'to' => $byRole(MemoPartyRole::To)->pluck('label_snapshot')->all(),
                'thru' => $byRole(MemoPartyRole::Thru)->pluck('label_snapshot')->all(),
                'cc' => $byRole(MemoPartyRole::Cc)->pluck('label_snapshot')->all(),
                'from' => $memo->origin_label,
            ],
            'signature' => $memo->signed_at === null ? null : [
                'mode' => $memo->signature_mode,
                'office' => $memo->origin_label,
                'signed_by' => $memo->signer?->full_name,
                'signed_for' => $signedFor?->full_name,
                'signed_at' => $this->dateTime($memo->signed_at),
                'image_url' => $memo->signature_id ? route('ememo.signature', $memo) : null,
                'statement' => $memo->signature_mode === 'for'
                    ? "Signed for {$signedFor?->full_name} by {$memo->signer?->full_name} under delegation"
                    : 'Signed electronically after re-authentication',
            ],
            'attachments' => $memo->attachments->map(fn (MemoAttachment $attachment) => [
                'id' => $attachment->id,
                'name' => $attachment->original_name,
                'size' => $this->size($attachment->size_bytes),
                'added_by' => $attachment->uploader?->full_name,
                'download_url' => route('ememo.attachments.download', [$memo, $attachment]),
                'remove_url' => $memo->status->isPreDispatch() ? route('ememo.drafts.attachments.destroy', [$memo, $attachment]) : null,
            ])->values()->all(),
            'route' => $this->route($memo, $parties),
            'clocks' => $memo->clocks()->with(['party', 'organizationalUnit'])->orderBy('id')->get()->map(fn (MemoClock $clock) => [
                'office' => $clock->party?->label_snapshot ?? $clock->organizationalUnit?->name ?? $memo->origin_label,
                'kind' => $clock->kind->label(),
                'due' => $this->dateTime($clock->due_at),
                'state' => $clock->completed_at !== null ? 'Completed' : ($clock->paused_at !== null ? 'Paused' : 'Open'),
                'tag' => ['value' => $clock->tag->value, 'label' => $clock->tag->label()],
            ])->all(),
            'history' => $gate->allows('viewHistory', $memo) ? $memo->history()->orderBy('sequence')->get()->map(fn (MemoHistoryEntry $entry) => [
                'sequence' => $entry->sequence,
                'event' => $entry->event->label(),
                'actor' => $entry->acting_label
                    ?? ($entry->on_behalf_of_name_snapshot ? "{$entry->actor_name_snapshot} on behalf of {$entry->on_behalf_of_name_snapshot}" : $entry->actor_name_snapshot),
                'when' => $this->dateTime($entry->created_at),
                'detail' => $this->detailFor($entry),
            ])->all() : [],
            'parent' => $memo->parent ? ['uuid' => $memo->parent->uuid, 'reference' => $memo->parent->reference ?? 'Earlier draft'] : null,
            'lock_version' => $memo->lock_version,
            'can' => [
                'edit' => $gate->allows('update', $memo),
                'discard' => $gate->allows('discard', $memo),
                'send_for_review' => $gate->allows('sendForReview', $memo),
                'return_to_drafter' => $gate->allows('returnToDrafter', $memo),
                'dispatch' => $gate->allows('dispatch', $memo),
                'endorse' => $gate->allows('endorse', $memo),
                'return' => $gate->allows('returnForCorrection', $memo),
                'forward' => $gate->allows('forward', $memo),
                'recall' => $gate->allows('recall', $memo),
                'copy' => $gate->allows('copyToDraft', $memo),
                'print' => $gate->allows('print', $memo),
            ],
        ];
    }

    /** @return list<array{label: string, role: string, state: string, note: ?string}> */
    private function route(Memo $memo, $parties): array
    {
        $stops = [[
            'label' => (string) $memo->origin_label,
            'role' => 'Sign',
            'state' => $memo->signed_at ? 'done' : ($memo->status === MemoStatus::UnderReview ? 'current' : 'pending'),
            'note' => $memo->signed_at ? 'Signed '.$this->dateTime($memo->signed_at) : null,
        ]];

        foreach ($parties->where('role', MemoPartyRole::Thru)->sortBy('sequence') as $party) {
            $stops[] = [
                'label' => $party->label_snapshot,
                'role' => 'Thru',
                'state' => $party->state->value,
                'note' => $party->state === MemoPartyState::Skipped ? 'Removed: '.$party->skip_reason : null,
            ];
        }

        $gatewayClock = $memo->clocks()->where('kind', MemoClockKind::Gateway->value)->with('organizationalUnit')->latest('id')->first();
        $toIds = $parties->where('role', MemoPartyRole::To)->pluck('position_id')->filter()->map(fn ($id) => (int) $id)->values()->all();
        $gateway = $gatewayClock?->organizationalUnit?->name ?? $this->routing->gatewayFor($toIds, $memo->confidential)?->gatewayUnit?->name;
        if ($gateway !== null) {
            $stops[] = [
                'label' => $gateway,
                'role' => 'Gateway',
                'state' => $gatewayClock === null ? 'pending' : ($gatewayClock->completed_at ? 'done' : 'current'),
                'note' => null,
            ];
        }

        foreach ($parties->whereIn('role', [MemoPartyRole::To, MemoPartyRole::Forwardee])->sortBy('sequence') as $party) {
            $stops[] = [
                'label' => $party->label_snapshot,
                'role' => $party->role === MemoPartyRole::To ? 'To' : 'Forwarded',
                'state' => $party->state->value,
                'note' => $party->first_opened_at ? 'Opened '.$this->dateTime($party->first_opened_at) : null,
            ];
        }

        return $stops;
    }

    private function awaiting(Memo $memo, $parties): ?string
    {
        $current = fn (array $roles) => $parties->whereIn('role', $roles)->where('state', MemoPartyState::Current)->pluck('label_snapshot')->implode(', ');

        return match ($memo->status) {
            MemoStatus::Draft => 'Draft: not yet sent',
            MemoStatus::UnderReview => "Awaiting review by {$memo->origin_label}",
            MemoStatus::AtThru => 'Awaiting endorsement by '.$current([MemoPartyRole::Thru]),
            MemoStatus::AtGateway => 'Awaiting the gateway',
            MemoStatus::WithHolder, MemoStatus::Minuted, MemoStatus::Acknowledging => 'With '.$current([MemoPartyRole::To, MemoPartyRole::Forwardee]),
            MemoStatus::ForDecision => 'Awaiting decision by '.$current([MemoPartyRole::To]),
            MemoStatus::Returned => 'Returned to the sender for correction',
            MemoStatus::Recalled => 'Recalled by the sender',
            MemoStatus::Closed => 'Closed',
        };
    }

    private function detailFor(MemoHistoryEntry $entry): ?string
    {
        $meta = (array) $entry->metadata;
        $parts = array_filter([
            isset($meta['reference']) ? 'Reference '.$meta['reference'] : null,
            isset($meta['office']) ? (string) $meta['office'] : null,
            isset($meta['to']) ? 'To '.$meta['to'] : null,
            isset($meta['attachment']) ? (string) $meta['attachment'] : null,
            isset($meta['gateway']) ? (string) $meta['gateway'] : null,
            isset($meta['reason']) ? 'Reason: '.$meta['reason'] : null,
            isset($meta['note']) ? 'Note: '.$meta['note'] : null,
            isset($meta['mode']) && $meta['mode'] === 'for' ? 'Signed for the office holder under delegation' : null,
        ]);

        return $parts === [] ? null : implode(' · ', $parts);
    }

    private function date(?CarbonInterface $date): ?string
    {
        return $date?->timezone(config('ememo.timezone'))->format('j F Y');
    }

    private function dateTime(?CarbonInterface $date): ?string
    {
        return $date?->timezone(config('ememo.timezone'))->format('j M Y, H:i');
    }

    private function size(int $bytes): string
    {
        return $bytes >= 1048576 ? round($bytes / 1048576, 1).' MB' : max(1, (int) round($bytes / 1024)).' KB';
    }
}
