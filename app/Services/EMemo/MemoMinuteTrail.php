<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoEndorsementAction;
use App\Enums\EMemo\MemoEventType;
use App\Enums\EMemo\MemoMessageKind;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoEndorsement;
use App\Models\EMemo\MemoHistoryEntry;
use App\Models\EMemo\MemoMessage;
use App\Models\EMemo\MemoParty;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Everything written under "Minutes and comments", oldest first, and the path
 * the memo took. It only reads, and brings together:
 *
 *  - the signed minutes (MemoEndorsement);
 *  - minutes written before signed minutes existed, which only the history holds;
 *  - comments Thru officers posted to everyone in the thread. Messages sent to
 *    one office only are private and are never printed on the memo.
 */
class MemoMinuteTrail
{
    /** History events that are an officer's minute, and the action each one was. */
    private const EARLIER = [
        MemoEventType::Endorsed->value => MemoEndorsementAction::Forwarded,
        MemoEventType::Forwarded->value => MemoEndorsementAction::Forwarded,
        MemoEventType::Returned->value => MemoEndorsementAction::Returned,
    ];

    /** @return list<array<string, mixed>> */
    public function entries(Memo $memo): array
    {
        if (! $memo->isDispatched()) {
            return [];
        }
        $signed = $memo->endorsements()->get();

        // The sort is stable, so minutes written in the same second keep their order.
        return collect([...$this->earlier($memo, $signed), ...$this->signed($memo, $signed), ...$this->threadComments($memo)])
            ->sortBy(fn (array $entry) => $entry['at']->getTimestamp())->values()->all();
    }

    /**
     * What stands beside each Thru officer at the top of the memo, as the
     * signature stands beside FROM: their latest minute that passed the memo on
     * or sent it back. Null for an officer who has not acted. Once the memo is
     * revised and has to come to them again, what they signed before is left to
     * the minutes below, so it never reads as agreeing to the new text.
     *
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, mixed>|null> in the order of the THRU lines
     */
    public function besideThru(Memo $memo, array $entries): array
    {
        $acted = [MemoEndorsementAction::Forwarded->value, MemoEndorsementAction::Returned->value];
        $version = max(1, (int) $memo->version);

        return $this->thru($memo)->map(fn (MemoParty $party) => collect($entries)->last(
            fn (array $entry) => $entry['source'] !== 'thread' && in_array($entry['action']['value'], $acted, true)
                && $entry['party_role'] === MemoPartyRole::Thru && $entry['position_id'] === $party->position_id
                && ($entry['version'] === $version || $party->state === MemoPartyState::Done)
        ))->all();
    }

    /**
     * Where the memo started: its originator, and the office it went to first.
     *
     * @return array{label: string, target: string}|null
     */
    public function start(Memo $memo): ?array
    {
        if (! $memo->isDispatched()) {
            return null;
        }
        $first = $this->thru($memo)->first()?->label_snapshot
            ?? $memo->parties->where('role', MemoPartyRole::To)->sortBy('sequence')->pluck('label_snapshot')->implode(', ');

        return $first === '' ? null : ['label' => $memo->originLabel(), 'target' => $first];
    }

    /**
     * The offices the memo passed through, in order: ITO, PITO, C/LEIT, ITO.
     *
     * @param  list<array<string, mixed>>  $entries
     * @return list<string>
     */
    public function flow(Memo $memo, array $entries): array
    {
        $start = $this->start($memo);
        if ($start === null) {
            return [];
        }
        $path = [$start['label'], $start['target']];
        foreach ($entries as $entry) {
            $next = match ($entry['action']['value']) {
                // A withdrawn question brings the memo back to the officer who asked it.
                MemoEndorsementAction::ClarificationWithdrawn->value => preg_replace('/^Ag\. /', '', $entry['title']),
                // A closed memo ends with its originator, even if the closing minute did not say so.
                MemoEndorsementAction::Received->value => $start['label'],
                default => $entry['target'],
            };
            if (filled($next) && $next !== end($path)) {
                $path[] = $next;
            }
        }

        // Short titles, unless two different offices would then read the same.
        $short = collect($path)->unique()->mapWithKeys(fn (string $label) => [$label => (string) MemoShortTitle::for($label)]);
        $shared = $short->countBy();

        return array_map(fn (string $label) => $shared[$short[$label]] > 1 ? $label : $short[$label], $path);
    }

    /**
     * @param  Collection<int, MemoEndorsement>  $signed
     * @return list<array<string, mixed>>
     */
    private function signed(Memo $memo, Collection $signed): array
    {
        $principals = User::withTrashed()->whereIn('id', $signed->pluck('on_behalf_of_user_id')->filter())->get()->keyBy('id');

        return $signed->map(fn (MemoEndorsement $entry) => [
            'id' => $entry->id,
            'source' => 'minute',
            'party_role' => $entry->role,
            'position_id' => $entry->position_id,
            'sequence' => $entry->sequence,
            'title' => $entry->officer_title,
            'short_title' => $entry->officer_abbreviation,
            'name' => $entry->officer_name.($entry->on_behalf_of_user_id ? ' for '.$principals->get($entry->on_behalf_of_user_id)?->full_name : ''),
            'role' => $this->stage($memo, $entry->role, $entry->position_id),
            'action' => $this->action($entry->action, $entry->target_label),
            'target' => $entry->target_label,
            'comment' => $entry->comment,
            'at' => $entry->created_at,
            'version' => $entry->memo_version,
            'signature_id' => $entry->signature_id,
            'signature_url' => $entry->signature_id ? route('ememo.endorsements.signature', [$memo, $entry]) : null,
            'signature_note' => $entry->signature_id ? null : 'No signature on file',
        ])->all();
    }

