<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoAction;
use App\Enums\EMemo\MemoClockKind;
use App\Enums\EMemo\MemoDecisionOutcome;
use App\Enums\EMemo\MemoEndorsementAction;
use App\Enums\EMemo\MemoEventType;
use App\Enums\EMemo\MemoMessageKind;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoStatus;
use App\Enums\EMemo\MemoType;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoAttachment;
use App\Models\EMemo\MemoClarification;
use App\Models\EMemo\MemoClock;
use App\Models\EMemo\MemoDecision;
use App\Models\EMemo\MemoHistoryEntry;
use App\Models\EMemo\MemoMessage;
use App\Models\EMemo\MemoMinutePhrase;
use App\Models\EMemo\MemoParty;
use App\Models\EMemo\MemoRead;
use App\Models\EMemo\MemoTaskLink;
use App\Models\EMemo\MemoVersion;
use App\Models\SubjectFile;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Gate;

/**
 * Shapes a memo for the memo page, the official print layout and the PDF.
 * Only call it for a memo the viewer may open (MemoPolicy::view).
 */
class MemoPresenter
{
    public function __construct(
        private MemoRoutingService $routing,
        private MemoAttachmentPreviewer $previews,
        private MemoActorResolver $actors,
        private MemoThreadService $thread,
        private MemoParticipation $participation,
        private MemoMinuteService $minutes,
        private MemoBringUpService $bringUps,
        private MemoGatewayService $gateway,
        private MemoCircularService $circulars,
        private MemoLifecycleService $lifecycle,
        private MemoSpecimenService $specimens,
        private MemoDispatchService $dispatch,
        private MemoClarificationService $clarifications,
        private MemoMinuteTrail $trail,
        private MemoOfficeDirectory $offices,
    ) {}

    /** The workflow's own words for the audit trail. */
    private const EVENT_LABELS = [
        'created' => 'Created',
        'dispatched' => 'Submitted',
        'resubmitted' => 'Resubmitted',
        'endorsed' => 'Forwarded',
        'returned' => 'Returned for revision',
        'returned_to_originator' => 'Returned to originator',
        'received_by_originator' => 'Received by originator',
        'minuted' => 'Minuted',
        'query_posted' => 'Question asked',
        'query_answered' => 'Question answered',
    ];

    /**
     * FROM: the originator's name and short role title, never a Thru officer
     * or the addressee. Taken at first submission; worked out live for a draft.
     *
     * @return array{name: ?string, role: ?string}
     */
    private function originator(Memo $memo): array
    {
        if ($memo->originator_name !== null) {
            return ['name' => $memo->originator_name, 'role' => $memo->originator_abbreviation];
        }
        $author = User::withTrashed()->find($memo->authorId());

        return ['name' => $author?->full_name, 'role' => MemoShortTitle::for(app(MemoPersonalOrigin::class)->line($memo, $author)['rank'], $memo->origin_label)];
    }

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
        $actor = $this->actors->for($viewer);
        $away = $this->clarifications->open($memo);
        $originator = $this->originator($memo);
        $minutes = $this->trail->entries($memo);
        $officer = $this->officerNames($memo);

