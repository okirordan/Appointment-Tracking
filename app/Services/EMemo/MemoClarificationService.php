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
use App\Models\EMemo\MemoClarification;
use App\Models\EMemo\MemoClock;
use App\Models\EMemo\MemoParty;
use App\Models\Position;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Request clarification: the officer holding a memo asks one who has already
 * acted on it. The memo goes to that officer, who replies, and it comes
 * straight back to the one who asked, not to the start of the chain. The
 * question and the reply are signed minutes on the memo. Officers further
 * along the chain see none of it until the memo is forwarded to them
 * (MemoVisibility).
 */
class MemoClarificationService
{
    public const ORIGINATOR = 'originator';

    private const PAUSE_REASON = 'clarification';

    public function __construct(
        private MemoDispatchService $dispatch,
        private MemoParticipation $participation,
        private MemoClockService $clocks,
        private MemoHistory $history,
        private MemoSpecimenService $specimens,
        private MemoEndorsementService $endorsements,
        private MemoNotifier $notifier,
        private EMemoSettings $settings,
    ) {}

    /**
     * Officers the holder may ask: the originator, and every officer on the
     * route who has already acted on the memo.
     *
     * @return Collection<int, array{key: string, label: string, name: ?string, party: ?MemoParty, position_id: ?int}>
     */
    public function targets(Memo $memo, MemoActor $actor): Collection
    {
        $holder = $memo->type === MemoType::Circular ? null : $this->dispatch->actionableParty($memo, $actor);
        if ($holder === null) {
            return collect();
        }

        $targets = collect();
        if (! $actor->holds($memo->origin_position_id) && ! $this->participation->isPersonalAuthor($memo, $actor)) {
            $targets->push([
                'key' => self::ORIGINATOR, 'label' => $memo->originLabel(), 'name' => $memo->originator_name,
                'party' => null, 'position_id' => $memo->origin_position_id,
            ]);
        }

        $names = $memo->endorsements()->whereNotNull('party_id')->pluck('officer_name', 'party_id');
        $acted = $memo->parties()
            ->whereIn('role', [MemoPartyRole::Thru->value, MemoPartyRole::To->value, MemoPartyRole::Forwardee->value])
            ->whereIn('state', [MemoPartyState::Done->value, MemoPartyState::Current->value])
            ->whereIn('id', $names->keys())
            ->whereNotNull('position_id')
            ->get()
            ->reject(fn (MemoParty $party) => $party->id === $holder->id || $actor->holds($party->position_id) || $party->position_id === $memo->origin_position_id)
            // The last officer to act first: usually the one to ask.
            ->sortByDesc(fn (MemoParty $party) => [$party->role !== MemoPartyRole::Thru, $party->sequence])
            ->unique('position_id');
        foreach ($acted->values() as $index => $party) {
            $targets->splice($index, 0, [[
                'key' => (string) $party->id, 'label' => $party->label_snapshot, 'name' => $names->get($party->id),
                'party' => $party, 'position_id' => $party->position_id,
            ]]);
        }

        return $targets->values();
    }

    public function request(Memo $memo, MemoActor $actor, string $target, string $question): MemoClarification
    {
        return DB::transaction(function () use ($memo, $actor, $target, $question) {
            $memo = Memo::query()->lockForUpdate()->findOrFail($memo->id);
            $holder = $this->dispatch->actionableParty($memo, $actor);
            if ($holder === null) {
                throw ValidationException::withMessages(['memo' => 'Only the officer holding the memo can ask for clarification.']);
            }
            $asked = $this->targets($memo, $actor)->firstWhere('key', $target);
            if ($asked === null) {
                throw ValidationException::withMessages(['target' => 'Choose an officer who has already acted on this memo.']);
            }
            $this->specimens->require($actor->realUser());

            $entry = $this->endorsements->record($memo, $actor, $holder, MemoEndorsementAction::ClarificationRequested, $question, $asked['label']);
            $clarification = MemoClarification::query()->create([
                'memo_id' => $memo->id,
                'asker_party_id' => $holder->id,
                'asker_position_id' => $holder->position_id,
                'asker_user_id' => $actor->user->id,
                'asker_label' => $holder->label_snapshot,
                'resume_status' => $memo->status,
                'asked_party_id' => $asked['party']?->id,
                'asked_position_id' => $asked['position_id'],
                'asked_originator' => $asked['key'] === self::ORIGINATOR,
                'asked_label' => $asked['label'],
                'question_id' => $entry->id,
                'asked_at' => now(),
            ]);

            // The memo is away: the holders' clocks wait, and the officer asked gets one.
            MemoClock::query()->where('memo_id', $memo->id)->whereNull('completed_at')
                ->whereIn('kind', [MemoClockKind::Thru->value, MemoClockKind::Holder->value])
                ->get()->each(fn (MemoClock $clock) => $this->clocks->pause($clock, self::PAUSE_REASON));
            $memo->forceFill(['status' => MemoStatus::Clarification, 'lock_version' => $memo->lock_version + 1])->save();
            $this->clocks->start($memo, MemoClockKind::Clarification,
                position: $asked['position_id'] === null ? null : Position::query()->withTrashed()->find($asked['position_id']),
                party: $asked['party'],
                userId: $asked['key'] === self::ORIGINATOR && $memo->isPersonal() ? $memo->authorId() : null);

            $this->history->record($memo, MemoEventType::ClarificationRequested, $actor->user, ['to' => $asked['label']], $holder->position, $this->actingIn($actor, $holder->position));
            $this->notifier->clarificationRequested($memo, $clarification);

            return $clarification;
        });
    }