    /**
     * Since signed minutes were introduced every such action writes one, so for
     * each office the events without a minute are the oldest ones.
     *
     * @param  Collection<int, MemoEndorsement>  $signed
     * @return list<array<string, mixed>>
     */
    private function earlier(Memo $memo, Collection $signed): array
    {
        $parties = $memo->parties->whereIn('role', [MemoPartyRole::Thru, MemoPartyRole::To, MemoPartyRole::Forwardee])->whereNotNull('position_id')->keyBy('position_id');
        $events = $memo->history()->reorder('sequence')->whereIn('event', array_keys(self::EARLIER))->whereIn('position_id', $parties->keys())->get()
            ->groupBy(fn (MemoHistoryEntry $event) => $event->position_id.'|'.self::EARLIER[$event->event->value]->value);
        $written = $signed->countBy(fn (MemoEndorsement $entry) => $entry->position_id.'|'.$entry->action->value);

        return $events->flatMap(fn (Collection $group, string $key) => $group->take(max(0, $group->count() - $written->get($key, 0))))
            ->sortBy('sequence')
            ->map(function (MemoHistoryEntry $event) use ($memo, $parties) {
                $party = $parties[$event->position_id];
                $details = (array) $event->metadata;
                $action = self::EARLIER[$event->event->value];
                $target = $details['to'] ?? ($action === MemoEndorsementAction::Returned ? $memo->originLabel() : $this->after($memo, $party));
                $title = ($event->acting_position_id !== null ? 'Ag. ' : '').$party->label_snapshot;

                return [
                    'id' => $event->id,
                    'source' => 'history',
                    'party_role' => $party->role,
                    'position_id' => $party->position_id,
                    'sequence' => $event->sequence,
                    'title' => $title,
                    'short_title' => MemoShortTitle::for($title),
                    'name' => $event->actor_name_snapshot.($event->on_behalf_of_name_snapshot ? " for {$event->on_behalf_of_name_snapshot}" : ''),
                    'role' => $this->stage($memo, $party->role, $party->position_id),
                    'action' => $this->action($action, $target),
                    'target' => $target,
                    'comment' => $details['note'] ?? $details['reason'] ?? null,
                    'at' => $event->created_at,
                    'version' => (int) ($details['version'] ?? 1),
                    // Nothing was signed then, and a later signature must not be put on it.
                    'signature_id' => null,
                    'signature_url' => null,
                    'signature_note' => 'Signature not recorded',
                ];
            })->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function threadComments(Memo $memo): array
    {
        $offices = $memo->parties->where('role', MemoPartyRole::Thru)->pluck('position_id')->filter()->values();

        return MemoMessage::query()->where('memo_id', $memo->id)->where('audience', 'all')->whereIn('author_position_id', $offices)
            // Minuting the memo out is an instruction to named officers, shown in the thread.
            ->where('kind', '!=', MemoMessageKind::Minute->value)->orderBy('id')->get()
            ->map(function (MemoMessage $message) use ($memo) {
                $title = ($message->acting_label !== null ? 'Ag. ' : '').$message->author_label_snapshot;

                return [
                    'id' => $message->id,
                    'source' => 'thread',
                    'party_role' => MemoPartyRole::Thru,
                    'position_id' => $message->author_position_id,
                    'sequence' => $message->id,
                    'title' => $title,
                    'short_title' => $message->author_abbreviation,
                    'name' => app(MemoThreadService::class)->authorName($message),
                    'role' => $this->stage($memo, MemoPartyRole::Thru, $message->author_position_id),
                    'action' => ['value' => 'thread_'.$message->kind->value, 'label' => $message->kind->label(), 'tone' => 'neutral', 'text' => $message->kind->label()],
                    'target' => null,
                    'comment' => $message->body,
                    'at' => $message->created_at,
                    'version' => 1,
                    'signature_id' => null,
                    'signature_url' => null,
                    'signature_note' => 'Posted in the thread',
                ];
            })->all();
    }

    /** @return array{value: string, label: string, tone: string, text: string} */
    private function action(MemoEndorsementAction $action, ?string $target): array
    {
        return ['value' => $action->value, 'label' => $action->label(), 'tone' => $action->tone(), 'text' => $action->describe($target)];
    }

    /** The officer's place on the route: From, Thru 1, Thru 2, To. */
    private function stage(Memo $memo, MemoPartyRole $role, ?int $positionId): string
    {
        if ($role === MemoPartyRole::From) {
            return 'From';
        }
        $index = $role === MemoPartyRole::Thru ? $this->thru($memo)->search(fn (MemoParty $party) => $party->position_id === $positionId) : false;

        return $index === false ? $role->label() : $role->label().' '.($index + 1);
    }

    /** @return Collection<int, MemoParty> the Thru officers the memo passes through, in order */
    private function thru(Memo $memo): Collection
    {
        return $memo->parties->where('role', MemoPartyRole::Thru)->where('state', '!=', MemoPartyState::Skipped)->sortBy('sequence')->values();
    }

    private function after(Memo $memo, MemoParty $party): string
    {
        $next = $party->role === MemoPartyRole::Thru ? $this->thru($memo)->first(fn (MemoParty $other) => $other->sequence > $party->sequence) : null;

        return $next?->label_snapshot
            ?? ($memo->parties->where('role', MemoPartyRole::To)->sortBy('sequence')->pluck('label_snapshot')->implode(', ') ?: 'the addressee');
    }
}
