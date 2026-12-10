<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoClockKind;
use App\Enums\EMemo\MemoEventType;
use App\Enums\EMemo\MemoMessageKind;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoClock;
use App\Models\EMemo\MemoMessage;
use App\Models\EMemo\MemoParty;
use App\Models\Position;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The memo thread (FR-5.2). Messages are never edited or deleted: a mistake
 * is fixed by posting a Correction that points at the original, which stays
 * as it was. A Query pauses the asker's clock and starts a clock for the
 * office asked; the Response stops that clock and resumes the asker's.
 */
class MemoThreadService
{
    /** Kinds a person may post from the thread composer. */
    public const COMPOSER_KINDS = [
        MemoMessageKind::Reply, MemoMessageKind::Query, MemoMessageKind::Response,
        MemoMessageKind::Feedback, MemoMessageKind::Comment, MemoMessageKind::Correction,
    ];

    /** Every kind the message endpoint accepts: the composer kinds, plus the advice brief an adviser returns (FR-4.2). */
    public const POSTABLE_KINDS = [...self::COMPOSER_KINDS, MemoMessageKind::AdviceBrief];

    public function __construct(
        private MemoParticipation $participation,
        private MemoClockService $clocks,
        private MemoHistory $history,
        private MemoDraftService $files,
        private MemoOfficeDirectory $offices,
    ) {}

    /**
     * @param  array{kind: string, body: string, audience?: ?string, direct_position_id?: ?int, quoted_message_id?: ?int, corrects_message_id?: ?int, answers_message_id?: ?int}  $data
     * @param  list<UploadedFile>  $files
     */
    public function post(Memo $memo, MemoActor $actor, array $data, array $files = []): MemoMessage
    {
        return DB::transaction(function () use ($memo, $actor, $data, $files) {
            $memo = Memo::query()->lockForUpdate()->findOrFail($memo->id);
            $kind = MemoMessageKind::from($data['kind']);
            $seat = $this->seatFor($memo, $actor, $kind);

            $audience = ($data['audience'] ?? 'all') === 'direct' ? 'direct' : 'all';
            $direct = $audience === 'direct' ? $this->directOffice($memo, (int) ($data['direct_position_id'] ?? 0), $seat) : null;
            $answers = null;
            $corrects = null;

            if ($kind === MemoMessageKind::Query && $direct === null) {
                throw ValidationException::withMessages(['direct_position_id' => 'Choose the office you are asking. A query goes to one office.']);
            }
            if ($kind === MemoMessageKind::Response) {
                $answers = $this->openQueryFor($memo, $actor, (int) ($data['answers_message_id'] ?? 0));
                // A response goes back to whoever asked, in the same audience.
                $audience = $answers->audience;
                $direct = $answers->audience === 'direct' && $answers->author_position_id !== null ? Position::query()->find($answers->author_position_id) : null;
            }
            if ($kind === MemoMessageKind::Correction) {
                $corrects = $this->ownMessage($memo, $actor, (int) ($data['corrects_message_id'] ?? 0));
                $audience = $corrects->audience;
                $direct = $corrects->direct_position_id !== null ? Position::query()->find($corrects->direct_position_id) : null;
            }
            $quoted = ! empty($data['quoted_message_id']) ? $this->visibleQuery($memo, $actor)->whereKey((int) $data['quoted_message_id'])->first() : null;

            $message = MemoMessage::query()->create([
                'memo_id' => $memo->id,
                'kind' => $kind,
                'audience' => $audience,
                'direct_position_id' => $direct?->id,
                'author_user_id' => $actor->realUser()->id,
                'author_name_snapshot' => $actor->realUser()->full_name,
                'on_behalf_of_user_id' => $actor->isDelegateSession() ? $actor->user->id : null,
                'author_position_id' => $seat['position_id'],
                'author_label_snapshot' => $seat['label'],
                'acting_label' => $seat['position_id'] !== null && $actor->isActingIn($seat['position_id']) ? "Acting {$seat['label']}" : null,
                'body' => $this->clean($data['body']),
                'quoted_message_id' => $quoted?->id,
                'quoted_text' => $quoted === null ? null : mb_substr($quoted->body, 0, 500),
                'corrects_message_id' => $corrects?->id,
                'answers_message_id' => $answers?->id,
                'created_at' => now(),
            ]);

            foreach ($files as $file) {
                $this->files->storeFile($memo, $actor, $file, $message->id, 'files');
            }

            $position = $seat['position_id'] !== null ? Position::query()->find($seat['position_id']) : null;
            $actingIn = $position !== null && $actor->isActingIn($position->id) ? $position : null;
            $to = $direct === null ? null : $this->offices->label($direct);

            match ($kind) {
                MemoMessageKind::Query => $this->ask($memo, $actor, $message, $direct, $position, $actingIn),
                MemoMessageKind::Response => $this->answer($memo, $actor, $message, $answers, $position, $actingIn),
                MemoMessageKind::AdviceBrief => $this->returnAdvice($memo, $actor, $seat, $position, $actingIn),
                default => $this->history->record($memo, MemoEventType::MessagePosted, $actor->user, array_filter(['kind' => $kind->label(), 'to' => $to]), $position, $actingIn),
            };

            // A named minutee reports back by posting Feedback, which stops their minute clock.
            if ($kind === MemoMessageKind::Feedback && in_array($seat['role'], [MemoPartyRole::Minutee, MemoPartyRole::Adviser], true)) {
                $this->completeAssigneeClocks($memo, $actor, $seat);
            }

            return $message;
        });
    }

