<?php

namespace App\Services;

use App\Enums\Role as SystemRole;
use App\Models\AnnotationTitle;
use App\Models\Department;
use App\Models\Division;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\RecipientAlias;
use App\Models\User;
use App\Models\UserPosition;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/** Reads the four lists of the Positions & Titles page. */
class PositionsPage
{
    private const PER_PAGE = 25;

    /** @var Collection<int, Position>|null */
    private ?Collection $posts = null;

    public function __construct(private PositionAdministration $positions, private PositionDirectory $directory) {}

    public static function like(string $term): string
    {
        return '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';
    }

    /** Posts whose title, abbreviation or holder matches. */
    public function query(string $term): Builder
    {
        $like = self::like($term);

        return Position::query()->whereNull('merged_into_position_id')->with('organizationalUnit.department')
            ->when($term !== '', fn (Builder $query) => $query->where(fn (Builder $match) => $match
                ->where('title', 'like', $like)->orWhere('official_title', 'like', $like)->orWhere('abbreviation', 'like', $like)->orWhereIn('id', $this->directory->matching($term))
                ->orWhereHas('appointments', fn (Builder $held) => $this->held($held)->whereHas('user', fn (Builder $user) => $user->where('full_name', 'like', $like)))))
            ->orderBy('hierarchy_level')->orderBy('title')->orderBy('id');
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        $active = fn () => Position::query()->where('active', true);

        return [
            'positions' => $active()->count(),
            'vacant' => $this->vacant($active())->count(),
            'conflict' => $this->positions->overCapacity()->count(),
            'missing' => $active()->whereNull('abbreviation')->count(),
            'staff' => $this->withoutPost()->count(),
            'titles' => $this->unmatched()->count(),
            'words' => $this->extraWords()->count(),
        ];
    }

    /** @return array{data: list<array<string, mixed>>, meta: array<string, int>} */
    public function positions(string $search, string $filter, ?int $department): array
    {
        $over = $this->positions->overCapacity();
        $page = $this->query($search)
            ->where('active', $filter !== 'inactive')
            ->when($filter === 'vacant', fn (Builder $query) => $this->vacant($query))
            ->when($filter === 'conflict', fn (Builder $query) => $query->whereIn('id', $over))
            ->when($filter === 'missing', fn (Builder $query) => $query->whereNull('abbreviation'))
            ->when($department !== null, fn (Builder $query) => $query->whereHas('organizationalUnit', fn (Builder $unit) => $unit->where('department_id', $department)))
            ->with(['role', 'supervisorPosition:id,title', 'appointments' => fn ($held) => $this->held($held->getQuery())->with('user:id,full_name')->orderBy('is_acting')->orderBy('id')])
            ->paginate(self::PER_PAGE)->withQueryString();

        return $this->paged($page, fn (Position $post) => [
            ...$this->record($post),
            'conflict' => $over->contains($post->id),
            'holders' => $post->appointments->where('is_acting', false)->pluck('user.full_name')->unique()->values(),
            'acting' => $post->appointments->where('is_acting', true)->pluck('user.full_name')->unique()->values(),
        ]);
    }

    /** @return array<string, mixed> what the edit form needs, on the list and on the post's own page */
    public function record(Position $position): array
    {
        return [
            'id' => $position->id,
            'title' => $position->title,
            'official_title' => $position->official_title,
            'abbreviation' => $position->abbreviation,
            'suggested_abbreviation' => $position->abbreviation === null ? $this->directory->suggestedAbbreviation($position) : null,
            'organizational_unit_id' => $position->organizational_unit_id,
            'office' => $position->organizationalUnit?->name,
            'department' => $position->organizationalUnit?->department?->name,
            'role_id' => $position->role_id,
            'role' => $position->role?->label(),
            'supervisor_position_id' => $position->supervisor_position_id,
            'supervisor' => $position->supervisorPosition?->title,
            'hierarchy_level' => $position->hierarchy_level,
            'level' => PositionAdministration::LEVELS[$position->hierarchy_level] ?? "Level {$position->hierarchy_level}",
            'is_head' => $position->is_head,
            'capacity' => $position->capacity,
            'active' => $position->active,
        ];
    }

