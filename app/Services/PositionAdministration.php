<?php

namespace App\Services;

use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoStatus;
use App\Enums\Role as SystemRole;
use App\Models\AnnotationTitle;
use App\Models\EMemo\MemoCategory;
use App\Models\EMemo\MemoGateway;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\RecipientAlias;
use App\Models\Role;
use App\Models\User;
use App\Models\UserPosition;
use App\Services\EMemo\MemoActorResolver;
use App\Services\Mail\MailRecordLabels;
use App\Services\Mail\SharedTitleDirectory;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Everything an administrator can do to a post: create, edit, switch off,
 * merge, and appoint to it. Nothing is deleted.
 *
 * A change that is allowed but needs a second look is refused once with a
 * `confirm` error that says why, and goes through when `$confirmed` is true.
 */
class PositionAdministration
{
    /** Grades as the approved structure uses them. */
    public const LEVELS = [
        10 => 'Permanent Secretary',
        20 => 'Director or Commissioner',
        30 => 'Assistant Commissioner',
        40 => 'Principal officer',
        50 => 'Senior officer',
        60 => 'Officer',
        80 => 'Support staff',
    ];

    public function __construct(
        private AuditLogger $audit,
        private PositionDirectory $directory,
        private UserPositionService $appointments,
        private StaffOrganizationalPlacementService $placement,
        private AdministratorAccessService $administrators,
        private SharedTitleDirectory $titles,
        private MailRecordLabels $mailLabels,
    ) {}

    /** @param array<string, mixed> $data */
    public function create(array $data, User $actor, bool $confirmed = false): Position
    {
        $position = new Position([...$data, 'active' => true, 'workflow_capabilities' => $this->capabilities((int) $data['hierarchy_level'])]);
        $this->check($position, $confirmed);

        DB::transaction(function () use ($position, $actor) {
            $position->save();
            $this->syncMailWords($position, null, null, $actor);
        });
        $this->audit->log('settings', "Created position {$position->title}", $actor, 'Position', $position->id, ['after' => $this->recorded($position)]);

        return $position;
    }

    /** @param array<string, mixed> $data */
    public function update(Position $position, array $data, ?User $actor, bool $confirmed = false): void
    {
        $this->refuseMerged($position);
        $before = $this->recorded($position);
        [$oldTitle, $oldAbbreviation] = [$position->title, $position->abbreviation];
        $position->fill($data);
        if (! $position->isDirty()) {
            return;
        }
        if ($position->isDirty(['title', 'official_title', 'abbreviation'])) {
            $this->refuseUntilLettersAreStored();
        }
        $this->check($position, $confirmed);
        $affectsHolders = $position->isDirty(['title', 'official_title', 'organizational_unit_id', 'role_id']);

        DB::transaction(function () use ($position, $actor, $oldTitle, $oldAbbreviation, $affectsHolders) {
            $position->save();
            $this->syncMailWords($position, $oldTitle, $oldAbbreviation, $actor);
            if ($affectsHolders) {
                $this->appointments->refreshHolders($position, $actor, 'The position was edited');
            }
        });
        app(MemoActorResolver::class)->flush();
        $this->audit->log('settings', "Updated position {$position->title}", $actor, 'Position', $position->id, ['before' => $before, 'after' => $this->recorded($position->refresh())]);
    }

    public function toggle(Position $position, User $actor): void
    {
        $this->refuseMerged($position);
        if ($position->active) {
            $blockers = $this->blockers($position);
            if ($blockers !== []) {
                throw ValidationException::withMessages(['position' => 'This position cannot be deactivated yet. '.implode(' ', $blockers)]);
            }
        }
        $position->update(['active' => ! $position->active]);
        app(MemoActorResolver::class)->flush();
        $this->audit->log('settings', ($position->active ? 'Activated' : 'Deactivated')." position {$position->title}", $actor, 'Position', $position->id);
    }

