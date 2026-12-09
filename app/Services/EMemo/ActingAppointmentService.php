<?php

namespace App\Services\EMemo;

use App\Enums\Role;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\User;
use App\Models\UserPosition;
use App\Services\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Acting appointments (E7, FR-7.1, FR-7.2, FR-7.5).
 *
 * An acting appointment is an extra, non-primary row on `user_positions`
 * with `is_acting` set and a period. It never touches the officer's own
 * post, role or title. While it is current the acting officer holds the
 * office's inbox and authority, and every action they take is labelled
 * "by X, acting Y". It carries no authority before it starts or after it
 * ends (SEC-05), because offices are always resolved through
 * `UserPosition::current()`.
 */
class ActingAppointmentService
{
    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_ISACS = 'isacs';

    public function __construct(
        private MemoReportingLine $line,
        private MemoOfficeDirectory $offices,
        private AuditLogger $audit,
    ) {}

    /**
     * The supervisor of an office appoints an acting officer to it, as do
     * e-Memo administrators and the system administrator.
     */
    public function mayAppoint(MemoActor $actor, Position $position): bool
    {
        if ($actor->isDelegateSession()) {
            return false;
        }
        if ($this->isAdministrator($actor->user)) {
            return true;
        }
        $supervisor = $this->line->supervisorOf($position);

        return $supervisor !== null && $actor->holds($supervisor->id);
    }

    public function isAdministrator(User $user): bool
    {
        return $user->role === Role::Sysadmin || $user->can('ememo.admin');
    }

    /**
     * @param  array{reason: string, source?: string, external_reference?: string|null}  $details
     */
    public function appoint(Position $position, User $acting, CarbonImmutable $from, CarbonImmutable $to, ?User $by, array $details): UserPosition
    {
        $from = $from->startOfDay();
        $to = $to->endOfDay();
        if ($to->lessThan($from)) {
            throw ValidationException::withMessages(['ends_on' => 'The end date cannot be before the start date.']);
        }
        if (! $position->active) {
            throw ValidationException::withMessages(['position_id' => 'That office is no longer active.']);
        }
        if (! $acting->active || $acting->locked) {
            throw ValidationException::withMessages(['user_id' => 'That officer’s account is not active.']);
        }
        if (UserPosition::query()->where('user_id', $acting->id)->where('position_id', $position->id)->where('is_acting', false)->current()->exists()) {
            throw ValidationException::withMessages(['user_id' => 'That officer already holds this office.']);
        }

        return DB::transaction(function () use ($position, $acting, $from, $to, $by, $details) {
            $overlap = UserPosition::query()->lockForUpdate()
                ->where('position_id', $position->id)
                ->where('is_acting', true)
                ->where('active', true)
                ->where('starts_at', '<=', $to)
                ->where(fn (Builder $end) => $end->whereNull('ends_at')->orWhere('ends_at', '>=', $from))
                ->when(isset($details['external_reference']), fn (Builder $other) => $other->where(fn (Builder $q) => $q
                    ->whereNull('external_reference')->orWhere('external_reference', '!=', $details['external_reference'])))
                ->exists();
            if ($overlap) {
                throw ValidationException::withMessages(['starts_on' => 'Someone is already acting in this office for part of that period.']);
            }

            $substantive = UserPosition::query()->current()->where('position_id', $position->id)->where('is_acting', false)->value('user_id');
            $appointment = UserPosition::query()->create([
                'user_id' => $acting->id,
                'position_id' => $position->id,
                'acting_for_user_id' => $substantive,
                'is_primary' => false,
                'is_acting' => true,
                'starts_at' => $from,
                'ends_at' => $to,
                'active' => true,
            ]);
            $appointment->forceFill([
                'acting_reason' => mb_substr(trim($details['reason']), 0, 255),
                'appointed_by_user_id' => $by?->id,
                'source' => $details['source'] ?? self::SOURCE_MANUAL,
                'external_reference' => $details['external_reference'] ?? null,
            ])->save();

            app(MemoActorResolver::class)->flush();
            $this->audit->log('ememo', "Appointed {$acting->full_name} acting {$this->offices->label($position)}", $by, 'UserPosition', $appointment->id, [
                'from' => $from->toDateString(), 'to' => $to->toDateString(), 'reason' => $details['reason'], 'source' => $details['source'] ?? self::SOURCE_MANUAL,
            ]);

            return $appointment;
        });
    }

    /** End an appointment now; one that has not started yet is cancelled. */
    public function end(UserPosition $appointment, ?User $by): void
    {
        abort_unless($appointment->is_acting, 404);
        $now = now();
        $scheduled = $appointment->starts_at !== null && $appointment->starts_at->greaterThan($now);
        $appointment->forceFill($scheduled ? ['active' => false] : ['ends_at' => $now->copy()->subSecond()])->save();
        app(MemoActorResolver::class)->flush();
        $this->audit->log('ememo', ($scheduled ? 'Cancelled' : 'Ended').' an acting appointment', $by, 'UserPosition', $appointment->id, [
            'office' => $appointment->position_id, 'officer' => $appointment->user_id,
        ]);
    }

