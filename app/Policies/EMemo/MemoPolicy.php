<?php

namespace App\Policies\EMemo;

use App\Enums\EMemo\MemoPartyRole;
use App\Models\EMemo\Memo;
use App\Models\User;
use App\Services\EMemo\MemoActor;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoVisibility;

/**
 * Server-side e-Memo rules. Hiding a button is never enough: every route
 * and service action checks these abilities. Phase 1 covers access and the
 * decision rule; later phases add the routing and lifecycle abilities.
 */
class MemoPolicy
{
    public function __construct(private MemoActorResolver $actors, private MemoVisibility $visibility) {}

    /** The whole module is unavailable while the feature switch is off. */
    public function before(User $user): ?bool
    {
        return config('ememo.enabled') ? null : false;
    }

    public function viewAny(User $user): bool
    {
        return $this->actor($user)->canView();
    }

    public function view(User $user, Memo $memo): bool
    {
        return $this->visibility->allows($memo, $this->actor($user));
    }

    /** Drafting needs a current office and, for delegates, the draft scope. */
    public function create(User $user): bool
    {
        $actor = $this->actor($user);

        return $actor->canView() && $actor->positionIds() !== [] && $actor->hasScope('draft');
    }

    /**
     * BR-07: only a holder of an addressed (To) office records the decision on
     * a For-approval memo, once. A delegate acting for the principal and a
     * gateway PA never may. An officer formally appointed to act in the
     * office holds it, so may decide.
     */
    public function decide(User $user, Memo $memo): bool
    {
        $actor = $this->actor($user);
        if ($actor->isDelegateSession() || ! $memo->action_required->requiresDecision()) {
            return false;
        }
        if (! $memo->isDispatched() || ! $memo->status->isOpen() || $memo->decisions()->where('decision_for', 'addressee')->exists()) {
            return false;
        }
        if (! $this->view($user, $memo)) {
            return false;
        }

        return $memo->parties()
            ->where('role', MemoPartyRole::To->value)
            ->whereIn('position_id', $actor->positionIds())
            ->exists();
    }

    /** The memo history is visible to anyone who can open the memo. */
    public function viewHistory(User $user, Memo $memo): bool
    {
        return $this->view($user, $memo);
    }

    /** Nobody edits or deletes a memo history entry, administrators included. */
    public function changeHistory(User $user, Memo $memo): bool
    {
        return false;
    }

    private function actor(User $user): MemoActor
    {
        return $this->actors->for($user);
    }
}