        return [
            'uuid' => $memo->uuid,
            'reference' => $memo->reference,
            'type' => ['value' => $memo->type->value, 'label' => $memo->typeLabel(), 'heading' => $memo->typeHeading()],
            'category' => $memo->category?->name,
            'status' => ['value' => $memo->status->value, 'label' => $memo->status->label().($away !== null ? " by {$away->asker_label}" : '')],
            'tag' => ['value' => $memo->current_tag->value, 'label' => $memo->current_tag->label()],
            'priority' => ['value' => $memo->priority->value, 'label' => $memo->priority->label()],
            'action' => ['value' => $memo->action_required->value, 'label' => $memo->action_required->label()],
            'confidential' => $memo->confidential,
            'subject' => $memo->subject,
            'body_html' => $memo->body_html ?? '',
            'date' => $this->date($memo->dispatched_at),
            'due' => $this->date($memo->due_at),
            'closed_at' => $this->date($memo->closed_at),
            'awaiting' => $this->awaiting($memo, $parties, $away),
            // Under the crest and the ministry's name: the postal address, then the officer's department on internal memos only.
            'letterhead' => [
                'department' => $memo->type === MemoType::InternalMemo ? ($memo->originDepartment?->name ?? $memo->originUnit?->department?->name) : null,
                'address' => $memo->letterhead?->address ?? config('ememo.letterhead_address'),
            ],
            'address' => [
                // Officers by name and short title: "Moses Atuhereize – PITO".
                'to' => $byRole(MemoPartyRole::To)->map($officer)->all(),
                'thru' => $this->thruLines($memo, $byRole(MemoPartyRole::Thru)->map($officer)->all(), $minutes),
                'cc' => $byRole(MemoPartyRole::Cc)->pluck('label_snapshot')->all(),
                // Name and short role title only: "Aneru – ITO".
                'from' => implode(' – ', array_filter([$originator['name'], $originator['role']])) ?: null,
                'from_parts' => $originator,
            ],
            'version' => (int) $memo->version,
            'revision' => (int) $memo->version > 1 ? ['version' => (int) $memo->version, 'date' => $this->date($memo->last_submitted_at)] : null,
            'versions' => $memo->versions()->get()->map(fn (MemoVersion $version) => [
                'version' => $version->version,
                'subject' => $version->subject,
                'body_html' => $version->body_html ?? '',
                'attachments' => (array) $version->attachment_names,
                'submitted_by' => $version->submitted_by_name,
                'submitted_at' => $this->dateTime($version->submitted_at),
            ])->all(),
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
            'attachments' => $memo->attachments->whereNull('message_id')->map(fn (MemoAttachment $attachment) => [
                ...$this->attachment($memo, $attachment),
                'added_by' => $attachment->uploader?->full_name,
                'remove_url' => $memo->status->isPreDispatch() ? route('ememo.drafts.attachments.destroy', [$memo, $attachment]) : null,
            ])->values()->all(),
            'route' => $route = $this->route($memo, $parties, $away),
            'tracker' => $this->tracker($memo, $parties, $route, $away),
            'outcome' => $this->outcome($memo, $actor),
            'clarification' => $away === null ? null : [
                'asker' => $away->asker_label,
                'asked' => $away->asked_label,
                'question' => $away->question?->comment,
                'when' => $this->dateTime($away->asked_at),
            ],
            'clarify_targets' => $gate->allows('requestClarification', $memo) ? $this->clarifications->targets($memo, $actor)->map(fn (array $target) => [
                'value' => $target['key'],
                'label' => $target['label'].($target['name'] ? " – {$target['name']}" : '').($target['key'] === MemoClarificationService::ORIGINATOR ? ' (originator)' : ''),
            ])->all() : [],
            'endorsements' => array_map(fn (array $entry) => [...array_diff_key($entry, ['at' => true, 'party_role' => true, 'position_id' => true]), 'when' => $this->dateTime($entry['at'])], $minutes),
            // How the memo moved, office by office, and how it set out.
            'flow' => $this->trail->flow($memo, $minutes),
            'submitted' => ($start = $this->trail->start($memo)) === null ? null : [
                'name' => $originator['name'],
                'role' => $originator['role'],
                'target' => $start['target'],
                'when' => $this->dateTime($memo->dispatched_at),
            ],
            'specimen' => $this->specimens->summary($actor->realUser(), parse_url(route('ememo.show', $memo), PHP_URL_PATH) ?: null),
            'return_targets' => $gate->allows('returnForCorrection', $memo) ? $this->dispatch->returnTargets($memo, $actor) : null,
            'phrases' => MemoMinutePhrase::query()->where('active', true)->orderBy('sort_order')->orderBy('text')->limit(12)->pluck('text')->all(),
            'clocks' => $memo->clocks()->with(['party', 'organizationalUnit'])->orderBy('id')->get()->map(fn (MemoClock $clock) => [
                'office' => $clock->party?->label_snapshot ?? $clock->organizationalUnit?->name ?? $memo->origin_label,
                'kind' => $clock->kind->label(),
                'due' => $this->dateTime($clock->due_at),
                'state' => $clock->completed_at !== null ? 'Completed' : ($clock->paused_at !== null ? 'Paused' : 'Open'),
                'tag' => ['value' => $clock->tag->value, 'label' => $clock->tag->label()],
            ])->all(),
            'history' => $gate->allows('viewHistory', $memo) ? $memo->history()->whereIn('event', MemoEventType::keyValues())->orderBy('sequence')->get()->map(fn (MemoHistoryEntry $entry) => [
                'sequence' => $entry->sequence,
                // A message is listed as what it was: Comment, Reply, Feedback.
                'event' => ($entry->event === MemoEventType::MessagePosted ? ((array) $entry->metadata)['kind'] ?? 'Comment' : null)
                    ?? self::EVENT_LABELS[$entry->event->value] ?? $entry->event->label(),
                'actor' => $entry->acting_label
                    ?? ($entry->on_behalf_of_name_snapshot ? "{$entry->actor_name_snapshot} on behalf of {$entry->on_behalf_of_name_snapshot}" : $entry->actor_name_snapshot),
                'post' => ((array) $entry->metadata)['post'] ?? null,
                'version' => ((array) $entry->metadata)['version'] ?? null,
                'when' => $this->dateTime($entry->created_at),
                'detail' => $this->detailFor($entry),
            ])->all() : [],
            'thread' => $memo->isDispatched() ? $this->thread($memo, $actor, $gate->allows('postMessage', $memo)) : null,
            'personal' => [
                'flagged' => MemoRead::query()->where('memo_id', $memo->id)->where('user_id', $viewer->id)->whereNotNull('flagged_at')->exists(),
                'bring_up' => ($bringUp = $this->bringUps->active($memo, $viewer)->first()) === null ? null : [
                    'on' => $bringUp->bring_up_on->format('j M Y'),
                    'reason' => MemoBringUpService::REASONS[$bringUp->reason] ?? $bringUp->reason,
                    'note' => $bringUp->note,
                ],
            ],
            'minute_options' => $gate->allows('minute', $memo) ? [
                'phrases' => MemoMinutePhrase::query()->where('active', true)->orderBy('sort_order')->orderBy('text')->get(['id', 'text'])
                    ->map(fn (MemoMinutePhrase $phrase) => ['value' => $phrase->id, 'label' => $phrase->text])->all(),
                'actions' => array_map(fn (MemoAction $action) => ['value' => $action->value, 'label' => $action->label()], MemoMinuteService::ACTIONS),
                'default_due_on' => $this->minutes->dueFor($memo, $actor, null)['due']->timezone(config('ememo.timezone'))->toDateString(),
            ] : null,
            'tasks' => MemoTaskLink::query()->where('memo_id', $memo->id)->with('task')->orderBy('id')->get()
                ->filter(fn (MemoTaskLink $link) => $link->task !== null)
                ->map(fn (MemoTaskLink $link) => [
                    'reference' => $link->task->reference,
                    'title' => $link->task->title,
                    'status' => $link->task->workflow_status->label(),
                    'progress' => (int) $link->task->progress_percent,
                    'due' => $link->task->due_date?->format('j M Y'),
                    'url' => $gate->allows('view', $link->task) ? route('tasks.show', $link->task) : null,
                ])->values()->all(),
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
                'message' => $gate->allows('postMessage', $memo),
                'minute' => $gate->allows('minute', $memo),
                'task' => $gate->allows('createTask', $memo),
                'bring_up' => $gate->allows('bringUp', $memo),
                'flag' => $gate->allows('flag', $memo),
                'decide' => $gate->allows('decide', $memo),
                'minister_decision' => $gate->allows('recordMinisterDecision', $memo),
                'gateway' => $gate->allows('handleGateway', $memo),
                'acknowledge' => $gate->allows('acknowledge', $memo),
                'coverage' => $gate->allows('viewCoverage', $memo),
                'close' => $gate->allows('close', $memo),
                'reopen' => $gate->allows('reopen', $memo),
                'receive' => $gate->allows('receive', $memo),
                'clarify' => $gate->allows('requestClarification', $memo),
                'clarify_reply' => $gate->allows('replyClarification', $memo),
                'clarify_withdraw' => $gate->allows('withdrawClarification', $memo),
                // Records files and moves through the registry; the holder files once.
                'registry_file' => $inRegistry = $gate->allows('fileInRegistry', $memo),
                'link_file' => $canLinkFile = $inRegistry || $gate->allows('linkSubjectFile', $memo),
            ],
            'subject_file' => $memo->subjectFile === null ? null : [
                'id' => $memo->subjectFile->id, 'code' => $memo->subjectFile->code, 'title' => $memo->subjectFile->title, 'folio' => $memo->folio_number,
            ],
            'subject_files' => $canLinkFile ? SubjectFile::query()->where('status', 'open')
                ->when(! $memo->confidential, fn ($files) => $files->where('confidential', false))
                ->orderBy('code')->limit(500)->get(['id', 'code', 'title'])
                ->map(fn (SubjectFile $file) => ['value' => $file->id, 'label' => "{$file->code} · {$file->title}"])->all() : [],
            'decisions' => $memo->decisions()->orderBy('id')->get()->map(fn (MemoDecision $decision) => [
                'for' => $decision->decision_for === 'minister' ? 'Minister’s decision' : 'Decision',
                'outcome' => ['value' => $decision->outcome->value, 'label' => $decision->outcome->label()],
                'note' => $decision->note,
                'decided_by' => $decision->decided_by_name_snapshot,
                'office' => $decision->office_snapshot,
                'recorded_by' => $decision->decision_for === 'minister' ? $decision->recordedBy?->full_name : null,
                'when' => $decision->recorded_at?->timezone(config('ememo.timezone'))->format('j M Y, H:i'),
            ])->values()->all(),
            'decision_outcomes' => array_map(fn (MemoDecisionOutcome $outcome) => ['value' => $outcome->value, 'label' => $outcome->label()], MemoDecisionOutcome::cases()),
            'acknowledgement' => $this->circulars->asksForAcknowledgement($memo) && $memo->isDispatched() ? [
                'mine_pending' => $this->circulars->pendingFor($memo, $actor)->exists(),
                'acknowledged' => $parties->whereIn('role', [MemoPartyRole::To, MemoPartyRole::Cc])->whereNotNull('acknowledged_at')->count(),
                'addressed' => $parties->whereIn('role', [MemoPartyRole::To, MemoPartyRole::Cc])->where('state', '!=', MemoPartyState::Skipped)->count(),
                'coverage_url' => $gate->allows('viewCoverage', $memo) ? route('ememo.circulars.coverage', $memo) : null,
            ] : null,
            'gateway' => $memo->status === MemoStatus::AtGateway ? [
                'unit' => ($clock = $this->gateway->clockFor($memo, $actor))?->organizationalUnit?->name,
                'due' => $clock?->due_at?->timezone(config('ememo.timezone'))->format('j M Y, H:i'),
                'advisers' => $parties->where('role', MemoPartyRole::Adviser)->map(fn (MemoParty $party) => [
                    'office' => $party->label_snapshot,
                    'state' => $party->state === MemoPartyState::Current ? 'Awaiting brief' : ($party->state === MemoPartyState::Done ? 'Brief returned' : 'Withdrawn'),
                ])->values()->all(),
            ] : null,
            'flagged_urgent' => $memo->isDispatched() && $this->gateway->isFlaggedUrgent($memo),
            'close_blockers' => $gate->allows('close', $memo) ? $this->lifecycle->blockers($memo) : [],
            'unfiled_warning' => $this->lifecycle->unfiledWarning($memo),
            // FR-8.5: scanned in by Records. The signature is on the paper original.
            'paper' => $memo->paper_origin ? ['reference' => $memo->original_reference, 'date' => $memo->original_date?->format('j F Y')] : null,
            'disposed_at' => $this->date($memo->disposed_at),
        ];
    }

    /**
     * THRU reads upwards from FROM: Thru 1, who receives the memo first, is the
     * lowest line and the most senior officer the highest, next to TO. Beside
     * each one who has acted: signature, time and comment.
     *
     * @param  list<string>  $officers  in the order the memo climbs
     * @param  list<array<string, mixed>>  $minutes
     * @return list<array{label: string, officer: string, minute: array<string, mixed>|null}> top line first
     */
    private function thruLines(Memo $memo, array $officers, array $minutes): array
    {
        $beside = $this->trail->besideThru($memo, $minutes);

        return array_reverse(array_map(fn (int $index) => [
            'label' => count($officers) === 1 ? 'THRU:' : 'THRU '.($index + 1).':',
            // Whoever acted is named, when it was not the officer it was sent to.
            'officer' => isset($beside[$index]) && ! str_starts_with($officers[$index], $beside[$index]['name'].' – ') ? $beside[$index]['name'].' – '.($beside[$index]['short_title'] ?? $beside[$index]['title']) : $officers[$index],
            'minute' => isset($beside[$index]) ? $this->thruMinute($memo, $beside[$index]) : null,
        ], array_keys($officers)));
    }

    /** Who a party is: stored when the memo was submitted, and worked out live for a draft. */
    private function officerNames(Memo $memo): \Closure
    {
        $live = $memo->isDispatched() ? [] : $this->offices->officersFor(
            $memo->parties->whereIn('role', [MemoPartyRole::To, MemoPartyRole::Thru])->pluck('position')->filter()->unique('id')->values()
        );

        return fn (MemoParty $party): string => $party->officer_snapshot ?? $live[$party->position_id] ?? (string) $party->label_snapshot;
    }

    /**
     * @param  array<string, mixed>  $entry  from MemoMinuteTrail
     * @return array<string, mixed>
     */
    private function thruMinute(Memo $memo, array $entry): array
    {
        $returned = $entry['action']['value'] === MemoEndorsementAction::Returned->value;
        $verb = $returned || $entry['signature_id'] === null ? $entry['action']['label'] : 'Signed';

        return [
            'name' => $entry['name'],
            'comment' => $entry['comment'],
            'signature_id' => $entry['signature_id'],
            'signature_url' => $entry['signature_url'],
            'status' => $verb.' '.$this->dateTime($entry['at']).($entry['version'] < (int) $memo->version ? " (version {$entry['version']})" : ''),
        ];
    }

    /**
     * How a closed memo ended, for the originator it went back to and the
     * officers it passed through: the final minute with who signed it and
     * when, the decision, and whether the originator has received it.
     *
     * @return array<string, mixed>|null
     */
    private function outcome(Memo $memo, MemoActor $actor): ?array
    {
        if (! $memo->status->isClosed()) {
            return null;
        }
        $minute = $memo->endorsements()->reorder()->whereIn('action', MemoEndorsementAction::closingValues())->latest('sequence')->first();
        $decision = $memo->decisions()->latest('id')->first()?->outcome;
        $thru = $memo->parties->where('role', MemoPartyRole::Thru)->whereNotNull('reached_at')->contains(fn (MemoParty $party) => $actor->holds($party->position_id));

        return [
            'decision' => $decision?->label(),
            'tone' => match ($decision) {
                MemoDecisionOutcome::NotApproved => 'bad',
                MemoDecisionOutcome::Approved, MemoDecisionOutcome::ApprovedWithConditions => 'good',
                default => 'neutral',
            },
            'office' => $minute?->officer_title ?? $memo->parties->firstWhere('position_id', $memo->closed_by_position_id)?->label_snapshot,
            'name' => $minute?->officer_name ?? $memo->closedBy?->full_name,
            'comment' => $minute?->comment ?? $memo->closing_note,
            'when' => $this->dateTime($memo->closed_at),
            'signature_url' => $minute?->signature_id ? route('ememo.endorsements.signature', [$memo, $minute]) : null,
            'returned_to' => $memo->returned_to_originator_at === null ? null : $memo->originLabel(),
            'received' => $memo->received_at === null ? null : ['by' => $memo->receivedBy?->full_name, 'when' => $this->dateTime($memo->received_at)],
            // For information only: a Thru officer who neither wrote nor closed the memo.
            'copy' => $thru && ! $actor->holds($memo->closed_by_position_id) && ! $this->participation->isOriginator($memo, $actor),
        ];
    }

    /** @return array<string, mixed> */
    private function thread(Memo $memo, MemoActor $actor, bool $canPost): array
    {
        $messages = $this->thread->visibleQuery($memo, $actor)
            ->with(['minute.targets', 'attachments'])
            ->orderBy('id')->get();
        $correctedBy = $messages->whereNotNull('corrects_message_id')->groupBy('corrects_message_id')->map(fn ($group) => $group->pluck('id')->all());
        $answered = $messages->whereNotNull('answers_message_id')->pluck('answers_message_id')->all();
        $tz = config('ememo.timezone');
        $taskRefs = MemoTaskLink::query()->where('memo_id', $memo->id)->whereNotNull('minute_id')->with('task:id,reference')->get()
            ->mapWithKeys(fn (MemoTaskLink $link) => [$link->minute_id => $link->task?->reference]);

        $seats = $this->participation->seats($memo, $actor);
        $ccOnly = $seats->isNotEmpty() && $seats->every(fn (array $seat) => $seat['role'] === MemoPartyRole::Cc);
        $own = $messages->where('author_user_id', $actor->realUser()->id)->where('kind', '!=', MemoMessageKind::Minute);

        return [
            'messages' => $messages->map(fn (MemoMessage $message) => [
                'id' => $message->id,
                'kind' => ['value' => $message->kind->value, 'label' => $message->kind->label()],
                'author' => $this->thread->authorName($message),
                'office' => $message->author_label_snapshot,
                'acting' => $message->acting_label,
                'when' => $message->created_at?->timezone($tz)->format('j M Y, H:i'),
                'body' => $message->body,
                'direct_to' => $message->audience === 'direct' ? ($message->direct_label_snapshot ?? 'one office') : null,
                'quoted' => $message->quoted_text,
                'corrects' => $message->corrects_message_id,
                'corrected_by' => $correctedBy->get($message->id, []),
                'answers' => $message->answers_message_id,
                'answered' => $message->kind === MemoMessageKind::Query ? in_array($message->id, $answered, true) : null,
                'attachments' => $message->attachments->map(fn (MemoAttachment $attachment) => $this->attachment($memo, $attachment))->values()->all(),
                'minute' => $message->minute === null ? null : [
                    'action' => MemoAction::tryFrom($message->minute->action_type)?->label() ?? $message->minute->action_type,
                    'due' => $message->minute->due_at?->timezone($tz)->format('j M Y'),
                    'to' => $message->minute->targets->pluck('label_snapshot')->filter()->values()->all(),
                    'task' => $taskRefs->get($message->minute->id),
                ],
            ])->values()->all(),
            'locked' => ! $memo->status->isOpen(),
            'can_post' => $canPost,
            'kinds' => ! $canPost ? [] : ($ccOnly
                ? [['value' => MemoMessageKind::Comment->value, 'label' => MemoMessageKind::Comment->label()]]
                : array_map(fn (MemoMessageKind $kind) => ['value' => $kind->value, 'label' => $kind->label()], [
                    // An office asked for advice answers with its brief first (FR-4.2).
                    ...($this->thread->pendingAdviserSeat($memo, $actor) !== null ? [MemoMessageKind::AdviceBrief] : []),
                    ...MemoThreadService::COMPOSER_KINDS,
                ])),
            'direct_offices' => $canPost ? $this->participation->directOffices($memo)
                ->reject(fn (array $office) => $seats->contains(fn (array $seat) => $seat['position_id'] === $office['id']))
                ->values()->all() : [],
            'open_queries' => $canPost ? $this->thread->openQueriesFor($memo, $actor)->orderBy('id')->get()
                ->map(fn (MemoMessage $query) => ['value' => $query->id, 'label' => $query->author_label_snapshot.': '.mb_strimwidth($query->body, 0, 80, '…')])->all() : [],
            'own_messages' => $canPost ? $own->map(fn (MemoMessage $message) => [
                'value' => $message->id,
                'label' => $message->kind->label().', '.$message->created_at?->timezone($tz)->format('j M H:i').': '.mb_strimwidth($message->body, 0, 60, '…'),
            ])->values()->all() : [],
        ];
    }

    /**
     * `mark` is what happened at the stop beyond its state (closed, or waiting
     * for clarification); `rounds` counts the clarifications asked from it.
     *
     * @return list<array{label: string, role: string, state: string, note: ?string, mark: ?string, rounds: int}>
     */
    private function route(Memo $memo, $parties, ?MemoClarification $away): array
    {
        $rounds = $memo->clarifications()->whereNotNull('ended_at')->pluck('asker_party_id')->countBy();
        $decision = $memo->status->isClosed() ? $memo->decisions()->latest('id')->first()?->outcome->label() : null;
        // The office that closed it: the one it was addressed or forwarded to, before a Thru stop it also held.
        $closer = ! $memo->status->isClosed() ? null : $parties
            ->whereIn('role', [MemoPartyRole::To, MemoPartyRole::Forwardee, MemoPartyRole::Thru])
            ->where('position_id', $memo->closed_by_position_id)->whereNotNull('position_id')
            ->sortBy(fn (MemoParty $party) => $party->role === MemoPartyRole::Thru ? 1 : 0)->first();
        $marks = fn (MemoParty $party) => [
            'mark' => match (true) {
                $away?->asker_party_id === $party->id => "awaiting clarification from {$away->asked_label}",
                $closer?->id === $party->id => 'Closed'.($decision !== null ? ": {$decision}" : ''),
                default => null,
            },
            'rounds' => (int) $rounds->get($party->id, 0),
        ];
        $stops = [[
            'label' => (string) $memo->origin_label,
            'role' => 'Sign',
            'state' => $memo->signed_at ? 'done' : ($memo->status === MemoStatus::UnderReview ? 'current' : 'pending'),
            'note' => $memo->signed_at ? 'Signed '.$this->dateTime($memo->signed_at) : null,
            'mark' => null,
            'rounds' => 0,
        ]];

        foreach ($parties->where('role', MemoPartyRole::Thru)->sortBy('sequence') as $party) {
            $stops[] = [
                'label' => $party->label_snapshot,
                'role' => 'Thru',
                'state' => $away?->asker_party_id === $party->id ? 'clarifying' : $party->state->value,
                'note' => $party->state === MemoPartyState::Skipped ? 'Removed: '.$party->skip_reason : null,
                ...$marks($party),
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
                'mark' => null,
                'rounds' => 0,
            ];
        }

        foreach ($parties->whereIn('role', [MemoPartyRole::To, MemoPartyRole::Forwardee])->sortBy('sequence') as $party) {
            $stops[] = [
                'label' => $party->label_snapshot,
                'role' => $party->role === MemoPartyRole::To ? 'To' : 'Forwarded',
                'state' => $away?->asker_party_id === $party->id ? 'clarifying' : $party->state->value,
                'note' => $party->first_opened_at ? 'Opened '.$this->dateTime($party->first_opened_at) : null,
                ...$marks($party),
            ];
        }

        // The journey ends where it began.
        if ($memo->status->isClosed() && $memo->returned_to_originator_at !== null) {
            $stops[] = [
                'label' => "Returned to {$memo->originLabel()}",
                'role' => 'Return',
                'state' => $memo->received_at === null ? 'current' : 'done',
                'note' => 'Returned '.$this->dateTime($memo->returned_to_originator_at).($memo->received_at !== null ? ' · Received '.$this->dateTime($memo->received_at) : ''),
                'mark' => $memo->received_at === null ? 'not yet received' : 'Received',
                'rounds' => 0,
            ];
        }

        return $stops;
    }

    /**
     * The status tracker: ITO ✔ → SITO ✔ → PITO (with it now) → C/LEIT, and
     * who holds the memo and for how long. A clarification shows as a loop at
     * the officer who asked, and a closed memo ends with its return.
     *
     * @param  list<array{label: string, role: string, state: string, note: ?string, mark: ?string, rounds: int}>  $route
     * @return array{steps: list<array{label: string, role: string, state: string, mark: ?string, rounds: int}>, holder: ?array{label: string, since: ?string, for: ?string}}
     */
    private function tracker(Memo $memo, $parties, array $route, ?MemoClarification $away): array
    {
        $steps = [];
        foreach ($route as $index => $stop) {
            if ($stop['state'] === 'skipped') {
                continue;
            }
            $state = $stop['state'];
            if ($index === 0) {
                $state = match (true) {
                    in_array($memo->status, [MemoStatus::Draft, MemoStatus::UnderReview, MemoStatus::Returned], true) => 'current',
                    $memo->signed_at !== null || $memo->paper_origin => 'done',
                    default => 'pending',
                };
            }
            $steps[] = [
                'label' => $stop['label'],
                'role' => $index === 0 ? 'From' : $stop['role'],
                'state' => $state,
                'mark' => $stop['mark'],
                'rounds' => $stop['rounds'],
            ];
        }

        $current = $parties->where('state', MemoPartyState::Current);
        [$label, $since] = match ($memo->status) {
            MemoStatus::Draft, MemoStatus::UnderReview => [(string) $memo->origin_label, null],
            MemoStatus::AtThru => [
                (string) $current->where('role', MemoPartyRole::Thru)->sortBy('sequence')->first()?->label_snapshot,
                $current->where('role', MemoPartyRole::Thru)->sortBy('sequence')->first()?->current_since,
            ],
            MemoStatus::AtGateway => [
                (string) ($memo->clocks()->where('kind', MemoClockKind::Gateway->value)->whereNull('completed_at')->with('organizationalUnit')->latest('id')->first()?->organizationalUnit?->name ?? 'The gateway'),
                $memo->clocks()->where('kind', MemoClockKind::Gateway->value)->whereNull('completed_at')->latest('id')->value('started_at'),
            ],
            MemoStatus::Returned => [
                (string) $memo->origin_label,
                $memo->history()->where('event', MemoEventType::Returned->value)->reorder('sequence', 'desc')->value('created_at'),
            ],
            MemoStatus::Clarification => [$away?->asked_label, $away?->asked_at],
            MemoStatus::ClosedReturned => [$memo->originLabel(), $memo->returned_to_originator_at],
            MemoStatus::Closed, MemoStatus::Recalled => [null, null],
            default => [
                $current->whereIn('role', [MemoPartyRole::To, MemoPartyRole::Forwardee])->pluck('label_snapshot')->implode(', '),
                $current->whereIn('role', [MemoPartyRole::To, MemoPartyRole::Forwardee])->pluck('current_since')->filter()->min(),
            ],
        };
        $since = $since === null ? null : CarbonImmutable::parse($since);

        return [
            'steps' => $steps,
            'holder' => $label === null || $label === '' ? null : [
                'label' => $label,
                'since' => $this->dateTime($since),
                'for' => match (true) {
                    $since === null => null,
                    $since->diffInSeconds(now(), true) < 60 => 'less than a minute',
                    default => $since->diffForHumans(['parts' => 2, 'syntax' => CarbonInterface::DIFF_ABSOLUTE, 'join' => true]),
                },
            ],
        ];
    }

    private function awaiting(Memo $memo, $parties, ?MemoClarification $away): ?string
    {
        $current = fn (array $roles) => $parties->whereIn('role', $roles)->where('state', MemoPartyState::Current)->pluck('label_snapshot')->implode(', ');

        return match ($memo->status) {
            MemoStatus::Draft => 'Draft: not yet sent',
            MemoStatus::UnderReview => "Awaiting review by {$memo->origin_label}",
            MemoStatus::AtThru => 'Awaiting endorsement by '.$current([MemoPartyRole::Thru]),
            MemoStatus::AtGateway => 'Awaiting the gateway',
            MemoStatus::WithHolder, MemoStatus::Minuted, MemoStatus::Acknowledging => 'With '.$current([MemoPartyRole::To, MemoPartyRole::Forwardee]),
            MemoStatus::ForDecision => 'Awaiting decision by '.$current([MemoPartyRole::To]),
            MemoStatus::Returned => 'Returned to the originator for revision',
            MemoStatus::Recalled => 'Recalled by the sender',
            MemoStatus::Clarification => "Awaiting a reply from {$away?->asked_label}",
            MemoStatus::ClosedReturned => "Waiting for {$memo->originLabel()} to mark it as received",
            MemoStatus::Closed => $memo->received_at !== null ? "Received by {$memo->originLabel()} on {$this->dateTime($memo->received_at)}" : null,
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
            isset($meta['original_reference']) ? 'Original reference '.$meta['original_reference'] : null,
            isset($meta['subject_file']) ? 'Subject file '.$meta['subject_file'] : null,
            isset($meta['gateway']) ? (string) $meta['gateway'] : null,
            isset($meta['on_behalf_of']) ? 'On behalf of '.$meta['on_behalf_of'] : null,
            isset($meta['outcome']) ? 'Decision: '.$meta['outcome'] : null,
            isset($meta['reason']) ? 'Reason: '.$meta['reason'] : null,
            isset($meta['resumes_at']) ? 'Resumes at '.$meta['resumes_at'] : null,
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

    /**
     * A file as the lists and the in-app previewer show it.
     *
     * @return array{id: int, name: string, size: string, extension: string, added_at: ?string, download_url: string, preview: array{kind: string, url: ?string}}
     */
    private function attachment(Memo $memo, MemoAttachment $attachment): array
    {
        $kind = $this->previews->kind($attachment);

        return [
            'id' => $attachment->id,
            'name' => $attachment->original_name,
            'size' => $this->size($attachment->size_bytes),
            'extension' => strtolower(pathinfo((string) $attachment->original_name, PATHINFO_EXTENSION)),
            'added_at' => $this->dateTime($attachment->created_at),
            'download_url' => route('ememo.attachments.download', [$memo, $attachment]),
            'preview' => ['kind' => $kind, 'url' => $kind === 'none' ? null : route('ememo.attachments.preview', [$memo, $attachment])],
        ];
    }

    private function size(int $bytes): string
    {
        return $bytes >= 1048576 ? round($bytes / 1048576, 1).' MB' : max(1, (int) round($bytes / 1024)).' KB';
    }
}