    public function reply(Memo $memo, MemoActor $actor, string $reply): MemoClarification
    {
        return DB::transaction(function () use ($memo, $actor, $reply) {
            $memo = Memo::query()->lockForUpdate()->findOrFail($memo->id);
            $clarification = $this->open($memo);
            if ($clarification === null || ! $this->mayReply($memo, $actor)) {
                throw ValidationException::withMessages(['memo' => 'This memo is not waiting for your clarification.']);
            }
            $this->specimens->require($actor->realUser());

            $party = $clarification->askedParty;
            $position = $party?->position ?? $memo->originPosition;
            $entry = $this->endorsements->record($memo, $actor, $party, MemoEndorsementAction::ClarificationGiven, $reply, $clarification->asker_label, $position);
            $this->end($memo, $clarification, 'answered', $entry->id);
            $this->history->record($memo, MemoEventType::ClarificationGiven, $actor->user, ['to' => $clarification->asker_label], $position, $this->actingIn($actor, $position));
            $this->notifier->clarificationGiven($memo, $clarification);

            return $clarification;
        });
    }

    /** The officer who asked takes the memo back without waiting, for example when the other is away. */
    public function withdraw(Memo $memo, MemoActor $actor, ?string $reason): MemoClarification
    {
        return DB::transaction(function () use ($memo, $actor, $reason) {
            $memo = Memo::query()->lockForUpdate()->findOrFail($memo->id);
            $clarification = $this->open($memo);
            if ($clarification === null || ! $this->mayWithdraw($memo, $actor)) {
                throw ValidationException::withMessages(['memo' => 'Only the officer who asked can withdraw the request.']);
            }
            $this->specimens->require($actor->realUser());

            $party = $clarification->askerParty;
            $this->endorsements->record($memo, $actor, $party, MemoEndorsementAction::ClarificationWithdrawn, $reason, $clarification->asked_label);
            $this->end($memo, $clarification, 'withdrawn');
            $this->history->record($memo, MemoEventType::ClarificationWithdrawn, $actor->user, array_filter(['to' => $clarification->asked_label, 'reason' => $reason]), $party->position, $this->actingIn($actor, $party->position));

            return $clarification;
        });
    }

    public function open(Memo $memo): ?MemoClarification
    {
        return $memo->status !== MemoStatus::Clarification ? null : MemoClarification::query()
            ->where('memo_id', $memo->id)->whereNull('ended_at')->latest('id')->first();
    }

    public function mayReply(Memo $memo, MemoActor $actor): bool
    {
        $clarification = $this->open($memo);

        return $clarification !== null && ($actor->holds($clarification->asked_position_id)
            || ($clarification->asked_originator && $this->participation->isOriginator($memo, $actor)));
    }

    public function mayWithdraw(Memo $memo, MemoActor $actor): bool
    {
        return $actor->holds($this->open($memo)?->asker_position_id);
    }

    /** Remind officers who have not replied within the set time, and again after each further period. */
    public function remindDue(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $before = $now->subHours($this->settings->clarificationReminderHours());
        $reminded = 0;
        $due = MemoClarification::query()->whereNull('ended_at')
            ->whereRaw('coalesce(last_reminded_at, asked_at) <= ?', [$before->toDateTimeString()])
            ->orderBy('id')->pluck('id');
        foreach ($due as $id) {
            $reminded += DB::transaction(function () use ($id, $now, $before) {
                $clarification = MemoClarification::query()->lockForUpdate()->with('memo')->find($id);
                if ($clarification === null || $clarification->ended_at !== null || ($clarification->last_reminded_at ?? $clarification->asked_at)->greaterThan($before)) {
                    return 0;
                }
                $clarification->forceFill(['last_reminded_at' => $now, 'reminders' => $clarification->reminders + 1])->save();
                $this->notifier->clarificationReminder($clarification->memo, $clarification);

                return 1;
            });
        }

        return $reminded;
    }

    /** The memo is back with the officer who asked, exactly where it was. */
    private function end(Memo $memo, MemoClarification $clarification, string $outcome, ?int $replyId = null): void
    {
        $clarification->forceFill(['ended_at' => now(), 'outcome' => $outcome, 'reply_id' => $replyId])->save();
        $memo->forceFill(['status' => $clarification->resume_status, 'lock_version' => $memo->lock_version + 1])->save();
        $clarification->askerParty->forceFill(['current_since' => now()])->save();
        $this->clocks->complete($memo, [MemoClockKind::Clarification], outcome: $outcome);
        MemoClock::query()->where('memo_id', $memo->id)->whereNull('completed_at')
            ->whereNotNull('paused_at')->where('pause_reason', self::PAUSE_REASON)
            ->with('memo')->get()->each(fn (MemoClock $clock) => $this->clocks->resume($clock));
        $this->clocks->refreshMemo($memo);
    }

    private function actingIn(MemoActor $actor, ?Position $position): ?Position
    {
        return $position !== null && $actor->isActingIn($position->id) ? $position : null;
    }
}