    /** Appoint or transfer an officer to the post, now or on a later date. */
    public function assign(Position $position, User $officer, User $actor, CarbonInterface|string $on, ?string $reason, bool $confirmed = false): UserPosition
    {
        $position->loadMissing(['role', 'organizationalUnit.department']);
        if ($officer->trashed() || ! $officer->active) {
            throw ValidationException::withMessages(['user_id' => 'That account is not active.']);
        }
        $on = Carbon::parse($on)->startOfDay();
        $current = $officer->currentPositionAssignment()->first();
        if ($current?->position_id === $position->id) {
            throw ValidationException::withMessages(['user_id' => "{$officer->full_name} already holds this post."]);
        }
        if ($current?->starts_at !== null && $on->lessThan($current->starts_at->copy()->startOfDay())) {
            throw ValidationException::withMessages(['effective_date' => "{$officer->full_name} took their present post on {$current->starts_at->format('d/m/Y')}. Choose that day or later."]);
        }
        $administrator = $officer->role === SystemRole::Sysadmin;
        $this->administrators->assertMayChange($actor, $officer, $administrator || $position->role?->name === SystemRole::Sysadmin->value, $position->organizationalUnit);
        if ($position->role !== null) {
            $this->placement->assertAssignable($position->role, $position->organizationalUnit);
        }

        $warnings = [...$this->accessChanges($officer, $position), ...$this->fullPost($position, $officer, $on)];
        foreach ($this->appointments->plannedFor($officer) as $planned) {
            $warnings[] = "This replaces their planned move to {$planned->position?->title} on {$planned->starts_at?->format('d/m/Y')}.";
        }
        $this->confirm($warnings, $confirmed);

        return $this->appointments->change($officer, $position, $actor, ['effective_date' => $on, 'reason' => $reason]);
    }

    /** Give an officer this post as well as the one they hold. Their title, office and system access stay as they are. */
    public function assignFurther(Position $position, User $officer, User $actor, CarbonInterface|string $on, ?string $reason, bool $confirmed = false): UserPosition
    {
        $position->loadMissing('organizationalUnit.department');
        if ($officer->trashed() || ! $officer->active) {
            throw ValidationException::withMessages(['user_id' => 'That account is not active.']);
        }
        $on = Carbon::parse($on)->startOfDay();
        $warnings = $this->fullPost($position, $officer, $on);
        $department = $position->organizationalUnit?->department;
        // DepartmentAccessService gives these accounts the departments of every post they hold.
        $byPost = $officer->organizational_unit_id === null || $officer->role === SystemRole::Secretary;
        if ($department !== null && $byPost && ! in_array($department->id, app(DepartmentAccessService::class)->currentDepartmentIds($officer), true)) {
            $warnings[] = "{$officer->full_name} will also have access to the records of {$department->name}.";
        }
        $this->confirm($warnings, $confirmed);

        return $this->appointments->add($officer, $position, $actor, $on, $reason);
    }

    /** The user forms cannot ask for confirmation, so they never add a holder to a post that is full. */
    public function refuseFullPost(Position $position, ?User $officer, CarbonInterface|string|null $on = null): void
    {
        $on = Carbon::parse($on ?? now());
        $others = $this->directory->holders($position, $on->isFuture() ? $on : now())->where('user_id', '!=', $officer?->id);
        if ($position->capacity !== null && $others->count() >= $position->capacity) {
            throw ValidationException::withMessages(['position_id' => "This post is held by {$others->pluck('user.full_name')->implode(', ')}. End that appointment in Positions & Titles first."]);
        }
    }

