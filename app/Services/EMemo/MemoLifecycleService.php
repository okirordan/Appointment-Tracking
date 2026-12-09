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
 * Closing stops every clock and locks the thread. The closing office may
 * reopen within the reopen window; after that only Records may (BR-10).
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
            return $memo->parties()->where('role', MemoPartyRole::From->value)->whereIn('position_id', $positions)->with('position')->first();
        }
        // Nobody works the Minister's office in ATS: once the Office of the PS
        // has recorded the Minister's decision, the PS's Thru office closes the submission.
        if ($memo->type === MemoType::Submission && $memo->decisions()->where('decision_for', 'minister')->exists()) {
            return $memo->parties()->where('role', MemoPartyRole::Thru->value)->whereIn('position_id', $positions)
                ->orderByDesc('sequence')->with('position')->first();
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

        return $blockers;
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

            $memo->forceFill([
                'status' => MemoStatus::Closed,
                'closed_at' => now(),
                'closed_by_user_id' => $actor->realUser()->id,
                'closed_by_position_id' => $party->position_id,
                'closing_note' => $note,
                'lock_version' => $memo->lock_version + 1,
            ])->save();
            $memo->parties()->where('state', MemoPartyState::Current->value)->where('role', '!=', MemoPartyRole::From->value)
                ->update(['state' => MemoPartyState::Done->value]);
            $this->clocks->complete($memo, outcome: 'closed');
            $position = $party->position;
            $this->history->record($memo, MemoEventType::Closed, $actor->user, array_filter(['note' => $note]), $position,
                $position !== null && $actor->isActingIn($position->id) ? $position : null);
            if ($minutes) {
                $this->endorsements->record($memo, $actor, $party, MemoEndorsementAction::Closed, $note);
            }

            return $memo;
        });
    }

    /** BR-10: the closing office within the window, otherwise Records. */
    public function mayReopen(Memo $memo, MemoActor $actor): bool
    {
        if ($memo->status !== MemoStatus::Closed || $memo->closed_at === null) {
            return false;
        }
        $withinWindow = CarbonImmutable::instance($memo->closed_at)->addDays($this->settings->reopenWindowDays())->isFuture();
        if ($withinWindow && $actor->holds($memo->closed_by_position_id) && $actor->hasScope('dispatch_for')) {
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