    /**
     * Thread messages the actor may read: everything posted to all
     * participants, and direct messages they wrote or that were written to
     * an office they hold.
     *
     * @return Builder<MemoMessage>
     */
    public function visibleQuery(Memo $memo, MemoActor $actor): Builder
    {
        $positions = $actor->positionIds() ?: [0];
        $ids = array_values(array_unique([$actor->user->id, $actor->realUser()->id]));

        return MemoMessage::query()
            ->where('memo_id', $memo->id)
            ->where(fn (Builder $query) => $query
                ->where('audience', 'all')
                ->orWhereIn('author_user_id', $ids)
                ->orWhereIn('on_behalf_of_user_id', $ids)
                ->orWhereIn('author_position_id', $positions)
                ->orWhereIn('direct_position_id', $positions)
                // The answer to a question asked by someone with no office, and corrections to it.
                ->orWhereIn('answers_message_id', $this->askedBy($memo, $ids))
                ->orWhereIn('corrects_message_id', MemoMessage::query()->select('id')->where('memo_id', $memo->id)
                    ->whereIn('answers_message_id', $this->askedBy($memo, $ids))));
    }

    /**
     * @param  list<int>  $userIds
     * @return Builder<MemoMessage>
     */
    private function askedBy(Memo $memo, array $userIds): Builder
    {
        return MemoMessage::query()->select('id')->where('memo_id', $memo->id)
            ->where(fn (Builder $asker) => $asker->whereIn('author_user_id', $userIds)->orWhereIn('on_behalf_of_user_id', $userIds));
    }

