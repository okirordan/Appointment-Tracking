<?php

namespace App\Http\Controllers\Oversight;

use App\Enums\Priority;
use App\Enums\Role;
use App\Enums\TaskStatus;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Division;
use App\Models\User;
use App\Services\Performance\PerformanceAccess;
use App\Services\PerformanceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class OfficerPerformanceController extends Controller
{
    public function __construct(
        private PerformanceService $performance,
        private PerformanceAccess $access,
    ) {}

    public function index(Request $request): Response
    {
        $filters = $this->filters($request);
        $term = $filters['q'];
        $searchApplied = mb_strlen($term) >= (int) config('ats.search.min_chars');

        // Current staff inside the viewer's reporting scope (PerformanceAccess).
        $query = $this->access->staff($request->user())
            ->with(['department:id,name', 'division:id,name,department_id'])
            ->where('active', true)
            ->whereIn('role', [Role::Officer->value, Role::Secretary->value, Role::Commissioner->value, Role::Clerk->value])
            ->when($filters['department'] !== '', fn ($query) => $query->where('department_id', (int) $filters['department']))
            ->when($filters['division'] !== '', fn ($query) => $query->where('division_id', (int) $filters['division']));

        if ($searchApplied) {
            $keywords = array_values(array_filter(preg_split('/\s+/u', $term) ?: []));
            foreach ($keywords as $keyword) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $keyword).'%';
                $query->where(fn ($q) => $q
                    ->where('full_name', 'like', $like)
                    ->orWhere('title', 'like', $like));
            }
        }

        $departmentSummaries = $this->performance->departmentSummaries(
            (clone $query)->get(['id', 'department_id']),
            $filters,
        );

        $rows = collect($this->performance->metricsForMany($query->orderBy('full_name')->limit(50)->get(), $filters))
            ->filter(fn (array $metrics) => $searchApplied || $metrics['assigned'] > 0)
            ->values()
            ->all();

        return Inertia::render('oversight/officer-performance', [
            'filters' => $filters,
            ...$this->filterOptions($request->user()),
            'rows' => $rows,
            'departmentSummaries' => $departmentSummaries,
            'selected' => null,
        ]);
    }

    public function show(Request $request, User $user): Response|RedirectResponse
    {
        // View-only access within the viewer's reporting scope; deactivated
        // officers remain viewable so their history stays available (PERF-005).
        if (! $this->access->canViewOfficer($request->user(), $user)) {
            return redirect()->route('performance.index')
                ->with('error', 'That member of staff is outside your reporting scope.');
        }
        $user->loadMissing(['department:id,name', 'division:id,name,department_id']);

        $filters = $this->filters($request);

        return Inertia::render('oversight/officer-performance', [
            'filters' => $filters,
            ...$this->filterOptions($request->user()),
            'rows' => [],
            'departmentSummaries' => [],
            'selected' => [
                ...$this->performance->metricsFor($user, $filters),
                'initials' => $user->initials(),
                ...$this->performance->portfolio($request->user(), $user, $filters),
            ],
        ]);
    }

    /** @return array{q: string, department: string, division: string, from: string, to: string, status: string, priority: string} */
    private function filters(Request $request): array
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'department' => ['nullable', 'integer', Rule::exists('departments', 'id'), ...$this->withinScope($request->user())],
            'division' => [
                'nullable',
                'integer',
                Rule::exists('divisions', 'id')->where(fn ($query) => $request->filled('department')
                    ? $query->where('department_id', $request->integer('department'))
                    : $query),
            ],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'status' => ['nullable', Rule::enum(TaskStatus::class)],
            'priority' => ['nullable', Rule::enum(Priority::class)],
        ]);

        return [
            'q' => trim((string) ($validated['q'] ?? '')),
            'department' => isset($validated['department']) ? (string) $validated['department'] : '',
            'division' => isset($validated['division']) ? (string) $validated['division'] : '',
            'from' => isset($validated['from']) ? (string) $validated['from'] : '',
            'to' => isset($validated['to']) ? (string) $validated['to'] : '',
            'status' => isset($validated['status']) ? (string) $validated['status'] : '',
            'priority' => isset($validated['priority']) ? (string) $validated['priority'] : '',
        ];
    }

    /**
     * A department outside the viewer's scope is refused, so changing the URL
     * can never widen what a Commissioner sees.
     *
     * @return list<mixed>
     */
    private function withinScope(User $viewer): array
    {
        $departments = $this->access->departmentIds($viewer);

        return $departments === null ? [] : [Rule::in($departments)];
    }

    /** @return array<string, mixed> */
    private function filterOptions(User $viewer): array
    {
        $scope = $this->access->departmentIds($viewer);
        $departmentOptions = Department::query()
            ->when($scope !== null, fn ($query) => $query->whereKey($scope))
            ->orderBy('name')
            ->get(['id', 'name', 'active']);

        return [
            'departmentOptions' => $departmentOptions,
            'divisionOptions' => Division::query()
                ->when($scope !== null, fn ($query) => $query->whereIn('department_id', $scope))
                ->with('department:id,name')
                ->orderBy('name')
                ->get(['id', 'department_id', 'name', 'active'])
                ->map(fn (Division $division) => [
                    'id' => $division->id,
                    'department_id' => $division->department_id,
                    'name' => $division->name,
                    'department_name' => $division->department->name,
                    'active' => $division->active,
                ]),
            'statusOptions' => collect(TaskStatus::cases())->map(fn (TaskStatus $status) => [
                'value' => $status->value,
                'label' => $status->label(),
            ]),
            'priorityOptions' => collect(Priority::cases())->map(fn (Priority $priority) => [
                'value' => $priority->value,
                'label' => $priority->label(),
            ]),
        ];
    }
}
