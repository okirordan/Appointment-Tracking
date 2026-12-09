<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoAction;
use App\Enums\EMemo\MemoClockKind;
use App\Enums\EMemo\MemoEventType;
use App\Enums\EMemo\MemoMessageKind;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoStatus;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoClock;
use App\Models\EMemo\MemoMessage;
use App\Models\EMemo\MemoMinute;
use App\Models\EMemo\MemoMinuteTarget;
use App\Models\EMemo\MemoParty;
use App\Models\Position;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The gateway (E4): a principal's office (for example the Office of the PS)
 * triages memos before they reach the principal. Handlers place a memo
 * before the principal, seek advice first, or return it to the sender.
 * Every action is recorded as the handler's, on behalf of the principal's
 * office. Confidential memos never come here (BR-15).
 */
class MemoGatewayService
{
    public function __construct(
        private MemoClockService $clocks,
        private MemoHistory $history,
        private MemoDispatchService $dispatch,
        private MemoOfficeDirectory $offices,
    ) {}

    /** The open gateway clock of a memo waiting at a gateway the actor works. */
    public function clockFor(Memo $memo, MemoActor $actor): ?MemoClock
    {
        if ($memo->status !== MemoStatus::AtGateway || $actor->gatewayUnitIds === []) {
            return null;
        }

        return MemoClock::query()->where('memo_id', $memo->id)->where('kind', MemoClockKind::Gateway->value)
            ->whereNull('completed_at')->whereIn('organizational_unit_id', $actor->gatewayUnitIds)
            ->with('organizationalUnit')->first();
    }

    /** FR-4.1: place the memo before the principal. It is delivered to the addressed offices. */
    public function place(Memo $memo, MemoActor $actor, ?string $note): Memo
    {
        return DB::transaction(function () use ($memo, $actor, $note) {
            [$memo, $clock] = $this->lock($memo, $actor);
            $this->clocks->complete($memo, [MemoClockKind::Gateway], outcome: 'placed');
            $this->dispatch->deliver($memo);
            $this->history->record($memo, MemoEventType::PlacedBeforePrincipal, $actor->user, array_filter([
                'note' => $note,
                'on_behalf_of' => $this->unitName($clock),
                'action' => $memo->action_required === MemoAction::ForApproval ? 'For decision' : null,
            ]));

            return $memo->refresh();
        });
    }

    /**
     * FR-4.2: minute the memo to an adviser for a brief. The memo stays at the
     * gateway; the adviser gets an adviser clock and answers with an advice brief.
     */
    public function seekAdvice(Memo $memo, MemoActor $actor, Position $adviser, string $question): MemoParty
    {
        return DB::transaction(function () use ($memo, $actor, $adviser, $question) {
            [$memo, $clock] = $this->lock($memo, $actor);
            if (! $adviser->active) {
                throw ValidationException::withMessages(['position_id' => 'That office is no longer active.']);
            }
            $pending = $memo->parties()->where('role', MemoPartyRole::Adviser->value)->where('position_id', $adviser->id)
                ->where('state', MemoPartyState::Current->value)->exists();
            if ($pending) {
                throw ValidationException::withMessages(['position_id' => 'That office has already been asked for advice and has not yet answered.']);
            }

            $label = $this->offices->label($adviser);
            $party = MemoParty::query()->create([
                'memo_id' => $memo->id,
                'role' => MemoPartyRole::Adviser,
                'sequence' => (int) $memo->parties()->where('role', MemoPartyRole::Adviser->value)->max('sequence') + 1,
                'position_id' => $adviser->id,
                'state' => MemoPartyState::Current,
                'label_snapshot' => $label,
                'unit_snapshot' => $adviser->organizationalUnit?->name,
            ]);
            $adviserClock = $this->clocks->start($memo, MemoClockKind::Adviser, party: $party);

            $message = MemoMessage::query()->create([
                'memo_id' => $memo->id,
                'kind' => MemoMessageKind::Minute,
                'audience' => 'all',
                'author_user_id' => $actor->realUser()->id,
                'author_name_snapshot' => $actor->realUser()->full_name,
                'on_behalf_of_user_id' => $actor->isDelegateSession() ? $actor->user->id : null,
                'author_label_snapshot' => $this->unitName($clock).' (gateway)',
                'body' => $question,
                'created_at' => now(),
            ]);
            $minute = MemoMinute::query()->create([
                'message_id' => $message->id,
                'memo_id' => $memo->id,
                'action_type' => MemoAction::ForComment->value,
                'due_at' => $adviserClock->due_at,
                'create_task' => false,
                'created_at' => now(),
            ]);
            MemoMinuteTarget::query()->create(['minute_id' => $minute->id, 'position_id' => $adviser->id, 'clock_id' => $adviserClock->id]);

            $this->history->record($memo, MemoEventType::AdviceSought, $actor->user, [
                'to' => $label,
                'note' => mb_strimwidth($question, 0, 300, '…'),
                'on_behalf_of' => $this->unitName($clock),
            ]);

            return $party;
        });
    }

    /** FR-4.4: the gateway returns the memo to the sender for correction. */
    public function returnToSender(Memo $memo, MemoActor $actor, string $reason): Memo
    {
        return DB::transaction(function () use ($memo, $actor, $reason) {
            [$memo, $clock] = $this->lock($memo, $actor);
            $memo->forceFill(['status' => MemoStatus::Returned, 'lock_version' => $memo->lock_version + 1])->save();
            $memo->parties()->where('role', MemoPartyRole::Adviser->value)->where('state', MemoPartyState::Current->value)
                ->update(['state' => MemoPartyState::Skipped->value]);
            $this->clocks->complete($memo, outcome: 'returned');
            $this->history->record($memo, MemoEventType::Returned, $actor->user, [
                'reason' => $reason,
                'on_behalf_of' => $this->unitName($clock),
            ]);

            return $memo;
        });
    }

    /** FR-4.5: mark a memo urgent for the principal's attention. The signed memo itself is not changed. */
    public function flagUrgent(Memo $memo, MemoActor $actor, ?string $note): void
    {
        DB::transaction(function () use ($memo, $actor, $note) {
            [$memo, $clock] = $this->lock($memo, $actor);
            if ($this->isFlaggedUrgent($memo)) {
                throw ValidationException::withMessages(['memo' => 'This memo is already flagged urgent.']);
            }
            $this->history->record($memo, MemoEventType::FlaggedUrgent, $actor->user, array_filter([
                'note' => $note,
                'on_behalf_of' => $this->unitName($clock),
            ]));
        });
    }

    public function isFlaggedUrgent(Memo $memo): bool
    {
        return $memo->history()->where('event', MemoEventType::FlaggedUrgent->value)->exists();
    }

    /** @return array{0: Memo, 1: MemoClock} */
    private function lock(Memo $memo, MemoActor $actor): array
    {
        $memo = Memo::query()->lockForUpdate()->findOrFail($memo->id);
        $clock = $this->clockFor($memo, $actor);
        if ($clock === null) {
            throw ValidationException::withMessages(['memo' => 'This memo is no longer waiting at your gateway.']);
        }

        return [$memo, $clock];
    }

    private function unitName(MemoClock $clock): string
    {
        return $clock->organizationalUnit?->name ?? 'Gateway';
    }
}
