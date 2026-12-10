<?php

namespace App\Policies\EMemo;

use App\Models\EMemo\MemoDisposalList;
use App\Models\User;
use App\Services\EMemo\MemoActorResolver;
use App\Services\ImpersonationService;

/** Disposal lists are Records' work: one officer prepares a list, another approves it (BR-18). Nobody deletes one. */
class MemoDisposalListPolicy
{
    public function __construct(private MemoActorResolver $actors, private ImpersonationService $support) {}

    /** Login As looks only. */
    public function before(User $user, string $ability): ?bool
    {
        return $ability !== 'viewAny' && $this->support->active() ? false : null;
    }

    public function viewAny(User $user): bool
    {
        return $this->records($user);
    }

    public function create(User $user): bool
    {
        return $this->records($user);
    }

    public function approve(User $user, MemoDisposalList $list): bool
    {
        return $this->records($user) && $list->status === 'draft' && $list->created_by_user_id !== $user->id;
    }

    public function carryOut(User $user, MemoDisposalList $list): bool
    {
        return $this->records($user) && $list->isApproved();
    }

    public function cancel(User $user, MemoDisposalList $list): bool
    {
        return $this->records($user) && in_array($list->status, ['draft', 'approved'], true);
    }

    public function delete(User $user, MemoDisposalList $list): bool
    {
        return false;
    }

    private function records(User $user): bool
    {
        $actor = $this->actors->for($user);

        return $actor->registry && $actor->canView();
    }
}