    /** @return array{data: list<array<string, mixed>>, meta: array<string, int>} */
    public function staff(string $search, ?int $department): array
    {
        $page = $this->withoutPost()->with(['department:id,name', 'organizationalUnit:id,name'])
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $match) => $match->where('full_name', 'like', self::like($search))->orWhere('title', 'like', self::like($search))))
            ->when($department !== null, fn (Builder $query) => $query->where('department_id', $department))
            ->orderBy('full_name')->paginate(self::PER_PAGE)->withQueryString();
        $held = UserPosition::query()->current()->whereHas('user', fn (Builder $user) => $user->where('active', true))->pluck('position_id')->flip();

        return $this->paged($page, fn (User $user) => [
            'id' => $user->id,
            'name' => $user->full_name,
            'title' => $user->title,
            'department' => $user->department?->name,
            'office' => $user->organizationalUnit?->name,
            'suggestions' => $this->posts()
                ->filter(fn (Position $post) => $user->department_id !== null && $post->organizationalUnit?->department_id === $user->department_id && PositionAudit::fits($user, $post))
                // The person's own office first, then posts nobody holds.
                ->sortBy(fn (Position $post) => [$post->organizational_unit_id === $user->organizational_unit_id ? 0 : 1, $held->has($post->id) ? 1 : 0])
                ->take(3)->map(fn (Position $post) => $this->option($post) + ['vacant' => ! $held->has($post->id)])->values(),
        ]);
    }

    /** @return array{data: list<array<string, mixed>>, meta: array<string, int>} */
    public function titles(string $search, string $filter): array
    {
        $query = match ($filter) {
            'labels' => AnnotationTitle::query()->where('active', true)->whereNull('position_id')->where('mail_label', true),
            'linked' => AnnotationTitle::query()->where('active', true)->whereNotNull('position_id'),
            'retired' => AnnotationTitle::query()->where('active', false),
            default => $this->unmatched(),
        };
        $page = $query->with(['createdBy:id,full_name', 'position.organizationalUnit:id,name', 'recipientAliases'])
            ->when($search !== '', fn (Builder $titles) => $titles->where(fn (Builder $match) => $match->where('shorthand', 'like', self::like($search))->orWhere('full_title', 'like', self::like($search))))
            ->orderBy('shorthand')->paginate(self::PER_PAGE)->withQueryString();

        return $this->paged($page, fn (AnnotationTitle $title) => [
            'id' => $title->id,
            'shorthand' => $title->shorthand,
            'full_title' => $title->full_title,
            'active' => $title->active,
            'mail_label' => $title->mail_label,
            'added_by' => $title->createdBy?->full_name ?? 'System',
            'position' => $title->position === null ? null : $this->option($title->position),
            'suggestions' => $title->position_id !== null ? [] : $this->posts()->filter(fn (Position $post) => $this->names($title, $post))->take(3)->map(fn (Position $post) => $this->option($post))->values(),
        ]);
    }

    /** @return array{data: list<array<string, mixed>>, meta: array<string, int>} */
    public function words(string $search): array
    {
        $page = $this->extraWords()->with(['target', 'updatedBy:id,full_name'])
            ->when($search !== '', fn (Builder $query) => $query->where('alias', 'like', self::like($search)))
            ->orderBy('alias')->orderBy('id')->paginate(self::PER_PAGE)->withQueryString();

        return $this->paged($page, function (RecipientAlias $alias) {
            $post = $alias->target instanceof User ? $alias->target->currentPositionAssignment()->with('position.organizationalUnit')->first()?->position : null;

            return [
                'id' => $alias->id,
                'alias' => $alias->alias,
                'target_type' => RecipientAlias::targetKey($alias->target_type),
                'target_id' => $alias->target_id,
                'target' => $this->targetName($alias->target),
                'active' => $alias->active,
                'updated_by' => $alias->updatedBy?->full_name ?? 'System',
                'updated_at' => $alias->updated_at?->format('d/m/Y'),
                // Shorthand kept against a person stops working when they move; it belongs to their post.
                'person' => $alias->target instanceof User,
                'post' => $post === null ? null : $this->option($post),
            ];
        });
    }

    /** @return array<string, Collection<int, array{id: int, label: string}>> offices a search word can find; posts are searched for instead */
    public function wordTargets(): array
    {
        $list = fn (string $model) => $model::query()->where('active', true)->orderBy('name')->get(['id', 'name'])->map(fn (Model $row) => ['id' => $row->id, 'label' => $row->name]);

        return ['department' => $list(Department::class), 'directorate' => $list(Division::class), 'unit' => $list(OrganizationalUnit::class)];
    }

    private function held(Builder $query): Builder
    {
        return $query->current()->whereHas('user', fn (Builder $user) => $user->where('active', true));
    }

    private function vacant(Builder $query): Builder
    {
        return $query->whereDoesntHave('appointments', fn (Builder $held) => $this->held($held)->where('is_acting', false));
    }

    private function withoutPost(): Builder
    {
        return User::query()->where('active', true)->where('role', '!=', SystemRole::Sysadmin->value)
            ->whereNotIn('id', UserPosition::query()->where('active', true)->where('is_acting', false)
                ->where(fn (Builder $end) => $end->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
                ->whereHas('position', fn (Builder $post) => $post->where('active', true))->select('user_id'));
    }

    /** Titles typed for mail that nobody has matched yet. Names of departments and offices are not posts. */
    private function unmatched(): Builder
    {
        return AnnotationTitle::query()->where('active', true)->whereNull('position_id')->where('mail_label', false)
            ->whereDoesntHave('recipientAliases', fn (Builder $alias) => $alias->whereIn('target_type', [Department::class, Division::class, OrganizationalUnit::class]));
    }

    /** A post's own abbreviation is edited on the post, so it is not listed as an extra word. */
    private function extraWords(): Builder
    {
        $own = RecipientAlias::query()->where('target_type', Position::class)->get(['id', 'normalized_alias', 'target_id']);
        $abbreviations = Position::withTrashed()->whereIn('id', $own->pluck('target_id'))->whereNotNull('abbreviation')->pluck('abbreviation', 'id');

        return RecipientAlias::query()->whereNotIn('id', $own
            ->filter(fn (RecipientAlias $alias) => isset($abbreviations[$alias->target_id]) && RecipientAlias::normalize($abbreviations[$alias->target_id]) === $alias->normalized_alias)
            ->pluck('id'));
    }

    private function names(AnnotationTitle $title, Position $post): bool
    {
        return PositionAudit::normalize($title->full_title) === PositionAudit::normalize($post->title)
            || ($post->abbreviation !== null && AnnotationTitle::normalize($post->abbreviation) === $title->normalized_shorthand)
            || $title->recipientAliases->contains(fn (RecipientAlias $alias) => $alias->target_type === Position::class && $alias->target_id === $post->id);
    }

    /** @return Collection<int, Position> */
    private function posts(): Collection
    {
        return $this->posts ??= Position::query()->where('active', true)->with('organizationalUnit:id,name,department_id')->orderBy('hierarchy_level')->orderBy('title')->get();
    }

    /** @return array{id: int, label: string, detail: string} */
    private function option(Position $post): array
    {
        return ['id' => $post->id, 'label' => $post->title, 'detail' => collect([$post->abbreviation, $post->organizationalUnit?->name])->filter()->join(' · ')];
    }

    private function targetName(?Model $target): string
    {
        return match (true) {
            $target instanceof User => $target->full_name,
            $target instanceof Position => $target->title,
            $target instanceof Department, $target instanceof Division, $target instanceof OrganizationalUnit => $target->name,
            default => 'No longer available',
        };
    }

    /** @return array{data: list<array<string, mixed>>, meta: array<string, int>} */
    private function paged(LengthAwarePaginator $page, callable $row): array
    {
        return [
            'data' => collect($page->items())->map($row)->values()->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ];
    }
}