    /**
     * Fold a duplicate into the post that stays. Its row is kept, switched
     * off, so old memos still name it; whoever holds the surviving post can
     * open them and receives what was waiting on it.
     */
    public function merge(Position $from, Position $into, User $actor, string $reason, bool $confirmed = false): void
    {
        $this->refuseMerged($from);
        if ($from->is($into) || ! $into->active || $into->merged_into_position_id !== null) {
            throw ValidationException::withMessages(['into_position_id' => 'Choose another position that is in use.']);
        }
        $this->refuseUntilLettersAreStored();
        if (MemoGateway::query()->where('principal_position_id', $from->id)->exists()) {
            throw ValidationException::withMessages(['into_position_id' => 'Memos to this post pass through a registry. Merge the other post into this one instead.']);
        }
        $open = $this->openAppointments($from)->with('user')->get();
        $moving = $open->where('is_primary', true)->where('awaiting_start', false)->filter(fn (UserPosition $row) => $row->user !== null);
        foreach ($moving as $row) {
            if ($this->appointments->plannedFor($row->user)->isNotEmpty()) {
                throw ValidationException::withMessages(['into_position_id' => "{$row->user->full_name} is due to move to another post. Cancel that move or wait until it has taken effect."]);
            }
        }
        $acting = $open->where('is_acting', true)->where('is_primary', false);
        $further = $open->where('is_acting', false)->where('is_primary', false);
        if ($acting->isNotEmpty() && $this->openAppointments($into)->where('is_acting', true)->exists()) {
            throw ValidationException::withMessages(['into_position_id' => 'Both posts have an acting officer. End one of the acting appointments first.']);
        }

        $warnings = $moving->flatMap(fn (UserPosition $row) => $this->accessChanges($row->user, $into->loadMissing(['role', 'organizationalUnit'])))->all();
        $holders = $this->directory->holders($into)->pluck('user.full_name')->merge($moving->pluck('user.full_name'))->unique();
        if ($into->capacity !== null && $holders->count() > $into->capacity) {
            $warnings[] = "The post is meant for {$into->capacity} and would be held by {$holders->implode(', ')}.";
        }
        $this->confirm($warnings, $confirmed);

        DB::transaction(function () use ($from, $into, $actor, $reason, $open, $moving, $acting, $further) {
            $this->moveReportingLines($from, $into);
            foreach ($moving as $row) {
                $this->appointments->change($row->user, $into, $actor, [
                    'supervisor_user_id' => $row->user->supervisor_user_id,
                    'ends_at' => $row->ends_at,
                    'reason' => "Merged with {$from->title}. {$reason}",
                ]);
            }
            // Appointments that have not started, and acting ones, simply point at the post that stays.
            $open->where('awaiting_start', true)->merge($acting)->each(fn (UserPosition $row) => $row->update(['position_id' => $into->id]));

            // Someone who already holds the post that stays does not hold it a second time.
            foreach ($further as $row) {
                $this->openAppointments($into)->where('user_id', $row->user_id)->where('is_acting', false)->exists()
                    ? $this->appointments->end($row, $actor, null, "Merged with {$into->title}. {$reason}")
                    : $row->update(['position_id' => $into->id]);
            }

            $abbreviation = $from->abbreviation;
            $this->moveSearchWords($from, $into, $actor);
            MemoCategory::query()->where('funds_check_position_id', $from->id)->update(['funds_check_position_id' => $into->id]);
            MemoCategory::query()->whereNotNull('extra_thru_position_ids')->get()->each(function (MemoCategory $category) use ($from, $into) {
                $stops = array_map(fn ($id) => (int) $id === $from->id ? $into->id : (int) $id, $category->extra_thru_position_ids ?? []);
                $category->update(['extra_thru_position_ids' => array_values(array_unique($stops))]);
            });
            DB::table('memo_templates')->where('owner_position_id', $from->id)->update(['owner_position_id' => $into->id]);
            AnnotationTitle::query()->where('position_id', $from->id)->update(['position_id' => $into->id]);
            Position::withTrashed()->where('merged_into_position_id', $from->id)->update(['merged_into_position_id' => $into->id]);
            $from->update(['active' => false, 'is_head' => false, 'merged_into_position_id' => $into->id]);
            if ($into->abbreviation === null && $abbreviation !== null) {
                $into->update(['abbreviation' => $abbreviation]);
            }
        });
        app(MemoActorResolver::class)->flush();
        $this->audit->log('settings', "Merged position {$from->title} into {$into->title}", $actor, 'Position', $from->id, [
            'into_position_id' => $into->id, 'moved_user_ids' => $moving->pluck('user_id')->values()->all(), 'reason' => $reason,
        ]);
    }

