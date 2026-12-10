<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoClockKind;
use App\Enums\EMemo\MemoEndorsementAction;
use App\Enums\EMemo\MemoEventType;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoStatus;
use App\Enums\EMemo\MemoType;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoParty;
use App\Models\EMemo\MemoTaskLink;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Closing and reopening (E11). A For-approval memo closes only after a
 * decision (FR-6.1), and only once its linked ATS assignments are finished.
 * Closing stops every clock and locks the thread, and sends the memo back to
 * its originator: it is "Closed – Returned to Originator" until they mark it
 * as received, and only then complete. Thru officers get the outcome for
 * information. The closing office may reopen within the reopen window; after
 * that only Records may (BR-10).
 */
class MemoLifecycleService
{
    private const HOLDING_ROLES = [MemoPartyRole::To, MemoPartyRole::Forwardee];

    public function __construct(
        private MemoClockService $clocks,
        private MemoHistory $history,
        private EMemoSettings $settings,
        private MemoSpecimenService $specimens,
        private MemoEndorsementService $endorsements,
        private MemoParticipation $participation,
        private MemoNotifier $notifier,
    ) {}

    /**
     * The office through which the actor may close: an addressed or forwarded
     * office holding the memo, or, for a circular, the sending office.
     */
    public function closingParty(Memo $memo, MemoActor $actor): ?MemoParty
    {
        if (! $memo->isDispatched() || ! in_array($memo->status, [MemoStatus::WithHolder, MemoStatus::Minuted, MemoStatus::ForDecision, MemoStatus::Acknowledging], true)) {
            return null;
        }
        $positions = $actor->positionIds() ?: [0];
        $holder = $memo->parties()->whereIn('role', array_map(fn (MemoPartyRole $role) => $role->value, self::HOLDING_ROLES))
            ->where('state', MemoPartyState::Current->value)->whereIn('position_id', $positions)
            ->orderBy('role')->orderBy('sequence')->with('position')->first();
        if ($holder !== null) {
            return $holder;
        }
        if ($memo->type === MemoType::Circular) {
            return $memo->parties()->where('role', MemoPartyRole::From->value)
                ->where(fn ($sender) => $sender->whereIn('position_id', $positions)->orWhere('user_id', $actor->user->id))
                ->with('position')->first();
        }
        // Nobody works the Minister's office in ATS: once the Office of the PS
        // has recorded the Minister's decision, the PS's Thru office closes the submission.
        if ($memo->type === MemoType::Submission && $memo->decisions()->where('decision_for', 'minister')->exists()) {
            return $memo->parties()->where('role', MemoPartyRole::Thru->value)->whereIn('position_id', $positions)
                ->reorder('sequence', 'desc')->with('position')->first();
        }

        return null;
    }

    /**
     * Reasons the memo cannot close yet; empty when it can.
     *
     * @return list<string>
     */
    public function blockers(Memo $memo): array
    {
        $blockers = [];
        if ($memo->action_required->requiresDecision() && ! $memo->decisions()->exists()) {
            $blockers[] = 'This memo is For approval. Record a decision before closing it.';
        }
        $open = MemoTaskLink::query()->where('memo_id', $memo->id)->with('task:id,reference,workflow_status')->get()
            ->filter(fn (MemoTaskLink $link) => $link->task !== null && ! $link->task->workflow_status->isClosed())
            ->map(fn (MemoTaskLink $link) => $link->task->reference);
        if ($open->isNotEmpty()) {
            $blockers[] = 'Linked ATS assignment '.$open->implode(', ').($open->count() > 1 ? ' are' : ' is').' not yet complete.';
        }
        if ($memo->folio_number === null && $this->settings->blockCloseUnfiled()) {
            $blockers[] = 'This memo is not on a subject file. Link it to a file, or ask Records to file it, before closing it.';
        }

        return $blockers;
    }

    /** BR-17: while closing is not blocked, an unfiled memo only warns. */
    public function unfiledWarning(Memo $memo): ?string
    {
        return $memo->folio_number === null && ! $this->settings->blockCloseUnfiled()
            ? 'This memo is not on a subject file yet. You can still close it, and it stays in the unfiled queue until it is filed.'
            : null;
    }

    public function close(Memo $memo, MemoActor $actor, ?string $note): Memo
    {
        return DB::transaction(function () use ($memo, $actor, $note) {
            $memo = Memo::query()->lockForUpdate()->findOrFail($memo->id);
            $party = $this->closingParty($memo, $actor);
            if ($party === null) {
                throw ValidationException::withMessages(['memo' => 'Only the office holding this memo can close it.']);
            }
            $blockers = $this->blockers($memo);
            if ($blockers !== []) {
                throw ValidationException::withMessages(['memo' => implode(' ', $blockers)]);
            }
            // Comment & close: the holder's closing minute is signed on the memo (not the circular's sender).
            $minutes = $party->role !== MemoPartyRole::From;
            if ($minutes) {
                $this->specimens->require($actor->realUser());
            }

            if ($minutes) {
                $this->endorsements->record($memo, $actor, $party, MemoEndorsementAction::Closed, $note,
                    $this->goesBack($memo, $actor, $party) ? $memo->originLabel() : null);
            }
            $this->finish($memo, $actor, $party, $note);

            return $memo;
        });
    }

