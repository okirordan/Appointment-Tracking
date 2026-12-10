<?php

namespace App\Services;

use App\Enums\Role as SystemRole;
use App\Models\Position;
use App\Models\Role;
use App\Models\User;
use App\Models\UserPosition;
use App\Models\UserPositionChange;
use App\Services\EMemo\MemoActorResolver;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Every substantive appointment, transfer and departure goes through here, so
 * the account, the appointment and the history always agree.
 *
 * `users.title`, role, department, division and unit are copies of the post.
 * A change with a later date leaves them alone until that day, when
 * `ats:apply-appointments` brings it into effect.
 *
 * An officer may also hold further posts (`is_primary` false, not acting).
 * Those give them the post's memos but never touch the account's copies.
 */
class UserPositionService
{
    public function __construct(
        private AuditLogger $audit,
        private PositionDirectory $directory,
        private StaffOrganizationalPlacementService $placement,
    ) {}

    /**
     * Change a user's organizational position without replacing their account.
     *
     * The position's configured role is the source of truth for dashboard and
     * permissions, while the exact position title remains the official title.
     * System Administrator access belongs to the person, so an administrator
     * keeps it whatever position they take, unless the caller passes the role.
     *
     * When no supervisor is passed, the officer reports to the holder of the post above.
     *
     * @param  array{
     *     supervisor_user_id?: int|null,
     *     is_acting?: bool,
     *     acting_for_user_id?: int|null,
     *     starts_at?: CarbonInterface|string|null,
     *     ends_at?: CarbonInterface|string|null,
     *     effective_date?: CarbonInterface|string|null,
     *     reason?: string|null,
     *     role?: Role|null
     * }  $options
     */
    public function change(User $user, Position $position, ?User $actor, array $options = []): UserPosition
    {
        $this->assertAssignable($position);
        $effectiveAt = isset($options['effective_date'])
            ? Carbon::parse($options['effective_date'])->startOfDay()
            : (isset($options['starts_at']) ? Carbon::parse($options['starts_at']) : now());

        $result = DB::transaction(function () use ($user, $position, $actor, $options, $effectiveAt) {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);
            $old = $this->open($lockedUser)->last();
            $oldRole = $lockedUser->permissionRole();
            $oldTitle = $lockedUser->title;
            $chosen = $options['role'] ?? null;
            $role = $this->roleFor($lockedUser, $position, $chosen);
            $supervisorId = array_key_exists('supervisor_user_id', $options) ? $options['supervisor_user_id'] : $this->supervisorFor($position, $lockedUser);
            $moves = $old?->position_id !== $position->id;
            $planned = $moves && $effectiveAt->isFuture();

            if (! $moves) {
                // The same post again, so a planned transfer or end date still stands.
                $appointment = $old;
                $appointment->update([
                    'supervisor_user_id' => $supervisorId,
                    'acting_for_user_id' => $options['acting_for_user_id'] ?? null,
                    'is_acting' => (bool) ($options['is_acting'] ?? false),
                    'starts_at' => $options['starts_at'] ?? $appointment->starts_at ?? $effectiveAt,
                    'ends_at' => array_key_exists('ends_at', $options) ? $options['ends_at'] : $appointment->ends_at,
                    'active' => true,
                ]);
            } else {
                if ($planned && $chosen !== null && ($chosen->name === SystemRole::Sysadmin->value) !== ($lockedUser->role === SystemRole::Sysadmin)) {
                    throw ValidationException::withMessages(['effective_date' => 'Administrator access cannot wait for a later date. Change it on its own first, then schedule the post.']);
                }
                $this->plannedFor($lockedUser)->each(fn (UserPosition $earlier) => $this->withdraw($earlier));
                $starts = $this->freeStart($lockedUser, $position, Carbon::parse($options['starts_at'] ?? $effectiveAt));
                // A further post that now becomes the main one is not held twice.
                foreach ($this->open($lockedUser)->merge($this->further($lockedUser, $position)) as $ending) {
                    $this->close($ending, $planned ? $starts->copy()->subSecond() : $effectiveAt, $planned);
                }

                $appointment = UserPosition::create([
                    'user_id' => $lockedUser->id,
                    'position_id' => $position->id,
                    'supervisor_user_id' => $supervisorId,
                    'acting_for_user_id' => $options['acting_for_user_id'] ?? null,
                    'is_primary' => true,
                    'is_acting' => (bool) ($options['is_acting'] ?? false),
                    'starts_at' => $starts,
                    'ends_at' => $options['ends_at'] ?? null,
                    'active' => true,
                    'awaiting_start' => $planned,
                ]);
            }

            if (! $planned) {
                $this->copyToAccount($lockedUser, $position, $role, $supervisorId);
                if ($moves) {
                    $this->placement->synchronizeSecretaryAttachment($lockedUser, $position->organizationalUnit, $actor);
                }
            }
            if ($moves || $oldRole?->id !== $role->id || $oldTitle !== $position->officialTitle()) {
                $this->record($lockedUser, $actor, $effectiveAt, $options['reason'] ?? null, $old?->position_id, $position->id, $oldRole, $role, $oldTitle, $position->officialTitle());
            }

            return [$appointment, $lockedUser, $old, $oldRole, $oldTitle, $role, $planned];
        });