    /** @return list<string> why the post cannot be switched off yet */
    public function blockers(Position $position): array
    {
        $blockers = [];
        $names = $this->openAppointments($position)->with('user')->get()->pluck('user.full_name')->filter()->unique();
        if ($names->isNotEmpty()) {
            $blockers[] = "Held by or due to {$names->implode(', ')}: end or move the appointment.";
        }
        $reports = Position::query()->where('active', true)->where('supervisor_position_id', $position->id)->count();
        if ($reports > 0) {
            $blockers[] = "{$reports} position(s) report to it: give them another supervisor.";
        }
        $memos = $this->openMemos($position);
        if ($memos > 0) {
            $blockers[] = "{$memos} open memo(s) still need this post: close or re-address them, or merge the post.";
        }
        $category = MemoCategory::query()->get()->contains(fn (MemoCategory $category) => $category->funds_check_position_id === $position->id
            || in_array($position->id, array_map('intval', $category->extra_thru_position_ids ?? []), true));
        if ($category || MemoGateway::query()->where('principal_position_id', $position->id)->where('active', true)->exists()) {
            $blockers[] = 'The e-Memo settings send memos through it: change those first.';
        }

        return $blockers;
    }

    /** Memos under way that came from the post or have still to pass it. */
    public function openMemos(Position $position): int
    {
        $ids = $this->directory->withMerged([$position->id]);

        return DB::table('memos')->whereIn('status', MemoStatus::openValues())
            ->where(fn ($memo) => $memo->whereIn('origin_position_id', $ids)
                ->orWhereExists(fn ($party) => $party->from('memo_parties')->whereColumn('memo_parties.memo_id', 'memos.id')
                    ->whereIn('memo_parties.position_id', $ids)
                    ->whereIn('memo_parties.state', [MemoPartyState::Pending->value, MemoPartyState::Current->value])))
            ->count();
    }