    /**
     * End the memo and send it back to the originator. Every closing action
     * comes through here: Comment & close, Approve and Not approved. Call it
     * inside the action's transaction, after the closing minute is written.
     */
    public function finish(Memo $memo, MemoActor $actor, MemoParty $party, ?string $note): void
    {
        $goesBack = $this->goesBack($memo, $actor, $party);
        $memo->forceFill([
            'status' => $goesBack ? MemoStatus::ClosedReturned : MemoStatus::Closed,
            'closed_at' => now(),
            'closed_by_user_id' => $actor->realUser()->id,
            'closed_by_position_id' => $party->position_id,
            'closing_note' => $note,
            'returned_to_originator_at' => $goesBack ? now() : null,
            'received_at' => null,
            'received_by_user_id' => null,
            'lock_version' => $memo->lock_version + 1,
        ])->save();
        $memo->parties()->where('state', MemoPartyState::Current->value)->where('role', '!=', MemoPartyRole::From->value)
            ->update(['state' => MemoPartyState::Done->value]);
        $this->clocks->complete($memo, outcome: 'closed');

        $position = $party->position;
        $actingIn = $position !== null && $actor->isActingIn($position->id) ? $position : null;
        $this->history->record($memo, MemoEventType::Closed, $actor->user, array_filter(['note' => $note]), $position, $actingIn);
        if ($goesBack) {
            $this->history->record($memo, MemoEventType::ReturnedToOriginator, $actor->user, ['to' => $memo->originLabel()], $position, $actingIn);
            $this->notifier->closed($memo, $party);
        }
    }

    /** Nobody to send it back to when the originating office closes its own memo or circular. */
    public function goesBack(Memo $memo, MemoActor $actor, MemoParty $party): bool
    {
        return $party->role !== MemoPartyRole::From && ! $actor->holds($memo->origin_position_id)
            && ! $this->participation->isPersonalAuthor($memo, $actor);
    }

    /** The originator marks the returned memo as received. That is signed on the memo and completes it. */
    public function receive(Memo $memo, MemoActor $actor, ?string $note): Memo
    {
        return DB::transaction(function () use ($memo, $actor, $note) {
            $memo = Memo::query()->lockForUpdate()->findOrFail($memo->id);
            if ($memo->status !== MemoStatus::ClosedReturned || ! $this->participation->isOriginator($memo, $actor)) {
                throw ValidationException::withMessages(['memo' => 'This memo is not waiting for you to receive it.']);
            }
            $this->specimens->require($actor->realUser());

            $memo->forceFill([
                'status' => MemoStatus::Closed,
                'received_at' => now(),
                'received_by_user_id' => $actor->realUser()->id,
                'lock_version' => $memo->lock_version + 1,
            ])->save();
            $origin = $memo->originPosition;
            $this->endorsements->record($memo, $actor, null, MemoEndorsementAction::Received, $note, position: $origin);
            $this->history->record($memo, MemoEventType::ReceivedByOriginator, $actor->user, array_filter(['note' => $note]), $origin,
                $origin !== null && $actor->isActingIn($origin->id) ? $origin : null);

            return $memo;
        });
    }

    /** BR-10: the closing office within the window, otherwise Records. */
    public function mayReopen(Memo $memo, MemoActor $actor): bool
    {
        // A memo on a disposal list, or disposed of through one, stays closed (BR-18).
        if (! $memo->status->isClosed() || $memo->closed_at === null || $memo->disposal_list_id !== null || $memo->disposed_at !== null) {
            return false;
        }
        $withinWindow = CarbonImmutable::instance($memo->closed_at)->addDays($this->settings->reopenWindowDays())->isFuture();
        $closedIt = $memo->closed_by_position_id !== null
            ? $actor->holds($memo->closed_by_position_id)
            : $this->participation->isPersonalAuthor($memo, $actor) && $memo->type === MemoType::Circular;
        if ($withinWindow && $closedIt && $actor->hasScope('dispatch_for')) {
            return true;
        }

        return $actor->registry;
    }

    public function reopen(Memo $memo, MemoActor $actor, string $reason): Memo
    {
        return DB::transaction(function () use ($memo, $actor, $reason) {
            $memo = Memo::query()->lockForUpdate()->findOrFail($memo->id);
            if (! $this->mayReopen($memo, $actor)) {
                throw ValidationException::withMessages(['reason' => 'Only the closing office can reopen this memo within '.$this->settings->reopenWindowDays().' days of closing; after that, only Records.']);
            }

            $party = $memo->parties()->whereIn('role', array_map(fn (MemoPartyRole $role) => $role->value, self::HOLDING_ROLES))
                ->where('position_id', $memo->closed_by_position_id)->orderBy('role')->orderBy('sequence')->first()
                ?? $memo->parties()->where('role', MemoPartyRole::To->value)->orderBy('sequence')->first();

            $memo->forceFill([
                'status' => MemoStatus::WithHolder,
                'closed_at' => null,
                'closed_by_user_id' => null,
                'returned_to_originator_at' => null,
                'received_at' => null,
                'received_by_user_id' => null,
                'reopened_at' => now(),
                'reopen_count' => $memo->reopen_count + 1,
                'lock_version' => $memo->lock_version + 1,
            ])->save();
            if ($party !== null) {
                $party->forceFill(['state' => MemoPartyState::Current])->save();
                $this->clocks->start($memo, MemoClockKind::Holder, party: $party);
            }
            $this->history->record($memo, MemoEventType::Reopened, $actor->user, ['reason' => $reason], $party?->position);

            return $memo->refresh();
        });
    }
}
