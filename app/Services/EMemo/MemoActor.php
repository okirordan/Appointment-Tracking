<?php

namespace App\Services\EMemo;

use App\Enums\Role;
use App\Models\User;

/**
 * Who is acting in e-Memo for this request, resolved once by
 * MemoActorResolver. Policies, folder queries and presenters take an actor
 * rather than reading roles directly.
 *
 * In a delegate ("acting for") session the authenticated user is the
 * principal and $delegate is the person really operating the session. Their
 * e-Memo reach is then limited to the delegation scopes.
 */
final class MemoActor
{
    /**
     * @param  list<int>  $substantivePositionIds
     * @param  list<int>  $actingPositionIds
     * @param  list<int>  $gatewayUnitIds
     * @param  list<string>  $delegateScopes
     */
    public function __construct(
        public readonly User $user,
        public readonly ?User $delegate,
        public readonly array $substantivePositionIds,
        public readonly array $actingPositionIds,
        public readonly array $gatewayUnitIds,
        public readonly array $delegateScopes,
        public readonly bool $registry,
        public readonly bool $admin,
        public readonly bool $usesEMemo,
    ) {}

    /** @return list<int> Every office the actor currently holds, substantive or acting. */
    public function positionIds(): array
    {
        return array_values(array_unique([...$this->substantivePositionIds, ...$this->actingPositionIds]));
    }

    public function holds(?int $positionId): bool
    {
        return $positionId !== null && in_array($positionId, $this->positionIds(), true);
    }

    public function isActingIn(?int $positionId): bool
    {
        return $positionId !== null
            && in_array($positionId, $this->actingPositionIds, true)
            && ! in_array($positionId, $this->substantivePositionIds, true);
    }

    public function isDelegateSession(): bool
    {
        return $this->delegate !== null;
    }

    /** Outside a delegate session every scope applies; inside one only those granted. */
    public function hasScope(string $scope): bool
    {
        return ! $this->isDelegateSession() || in_array($scope, $this->delegateScopes, true);
    }

    /** May open memos at all. */
    public function canView(): bool
    {
        return $this->usesEMemo && $this->user->role !== Role::Sysadmin && $this->hasScope('view');
    }

    /** Confidential access is off by default for delegates (FR-7.3). */
    public function canSeeConfidential(): bool
    {
        return $this->canView() && $this->hasScope('confidential');
    }

    /** The person who actually performs actions (the delegate while acting for someone). */
    public function realUser(): User
    {
        return $this->delegate ?? $this->user;
    }
}
