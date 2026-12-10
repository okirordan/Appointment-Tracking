<?php

namespace App\Services\EMemo;

use App\Enums\Role;
use App\Models\EMemo\MemoGateway;
use App\Models\PrincipalDelegate;
use App\Models\Role as PermissionRole;
use App\Models\SecretaryOfficeAttachment;
use App\Models\User;
use App\Models\UserPosition;
use App\Services\DelegatedRecordingService;
use App\Services\PositionDirectory;
use Illuminate\Http\Request;

/**
 * Builds the MemoActor for a user. Authority comes only from current,
 * effective appointments: an ended or future appointment grants nothing
 * (docs/security-findings-and-remediation.md, SEC-05).
 */
class MemoActorResolver
{
    /** @var array<string, MemoActor> */
    private array $resolved = [];

    public function __construct(private DelegatedRecordingService $delegation, private PositionDirectory $posts) {}

    public function for(User $user, ?Request $request = null): MemoActor
    {
        $request ??= request();
        // The delegate applies only when this user is the request's principal.
        $delegate = $request !== null && $request->user()?->id === $user->id ? $this->delegation->delegate($request) : null;
        $key = 'ememo.actor.'.$user->id.':'.($delegate?->id ?? '-');

        // Cached on the request, so every policy check in one request shares it.
        if ($request !== null && $request->attributes->has($key)) {
            return $request->attributes->get($key);
        }
        $actor = $this->resolved[$key] ??= $this->build($user, $delegate, $request);
        $request?->attributes->set($key, $actor);

        return $actor;
    }

    /** Forget cached actors, e.g. after appointments change within a request or test. */
    public function flush(?Request $request = null): void
    {
        $this->resolved = [];
        $request ??= request();
        foreach (array_keys($request?->attributes->all() ?? []) as $key) {
            if (str_starts_with((string) $key, 'ememo.actor.')) {
                $request->attributes->remove($key);
            }
        }
    }

    private function build(User $user, ?User $delegate, ?Request $request): MemoActor
    {
        $appointments = UserPosition::query()->current()
            ->where('user_id', $user->id)
            ->whereHas('position', fn ($position) => $position->where('active', true))
            ->get(['position_id', 'is_acting']);
        $substantive = $appointments->where('is_acting', false)->pluck('position_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $acting = $appointments->where('is_acting', true)->pluck('position_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        // Memos of a duplicate post go with the post it was merged into.
        [$substantive, $acting] = [$this->posts->withMerged($substantive), $this->posts->withMerged($acting)];

        $scopes = [];
        if ($delegate !== null) {
            $session = $this->delegation->session($request);
            $assignment = $session === null ? null : PrincipalDelegate::query()->current()->find($session['assignment_id'] ?? null);
            $scopes = array_values(array_intersect(PrincipalDelegate::MEMO_SCOPES, (array) ($assignment?->memo_scopes ?? [])));
        }

        // System administrators use e-Memo as anyone else: they see only memos they are a party to.
        $usable = $user->mayAuthenticate()
            && ($user->role === Role::Sysadmin || $user->can('ememo.use') || $this->baseRoleGrants($user, 'ememo.use'));

        return new MemoActor(
            user: $user,
            delegate: $delegate,
            substantivePositionIds: $substantive,
            actingPositionIds: $acting,
            gatewayUnitIds: $this->gatewayUnits($user, $delegate, $scopes, [...$substantive, ...$acting]),
            delegateScopes: $scopes,
            // Registry and administration are never exercised through a delegate session.
            registry: $delegate === null && $user->can('ememo.registry'),
            admin: $delegate === null && $user->can('ememo.admin'),
            usesEMemo: $usable,
        );
    }

    /**
     * A user's permission role may be a custom role that an administrator made
     * before e-Memo existed, so it lacks the e-Memo permissions. Their base role
     * (users.role) is the built-in role of the same name; what that role grants
     * applies too. Taking the permission off the built-in role still revokes it.
     */
    private function baseRoleGrants(User $user, string $permission): bool
    {
        $base = $user->role instanceof Role ? $user->role->value : (string) $user->role;
        $role = PermissionRole::query()->where('name', $base)->where('guard_name', 'web')->first();

        return $role !== null && $role->permissions->contains('name', $permission);
    }

    /**
     * Gateway units this actor works: secretaries attached to a gateway unit
     * (the PA in the Office of the PS), and delegates granted "manage gateway"
     * for a principal whose office has a gateway.
     *
     * @param  list<string>  $scopes
     * @param  list<int>  $positionIds
     * @return list<int>
     */
    private function gatewayUnits(User $user, ?User $delegate, array $scopes, array $positionIds): array
    {
        $gateways = MemoGateway::query()->where('active', true)->get(['principal_position_id', 'gateway_unit_id']);
        if ($gateways->isEmpty()) {
            return [];
        }

        $units = [];
        if ($delegate === null && $user->role === Role::Secretary) {
            $attached = SecretaryOfficeAttachment::query()->current()
                ->where('secretary_user_id', $user->id)
                ->pluck('organizational_unit_id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $units = $gateways->whereIn('gateway_unit_id', $attached)->pluck('gateway_unit_id')->all();
        }
        if ($delegate !== null && in_array('manage_gateway', $scopes, true)) {
            $units = [...$units, ...$gateways->whereIn('principal_position_id', $positionIds)->pluck('gateway_unit_id')->all()];
        }

        return array_values(array_unique(array_map('intval', $units)));
    }
}
