<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoClockKind;
use App\Enums\EMemo\MemoDecisionOutcome;
use App\Enums\EMemo\MemoEndorsementAction;
use App\Enums\EMemo\MemoEventType;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoStatus;
use App\Enums\EMemo\MemoType;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoDecision;
use App\Models\EMemo\MemoGateway;
use App\Models\EMemo\MemoParty;
use App\Services\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Decisions on For-approval memos (FR-6.1) and the Minister's decision on a
 * submission (FR-6.5). A decision is written once and locks: the model is
 * append-only and the table allows one decision per memo and decider.
 * The addressee's decision ends the memo and sends it back to the originator,
 * unless it is only deferred or a linked ATS assignment is still running.
 */
class MemoDecisionService
{
    public function __construct(
        private MemoClockService $clocks,
        private MemoHistory $history,
        private MemoDraftService $files,
        private MemoRoutingService $routing,
        private AuditLogger $audit,
        private MemoSpecimenService $specimens,
        private MemoEndorsementService $endorsements,
        private MemoLifecycleService $lifecycle,
        private MemoNotifier $notifier,
    ) {}

    /**
     * BR-07: the holder of an addressed office decides in person. The policy
     * has already refused delegates and gateway handlers; this re-checks the
     * office inside the transaction.
     */
    public function decide(Memo $memo, MemoActor $actor, MemoDecisionOutcome $outcome, ?string $note): MemoDecision
    {
        if ($actor->isDelegateSession()) {
            throw ValidationException::withMessages(['outcome' => 'A delegate cannot record a decision. The office holder must record it.']);
        }

        return DB::transaction(function () use ($memo, $actor, $outcome, $note) {
            $memo = Memo::query()->lockForUpdate()->findOrFail($memo->id);
            $party = $this->deciderParty($memo, $actor);
            if ($party === null || ! $memo->action_required->requiresDecision() || ! $memo->status->isOpen() || $memo->status === MemoStatus::Clarification) {
                throw ValidationException::withMessages(['outcome' => 'This memo is not waiting for your decision.']);
            }
            if ($memo->decisions()->where('decision_for', 'addressee')->exists()) {
                throw ValidationException::withMessages(['outcome' => 'A decision has already been recorded. It cannot be changed.']);
            }
            $this->requireNote($outcome, $note);
            $this->specimens->require($actor->realUser());

            $decision = $this->write($memo, [
                'decision_for' => 'addressee',
                'outcome' => $outcome,
                'note' => $note,
                'decided_by_user_id' => $actor->user->id,
                'decided_by_name_snapshot' => $actor->user->full_name,
                'decided_by_position_id' => $party->position_id,
                'recorded_by_user_id' => $actor->user->id,
            ]);

            // Deciding is the addressee's action: their clock stops.
            $this->clocks->complete($memo, [MemoClockKind::Holder], $party->position_id, 'decided');
            if ($memo->status === MemoStatus::ForDecision) {
                $memo->forceFill(['status' => MemoStatus::WithHolder])->save();
            }
            $position = $party->position;
            $this->history->record($memo, MemoEventType::DecisionRecorded, $actor->user, array_filter([
                'outcome' => $outcome->label(),
                'note' => $note,
            ]), $position, $position !== null && $actor->isActingIn($position->id) ? $position : null);
            // The decision is written on the memo as the addressee's signed minute, and the memo goes back.
            $final = $outcome !== MemoDecisionOutcome::Deferred && $this->lifecycle->blockers($memo) === [];
            $this->endorsements->record($memo, $actor, $party, MemoEndorsementAction::forDecision($outcome), $note,
                $final && $this->lifecycle->goesBack($memo, $actor, $party) ? $memo->originLabel() : null);
            $final ? $this->lifecycle->finish($memo, $actor, $party, $note) : $this->notifier->decisionRecorded($memo);
            $this->audit->log('ememo', 'e-Memo decision recorded', $actor->user, 'Memo', $memo->id, ['outcome' => $outcome->value, 'reference' => $memo->reference]);

            return $decision;
        });
    }

