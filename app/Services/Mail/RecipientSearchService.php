<?php

namespace App\Services\Mail;

use App\Enums\OrganizationalUnitType;
use App\Enums\Role;
use App\Models\AnnotationTitle;
use App\Models\Department;
use App\Models\Division;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\RecipientAlias;
use App\Models\User;
use App\Services\DepartmentAccessService;
use App\Services\SecretaryAuthorityService;
use App\Services\Tasks\AssignmentTargetService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class RecipientSearchService
{
    /** @var array<int, string|null> */
    private array $titleShorthandCache = [];

    private ?Collection $sharedTitles = null;

    private function sharedTitles(): Collection
    {
        return $this->sharedTitles ??= AnnotationTitle::where('active', true)->get()->keyBy('normalized_full_title');
    }

    public function __construct(
        private SecretaryAuthorityService $secretaryAuthority,
        private DepartmentAccessService $departments,
        private AssignmentTargetService $targets,
    ) {}

    /**
     * @return Builder<User>
     */
    public function assignableUsers(User $actor): Builder
    {
        if ($actor->role === Role::Secretary && ! $this->secretaryAuthority->allows($actor, 'mail.assign')) {
            return $this->targets->eligibleUsers()->whereRaw('1 = 0');
        }

        $query = $this->targets->eligibleUsers();
        if (! $this->departments->scopesMail($actor)) {
            return $query;
        }

        $departmentIds = $this->departments->currentDepartmentIds($actor);
        if ($departmentIds === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $scope) use ($departmentIds) {
            $scope->whereIn('department_id', $departmentIds)
                ->orWhereHas(
                    'currentPositionAssignment.position.organizationalUnit',
                    fn (Builder $unit) => $unit->whereIn('department_id', $departmentIds),
                );
        });
    }

    public function isAssignable(User $actor, User $recipient): bool
    {
        return $this->assignableUsers($actor)->whereKey($recipient->id)->exists();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function search(User $actor, string $term, int $limit = 50, bool $assignmentScoped = true, ?Builder $eligibleUsers = null, bool $includeGroups = true): array
    {
        $term = trim($term);
        $normalized = RecipientAlias::normalize($term);

        if (mb_strlen($term) < 2 || mb_strlen($normalized) < 2) {
            return [];
        }

        $tokens = collect(preg_split('/[^a-z0-9]+/', Str::lower(Str::ascii($term))) ?: [])
            ->filter(fn (string $token) => mb_strlen($token) >= 2)
            ->unique()
            ->values();

        $aliases = RecipientAlias::query()
            ->available()
            ->where(fn (Builder $aliases) => $aliases
                ->where('normalized_alias', 'like', '%'.$this->escapeLike($normalized).'%')
                ->orWhereHas('annotationTitle', fn (Builder $title) => $title
                    ->where('normalized_shorthand', 'like', '%'.$this->escapeLike($normalized).'%')
                    ->orWhere('normalized_full_title', 'like', '%'.$this->escapeLike($normalized).'%')))
            ->orderByRaw('normalized_alias = ? desc', [$normalized])
            ->orderByRaw('LENGTH(normalized_alias)')
            ->limit(30)
            ->get();

        $exactAliasMatch = $aliases->contains(fn (RecipientAlias $alias) => $alias->normalized_alias === $normalized);
        if ($exactAliasMatch) {
            $aliases = $aliases->where('normalized_alias', $normalized)->values();
        }

        $targets = $this->aliasTargets($aliases);
        $titleMatches = $this->sharedTitles()->where('normalized_shorthand', $normalized)->pluck('full_title')->all();
        $users = ($eligibleUsers ?? ($assignmentScoped ? $this->assignableUsers($actor) : $this->targets->eligibleUsers()))
            ->with([
                'organizationalUnit.department', 'organizationalUnit.division',
                'department:id,name,code,head_user_id,organizational_unit_id',
                'division:id,name,code',
                'currentPositionAssignment.position:id,organizational_unit_id,title,official_title,abbreviation',
                'currentPositionAssignment.position.organizationalUnit:id,department_id,division_id,type,name,code',
                'currentPositionAssignment.position.organizationalUnit.department:id,name,code,head_user_id,organizational_unit_id',
                'currentPositionAssignment.position.organizationalUnit.division:id,name,code',
            ])
            ->where(function (Builder $matches) use ($tokens, $targets, $exactAliasMatch, $titleMatches) {
                if ($tokens->isNotEmpty() && ! $exactAliasMatch) {
                    $matches->where(function (Builder $direct) use ($tokens) {
                        foreach ($tokens as $token) {
                            $like = '%'.$this->escapeLike($token).'%';
                            $direct->where(function (Builder $part) use ($like) {
                                $part->where('full_name', 'like', $like)
                                    ->orWhere('username', 'like', $like)
                                    ->orWhere('employee_number', 'like', $like)
                                    ->orWhere('title', 'like', $like)
                                    ->orWhereHas('department', fn (Builder $department) => $department
                                        ->where('name', 'like', $like)->orWhere('code', 'like', $like))
                                    ->orWhereHas('division', fn (Builder $division) => $division
                                        ->where('name', 'like', $like)->orWhere('code', 'like', $like))
                                    ->orWhereHas('currentPositionAssignment.position', fn (Builder $position) => $position
                                        ->where('title', 'like', $like)
                                        ->orWhereHas('organizationalUnit', fn (Builder $unit) => $unit
                                            ->where('name', 'like', $like)
                                            ->orWhere('code', 'like', $like)
                                            ->orWhereHas('division', fn (Builder $division) => $division
                                                ->where('name', 'like', $like)->orWhere('code', 'like', $like))));
                            });
                        }
                    });
                }

                $method = $tokens->isNotEmpty() && ! $exactAliasMatch ? 'orWhere' : 'where';
                $matches->{$method}(function (Builder $aliasQuery) use ($targets) {
                    $aliasQuery->when($targets[User::class] !== [], fn (Builder $query) => $query->orWhereIn('users.id', $targets[User::class]))
                        ->when($targets[Department::class] !== [], fn (Builder $query) => $query->orWhereIn('department_id', $targets[Department::class]))
                        ->when($targets[Division::class] !== [], fn (Builder $query) => $query
                            ->orWhereIn('division_id', $targets[Division::class])
                            ->orWhereHas('currentPositionAssignment.position.organizationalUnit', fn (Builder $unit) => $unit->whereIn('division_id', $targets[Division::class])))
                        ->when($targets[Position::class] !== [], fn (Builder $query) => $query
                            ->orWhereHas('currentPositionAssignment', fn (Builder $assignment) => $assignment->whereIn('position_id', $targets[Position::class])))
                        ->when($targets[OrganizationalUnit::class] !== [], fn (Builder $query) => $query
                            ->orWhereHas('currentPositionAssignment.position', fn (Builder $position) => $position->whereIn('organizational_unit_id', $targets[OrganizationalUnit::class])));
                });
                if ($titleMatches !== []) {
                    $matches->orWhereHas('currentPositionAssignment.position', fn (Builder $position) => $position->whereIn('title', $titleMatches))
                        ->orWhere(fn (Builder $legacy) => $legacy->whereDoesntHave('currentPositionAssignment')->whereIn('title', $titleMatches));
                }
            })
            ->limit(100)
            ->get();
        $displayAliases = $this->applicableAliases($users);

        $userResults = $users
            ->unique('id')
            ->map(fn (User $user) => $this->result($user, $aliases, $displayAliases, $normalized))
            ->values();

        return $userResults
            ->concat($includeGroups ? $this->groupResults($term, $normalized, $aliases) : [])
            ->sortByDesc('score')
            ->take($limit)
            ->values()
            ->map(fn (array $result) => collect($result)->except('score')->all())
            ->all();
    }

    /** @return list<array<string, mixed>> */
    public function directory(User $actor, string $term, int $limit = 50): array
    {
        return $this->search($actor, $term, $limit, false);
    }

    /** @return list<array<string, mixed>> */
    public function departmentInteractionDirectory(User $actor, string $term, int $limit = 12): array
    {
        $eligibleUnitIds = OrganizationalUnit::query()
            ->where('active', true)
            ->whereNull('deleted_at')
            ->whereIn('type', collect(OrganizationalUnitType::selectable())->map->value)
            ->where(fn (Builder $query) => $query
                ->whereNull('code')
                ->orWhere('code', '!=', 'OPS'))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        return collect($this->directory($actor, $term, max(48, $limit * 4)))
            ->filter(fn (array $recipient) => $eligibleUnitIds->has((int) ($recipient['organizational_unit_id'] ?? 0)))
            ->take($limit)
            ->values()
            ->all();
    }

    public function titleShorthand(User $user): ?string
    {
        if (array_key_exists($user->id, $this->titleShorthandCache)) {
            return $this->titleShorthandCache[$user->id];
        }

        $user->loadMissing([
            'department:id,name,code,head_user_id,organizational_unit_id',
            'division:id,name,code',
            'currentPositionAssignment.position:id,organizational_unit_id,title,official_title,abbreviation',
            'currentPositionAssignment.position.organizationalUnit:id,department_id,division_id,type,name,code',
        ]);

        return $this->titleShorthandCache[$user->id] = $user->currentPositionAssignment?->position?->abbreviation ?? $this->titleAlias(
            $user,
            $this->applicableAliases(collect([$user])),
        )?->alias ?? $this->sharedTitles()->get(AnnotationTitle::normalize($user->officialTitle() ?? ''))?->shorthand;
    }

    /** @return array<class-string, list<int>> */
    private function aliasTargets(Collection $aliases): array
    {
        $targets = collect(RecipientAlias::TARGET_TYPES)->values()->mapWithKeys(fn (string $class) => [$class => []])->all();

        foreach ($aliases as $alias) {
            if (array_key_exists($alias->target_type, $targets)) {
                $targets[$alias->target_type][] = (int) $alias->target_id;
            }
        }

        return array_map(fn (array $ids) => array_values(array_unique($ids)), $targets);
    }

    private function applicableAliases(Collection $users): Collection
    {
        $userIds = $users->pluck('id')->all();
        $departmentIds = $users
            ->map(fn (User $user) => $user->currentPositionAssignment?->position?->organizationalUnit?->department_id ?? $user->department_id)
            ->filter()
            ->unique()
            ->values()
            ->all();
        $divisionIds = $users->map(fn (User $user) => $user->currentPositionAssignment?->position?->organizationalUnit?->division_id ?? $user->division_id)->filter()->unique()->values()->all();
        $positionIds = $users->map(fn (User $user) => $user->currentPositionAssignment?->position_id)->filter()->unique()->values()->all();
        $unitIds = $users->map(fn (User $user) => $user->currentPositionAssignment?->position?->organizational_unit_id)->filter()->unique()->values()->all();

        return RecipientAlias::query()->available()->where(function (Builder $query) use ($userIds, $departmentIds, $divisionIds, $positionIds, $unitIds) {
            $query->where(fn (Builder $target) => $target->where('target_type', User::class)->whereIn('target_id', $userIds))
                ->orWhere(fn (Builder $target) => $target->where('target_type', Department::class)->whereIn('target_id', $departmentIds))
                ->orWhere(fn (Builder $target) => $target->where('target_type', Division::class)->whereIn('target_id', $divisionIds))
                ->orWhere(fn (Builder $target) => $target->where('target_type', Position::class)->whereIn('target_id', $positionIds))
                ->orWhere(fn (Builder $target) => $target->where('target_type', OrganizationalUnit::class)->whereIn('target_id', $unitIds));
        })->get();
    }

    /** @return array<string, mixed> */
    private function result(User $user, Collection $matchedAliases, Collection $displayAliases, string $normalized): array
    {
        $assignment = $user->currentPositionAssignment;
        $position = $assignment?->position;
        $unit = $position?->organizationalUnit ?? $user->organizationalUnit;
        $department = $unit?->department ?? $user->department;
        $matchingAliases = $matchedAliases->filter(fn (RecipientAlias $alias) => $this->aliasMatches($alias, $user));
        $bestAlias = $matchingAliases->sortByDesc(fn (RecipientAlias $alias) => $alias->normalized_alias === $normalized ? 2 : 1)->first();
        $displayAlias = $bestAlias ?? $displayAliases
            ->filter(fn (RecipientAlias $alias) => $this->aliasMatches($alias, $user))
            ->sortByDesc(fn (RecipientAlias $alias) => match ($alias->target_type) {
                User::class => 5,
                Position::class => 4,
                OrganizationalUnit::class => 3,
                Division::class => 2,
                Department::class => 1,
                default => 0,
            })
            ->first();
        $titleAlias = $this->titleAlias($user, $displayAliases);
        $fields = [
            'name' => RecipientAlias::normalize($user->full_name),
            'username' => RecipientAlias::normalize($user->username),
            'staff' => RecipientAlias::normalize((string) $user->employee_number),
            'title' => RecipientAlias::normalize($position?->title ?? (string) $user->title),
            'department' => RecipientAlias::normalize($department?->name ?? ''),
            'department_code' => RecipientAlias::normalize($department?->code ?? ''),
            'division' => RecipientAlias::normalize($unit?->division?->name ?? $user->division?->name ?? ''),
            'unit' => RecipientAlias::normalize($unit?->name ?? ''),
        ];

        $score = match (true) {
            $bestAlias?->normalized_alias === $normalized => 1000,
            $fields['name'] === $normalized => 960,
            in_array($normalized, [$fields['username'], $fields['staff']], true) => 940,
            $fields['title'] === $normalized => 900,
            $bestAlias !== null => 860,
            str_starts_with($fields['name'], $normalized) => 820,
            in_array($normalized, [$fields['department'], $fields['department_code'], $fields['division'], $fields['unit']], true) => 780,
            default => 600,
        };

        if ($bestAlias?->target_type === Department::class && $department?->head_user_id === $user->id) {
            $score += 30;
        }

        $matchedType = $bestAlias === null
            ? $this->directMatchType($fields, $normalized, $unit?->type)
            : RecipientAlias::targetKey($bestAlias->target_type);

        return [
            'id' => $user->id,
            'key' => 'user:'.$user->id,
            'assignment_target_type' => 'individual',
            'recipient_type' => $matchedType,
            'name' => $user->full_name,
            'title' => $position?->title ?? $user->title,
            'position_id' => $position?->id,
            'department_id' => $department?->id,
            'organizational_unit_id' => $unit?->id ?? $user->organizational_unit_id ?? $department?->organizational_unit_id,
            'department' => $department?->name,
            'context' => $unit?->name ?? $user->division?->name,
            'office' => $unit?->type === 'office' ? $unit->name : null,
            'shorthand_code' => $displayAlias?->alias,
            'title_shorthand' => $position?->abbreviation ?? $titleAlias?->alias ?? $this->sharedTitles()->get(AnnotationTitle::normalize($position?->title ?? $user->title ?? ''))?->shorthand,
            'department_shorthand' => $department?->code,
            'staff_id' => $user->employee_number,
            'status' => 'Available',
            'role' => $user->roleLabel(),
            'initials' => $user->initials(),
            'score' => $score,
        ];
    }

    /** @return Collection<int, array<string, mixed>> */
    private function groupResults(string $term, string $normalized, Collection $aliases): Collection
    {
        $like = '%'.$this->escapeLike($term).'%';
        $departmentIds = $aliases
            ->where('target_type', Department::class)
            ->pluck('target_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $officeIds = $aliases
            ->where('target_type', OrganizationalUnit::class)
            ->pluck('target_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $departments = Department::query()
            ->where('active', true)
            ->where(function (Builder $query) use ($like, $departmentIds) {
                $query->where('name', 'like', $like)->orWhere('code', 'like', $like);
                if ($departmentIds !== []) {
                    $query->orWhereIn('id', $departmentIds);
                }
            })
            ->limit(8)
            ->get()
            ->map(fn (Department $department) => [
                'id' => $department->id,
                'key' => 'department:'.$department->id,
                'assignment_target_type' => 'department',
                'recipient_type' => 'department',
                'name' => $department->name,
                'title' => 'Shared department assignment',
                'department_id' => $department->id,
                'organizational_unit_id' => $department->organizational_unit_id,
                'department' => $department->name,
                'context' => 'All authorised active department members',
                'office' => null,
                'shorthand_code' => $department->code,
                'title_shorthand' => null,
                'department_shorthand' => $department->code,
                'staff_id' => null,
                'status' => 'Available',
                'role' => 'Department',
                'initials' => Str::upper(Str::substr($department->code ?: $department->name, 0, 2)),
                'score' => in_array($department->id, $departmentIds, true) ? 850 : 540,
            ]);

        $offices = OrganizationalUnit::query()
            ->with('department:id,name,code')
            ->where('active', true)
            ->whereIn('type', ['office', 'department', 'directorate', 'unit'])
            ->where(function (Builder $query) use ($like, $officeIds) {
                $query->where('name', 'like', $like)->orWhere('code', 'like', $like);
                if ($officeIds !== []) {
                    $query->orWhereIn('id', $officeIds);
                }
            })
            ->limit(8)
            ->get()
            ->map(fn (OrganizationalUnit $office) => [
                'id' => $office->id,
                'key' => 'office:'.$office->id,
                'assignment_target_type' => 'office',
                'recipient_type' => 'office',
                'name' => $office->name,
                'title' => 'Shared office assignment',
                'department_id' => $office->department_id,
                'organizational_unit_id' => $office->id,
                'department' => $office->department?->name,
                'context' => 'All authorised active office members',
                'office' => $office->name,
                'shorthand_code' => $office->code,
                'title_shorthand' => $office->code,
                'department_shorthand' => $office->department?->code,
                'staff_id' => null,
                'status' => 'Available',
                'role' => 'Office',
                'initials' => Str::upper(Str::substr($office->code ?: $office->name, 0, 2)),
                'score' => in_array($office->id, $officeIds, true) ? 850 : 530,
            ]);

        return $departments->concat($offices)->unique('key')->values();
    }

    private function aliasMatches(RecipientAlias $alias, User $user): bool
    {
        $unit = $user->currentPositionAssignment?->position?->organizationalUnit;

        return match ($alias->target_type) {
            User::class => (int) $alias->target_id === $user->id,
            Position::class => (int) $alias->target_id === $user->currentPositionAssignment?->position_id,
            Department::class => (int) $alias->target_id === ($unit?->department_id ?? $user->department_id),
            Division::class => (int) $alias->target_id === ($unit?->division_id ?? $user->division_id),
            OrganizationalUnit::class => (int) $alias->target_id === $unit?->id,
            default => false,
        };
    }

    private function titleAlias(User $user, Collection $aliases): ?RecipientAlias
    {
        return $aliases
            ->filter(fn (RecipientAlias $alias) => $this->aliasMatches($alias, $user))
            ->filter(fn (RecipientAlias $alias) => in_array($alias->target_type, [User::class, Position::class, OrganizationalUnit::class], true))
            ->sortByDesc(fn (RecipientAlias $alias) => match ($alias->target_type) {
                Position::class => 3,
                User::class => 2,
                OrganizationalUnit::class => 1,
                default => 0,
            })
            ->first();
    }

    /** @param array<string, string> $fields */
    private function directMatchType(array $fields, string $normalized, ?string $unitType): string
    {
        if (str_contains($fields['name'], $normalized) || str_contains($fields['username'], $normalized) || str_contains($fields['staff'], $normalized)) {
            return 'officer';
        }
        if (str_contains($fields['title'], $normalized)) {
            return 'position';
        }
        if (str_contains($fields['department'], $normalized) || str_contains($fields['department_code'], $normalized)) {
            return 'department';
        }
        if (str_contains($fields['division'], $normalized)) {
            return 'directorate';
        }

        return $unitType === 'office' ? 'office' : 'unit';
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
