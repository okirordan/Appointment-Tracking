<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Role as SystemRole;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Position;
use App\Models\Role;
use App\Models\User;
use App\Models\UserPosition;
use App\Models\UserPositionChange;
use App\Services\EMemo\ActingAppointmentService;
use App\Services\PositionAdministration;
use App\Services\PositionDirectory;
use App\Services\PositionsPage;
use App\Services\StaffOrganizationalPlacementService;
use App\Services\UserPositionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Positions & Titles: the one place posts, titles, abbreviations and appointments are managed. */
class PositionController extends Controller
{
    private const TABS = ['positions', 'staff', 'titles', 'words'];

    public function __construct(
        private PositionAdministration $positions,
        private PositionDirectory $directory,
        private PositionsPage $page,
    ) {}

    public function index(Request $request): Response
    {
        $tab = in_array($request->query('tab'), self::TABS, true) ? $request->query('tab') : 'positions';
        $search = mb_substr(trim((string) $request->query('q', '')), 0, 100);
        $filter = (string) $request->query('filter', '');
        $department = $request->integer('department') ?: null;

        return Inertia::render('admin/positions/index', [
            'tab' => $tab,
            'search' => $search,
            'filter' => $filter,
            'department' => $department,
            'counts' => $this->page->counts(),
            'rows' => match ($tab) {
                'staff' => $this->page->staff($search, $department),
                'titles' => $this->page->titles($search, $filter),
                'words' => $this->page->words($search),
                default => $this->page->positions($search, $filter, $department),
            },
            'departments' => Department::query()->where('active', true)->orderBy('name')->get(['id', 'name']),
            'form' => $tab === 'positions' ? $this->formOptions() : null,
            'wordTargets' => $tab === 'words' ? $this->page->wordTargets() : null,
            'today' => now()->toDateString(),
        ]);
    }

    public function show(Position $position): Response
    {
        $position->load(['organizationalUnit.department', 'role', 'supervisorPosition', 'mergedInto']);
        $ids = $this->directory->withMerged([$position->id]);
        $open = $this->positions->openAppointments($position)->with(['user.currentPositionAssignment.position:id,title', 'position'])->get();
        $past = UserPosition::query()->whereIn('position_id', $ids)->whereNotIn('id', $open->pluck('id'))
            // A planned appointment that was cancelled never started, so it is not a past holder.
            ->where(fn ($held) => $held->whereNull('starts_at')->orWhereNull('ends_at')->orWhereColumn('ends_at', '!=', 'starts_at'))
            ->where(fn ($started) => $started->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->with(['user' => fn ($user) => $user->withTrashed()])->orderByDesc('ends_at')->orderByDesc('id')->limit(50)->get();

        return Inertia::render('admin/positions/show', [
            'position' => [
                ...$this->page->record($position),
                'merged_into' => $position->mergedInto === null ? null : ['id' => $position->mergedInto->id, 'title' => $position->mergedInto->title],
            ],
            'appointments' => $open->map(fn (UserPosition $row) => $this->appointment($row) + [
                'main' => $row->is_primary,
                'starts_on' => $row->starts_at?->toDateString(),
                'ends_on' => $row->ends_at?->toDateString(),
                // A move that waits for its day is cancelled and made again rather than edited.
                'editable' => ! $row->is_acting && ! $row->awaiting_start,
                'holds' => $row->user?->currentPositionAssignment?->position?->title,
                'state' => $row->starts_at?->isFuture() ? 'planned' : ($row->is_acting ? 'acting' : 'holder'),
            ])->values(),
            'past' => $past->map(fn (UserPosition $row) => $this->appointment($row)),
            'reports' => Position::query()->where('active', true)->where('supervisor_position_id', $position->id)->orderBy('hierarchy_level')->orderBy('title')->get(['id', 'title', 'abbreviation']),
            'mergedFrom' => Position::withTrashed()->where('merged_into_position_id', $position->id)->orderBy('title')->get(['id', 'title']),
            'openMemos' => $this->positions->openMemos($position),
            'blockers' => $position->active ? $this->positions->blockers($position) : [],
            'history' => $this->history($ids),
            'form' => $this->formOptions(),
            'today' => now()->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $position = $this->positions->create($this->validated($request), $request->user(), $request->boolean('confirmed'));

        return redirect()->route('admin.positions.show', $position)->with('success', "{$position->title} created. It is vacant until you assign an officer.");
    }

    public function update(Request $request, Position $position): RedirectResponse
    {
        $this->positions->update($position, $this->validated($request, $position), $request->user(), $request->boolean('confirmed'));

        return back()->with('success', "{$position->title} saved.");
    }

    public function toggle(Request $request, Position $position): RedirectResponse
    {
        $this->positions->toggle($position, $request->user());

        return back()->with('success', "{$position->title} ".($position->active ? 'activated.' : 'deactivated. Its records are kept.'));
    }

    public function merge(Request $request, Position $position): RedirectResponse
    {
        $data = $request->validate([
            'into_position_id' => ['required', 'integer', Rule::exists('positions', 'id')->whereNull('deleted_at')],
            'reason' => ['required', 'string', 'max:500'],
        ], ['into_position_id.required' => 'Choose the position to keep.']);
        $into = Position::query()->findOrFail($data['into_position_id']);
        $this->positions->merge($position, $into, $request->user(), $data['reason'], $request->boolean('confirmed'));

        return redirect()->route('admin.positions.show', $into)->with('success', "{$position->title} was merged into this position.");
    }

    public function assign(Request $request, Position $position): RedirectResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')->whereNull('deleted_at')],
            'keep_current' => ['boolean'],
            'effective_date' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:500'],
        ], ['user_id.required' => 'Choose the officer.']);
        $officer = User::query()->findOrFail($data['user_id']);
        $further = $request->boolean('keep_current');
        $row = $further
            ? $this->positions->assignFurther($position, $officer, $request->user(), $data['effective_date'], $data['reason'], $request->boolean('confirmed'))
            : $this->positions->assign($position, $officer, $request->user(), $data['effective_date'], $data['reason'], $request->boolean('confirmed'));

        return back()->with('success', $row->starts_at->isFuture()
            ? "{$officer->full_name} takes up {$position->title} on {$row->starts_at->format('d/m/Y')}."
            : "{$officer->full_name} now ".($further ? 'also ' : '')."holds {$position->title}.");
    }

