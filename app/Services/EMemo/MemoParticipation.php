<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoParty;
use Illuminate\Support\Collection;

/**
 * Where people take part in a dispatched memo's thread: the offices (or named
 * officers) the memo has reached. An office that is only waiting further down
 * the route, or that was removed from it, has not received the memo yet.
 */
class MemoParticipation
{
    /** Seats are tried in this order when choosing who a message is "from". */
    private const ORDER = ['to', 'forwardee', 'minutee', 'adviser', 'thru', 'from', 'cc'];

    /**
     * The actor's seats on the memo, best first.
     *
     * @return Collection<int, array{position_id: ?int, user_id: ?int, label: string, role: MemoPartyRole, party_id: ?int}>
     */
    public function seats(Memo $memo, MemoActor $actor): Collection
    {
        if (! $memo->isDispatched()) {
            return collect();
        }

        $positions = $actor->positionIds();
        $seats = $this->reached($memo)
            ->filter(fn (MemoParty $party) => ($party->position_id !== null && in_array($party->position_id, $positions, true))
                || ($party->user_id !== null && $party->user_id === $actor->user->id))
            ->map(fn (MemoParty $party) => [
                'position_id' => $party->position_id,
                'user_id' => $party->user_id,
                'label' => $party->label_snapshot,
                'role' => $party->role,
                'party_id' => $party->id,
            ]);

        if ($actor->holds($memo->origin_position_id) || $actor->holds($memo->signatory_position_id)) {
            $seats->push([
                'position_id' => $actor->holds($memo->origin_position_id) ? $memo->origin_position_id : $memo->signatory_position_id,
                'user_id' => null,
                'label' => (string) $memo->origin_label,
                'role' => MemoPartyRole::From,
                'party_id' => null,
            ]);
        }

        return $seats
            ->unique(fn (array $seat) => $seat['role']->value.'|'.$seat['position_id'].'|'.$seat['user_id'])
            ->sortBy(fn (array $seat) => array_search($seat['role']->value, self::ORDER, true))
            ->values();
    }

    /**
     * Offices that have received the memo and can be written to directly.
     *
     * @return Collection<int, array{id: int, label: string}>
     */
    public function directOffices(Memo $memo): Collection
    {
        $offices = $this->reached($memo)
            ->filter(fn (MemoParty $party) => $party->position_id !== null && $party->role !== MemoPartyRole::From)
            ->map(fn (MemoParty $party) => ['id' => (int) $party->position_id, 'label' => $party->label_snapshot]);
        if ($memo->origin_position_id !== null) {
            $offices->prepend(['id' => (int) $memo->origin_position_id, 'label' => (string) $memo->origin_label]);
        }

        return $offices->unique('id')->values();
    }

    /** The originator: who wrote the memo (or the principal it was written for), or a holder of the office it is from. */
    public function isOriginator(Memo $memo, MemoActor $actor): bool
    {
        return $this->isDrafter($memo, $actor) || $actor->holds($memo->origin_position_id);
    }

    /** The person who drafted it, or the principal it was drafted for (and that principal's delegates while acting for them). */
    public function isDrafter(Memo $memo, MemoActor $actor): bool
    {
        return in_array($memo->created_by_user_id, [$actor->realUser()->id, $actor->user->id], true)
            || $memo->created_on_behalf_of_user_id === $actor->user->id;
    }

    /** The actor is the person (with no office) the memo is from. */
    public function isPersonalAuthor(Memo $memo, MemoActor $actor): bool
    {
        return $memo->isPersonal() && $memo->authorId() === $actor->user->id;
    }

    /** @return Collection<int, MemoParty> */
    private function reached(Memo $memo): Collection
    {
        $memo->loadMissing('parties');

        return $memo->parties
            ->whereIn('state', [MemoPartyState::Current, MemoPartyState::Done])
            ->sortBy([['role', 'asc'], ['sequence', 'asc']])
            ->values();
    }
}