    /** Live, Scheduled or Ended. */
    public function state(UserPosition $appointment): string
    {
        $now = now();

        return match (true) {
            ! $appointment->active || ($appointment->ends_at !== null && $appointment->ends_at->lessThan($now)) => 'ended',
            $appointment->starts_at !== null && $appointment->starts_at->greaterThan($now) => 'scheduled',
            default => 'live',
        };
    }

    /**
     * Appointments the actor may see: for offices they hold, act in or
     * supervise, and their own; administrators see them all.
     *
     * @return Collection<int, UserPosition>
     */
    public function visibleTo(MemoActor $actor, int $limit = 200): Collection
    {
        $query = UserPosition::query()->where('is_acting', true)
            ->with(['position.organizationalUnit', 'user', 'actingFor', 'appointedBy'])
            ->orderByDesc('starts_at')->limit($limit);

        if (! $this->isAdministrator($actor->user)) {
            $held = $actor->positionIds() ?: [0];
            $supervised = $this->supervisedIds($actor->positionIds()) ?: [0];
            $query->where(fn (Builder $mine) => $mine
                ->whereIn('position_id', $held)
                ->orWhereIn('position_id', $supervised)
                ->orWhere('user_id', $actor->user->id)
                ->orWhere('appointed_by_user_id', $actor->user->id));
        }

        return $query->get();
    }

    /**
     * Offices the actor may appoint an acting officer to: those reporting
     * to an office they hold; administrators may choose any office.
     *
     * @return list<array{value: int, label: string}>
     */
    public function appointableOffices(MemoActor $actor): array
    {
        if ($actor->isDelegateSession()) {
            return [];
        }
        $query = Position::query()->where('active', true)->orderBy('hierarchy_level')->orderBy('title');
        if (! $this->isAdministrator($actor->user)) {
            $query->whereIn('id', $this->supervisedIds($actor->substantivePositionIds) ?: [0]);
        } else {
            $query->limit(500);
        }
        $positions = $query->get();
        $labels = $this->offices->labelsFor($positions);

        return $positions->filter(fn (Position $position) => $this->mayAppoint($actor, $position))
            ->map(fn (Position $position) => ['value' => $position->id, 'label' => $labels[$position->id] ?? $position->title])
            ->values()->all();
    }

    /**
     * Offices whose supervisor on the reporting line is one of these offices,
     * whether the line is explicit or comes from the unit tree.
     *
     * @param  list<int>  $held
     * @return list<int>
     */
    public function supervisedIds(array $held): array
    {
        if ($held === []) {
            return [];
        }
        $units = Position::query()->whereIn('id', $held)->pluck('organizational_unit_id')->filter()->unique()->all();
        $childUnits = OrganizationalUnit::query()->whereIn('parent_id', $units ?: [0])->pluck('id')->all();

        return Position::query()->where('active', true)->whereNotIn('id', $held)
            ->where(fn (Builder $near) => $near->whereIn('supervisor_position_id', $held)
                ->orWhereIn('organizational_unit_id', [...$units, ...$childUnits] ?: [0]))
            ->get()
            ->filter(fn (Position $position) => in_array($this->line->supervisorOf($position)?->id, $held, true))
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /**
     * ISACS seam (FR-7.5): appointments read from the HR system are created
     * or updated by their external reference. Each row: external_reference,
     * position_id, user_id, starts_on, ends_on, reason. Returns how many rows
     * were applied; rows naming unknown offices or officers are skipped.
     *
     * @param  iterable<array<string, mixed>>  $rows
     */
    public function importFromIsacs(iterable $rows): int
    {
        $applied = 0;
        foreach ($rows as $row) {
            $reference = trim((string) ($row['external_reference'] ?? ''));
            $position = Position::query()->find($row['position_id'] ?? null);
            $user = User::query()->find($row['user_id'] ?? null);
            if ($reference === '' || $position === null || $user === null) {
                continue;
            }
            $from = CarbonImmutable::parse((string) $row['starts_on'], config('ememo.timezone'));
            $to = CarbonImmutable::parse((string) $row['ends_on'], config('ememo.timezone'));
            $existing = UserPosition::query()->where('source', self::SOURCE_ISACS)->where('external_reference', $reference)->first();
            if ($existing !== null) {
                if ($existing->user_id === $user->id && $existing->position_id === $position->id) {
                    $existing->forceFill(['starts_at' => $from->startOfDay(), 'ends_at' => $to->endOfDay(), 'acting_reason' => $row['reason'] ?? $existing->acting_reason])->save();
                    $applied++;

                    continue;
                }
                $existing->forceFill(['active' => false])->save();
            }
            try {
                $this->appoint($position, $user, $from, $to, null, [
                    'reason' => (string) ($row['reason'] ?? 'Acting appointment from ISACS'),
                    'source' => self::SOURCE_ISACS,
                    'external_reference' => $reference,
                ]);
                $applied++;
            } catch (ValidationException) {
                // A conflicting or invalid row is left for a person to resolve.
            }
        }

        return $applied;
    }
}