    /**
     * Queries addressed to an office the actor holds that have no response yet.
     *
     * @return Builder<MemoMessage>
     */
    public function openQueriesFor(Memo $memo, MemoActor $actor): Builder
    {
        return MemoMessage::query()
            ->where('memo_id', $memo->id)
            ->where('kind', MemoMessageKind::Query->value)
            ->whereIn('direct_position_id', $actor->positionIds() ?: [0])
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('memo_messages as responses')
                ->whereColumn('responses.answers_message_id', 'memo_messages.id'));
    }

    /** @return array{position_id: ?int, user_id: ?int, label: string, role: MemoPartyRole, party_id: ?int} */
    private function seatFor(Memo $memo, MemoActor $actor, MemoMessageKind $kind): array
    {
        if (! in_array($kind, self::POSTABLE_KINDS, true)) {
            throw ValidationException::withMessages(['kind' => 'That kind of message cannot be posted here.']);
        }

        $seats = $this->participation->seats($memo, $actor);
        if ($kind === MemoMessageKind::AdviceBrief) {
            $adviser = $this->pendingAdviserSeat($memo, $actor);
            if ($adviser === null) {
                throw ValidationException::withMessages(['kind' => 'Only an office asked for advice on this memo can return an advice brief.']);
            }

            return $adviser;
        }
        $full = $seats->first(fn (array $seat) => $seat['role'] !== MemoPartyRole::Cc);
        if ($full !== null) {
            return $full;
        }

        $cc = $seats->first();
        if ($cc !== null && $memo->allow_cc_comment && $kind === MemoMessageKind::Comment) {
            return $cc;
        }

        throw ValidationException::withMessages(['kind' => $cc !== null
            ? ($memo->allow_cc_comment ? 'Copied offices can post comments only.' : 'The sender has not invited comments from copied offices.')
            : 'Only offices the memo has reached can write in the thread.']);
    }

    /**
     * The adviser seat through which the actor still owes advice, if any.
     *
     * @return array{position_id: ?int, user_id: ?int, label: string, role: MemoPartyRole, party_id: ?int}|null
     */
    public function pendingAdviserSeat(Memo $memo, MemoActor $actor): ?array
    {
        return $this->participation->seats($memo, $actor)->first(fn (array $seat) => $seat['role'] === MemoPartyRole::Adviser
            && MemoParty::query()->whereKey($seat['party_id'])->where('state', MemoPartyState::Current->value)->exists());
    }

    /** The brief is back: the adviser's clock stops and the gateway can place the memo. */
    private function returnAdvice(Memo $memo, MemoActor $actor, array $seat, ?Position $position, ?Position $actingIn): void
    {
        MemoParty::query()->whereKey($seat['party_id'])->update(['state' => MemoPartyState::Done->value]);
        MemoClock::query()->where('memo_id', $memo->id)->where('party_id', $seat['party_id'])
            ->where('kind', MemoClockKind::Adviser->value)->whereNull('completed_at')
            ->update(['completed_at' => now(), 'outcome' => 'advised']);
        $this->clocks->refreshMemo($memo);
        $this->history->record($memo, MemoEventType::AdviceReturned, $actor->user, ['office' => $seat['label']], $position, $actingIn);
    }

    private function directOffice(Memo $memo, int $positionId, array $seat): Position
    {
        $allowed = $this->participation->directOffices($memo)->pluck('id')->all();
        if ($positionId === 0 || ! in_array($positionId, $allowed, true)) {
            throw ValidationException::withMessages(['direct_position_id' => 'Choose an office the memo has reached.']);
        }
        if ($positionId === $seat['position_id']) {
            throw ValidationException::withMessages(['direct_position_id' => 'Choose another office: this is the office you are writing from.']);
        }

        return Position::query()->findOrFail($positionId);
    }

    private function openQueryFor(Memo $memo, MemoActor $actor, int $messageId): MemoMessage
    {
        $query = $this->openQueriesFor($memo, $actor)->whereKey($messageId)->first();
        if ($query === null) {
            throw ValidationException::withMessages(['answers_message_id' => 'Choose an open query addressed to your office.']);
        }

        return $query;
    }

    private function ownMessage(Memo $memo, MemoActor $actor, int $messageId): MemoMessage
    {
        $original = MemoMessage::query()->where('memo_id', $memo->id)->whereKey($messageId)
            ->where('author_user_id', $actor->realUser()->id)
            ->whereNotIn('kind', [MemoMessageKind::Minute->value])
            ->first();
        if ($original === null) {
            throw ValidationException::withMessages(['corrects_message_id' => 'You can correct only a message you wrote.']);
        }

        return $original;
    }

    /** The asker's own clocks pause; the office asked gets a clock of its own. */
    private function ask(Memo $memo, MemoActor $actor, MemoMessage $message, Position $direct, ?Position $position, ?Position $actingIn): void
    {
        $asked = $this->offices->label($direct);
        $paused = [];
        foreach ($this->clocks->openFor($memo, $position !== null ? [$position->id] : [], $actor->user->id) as $clock) {
            if ($clock->kind !== MemoClockKind::Queried && $this->clocks->pause($clock, 'query', $message)) {
                $paused[] = $clock;
            }
        }
        $this->clocks->start($memo, MemoClockKind::Queried, position: $direct, at: $message->created_at);
        $this->history->record($memo, MemoEventType::QueryPosted, $actor->user, ['to' => $asked], $position, $actingIn);
        if ($paused !== []) {
            $this->history->record($memo, MemoEventType::ClockPaused, $actor->user, ['office' => $message->author_label_snapshot, 'reason' => "Waiting for a response from {$asked}"], $position, $actingIn);
        }
        $this->clocks->refreshMemo($memo);
    }

    /** The answering office's clock stops and the asker's clocks resume. */
    private function answer(Memo $memo, MemoActor $actor, MemoMessage $message, MemoMessage $query, ?Position $position, ?Position $actingIn): void
    {
        MemoClock::query()->where('memo_id', $memo->id)->whereNull('completed_at')
            ->where('kind', MemoClockKind::Queried->value)
            ->where('position_id', $query->direct_position_id)
            ->where('started_at', $query->created_at)
            ->get()
            ->each(fn (MemoClock $clock) => $clock->forceFill(['completed_at' => now(), 'outcome' => 'answered'])->save());

        $this->history->record($memo, MemoEventType::QueryAnswered, $actor->user, ['to' => $query->author_label_snapshot], $position, $actingIn);
        app(MemoNotifier::class)->queryAnswered($memo, $query->author_user_id, $query->author_position_id);
        if ($this->clocks->resumePausedBy(message: $query) !== []) {
            $this->history->record($memo, MemoEventType::ClockResumed, $actor->user, ['office' => $query->author_label_snapshot, 'reason' => 'Query answered']);
        }
        $this->clocks->refreshMemo($memo);
    }

    private function completeAssigneeClocks(Memo $memo, MemoActor $actor, array $seat): void
    {
        MemoClock::query()->where('memo_id', $memo->id)->whereNull('completed_at')
            ->whereIn('kind', [MemoClockKind::Assignee->value, MemoClockKind::Adviser->value])
            ->where(fn (Builder $query) => $seat['position_id'] !== null
                ? $query->where('position_id', $seat['position_id'])
                : $query->where('user_id', $seat['user_id'] ?? $actor->user->id))
            ->get()
            ->each(fn (MemoClock $clock) => $clock->forceFill(['completed_at' => now(), 'outcome' => 'reported'])->save());
        $this->clocks->refreshMemo($memo);
    }

    /** Thread text is plain text: control characters are dropped and it is shown escaped. */
    private function clean(string $body): string
    {
        $body = preg_replace('/[^\P{C}\n\t]/u', '', str_replace(["\r\n", "\r"], "\n", $body)) ?? '';

        return trim($body);
    }

    public function authorName(MemoMessage $message): string
    {
        $who = $message->author_name_snapshot;
        if ($message->on_behalf_of_user_id !== null) {
            $principal = User::withTrashed()->find($message->on_behalf_of_user_id)?->full_name;
            $who .= $principal ? " on behalf of {$principal}" : '';
        }

        return $who;
    }
}