        [$appointment, $changedUser, $old, $oldRole, $oldTitle, $newRole, $planned] = $result;
        $this->forgetActors();
        $this->audit->log(
            'user',
            ($planned ? 'Scheduled a change of' : 'Changed')." organizational position for {$changedUser->username}",
            $actor,
            'User',
            $changedUser->id,
            [
                'previous_position_id' => $old?->position_id,
                'new_position_id' => $position->id,
                'previous_role' => $oldRole?->name,
                'new_role' => $newRole->name,
                'previous_title' => $oldTitle,
                'new_title' => $position->officialTitle(),
                'effective_date' => $effectiveAt->toDateString(),
                'reason' => $options['reason'] ?? null,
            ],
        );

        return $appointment;
    }

    /** Give an officer a further post, now or later, beside the main one they keep. */
    public function add(User $user, Position $position, ?User $actor, CarbonInterface|string $on, ?string $reason = null): UserPosition
    {
        $this->assertAssignable($position);
        $on = Carbon::parse($on)->startOfDay();
        $appointment = DB::transaction(function () use ($user, $position, $actor, $on, $reason) {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            $main = $this->open($locked);
            if ($main->isEmpty()) {
                throw ValidationException::withMessages(['user_id' => "{$locked->full_name} holds no post yet, so this must be their main one."]);
            }
            if ($main->merge($this->further($locked, $position))->merge($this->plannedFor($locked))->contains('position_id', $position->id)) {
                throw ValidationException::withMessages(['user_id' => "{$locked->full_name} already holds this post or is due to take it."]);
            }
            $appointment = UserPosition::create([
                'user_id' => $locked->id,
                'position_id' => $position->id,
                'is_primary' => false,
                'is_acting' => false,
                'starts_at' => $this->freeStart($locked, $position, $on),
                'active' => true,
            ]);
            $role = $locked->permissionRole();
            $this->record($locked, $actor, $on, $reason, null, $position->id, $role, $role, $locked->title, $locked->title);

            return $appointment;
        });
        $this->forgetActors();
        $this->audit->log('user', "Gave {$user->username} a further position", $actor, 'User', $user->id, [
            'position_id' => $position->id, 'effective_date' => $on->toDateString(), 'reason' => $reason,
        ]);

        return $appointment;
    }

    /** Correct when an appointment began, or set or remove its last day. */
    public function amend(UserPosition $appointment, ?User $actor, CarbonInterface|string $start, CarbonInterface|string|null $end, string $reason): void
    {
        abort_if($appointment->is_acting || $appointment->awaiting_start, 404);
        $before = [$appointment->starts_at?->toDateString(), $appointment->ends_at?->toDateString()];
        $start = Carbon::parse($start)->startOfDay();
        $end = $end === null ? null : Carbon::parse($end)->endOfDay();
        if ($before === [$start->toDateString(), $end?->toDateString()]) {
            return;
        }
        if ($start->isFuture() && ! $appointment->starts_at?->isFuture()) {
            throw ValidationException::withMessages(['starts_on' => 'This officer already holds the post. Choose today or an earlier day.']);
        }
        if ($end !== null && ($end->isPast() || $end->lessThan($start))) {
            throw ValidationException::withMessages(['ends_on' => 'Choose today or a later day, after the start.']);
        }

        DB::transaction(function () use ($appointment, $start, $end, $before) {
            $user = User::withTrashed()->lockForUpdate()->findOrFail($appointment->user_id);
            if ($appointment->is_primary) {
                $planned = $this->plannedFor($user)->first();
                if ($planned !== null && $before[1] !== $end?->toDateString()) {
                    throw ValidationException::withMessages(['ends_on' => 'This officer moves to another post on '.$planned->starts_at?->format('d/m/Y').'. Cancel that move first.']);
                }
                $earlier = UserPosition::query()->where('user_id', $user->id)->where('is_primary', true)->whereKeyNot($appointment->id)
                    ->where('starts_at', '<=', $appointment->starts_at ?? now())->where('ends_at', '>=', $start->copy()->addDay())->with('position')->orderByDesc('ends_at')->first();
                if ($earlier !== null && $before[0] !== $start->toDateString()) {
                    throw ValidationException::withMessages(['starts_on' => "They held {$earlier->position?->title} until {$earlier->ends_at->format('d/m/Y')}. Choose that day or later."]);
                }
            }
            $appointment->update([
                ...($before[0] === $start->toDateString() ? [] : ['starts_at' => $this->freeStart($user, $appointment->position, $start)]),
                ...($before[1] === $end?->toDateString() ? [] : ['ends_at' => $end]),
            ]);
        });
        $this->forgetActors();
        $this->audit->log('user', "Changed the dates of {$appointment->user?->full_name}", $actor, 'Position', $appointment->position_id, [
            'user_position_id' => $appointment->id, 'before' => $before, 'after' => [$start->toDateString(), $end?->toDateString()], 'reason' => $reason,
        ]);
    }

    /**
     * End a substantive appointment. With a later date the officer holds the
     * post until the end of that day. Their system role and office stay as
     * they are until they take another post or the account is changed.
     */
    public function end(UserPosition $appointment, ?User $actor, CarbonInterface|string|null $on = null, ?string $reason = null): void
    {
        if ($appointment->awaiting_start) {
            $this->cancelPlanned($appointment, $actor, $reason);

            return;
        }
        $on = Carbon::parse($on ?? now());
        $ends = $on->isToday() ? now() : $on->endOfDay();
        $later = $ends->isFuture();

        DB::transaction(function () use ($appointment, $actor, $reason, $ends, $later) {
            $user = User::withTrashed()->lockForUpdate()->findOrFail($appointment->user_id);
            $planned = $appointment->is_primary ? $this->plannedFor($user)->first() : null;
            if ($planned?->starts_at !== null && $ends->greaterThanOrEqualTo($planned->starts_at)) {
                throw ValidationException::withMessages(['effective_date' => 'This officer moves to another post on '.$planned->starts_at->format('d/m/Y').'. Choose an earlier date or cancel that move.']);
            }
            // A further post that has not started is simply taken back.
            $this->close($appointment, $ends, $later && ! $appointment->starts_at?->isFuture());
            $role = $user->permissionRole();
            $this->record($user, $actor, $ends, $reason, $appointment->position_id, null, $role, $role, $user->title, $user->title);
        });
        $this->forgetActors();
        $this->audit->log('user', ($later ? 'Scheduled the end of' : 'Ended')." an appointment for {$appointment->user?->username}", $actor, 'User', $appointment->user_id, [
            'position_id' => $appointment->position_id, 'ends_at' => $ends->toDateTimeString(), 'reason' => $reason,
        ]);
    }

    /** Withdraw a change that has not started; the officer stays in their present post. */
    public function cancelPlanned(UserPosition $planned, ?User $actor, ?string $reason = null): void
    {
        abort_unless($planned->awaiting_start && $planned->active, 404);
        DB::transaction(function () use ($planned, $actor, $reason) {
            $user = User::withTrashed()->lockForUpdate()->findOrFail($planned->user_id);
            $this->withdraw($planned);
            $role = $user->permissionRole();
            $this->record($user, $actor, now(), trim('Planned change cancelled. '.$reason), $planned->position_id, $this->open($user)->last()?->position_id, $role, $role, $planned->position?->officialTitle(), $user->title);
        });
        $this->forgetActors();
        $this->audit->log('user', "Cancelled a planned change of position for {$planned->user?->username}", $actor, 'User', $planned->user_id, [
            'position_id' => $planned->position_id, 'was_to_start' => $planned->starts_at?->toDateString(), 'reason' => $reason,
        ]);
    }

    /**
     * The account is being switched off or removed, so every post it holds,
     * acts in or is due to take becomes free.
     *
     * @return list<string> titles of the substantive posts that ended
     */
    public function endAll(User $user, ?User $actor, string $reason): array
    {
        $ended = DB::transaction(function () use ($user, $actor, $reason) {
            $locked = User::withTrashed()->lockForUpdate()->findOrFail($user->id);
            $this->plannedFor($locked)->each(fn (UserPosition $planned) => $this->withdraw($planned));
            $held = UserPosition::query()->where('user_id', $locked->id)->where('active', true)
                ->where(fn ($end) => $end->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
                ->with('position')->get();
            $role = $locked->permissionRole();
            foreach ($held as $appointment) {
                $this->close($appointment, now(), false);
                if ($appointment->is_primary) {
                    $this->record($locked, $actor, now(), $reason, $appointment->position_id, null, $role, $role, $locked->title, $locked->title);
                }
            }

            return $held;
        });
        if ($ended->isEmpty()) {
            return [];
        }
        $this->forgetActors();
        $this->audit->log('user', "Ended every appointment of {$user->username}", $actor, 'User', $user->id, [
            'position_ids' => $ended->pluck('position_id')->all(), 'reason' => $reason,
        ]);

        return $ended->where('is_primary', true)->map(fn (UserPosition $appointment) => $appointment->position?->title)->filter()->values()->all();
    }

    /** Bring planned changes into effect on their day. Returns how many were applied. */
    public function applyDue(): int
    {
        $applied = 0;
        $due = UserPosition::query()->where('awaiting_start', true)->where('active', true)->where('starts_at', '<=', now())->orderBy('starts_at')->pluck('id');
        foreach ($due as $id) {
            $user = DB::transaction(function () use ($id) {
                $planned = UserPosition::query()->where('awaiting_start', true)->where('active', true)
                    ->with(['position.role', 'position.organizationalUnit'])->lockForUpdate()->find($id);
                $user = $planned === null ? null : User::query()->lockForUpdate()->find($planned->user_id);
                if ($user === null || $planned->position?->role === null) {
                    return null;
                }
                $further = $this->further($user, $planned->position);
                foreach ($this->open($user)->merge($further) as $earlier) {
                    $this->close($earlier, $planned->starts_at->copy()->subSecond(), false);
                }
                $planned->update(['awaiting_start' => false]);
                $this->copyToAccount($user, $planned->position, $this->roleFor($user, $planned->position), $planned->supervisor_user_id);
                $this->placement->synchronizeSecretaryAttachment($user, $planned->position->organizationalUnit, null);

                return $user;
            });
            if ($user !== null) {
                $applied++;
                $this->audit->log('user', "Brought a planned change of position into effect for {$user->username}", null, 'User', $user->id, ['user_position_id' => $id]);
            }
        }
        if ($applied > 0) {
            $this->forgetActors();
        }

        return $applied;
    }

    /** The post itself was edited: bring the accounts of its holders into line. */
    public function refreshHolders(Position $position, ?User $actor, string $reason): void
    {
        $position->refresh()->load(['role', 'organizationalUnit']);
        DB::transaction(function () use ($position, $actor, $reason) {
            $holders = UserPosition::query()->current()->where('position_id', $position->id)->where('is_primary', true)->where('awaiting_start', false)->get();
            foreach ($holders as $appointment) {
                $user = User::query()->lockForUpdate()->find($appointment->user_id);
                if ($user === null) {
                    continue;
                }
                [$oldRole, $oldTitle] = [$user->permissionRole(), $user->title];
                $role = $this->roleFor($user, $position);
                $this->copyToAccount($user, $position, $role, $user->supervisor_user_id);
                $this->placement->synchronizeSecretaryAttachment($user, $position->organizationalUnit, $actor);
                if ($oldRole?->id !== $role->id || $oldTitle !== $position->officialTitle()) {
                    $this->record($user, $actor, now(), $reason, $position->id, $position->id, $oldRole, $role, $oldTitle, $position->officialTitle());
                }
            }
        });
        $this->forgetActors();
    }

    /** The system role the officer will have in this post. */
    public function roleFor(User $user, Position $position, ?Role $chosen = null): Role
    {
        $administrator = $chosen === null
            ? $user->role === SystemRole::Sysadmin
            : $chosen->name === SystemRole::Sysadmin->value;

        return $administrator ? ($chosen ?? $user->permissionRole() ?? $position->role) : $position->role;
    }

    /** @return Collection<int, UserPosition> changes that have not started yet */
    public function plannedFor(User $user): Collection
    {
        return UserPosition::query()->where('user_id', $user->id)->where('awaiting_start', true)->where('active', true)->orderBy('starts_at')->get();
    }

    private function assertAssignable(Position $position): void
    {
        $position->loadMissing(['role', 'organizationalUnit']);
        if ($position->role === null || ! $position->role->is_active || SystemRole::tryFrom((string) $position->role->name) === null) {
            throw ValidationException::withMessages([
                'position_id' => 'This position must be linked to an active system role before it can be assigned.',
            ]);
        }
        if (! $position->active || $position->merged_into_position_id !== null) {
            throw ValidationException::withMessages(['position_id' => 'This position is no longer in use.']);
        }
    }

    /** @return Collection<int, UserPosition> the user's own posts that have neither ended nor are still to start */
    private function open(User $user): Collection
    {
        return UserPosition::query()->where('user_id', $user->id)->where('is_primary', true)->where('active', true)->where('awaiting_start', false)
            ->where(fn ($end) => $end->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
            ->with('position')->orderBy('id')->get();
    }

    /** @return Collection<int, UserPosition> this post, where the user holds it or is due to hold it beside their main one */
    private function further(User $user, Position $position): Collection
    {
        return UserPosition::query()->where('user_id', $user->id)->where('position_id', $position->id)->where('is_primary', false)->where('is_acting', false)->where('active', true)
            ->where(fn ($end) => $end->whereNull('ends_at')->orWhere('ends_at', '>=', now()))->with('position')->get();
    }

    /** Set the end date, never before the start. A post still held until then stays active. */
    private function close(UserPosition $appointment, CarbonInterface $at, bool $stillHeld): void
    {
        $appointment->update([
            'active' => $stillHeld,
            'ends_at' => $appointment->starts_at?->greaterThan($at) ? $appointment->starts_at : $at,
        ]);
    }

    /** Take back a planned change, and the end date it put on the present post. */
    private function withdraw(UserPosition $planned): void
    {
        UserPosition::query()->where('user_id', $planned->user_id)->where('is_acting', false)->where('active', true)->where('awaiting_start', false)
            ->where(fn ($held) => $held->where('is_primary', true)->orWhere('position_id', $planned->position_id))
            ->where('ends_at', $planned->starts_at?->copy()->subSecond())->get()
            ->each(fn (UserPosition $present) => $present->update(['ends_at' => null]));
        // Ending when it was to begin marks an appointment that was never held.
        $planned->update(['active' => false, 'awaiting_start' => false, 'ends_at' => $planned->starts_at]);
    }

    /** A person may return to a post on a date they already have a record for; both records are kept. */
    private function freeStart(User $user, Position $position, Carbon $start): Carbon
    {
        $start = $start->copy()->startOfSecond();
        while (UserPosition::query()->where('user_id', $user->id)->where('position_id', $position->id)->where('starts_at', $start)->exists()) {
            $start->addSecond();
        }

        return $start;
    }

    private function supervisorFor(Position $position, User $user): ?int
    {
        $above = $position->supervisorPosition;

        return $above === null ? null : $this->directory->holders($above)->firstWhere('user_id', '!=', $user->id)?->user_id;
    }

    private function copyToAccount(User $user, Position $position, Role $role, ?int $supervisorId): void
    {
        $unit = $position->organizationalUnit;
        // An administrator may hold a custom role, so the account's own role decides too.
        $administrator = $role->name === SystemRole::Sysadmin->value || (SystemRole::tryFrom($role->name) === null && $user->role === SystemRole::Sysadmin);
        $superAdmin = $administrator && $user->roles()->where('name', 'super_admin')->exists();
        $user->forceFill([
            'title' => $position->officialTitle(),
            'role' => $administrator ? SystemRole::Sysadmin->value : $position->role->name,
            'department_id' => $unit?->department_id,
            'division_id' => $unit?->division_id,
            'organizational_unit_id' => $unit?->id,
            'supervisor_user_id' => $supervisorId,
        ])->save();
        $user->syncRoles($superAdmin ? [$role, 'super_admin'] : [$role]);
        $user->unsetRelation('roles');
        $user->unsetRelation('currentPositionAssignment');
    }

    private function record(User $user, ?User $actor, CarbonInterface $effective, ?string $reason, ?int $from, ?int $to, ?Role $oldRole, ?Role $newRole, ?string $oldTitle, ?string $newTitle): void
    {
        UserPositionChange::create([
            'user_id' => $user->id,
            'previous_position_id' => $from,
            'new_position_id' => $to,
            'previous_role_id' => $oldRole?->id,
            'new_role_id' => $newRole?->id,
            'previous_title' => $oldTitle,
            'new_title' => $newTitle,
            'effective_date' => $effective->toDateString(),
            'changed_at' => now(),
            'changed_by_user_id' => $actor?->id,
            'reason' => $reason,
        ]);
    }

    private function forgetActors(): void
    {
        app(MemoActorResolver::class)->flush();
    }
}