    /** @return Builder<UserPosition> appointments of any kind that have not ended */
    public function openAppointments(Position $position): Builder
    {
        return UserPosition::query()->where('position_id', $position->id)->where('active', true)
            ->where(fn (Builder $end) => $end->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
            ->whereHas('user', fn ($user) => $user->where('active', true))->orderBy('starts_at');
    }

    private function check(Position $position, bool $confirmed): void
    {
        $unit = OrganizationalUnit::query()->find($position->organizational_unit_id);
        if ($position->isDirty(['title', 'organizational_unit_id'])) {
            $twin = Position::query()->where('organizational_unit_id', $position->organizational_unit_id)->where('active', true)->whereKeyNot($position->id ?? 0)->get()
                ->first(fn (Position $other) => PositionAudit::normalize($other->title) === PositionAudit::normalize($position->title));
            if ($twin !== null) {
                throw ValidationException::withMessages(['title' => "{$unit?->name} already has the post “{$twin->title}”."]);
            }
        }
        if ($position->is_head && $position->isDirty(['is_head', 'organizational_unit_id'])) {
            $head = Position::query()->where('organizational_unit_id', $position->organizational_unit_id)->where('active', true)->where('is_head', true)->whereKeyNot($position->id ?? 0)->first();
            if ($head !== null) {
                throw ValidationException::withMessages(['is_head' => "“{$head->title}” is already marked as the head of {$unit?->name}."]);
            }
        }
        if ($position->isDirty('supervisor_position_id') && $this->reportsToItself($position)) {
            throw ValidationException::withMessages(['supervisor_position_id' => 'That post reports, directly or through others, to this one.']);
        }

        $warnings = [];
        if (filled($position->abbreviation) && $position->isDirty('abbreviation')) {
            $clash = Position::query()->where('active', true)->whereNotNull('abbreviation')->whereKeyNot($position->id ?? 0)->get()
                ->first(fn (Position $other) => RecipientAlias::normalize($other->abbreviation) === RecipientAlias::normalize($position->abbreviation)
                    && PositionAudit::grade($other->title) !== PositionAudit::grade($position->title));
            if ($clash !== null) {
                $warnings[] = "{$position->abbreviation} is already the abbreviation of a different grade: “{$clash->title}”. People may address the wrong one.";
            }
        }
        $holders = $position->exists ? $this->directory->holders($position) : collect();
        if ($holders->isNotEmpty()) {
            $names = $holders->pluck('user.full_name')->implode(', ');
            if ($position->isDirty('role_id')) {
                $from = Role::query()->find($position->getOriginal('role_id'));
                $warnings[] = "System access of {$names} changes from {$from?->label()} to ".Role::query()->find($position->role_id)?->label().'.';
            }
            if ($position->isDirty('organizational_unit_id')) {
                $warnings[] = "{$names} will move to {$unit?->name} and see that office’s work.";
            }
            if ($position->capacity !== null && $position->isDirty('capacity') && $holders->count() > $position->capacity) {
                $warnings[] = "The post already has {$holders->count()} holders: {$names}.";
            }
        }
        $this->confirm($warnings, $confirmed);
    }

    /** @return list<string> */
    private function accessChanges(User $officer, Position $position): array
    {
        $changes = [];
        $role = $this->appointments->roleFor($officer, $position);
        if ($officer->roleName() !== $role->name) {
            $changes[] = "System access of {$officer->full_name} changes from {$officer->roleLabel()} to {$role->label()}.";
        }
        if ($officer->organizational_unit_id !== null && $officer->organizational_unit_id !== $position->organizational_unit_id) {
            $changes[] = "{$officer->full_name} moves from {$officer->organizationalUnit?->name} to {$position->organizationalUnit?->name} and will see that office’s work.";
        }

        return $changes;
    }

    /** @return list<string> */
    private function fullPost(Position $position, User $officer, CarbonInterface $on): array
    {
        $others = $this->directory->holders($position, $on->isFuture() ? $on : now())->where('user_id', '!=', $officer->id);

        return $position->capacity !== null && $others->count() >= $position->capacity
            ? ["This post is meant for {$position->capacity} and is held by {$others->pluck('user.full_name')->implode(', ')}. A memo to the post will go to all of them."]
            : [];
    }

    /** @param list<string> $warnings */
    private function confirm(array $warnings, bool $confirmed): void
    {
        if ($warnings !== [] && ! $confirmed) {
            throw ValidationException::withMessages(['confirm' => implode("\n", $warnings)]);
        }
    }

    private function refuseMerged(Position $position): void
    {
        if ($position->merged_into_position_id !== null) {
            throw ValidationException::withMessages(['position' => 'This position was merged into another and is kept only for old records.']);
        }
    }

    /** Until every old letter has stored its titles, a rename would change how it reads. */
    private function refuseUntilLettersAreStored(): void
    {
        if (! $this->mailLabels->isComplete()) {
            throw ValidationException::withMessages(['position' => 'Titles cannot change yet: old letters have not finished storing the titles they were issued with. Run “php artisan ats:store-mail-labels” on the server first.']);
        }
    }

    private function reportsToItself(Position $position): bool
    {
        $seen = [];
        $next = $position->supervisor_position_id;
        while ($next !== null && ! isset($seen[$next])) {
            if ($next === $position->id) {
                return true;
            }
            $seen[$next] = true;
            $next = Position::query()->whereKey($next)->value('supervisor_position_id');
        }

        return false;
    }

    private function moveReportingLines(Position $from, Position $into): void
    {
        // If the surviving post reports up to the duplicate, that branch moves up a step instead of looping.
        $branch = null;
        $seen = [];
        for ($post = $into; $post !== null && ! isset($seen[$post->id]); $post = $post->supervisorPosition()->first()) {
            $seen[$post->id] = true;
            if ($post->supervisor_position_id === $from->id) {
                $branch = $post->id;
                break;
            }
        }
        if ($branch !== null) {
            Position::query()->whereKey($branch)->update(['supervisor_position_id' => $from->supervisor_position_id]);
        }
        Position::query()->where('supervisor_position_id', $from->id)->update(['supervisor_position_id' => $into->id]);
        $into->refresh();
    }

    private function moveSearchWords(Position $from, Position $into, User $actor): void
    {
        $existing = RecipientAlias::withTrashed()->where('target_type', Position::class)->where('target_id', $into->id)->pluck('normalized_alias')->flip();
        foreach (RecipientAlias::query()->where('target_type', Position::class)->where('target_id', $from->id)->get() as $alias) {
            $alias->update([
                ...($existing->has($alias->normalized_alias) ? ['active' => false] : ['target_id' => $into->id]),
                'updated_by_user_id' => $actor->id,
            ]);
        }
    }

    /**
     * Mail finds and labels a post through its shorthand and shared title, so
     * both follow the post when its title or abbreviation changes.
     */
    private function syncMailWords(Position $position, ?string $oldTitle, ?string $oldAbbreviation, ?User $actor): void
    {
        $words = fn () => RecipientAlias::withTrashed()->where('target_type', Position::class)->where('target_id', $position->id);
        $own = $oldAbbreviation === null ? null : $words()->where('normalized_alias', RecipientAlias::normalize($oldAbbreviation))->first();

        if ($position->abbreviation !== $oldAbbreviation) {
            if ($position->abbreviation === null) {
                $own?->update(['active' => false, 'updated_by_user_id' => $actor?->id]);
                if ($own?->annotation_title_id !== null) {
                    $this->titles->refreshAvailability($own->annotation_title_id, $actor?->id);
                }

                return;
            }
            $alias = $words()->where('normalized_alias', RecipientAlias::normalize($position->abbreviation))->first();
            if ($alias !== null && $own !== null && ! $alias->is($own)) {
                $own->update(['active' => false, 'updated_by_user_id' => $actor?->id]);
            }
            $alias ??= $own ?? new RecipientAlias(['target_type' => Position::class, 'target_id' => $position->id, 'created_by_user_id' => $actor?->id]);
            $alias->fill(['alias' => $position->abbreviation, 'active' => true, 'updated_by_user_id' => $actor?->id]);
            $alias->deleted_at = null;
            // A title used only by this post is renamed below; a shared one is left to the others.
            $title = $this->ownTitle($own?->annotationTitle, $position, $oldAbbreviation);
            $this->renameTitle($title, $position, $oldTitle, $actor);
            $alias->save();
            $alias->unsetRelation('target');
            $this->titles->link($alias);

            return;
        }
        if ($oldTitle !== null && $oldTitle !== $position->title) {
            $this->renameTitle($this->ownTitle($own?->annotationTitle, $position, $oldAbbreviation), $position, $oldTitle, $actor);
        }
    }

    private function ownTitle(?AnnotationTitle $title, Position $position, ?string $oldAbbreviation): ?AnnotationTitle
    {
        if ($title === null || $oldAbbreviation === null || $title->normalized_shorthand !== AnnotationTitle::normalize($oldAbbreviation)) {
            return null;
        }
        $shared = $title->recipientAliases()->where(fn ($other) => $other->where('target_type', '!=', Position::class)->orWhere('target_id', '!=', $position->id))->exists();

        return $shared || ($title->position_id !== null && $title->position_id !== $position->id) ? null : $title;
    }

    private function renameTitle(?AnnotationTitle $title, Position $position, ?string $oldTitle, ?User $actor): void
    {
        if ($title === null) {
            return;
        }
        $free = fn (string $column, string $value) => AnnotationTitle::query()->whereKeyNot($title->id)->where($column, AnnotationTitle::normalize($value))->doesntExist();
        $changes = [];
        if (filled($position->abbreviation) && $free('normalized_shorthand', $position->abbreviation)) {
            $changes['shorthand'] = $position->abbreviation;
        }
        if ($oldTitle !== null && $title->normalized_full_title === AnnotationTitle::normalize($oldTitle) && $free('normalized_full_title', $position->title)) {
            $changes['full_title'] = $position->title;
        }
        if ($changes !== []) {
            $title->update([...$changes, 'updated_by_user_id' => $actor?->id]);
        }
    }

    /** @return list<string> */
    private function capabilities(int $level): array
    {
        return match (true) {
            $level <= 20 => ['assign', 'review', 'approve', 'reject', 'return', 'escalate'],
            $level <= 40 => ['assign', 'review', 'return'],
            default => [],
        };
    }

    /** @return array<string, mixed> */
    private function recorded(Position $position): array
    {
        return $position->only(['title', 'official_title', 'abbreviation', 'organizational_unit_id', 'role_id', 'supervisor_position_id', 'hierarchy_level', 'is_head', 'capacity', 'active']);
    }

    /** @return Collection<int, int> posts with more holders than they are meant to have */
    public function overCapacity(): Collection
    {
        $holders = UserPosition::query()->current()->where('is_acting', false)->whereHas('user', fn ($user) => $user->where('active', true))
            ->selectRaw('position_id, count(distinct user_id) as held')->groupBy('position_id')->pluck('held', 'position_id');

        return Position::query()->where('active', true)->whereNotNull('capacity')->whereIn('id', $holders->filter(fn ($held) => $held > 1)->keys())
            ->pluck('capacity', 'id')->filter(fn ($capacity, $id) => $holders[$id] > $capacity)->keys();
    }
}
