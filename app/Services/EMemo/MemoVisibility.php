<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoClockKind;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoStatus;
use App\Enums\EMemo\MemoType;
use App\Models\EMemo\Memo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Which memos an actor may open. Every memo list, search, report row,
 * notification, attachment download and export goes through this scope.
 *
 * - Drafts are private to their drafter (and principal), and to the
 *   signatory office while under review.
 * - Dispatched memos are visible to their parties' offices and named
 *   officers once the memo has reached them (a Thru officer waits for the
 *   one before; the addressee waits for the last Thru officer), the originating and signing offices, gateway handlers whose
 *   gateway the memo passed through (and submissions that go through that
 *   gateway's principal, FR-6.5), supervisors an overdue step was escalated
 *   to (BR-14), and Records.
 * - While a memo is away for clarification, and until it is forwarded again,
 *   an office still waiting further along the chain sees neither the memo
 *   nor the exchange, whatever other rule would let it in.
 * - Confidential memos are visible only to parties (never Cc offices), the
 *   originating and signing offices, and delegates holding the confidential
 *   scope. Not the gateway, not Records, not administrators (BR-15).
 */
class MemoVisibility
{
    /** @param Builder<Memo> $query */
    public function apply(Builder $query, MemoActor $actor): Builder
    {
        if (! $actor->canView()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $visible) use ($actor) {
            $visible->where(fn (Builder $open) => $open
                ->where('memos.confidential', false)
                ->where(fn (Builder $rule) => $this->reach($rule, $actor, false)));

            if ($actor->canSeeConfidential()) {
                $visible->orWhere(fn (Builder $confidential) => $confidential
                    ->where('memos.confidential', true)
                    ->where(fn (Builder $rule) => $this->reach($rule, $actor, true)));
            }
        });
    }

    public function allows(Memo $memo, MemoActor $actor): bool
    {
        return $this->apply(Memo::query()->whereKey($memo->getKey()), $actor)->exists();
    }

    /** A Thru party whose office is the principal of a gateway the actor works. */
    public function throughGatewayPrincipal(QueryBuilder $thru, MemoActor $actor): void
    {
        $thru->selectRaw('1')->from('memo_parties')
            ->whereColumn('memo_parties.memo_id', 'memos.id')
            ->where('memo_parties.role', MemoPartyRole::Thru->value)
            ->whereIn('memo_parties.position_id', fn (QueryBuilder $principals) => $principals->select('principal_position_id')
                ->from('memo_gateways')->where('active', true)->whereIn('gateway_unit_id', $actor->gatewayUnitIds ?: [0]));
    }

    /** An office still waiting for the memo, with a clarification asked since it last had it (if it ever did). */
    private function waitingOffice(QueryBuilder $query): QueryBuilder
    {
        return $query->selectRaw('1')->from('memo_parties as waiting')
            ->whereColumn('waiting.memo_id', 'memos.id')
            ->where('waiting.state', MemoPartyState::Pending->value)
            ->whereExists(fn (QueryBuilder $asked) => $this->askedSince($asked, 'waiting'));
    }

    private function askedSince(QueryBuilder $query, string $party): void
    {
        $query->selectRaw('1')->from('memo_clarifications')
            ->whereColumn('memo_clarifications.memo_id', "{$party}.memo_id")
            ->where(fn (QueryBuilder $since) => $since->whereNull("{$party}.current_since")
                ->orWhereColumn('memo_clarifications.asked_at', '>=', "{$party}.current_since"));
    }

    private function reach(Builder $query, MemoActor $actor, bool $confidential): void
    {
        $userId = $actor->user->id;
        $positions = $actor->positionIds();
        $roles = $confidential ? MemoPartyRole::confidentialValues() : MemoPartyRole::values();

        $query
            // Drafter, or the principal a delegate drafted for.
            ->where('memos.created_by_user_id', $userId)
            ->orWhere('memos.created_on_behalf_of_user_id', $userId)
            // The signatory office reviews drafts prepared for it (FR-1.4).
            ->orWhere(fn (Builder $review) => $review
                ->where('memos.status', MemoStatus::UnderReview->value)
                ->whereIn('memos.signatory_position_id', $positions))
            ->orWhere(fn (Builder $dispatched) => $dispatched
                ->whereNotNull('memos.dispatched_at')
                ->where(function (Builder $party) use ($userId, $positions, $roles, $confidential, $actor) {
                    $party->whereIn('memos.origin_position_id', $positions)
                        ->orWhereIn('memos.signatory_position_id', $positions)
                        ->orWhere('memos.signed_by_user_id', $userId)
                        ->orWhere('memos.signed_for_user_id', $userId)
                        // Sequential routing: an office further down the chain sees the memo only once it reaches them.
                        ->orWhereExists(fn (QueryBuilder $parties) => $parties
                            ->selectRaw('1')
                            ->from('memo_parties')
                            ->whereColumn('memo_parties.memo_id', 'memos.id')
                            ->whereIn('memo_parties.role', $roles)
                            ->whereNotNull('memo_parties.reached_at')
                            // Held it before and gave it back: the exchange since then is not theirs to see yet.
                            ->where(fn (QueryBuilder $held) => $held
                                ->where('memo_parties.state', '!=', MemoPartyState::Pending->value)
                                ->orWhereNotExists(fn (QueryBuilder $asked) => $this->askedSince($asked, 'memo_parties')))
                            ->where(fn (QueryBuilder $who) => $who
                                ->whereIn('memo_parties.position_id', $positions)
                                ->orWhere('memo_parties.user_id', $userId)));

                    if ($confidential) {
                        return;
                    }
                    // BR-14: the supervisor an overdue step was escalated to can open the memo.
                    if ($positions !== []) {
                        $party->orWhereExists(fn (QueryBuilder $escalated) => $escalated
                            ->selectRaw('1')
                            ->from('memo_clocks')
                            ->whereColumn('memo_clocks.memo_id', 'memos.id')
                            ->whereIn('memo_clocks.escalated_to_position_id', $positions)
                            ->whereNotExists(fn (QueryBuilder $waiting) => $this->waitingOffice($waiting)
                                ->whereColumn('waiting.position_id', 'memo_clocks.escalated_to_position_id')));
                    }
                    if ($actor->gatewayUnitIds !== []) {
                        $party->orWhereExists(fn (QueryBuilder $clocks) => $clocks
                            ->selectRaw('1')
                            ->from('memo_clocks')
                            ->whereColumn('memo_clocks.memo_id', 'memos.id')
                            ->where('memo_clocks.kind', MemoClockKind::Gateway->value)
                            ->whereIn('memo_clocks.organizational_unit_id', $actor->gatewayUnitIds));
                        // FR-6.5: the Office of the PS sees submissions that go through the PS, to record the Minister's decision.
                        $party->orWhere(fn (Builder $submission) => $submission
                            ->where('memos.type', MemoType::Submission->value)
                            ->whereExists(fn (QueryBuilder $thru) => $this->throughGatewayPrincipal($thru, $actor))
                            ->whereNotExists(fn (QueryBuilder $waiting) => $this->waitingOffice($waiting)
                                ->whereIn('waiting.position_id', fn (QueryBuilder $principals) => $principals->select('principal_position_id')
                                    ->from('memo_gateways')->where('active', true)->whereIn('gateway_unit_id', $actor->gatewayUnitIds))));
                    }
                    if ($actor->registry) {
                        $party->orWhereRaw('1 = 1');
                    }
                }));
    }
}