    public function amendAppointment(Request $request, UserPosition $appointment, UserPositionService $service): RedirectResponse
    {
        $data = $request->validate([
            'starts_on' => ['required', 'date'],
            'ends_on' => ['nullable', 'date'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        abort_unless($appointment->active && ($appointment->ends_at === null || $appointment->ends_at->isFuture()), 404);
        $service->amend($appointment, $request->user(), $data['starts_on'], $data['ends_on'] ?? null, $data['reason']);

        return back()->with('success', 'Dates saved.');
    }

    public function endAppointment(Request $request, UserPosition $appointment, UserPositionService $service, ActingAppointmentService $acting): RedirectResponse
    {
        $data = $request->validate(['effective_date' => ['nullable', 'date'], 'reason' => ['required', 'string', 'max:500']]);
        abort_unless($appointment->active && ($appointment->ends_at === null || $appointment->ends_at->isFuture()), 404);
        if ($appointment->is_acting && ! $appointment->is_primary) {
            $acting->end($appointment, $request->user());
        } else {
            $service->end($appointment, $request->user(), $data['effective_date'] ?? null, $data['reason']);
        }

        return back()->with('success', 'Appointment updated.');
    }

    public function search(Request $request): JsonResponse
    {
        $term = mb_substr(trim((string) $request->query('q', '')), 0, 100);
        $rows = mb_strlen($term) < 2 ? [] : $this->page->query($term)->where('active', true)
            ->whereKeyNot($request->integer('except'))->limit(15)->get()
            ->map(fn (Position $post) => [
                'id' => $post->id,
                'label' => $post->title,
                'detail' => collect([$post->abbreviation, $post->organizationalUnit?->name])->filter()->join(' · '),
            ])->all();

        return response()->json(['data' => $rows]);
    }

    public function officers(Request $request): JsonResponse
    {
        $term = mb_substr(trim((string) $request->query('q', '')), 0, 100);
        $like = PositionsPage::like($term);
        $rows = mb_strlen($term) < 2 ? [] : User::query()->where('active', true)
            ->where(fn ($match) => $match->where('full_name', 'like', $like)->orWhere('username', 'like', $like)->orWhere('employee_number', 'like', $like))
            ->with(['currentPositionAssignment.position:id,title', 'organizationalUnit:id,name'])->orderBy('full_name')->limit(15)->get()
            ->map(fn (User $user) => [
                'id' => $user->id,
                'label' => $user->full_name,
                'holds' => $user->currentPositionAssignment?->position?->title,
                'detail' => $user->currentPositionAssignment?->position?->title ?? collect(['No post', $user->title, $user->organizationalUnit?->name])->filter()->join(' · '),
            ])->all();

        return response()->json(['data' => $rows]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Position $position = null): array
    {
        foreach (['title', 'official_title', 'abbreviation'] as $field) {
            $request->merge([$field => preg_replace('/\s+/u', ' ', trim((string) $request->input($field))) ?: null]);
        }
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255', 'regex:/\p{L}/u'],
            'official_title' => ['nullable', 'string', 'max:255', 'regex:/\p{L}/u'],
            'abbreviation' => ['nullable', 'string', 'max:40', "regex:/\A[\p{L}\p{N}][\p{L}\p{N}\s\/&().,'-]*\z/u"],
            'organizational_unit_id' => ['required', 'integer', Rule::exists('organizational_units', 'id')->whereNull('deleted_at')->where('active', true)],
            // Administrator access belongs to the person, never to a post.
            'role_id' => ['required', 'integer', Rule::in([...$this->roles()->pluck('id'), ...($position?->role_id ? [$position->role_id] : [])])],
            'supervisor_position_id' => ['nullable', 'integer', Rule::exists('positions', 'id')->whereNull('deleted_at')->where('active', true)],
            'hierarchy_level' => ['required', 'integer', Rule::in([...array_keys(PositionAdministration::LEVELS), ...($position ? [$position->hierarchy_level] : [])])],
            'is_head' => ['boolean'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:500'],
        ], [
            'abbreviation.regex' => 'Use letters, numbers, spaces and / & - . , ( ) only.',
            'organizational_unit_id.required' => 'Choose the office this post belongs to.',
            'role_id.required' => 'Choose the system access that goes with the post.',
        ]);

        return [...$data, 'is_head' => $request->boolean('is_head')];
    }

    /** @return array<string, mixed> */
    private function formOptions(): array
    {
        return [
            'units' => collect(app(StaffOrganizationalPlacementService::class)->options())->map(fn (array $unit) => ['id' => $unit['id'], 'label' => $unit['path']])->values(),
            'roles' => $this->roles()->map(fn (Role $role) => ['id' => $role->id, 'label' => $role->label()])->values(),
            'levels' => collect(PositionAdministration::LEVELS)->map(fn (string $label, int $level) => ['id' => $level, 'label' => $label])->values(),
        ];
    }

    /** Only built-in roles open a dashboard, so only those can go with a post. */
    private function roles()
    {
        $names = collect(SystemRole::cases())->map->value->reject(fn (string $name) => $name === SystemRole::Sysadmin->value)->all();

        return Role::query()->where('is_active', true)->whereIn('name', $names)->orderBy('hierarchy_level')->orderBy('display_name')->get();
    }

    /** @return array<string, mixed> */
    private function appointment(UserPosition $row): array
    {
        return [
            'id' => $row->id,
            'user_id' => $row->user_id,
            'name' => $row->user?->full_name ?? 'Former user',
            'acting' => $row->is_acting,
            'from' => $row->starts_at?->format('d/m/Y'),
            'to' => $row->ends_at?->format('d/m/Y'),
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return list<array{when: ?string, what: string, who: string, reason: ?string}>
     */
    private function history(array $ids): array
    {
        $moves = UserPositionChange::query()->with(['user' => fn ($user) => $user->withTrashed(), 'changedBy'])
            ->where(fn ($either) => $either->whereIn('previous_position_id', $ids)->orWhereIn('new_position_id', $ids))->latest('changed_at')->limit(40)->get()
            ->map(fn (UserPositionChange $change) => [
                'at' => $change->changed_at,
                'what' => ($change->user?->full_name ?? 'A former user').match (true) {
                    $change->previous_position_id === $change->new_position_id => ': title or access updated',
                    in_array($change->new_position_id, $ids, true) => ' appointed from ',
                    default => ' left the post on ',
                }.($change->previous_position_id === $change->new_position_id ? '' : $change->effective_date?->format('d/m/Y')),
                'who' => $change->changedBy?->full_name ?? 'System',
                'reason' => $change->reason,
            ]);
        $edits = AuditLog::query()->where('target_type', 'Position')->whereIn('target_id', $ids)->latest('id')->limit(40)->get()
            ->map(fn (AuditLog $entry) => ['at' => $entry->created_at, 'what' => $entry->action, 'who' => $entry->actor_name_snapshot ?? 'System', 'reason' => $entry->metadata_json['reason'] ?? null]);

        return $moves->toBase()->merge($edits->toBase())->sortByDesc('at')->take(50)
            ->map(fn (array $row) => ['when' => $row['at']?->format('d/m/Y H:i'), 'what' => $row['what'], 'who' => $row['who'], 'reason' => $row['reason']])->values()->all();
    }
}