    /**
     * FR-6.5: the Office of the PS records the Minister's decision on a
     * submission, with the signed copy if there is one. It is a record of
     * the Minister's decision, so the decider is named and the recorder is
     * the person entering it.
     */
    public function recordMinisterDecision(Memo $memo, MemoActor $actor, MemoDecisionOutcome $outcome, ?string $note, string $decidedBy, ?UploadedFile $file = null): MemoDecision
    {
        $this->specimens->assertMaySign($actor->realUser());

        return DB::transaction(function () use ($memo, $actor, $outcome, $note, $decidedBy, $file) {
            $memo = Memo::query()->lockForUpdate()->findOrFail($memo->id);
            if ($memo->decisions()->where('decision_for', 'minister')->exists()) {
                throw ValidationException::withMessages(['outcome' => 'The Minister’s decision has already been recorded. It cannot be changed.']);
            }
            if (! $this->mayRecordForMinister($memo, $actor)) {
                throw ValidationException::withMessages(['outcome' => 'Only the Office of the PS records the Minister’s decision on an open submission.']);
            }
            $this->requireNote($outcome, $note);

            $decision = $this->write($memo, [
                'decision_for' => 'minister',
                'outcome' => $outcome,
                'note' => $note,
                'decided_by_user_id' => null,
                'decided_by_name_snapshot' => mb_substr(trim($decidedBy), 0, 255),
                'decided_by_position_id' => $memo->parties()->where('role', MemoPartyRole::To->value)->orderBy('sequence')->value('position_id'),
                'recorded_by_user_id' => $actor->realUser()->id,
            ]);
            if ($file !== null) {
                $this->files->storeFile($memo, $actor, $file, null, 'file');
            }

            $this->clocks->complete($memo, [MemoClockKind::Holder], outcome: 'decided');
            if ($memo->status === MemoStatus::ForDecision) {
                $memo->forceFill(['status' => MemoStatus::WithHolder])->save();
            }
            $this->history->record($memo, MemoEventType::DecisionRecorded, $actor->user, array_filter([
                'outcome' => $outcome->label(),
                'office' => 'Minister’s decision, decided by '.$decision->decided_by_name_snapshot,
                'note' => $note,
            ]));
            $this->notifier->decisionRecorded($memo);
            $this->audit->log('ememo', 'e-Memo Minister’s decision recorded', $actor->user, 'Memo', $memo->id, ['outcome' => $outcome->value, 'reference' => $memo->reference]);

            return $decision;
        });
    }

    /**
     * The Office of the PS records the Minister's decision: the PS (the
     * submission's mandatory Thru stop) or a handler of a gateway that
     * serves the PS. Not in a delegate session.
     */
    public function mayRecordForMinister(Memo $memo, MemoActor $actor): bool
    {
        if ($memo->type !== MemoType::Submission || ! $memo->isDispatched() || ! $memo->status->isOpen() || $actor->isDelegateSession()) {
            return false;
        }
        if (in_array($memo->status, [MemoStatus::AtThru, MemoStatus::AtGateway, MemoStatus::Clarification], true) || $memo->decisions()->where('decision_for', 'minister')->exists()) {
            return false;
        }
        $ps = $this->routing->principalSecretaryPosition();
        if ($ps === null) {
            return false;
        }
        if ($actor->holds($ps->id)) {
            return true;
        }

        return $actor->gatewayUnitIds !== [] && MemoGateway::query()->where('active', true)
            ->where('principal_position_id', $ps->id)->whereIn('gateway_unit_id', $actor->gatewayUnitIds)->exists();
    }

    /** The addressed office through which the actor holds the memo. */
    public function deciderParty(Memo $memo, MemoActor $actor): ?MemoParty
    {
        return $memo->parties()->where('role', MemoPartyRole::To->value)
            ->whereIn('state', [MemoPartyState::Current->value, MemoPartyState::Done->value])
            ->whereIn('position_id', $actor->positionIds() ?: [0])
            ->orderBy('sequence')->with('position')->first();
    }

    private function requireNote(MemoDecisionOutcome $outcome, ?string $note): void
    {
        if (in_array($outcome, [MemoDecisionOutcome::ApprovedWithConditions, MemoDecisionOutcome::NotApproved, MemoDecisionOutcome::Deferred], true) && trim((string) $note) === '') {
            throw ValidationException::withMessages(['note' => match ($outcome) {
                MemoDecisionOutcome::ApprovedWithConditions => 'State the conditions.',
                MemoDecisionOutcome::NotApproved => 'Give the reason the request is not approved.',
                default => 'Say why the decision is deferred, or until when.',
            }]);
        }
    }

    /** @param array<string, mixed> $attributes */
    private function write(Memo $memo, array $attributes): MemoDecision
    {
        try {
            return MemoDecision::query()->create(['memo_id' => $memo->id, 'recorded_at' => now(), ...$attributes]);
        } catch (QueryException) {
            // The unique (memo, decision_for) index caught a concurrent second decision.
            throw ValidationException::withMessages(['outcome' => 'A decision has already been recorded. It cannot be changed.']);
        }
    }
}
