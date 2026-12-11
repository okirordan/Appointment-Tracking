<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoClockKind;
use App\Enums\EMemo\MemoDecisionOutcome;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoPriority;
use App\Enums\EMemo\MemoStatus;
use App\Enums\EMemo\MemoTag;
use App\Enums\EMemo\MemoType;
use App\Enums\Role;
use App\Models\Department;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoCategory;
use App\Models\EMemo\MemoHistoryEntry;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\User;
use App\Services\DepartmentAccessService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * e-Memo reports (§12). Every report is limited to the viewer's organisational
 * scope: the whole Ministry for the PS, Records and administrators, otherwise
 * the viewer's department. Confidential memos are never listed: rows leave
 * them out and the report says how many were left out (counts only).
 */
class EMemoReportService
{
    /** key => [title, what it shows]. Order follows the prototype. */
    public const REPORTS = [
        'register' => ['Memo register', 'All memos with parties, status, tag'],
        'overdue' => ['Overdue memos', 'Red items by holder and office'],
        'turnaround' => ['Turnaround time', 'Average and longest TAT by clock kind'],
        'volume' => ['Volume', 'Sent and received per office per month'],
        'history' => ['Memo history', 'Full timeline of one memo'],
        'gateway' => ['Gateway dwell', 'Wait in the Office of the PS before placement'],
        'thru' => ['Thru dwell', 'Which Thru stops hold memos longest'],
        'decisions' => ['Decision register', 'Approvals with decision, decider, conditions'],
        'circulars' => ['Circular acknowledgement', 'Offices yet to acknowledge'],
        'coverage' => ['Acting coverage gaps', 'Offices with open memos and no holder'],
        'unfiled' => ['Unfiled memos', 'Memos not linked to a subject file'],
        'bring-ups' => ['Bring-up due', 'BU items due today and missed'],
        'reporting-lines' => ['Reporting lines', 'Offices whose supervisor comes from the unit tree'],
    ];

    /** Rows shown on screen; exports take up to EXPORT_LIMIT. */
    public const SCREEN_LIMIT = 500;

    public const EXPORT_LIMIT = 10000;

    public function __construct(
        private WorkingCalendar $calendar,
        private MemoOfficeDirectory $offices,
        private MemoReportingLine $line,
        private CoverageGapDetector $gaps,
        private DepartmentAccessService $departments,
    ) {}

    /** @return array<string, mixed> validation rules for the shared filters */
    public function rules(): array
    {
        return [
            'department' => ['nullable', 'integer'],
            'division' => ['nullable', 'integer'],
            'unit' => ['nullable', 'integer'],
            'office' => ['nullable', 'integer'],
            'category' => ['nullable', 'integer'],
            'priority' => ['nullable', Rule::enum(MemoPriority::class)],
            'period' => ['nullable', 'string', 'regex:/^(all|year|\d{4}-(0[1-9]|1[0-2]))$/'],
            'ref' => ['nullable', 'string', 'max:120'],
        ];
    }

    /** null: the whole Ministry. Otherwise the departments the viewer may report on. */
    public function scopeDepartments(User $viewer): ?array
    {
        if (in_array($viewer->role, [Role::Ps, Role::Sysadmin, Role::Clerk], true) || $viewer->can('ememo.admin') || $viewer->can('ememo.registry')) {
            return null;
        }

        return $this->departments->currentDepartmentIds($viewer);
    }

    /**
     * Filter choices within the viewer's scope.
     *
     * @return array<string, mixed>
     */
    public function options(User $viewer): array
    {
        $scope = $this->scopeDepartments($viewer);
        $now = CarbonImmutable::now(config('ememo.timezone'));

        return [
            'departments' => Department::query()->where('active', true)->when($scope !== null, fn ($query) => $query->whereIn('id', $scope ?: [0]))
                ->orderBy('name')->get(['id', 'name'])->map(fn (Department $department) => ['id' => $department->id, 'name' => $department->name]),
            'divisions' => OrganizationalUnit::query()->where('active', true)->where('type', 'division')
                ->when($scope !== null, fn ($query) => $query->whereIn('department_id', $scope ?: [0]))
                ->orderBy('name')->get(['id', 'name', 'department_id'])->map(fn (OrganizationalUnit $unit) => ['id' => $unit->id, 'name' => $unit->name, 'department_id' => $unit->department_id]),
            'units' => OrganizationalUnit::query()->where('active', true)->whereIn('type', ['unit', 'section', 'office'])
                ->when($scope !== null, fn ($query) => $query->whereIn('department_id', $scope ?: [0]))
                ->orderBy('name')->get(['id', 'name', 'department_id', 'division_id'])->map(fn (OrganizationalUnit $unit) => [
                    'id' => $unit->id, 'name' => $unit->name, 'department_id' => $unit->department_id, 'division_id' => $unit->division_id,
                ]),
            'categories' => MemoCategory::query()->orderBy('sort_order')->orderBy('name')->get(['id', 'name'])->map(fn (MemoCategory $category) => ['id' => $category->id, 'name' => $category->name]),
            'priorities' => collect(MemoPriority::cases())->map(fn (MemoPriority $priority) => ['value' => $priority->value, 'label' => $priority->label()]),
            'periods' => [
                ...collect(range(0, 11))->map(fn (int $back) => ['value' => $now->subMonthsNoOverflow($back)->format('Y-m'), 'label' => $now->subMonthsNoOverflow($back)->format('F Y')])->all(),
                ['value' => 'year', 'label' => 'This year'],
                ['value' => 'all', 'label' => 'All time'],
            ],
            'default_period' => $now->format('Y-m'),
            'scope' => $scope === null ? 'Whole Ministry' : (Department::query()->whereIn('id', $scope ?: [0])->orderBy('name')->pluck('name')->implode(', ') ?: 'No department'),
        ];
    }

    /**
     * Run one report.
     *
     * @param  array<string, mixed>  $filters
     * @return array{columns: list<array{key: string, label: string, numeric?: bool}>, rows: list<array<string, mixed>>, total: int, confidential: int, note: string|null}
     */
    public function run(string $report, User $viewer, array $filters, int $limit = self::SCREEN_LIMIT): array
    {
        $result = match ($report) {
            'register' => $this->register($viewer, $filters, $limit),
            'overdue' => $this->overdue($viewer, $filters, $limit),
            'turnaround' => $this->turnaround($viewer, $filters),
            'volume' => $this->volume($viewer, $filters),
            'history' => $this->history($viewer, $filters),
            'gateway' => $this->dwell(MemoClockKind::Gateway, $viewer, $filters),
            'thru' => $this->dwell(MemoClockKind::Thru, $viewer, $filters),
            'decisions' => $this->decisions($viewer, $filters, $limit),
            'circulars' => $this->circulars($viewer, $filters, $limit),
            'coverage' => $this->coverage($viewer),
            'unfiled' => $this->unfiled($viewer, $filters, $limit),
            'bring-ups' => $this->bringUps($viewer, $filters, $limit),
            'reporting-lines' => $this->reportingLines($viewer, $filters, $limit),
        };

        return [...['total' => count($result['rows']), 'confidential' => 0, 'note' => null], ...$result];
    }

    /**
     * The headline charts above the report list: gateway and Thru dwell, and
     * open red memos by department.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function summary(User $viewer, array $filters): array
    {
        $dwell = collect([
            ...array_slice($this->dwell(MemoClockKind::Gateway, $viewer, $filters)['rows'], 0, 2),
            ...array_slice($this->dwell(MemoClockKind::Thru, $viewer, $filters)['rows'], 0, 4),
        ])->map(fn (array $row) => ['label' => $row['office'], 'average' => $row['average'], 'green' => $row['green'], 'orange' => $row['orange'], 'red' => $row['red']]);

        $red = $this->openClocks($viewer, $filters)->where('memo_clocks.tag', MemoTag::Red->value)
            ->leftJoin('positions as clock_positions', 'clock_positions.id', '=', 'memo_clocks.position_id')
            ->leftJoin('organizational_units as clock_units', 'clock_units.id', '=', DB::raw('coalesce(clock_positions.organizational_unit_id, memo_clocks.organizational_unit_id)'))
            ->leftJoin('departments as clock_departments', 'clock_departments.id', '=', 'clock_units.department_id')
            ->get(['memo_clocks.memo_id', 'memo_clocks.due_at', 'clock_departments.name as department']);
        $now = CarbonImmutable::now();
        $byDepartment = $red->groupBy(fn ($clock) => $clock->department ?? 'Ministry offices')->map(fn (Collection $clocks, string $department) => [
            'department' => $department,
            'red' => $clocks->pluck('memo_id')->unique()->count(),
            'longest' => $this->days($clocks->map(fn ($clock) => $this->calendar->workingMinutesBetween(CarbonImmutable::parse($clock->due_at), $now))->max() ?? 0),
        ])->sortByDesc('red')->values()->take(8);

        return ['dwell' => $dwell->values(), 'overdue' => $byDepartment];
    }

    /** @param array<string, mixed> $filters */
    private function register(User $viewer, array $filters, int $limit): array
    {
        $memos = $this->memos($viewer, $filters)->with('parties');
        $confidential = (clone $memos)->where('memos.confidential', true)->count();
        $listed = $memos->where('memos.confidential', false);
        $total = (clone $listed)->count();

        return [
            'columns' => $this->columns(['reference' => 'Reference', 'date' => 'Date', 'type' => 'Type', 'subject' => 'Subject', 'from' => 'From', 'to' => 'To', 'priority' => 'Priority', 'status' => 'Status', 'tag' => 'Tag']),
            'rows' => $listed->orderByDesc('memos.dispatched_at')->limit($limit)->get()->map(fn (Memo $memo) => [
                'memo_id' => $memo->id,
                'reference' => $memo->reference,
                'date' => $this->date($memo->dispatched_at),
                'type' => $memo->paper_origin ? 'Paper memo' : $memo->typeLabel(),
                'subject' => $memo->subject,
                'from' => $memo->origin_label,
                'to' => $memo->parties->where('role', MemoPartyRole::To)->sortBy('sequence')->pluck('label_snapshot')->implode('; '),
                'priority' => $memo->priority?->label(),
                'status' => $memo->disposed_at !== null ? 'Disposed' : $memo->status->label(),
                'tag' => $memo->status->isOpen() ? $memo->current_tag?->label() : null,
            ])->all(),
            'total' => $total,
            'confidential' => $confidential,
        ];
    }

    /** @param array<string, mixed> $filters */
    private function overdue(User $viewer, array $filters, int $limit): array
    {
        $clocks = $this->openClocks($viewer, $filters)->where('memo_clocks.tag', MemoTag::Red->value)
            ->leftJoin('users as holders', 'holders.id', '=', 'memo_clocks.user_id')
            ->leftJoin('organizational_units as gateway_units', 'gateway_units.id', '=', 'memo_clocks.organizational_unit_id')
            ->orderBy('memo_clocks.due_at')
            ->get(['memo_clocks.*', 'memos.reference', 'memos.subject', 'memos.confidential', 'holders.full_name as holder', 'gateway_units.name as gateway_unit']);
        $labels = $this->positionLabels($clocks->pluck('position_id'));
        $now = CarbonImmutable::now();
        $listed = $clocks->where('confidential', false);

        return [
            'columns' => $this->columns(['office' => 'Office', 'holder' => 'Holder', 'kind' => 'Step', 'reference' => 'Reference', 'subject' => 'Subject', 'due' => 'Was due', 'overdue' => 'Overdue (working days)'], ['overdue']),
            'rows' => $listed->take($limit)->map(fn ($clock) => [
                'memo_id' => $clock->memo_id,
                'office' => $labels[$clock->position_id] ?? $clock->gateway_unit ?? '—',
                'holder' => $clock->holder,
                'kind' => MemoClockKind::tryFrom($clock->kind)?->label() ?? $clock->kind,
                'reference' => $clock->reference,
                'subject' => $clock->subject,
                'due' => $this->date(CarbonImmutable::parse($clock->due_at)),
                'overdue' => $this->days($this->calendar->workingMinutesBetween(CarbonImmutable::parse($clock->due_at), $now)),
            ])->values()->all(),
            'total' => $listed->count(),
            'confidential' => $clocks->where('confidential', true)->pluck('memo_id')->unique()->count(),
        ];
    }

    /** @param array<string, mixed> $filters */
    private function turnaround(User $viewer, array $filters): array
    {
        $clocks = $this->periodClocks($viewer, $filters)->get(['memo_clocks.kind', 'memo_clocks.started_at', 'memo_clocks.completed_at', 'memo_clocks.paused_minutes', 'memo_clocks.budget_minutes', 'memo_clocks.red_at']);
        $rows = $clocks->groupBy('kind')->map(function (Collection $group, string $kind) {
            $done = $group->whereNotNull('completed_at');
            $taken = $done->map(fn ($clock) => $this->taken($clock));

            return [
                'kind' => MemoClockKind::tryFrom($kind)?->label() ?? $kind,
                'completed' => $done->count(),
                'open' => $group->whereNull('completed_at')->count(),
                'average' => $taken->isEmpty() ? null : $this->days((int) round($taken->avg())),
                'longest' => $taken->isEmpty() ? null : $this->days((int) $taken->max()),
                'late' => $done->whereNotNull('red_at')->count(),
            ];
        })->sortByDesc('completed')->values()->all();

        return [
            'columns' => $this->columns(['kind' => 'Clock', 'completed' => 'Completed', 'open' => 'Still open', 'average' => 'Average (working days)', 'longest' => 'Longest (working days)', 'late' => 'Finished late'], ['completed', 'open', 'average', 'longest', 'late']),
            'rows' => $rows,
            'note' => 'Working days only: weekends, public holidays and paused time are left out. Confidential memos are counted.',
        ];
    }

    /** @param array<string, mixed> $filters */
    private function volume(User $viewer, array $filters): array
    {
        $memos = $this->memos($viewer, $filters);
        $month = DB::connection()->getDriverName() === 'sqlite' ? "strftime('%Y-%m', memos.dispatched_at)" : "date_format(memos.dispatched_at, '%Y-%m')";
        $sent = (clone $memos)->whereNotNull('memos.origin_position_id')
            ->groupBy('memos.origin_position_id', DB::raw($month))
            ->select(DB::raw("memos.origin_position_id as position_id, {$month} as month, count(*) as total"))->toBase()->get();
        $received = (clone $memos)->join('memo_parties as received', 'received.memo_id', '=', 'memos.id')
            ->where('received.role', MemoPartyRole::To->value)->whereNotNull('received.position_id')
            ->groupBy('received.position_id', DB::raw($month))
            ->select(DB::raw("received.position_id as position_id, {$month} as month, count(distinct memos.id) as total"))->toBase()->get();
        $labels = $this->positionLabels($sent->pluck('position_id')->merge($received->pluck('position_id')));

        $rows = [];
        foreach ([['sent', $sent], ['received', $received]] as [$column, $counts]) {
            foreach ($counts as $count) {
                $key = "{$count->position_id}|{$count->month}";
                $rows[$key] ??= ['office' => $labels[$count->position_id] ?? 'Office removed', 'month' => CarbonImmutable::createFromFormat('Y-m', $count->month)->format('M Y'), 'sort' => $count->month, 'sent' => 0, 'received' => 0];
                $rows[$key][$column] = (int) $count->total;
            }
        }

        return [
            'columns' => $this->columns(['office' => 'Office', 'month' => 'Month', 'sent' => 'Sent', 'received' => 'Received'], ['sent', 'received']),
            'rows' => collect($rows)->sortBy([['sort', 'desc'], ['office', 'asc']])->map(fn (array $row) => collect($row)->except('sort')->all())->values()->all(),
            'note' => 'Counts include confidential memos; none is listed.',
        ];
    }

    /** FR-11.2: the full timeline of one memo, only when the viewer may see that memo's history. */
    private function history(User $viewer, array $filters): array
    {
        $columns = $this->columns(['sequence' => '#', 'when' => 'When', 'event' => 'Event', 'actor' => 'By', 'office' => 'Office'], ['sequence']);
        $reference = trim((string) ($filters['ref'] ?? ''));
        if ($reference === '') {
            return ['columns' => $columns, 'rows' => [], 'note' => 'Enter a memo reference to see its history.'];
        }
        $memo = Memo::query()->where('reference', $reference)->first();
        if ($memo === null || ! Gate::forUser($viewer)->allows('viewHistory', $memo)) {
            return ['columns' => $columns, 'rows' => [], 'note' => 'No memo you may see has that reference.'];
        }
        $tz = config('ememo.timezone');

        return [
            'columns' => $columns,
            'rows' => $memo->history()->orderBy('sequence')->get()->map(fn (MemoHistoryEntry $entry) => [
                'sequence' => $entry->sequence,
                'when' => $entry->created_at?->timezone($tz)->format('j M Y H:i'),
                'event' => $entry->event->label(),
                'actor' => $entry->acting_label ?? ($entry->on_behalf_of_name_snapshot ? "{$entry->actor_name_snapshot} on behalf of {$entry->on_behalf_of_name_snapshot}" : $entry->actor_name_snapshot),
                'office' => ((array) $entry->metadata)['post'] ?? null,
            ])->all(),
            'note' => "{$memo->reference}: {$memo->subject}",
            'memo_id' => $memo->id,
        ];
    }

    /** Gateway or Thru dwell: how long memos wait at each stop, in working days. */
    private function dwell(MemoClockKind $kind, User $viewer, array $filters): array
    {
        $clocks = $this->periodClocks($viewer, $filters)->where('memo_clocks.kind', $kind->value)
            ->leftJoin('organizational_units as dwell_units', 'dwell_units.id', '=', 'memo_clocks.organizational_unit_id')
            ->get(['memo_clocks.position_id', 'memo_clocks.started_at', 'memo_clocks.completed_at', 'memo_clocks.paused_minutes', 'memo_clocks.tag', 'memo_clocks.red_at', 'memo_clocks.orange_at', 'dwell_units.name as unit']);
        $labels = $this->positionLabels($clocks->pluck('position_id'));
        $group = fn ($clock) => $kind === MemoClockKind::Gateway ? ($clock->unit ?? 'Gateway') : ($labels[$clock->position_id] ?? 'Office removed');

        $rows = $clocks->groupBy($group)->map(function (Collection $stops, string $office) use ($kind) {
            $taken = $stops->map(fn ($clock) => $this->taken($clock));
            // Each stop counted once, by the worst colour it reached.
            $red = $stops->whereNotNull('red_at')->count();
            $orange = $stops->whereNull('red_at')->whereNotNull('orange_at')->count();

            return [
                'office' => $kind === MemoClockKind::Thru ? "{$office} (Thru)" : $office,
                'stops' => $stops->count(),
                'open' => $stops->whereNull('completed_at')->count(),
                'average' => $this->days((int) round($taken->avg() ?? 0)),
                'longest' => $this->days((int) ($taken->max() ?? 0)),
                'green' => $stops->count() - $red - $orange,
                'orange' => $orange,
                'red' => $red,
            ];
        })->sortByDesc('average')->values()->all();

        return [
            'columns' => $this->columns(['office' => 'Office', 'stops' => 'Memos', 'open' => 'Waiting now', 'average' => 'Average (working days)', 'longest' => 'Longest (working days)', 'green' => 'On time', 'orange' => 'Due soon', 'red' => 'Overdue'], ['stops', 'open', 'average', 'longest', 'green', 'orange', 'red']),
            'rows' => $rows,
            'note' => 'Counts include confidential memos; none is listed.',
        ];
    }

    /** @param array<string, mixed> $filters */
    private function decisions(User $viewer, array $filters, int $limit): array
    {
        $decisions = $this->memos($viewer, $filters)->join('memo_decisions', 'memo_decisions.memo_id', '=', 'memos.id');
        $confidential = (clone $decisions)->where('memos.confidential', true)->count();
        $listed = $decisions->where('memos.confidential', false);
        $tz = config('ememo.timezone');

        return [
            'columns' => $this->columns(['reference' => 'Reference', 'subject' => 'Subject', 'decision_for' => 'Decision', 'outcome' => 'Outcome', 'decider' => 'Decided by', 'office' => 'Office', 'conditions' => 'Note or conditions', 'date' => 'Recorded']),
            'rows' => (clone $listed)->orderByDesc('memo_decisions.recorded_at')->limit($limit)
                ->get(['memos.id', 'memos.reference', 'memos.subject', 'memo_decisions.decision_for', 'memo_decisions.outcome', 'memo_decisions.decided_by_name_snapshot', 'memo_decisions.office_snapshot', 'memo_decisions.note', 'memo_decisions.recorded_at'])
                ->map(fn ($row) => [
                    'memo_id' => $row->id,
                    'reference' => $row->reference,
                    'subject' => $row->subject,
                    'decision_for' => $row->decision_for === 'minister' ? 'Minister' : 'Office',
                    'outcome' => MemoDecisionOutcome::tryFrom((string) $row->outcome)?->label() ?? $row->outcome,
                    'decider' => $row->decided_by_name_snapshot,
                    'office' => $row->office_snapshot,
                    'conditions' => $row->note,
                    'date' => $row->recorded_at === null ? null : CarbonImmutable::parse($row->recorded_at)->timezone($tz)->format('j M Y'),
                ])->all(),
            'total' => (clone $listed)->count(),
            'confidential' => $confidential,
        ];
    }

    /** @param array<string, mixed> $filters */
    private function circulars(User $viewer, array $filters, int $limit): array
    {
        $parties = $this->memos($viewer, $filters)
            ->where(fn (Builder $memos) => $memos->where('memos.type', MemoType::Circular->value)->orWhere('memos.require_acknowledgement', true))
            ->whereIn('memos.status', MemoStatus::openValues())
            ->join('memo_parties as addressed', 'addressed.memo_id', '=', 'memos.id')
            ->whereIn('addressed.role', [MemoPartyRole::To->value, MemoPartyRole::Cc->value])
            ->whereIn('addressed.state', [MemoPartyState::Current->value, MemoPartyState::Done->value])
            ->whereNull('addressed.acknowledged_at');
        $confidential = (clone $parties)->where('memos.confidential', true)->distinct()->count('memos.id');
        $listed = $parties->where('memos.confidential', false);
        $now = CarbonImmutable::now();

        return [
            'columns' => $this->columns(['reference' => 'Reference', 'subject' => 'Subject', 'office' => 'Office yet to acknowledge', 'role' => 'As', 'since' => 'Received', 'waiting' => 'Waiting (working days)'], ['waiting']),
            'rows' => (clone $listed)->orderBy('memos.dispatched_at')->limit($limit)
                ->get(['memos.id', 'memos.reference', 'memos.subject', 'memos.dispatched_at', 'addressed.label_snapshot', 'addressed.role', 'addressed.reached_at'])
                ->map(fn ($row) => [
                    'memo_id' => $row->id,
                    'reference' => $row->reference,
                    'subject' => $row->subject,
                    'office' => $row->label_snapshot,
                    'role' => MemoPartyRole::tryFrom($row->role)?->label(),
                    'since' => $this->date(CarbonImmutable::parse($row->reached_at ?? $row->dispatched_at)),
                    'waiting' => $this->days($this->calendar->workingMinutesBetween(CarbonImmutable::parse($row->reached_at ?? $row->dispatched_at), $now)),
                ])->all(),
            'total' => (clone $listed)->count(),
            'confidential' => $confidential,
        ];
    }

    /** FR-7.4: counts only, so a gap never reveals which memos wait. */
    private function coverage(User $viewer): array
    {
        $scope = $this->scopeDepartments($viewer);
        $gaps = collect($this->gaps->gaps());
        if ($scope !== null) {
            $inScope = Position::query()->whereIn('id', $gaps->pluck('position_id'))
                ->whereHas('organizationalUnit', fn ($unit) => $unit->whereIn('department_id', $scope ?: [0]))->pluck('id')->flip();
            $gaps = $gaps->filter(fn (array $gap) => $inScope->has($gap['position_id']));
        }

        return [
            'columns' => $this->columns(['office' => 'Office', 'open' => 'Open memos', 'supervisor' => 'Supervisor to act'], ['open']),
            'rows' => $gaps->map(fn (array $gap) => ['office' => $gap['office'], 'open' => $gap['open'], 'supervisor' => $gap['supervisor']])->values()->all(),
            'note' => 'An office is listed when memos wait on it and nobody holds it, substantively or acting. Appoint someone to act from Acting & delegation.',
        ];
    }

    /** @param array<string, mixed> $filters */
    private function unfiled(User $viewer, array $filters, int $limit): array
    {
        $memos = $this->memos($viewer, $filters)->whereNull('memos.subject_file_id')->whereNull('memos.disposed_at')
            ->where('memos.status', '!=', MemoStatus::Recalled->value);
        $confidential = (clone $memos)->where('memos.confidential', true)->count();
        $listed = $memos->where('memos.confidential', false);

        return [
            'columns' => $this->columns(['reference' => 'Reference', 'date' => 'Date', 'subject' => 'Subject', 'from' => 'From', 'status' => 'Status']),
            'rows' => (clone $listed)->orderBy('memos.dispatched_at')->limit($limit)->get()->map(fn (Memo $memo) => [
                'memo_id' => $memo->id,
                'reference' => $memo->reference,
                'date' => $this->date($memo->dispatched_at),
                'subject' => $memo->subject,
                'from' => $memo->origin_label,
                'status' => $memo->status->label(),
            ])->all(),
            'total' => (clone $listed)->count(),
            'confidential' => $confidential,
            'note' => 'Confidential memos are filed by their holder; Records sees only how many there are.',
        ];
    }

    /** Bring-ups due today, and those whose date passed while the memo is still open. */
    private function bringUps(User $viewer, array $filters, int $limit): array
    {
        $today = CarbonImmutable::now(config('ememo.timezone'))->toDateString();
        $bringUps = $this->memos($viewer, [...$filters, 'period' => 'all'])->join('memo_bring_ups', 'memo_bring_ups.memo_id', '=', 'memos.id')
            ->whereNull('memo_bring_ups.cancelled_at')
            ->where(fn (Builder $due) => $due->whereDate('memo_bring_ups.bring_up_on', $today)
                ->orWhere(fn (Builder $missed) => $missed->whereDate('memo_bring_ups.bring_up_on', '<', $today)->whereIn('memos.status', MemoStatus::openValues())
                    ->whereDate('memo_bring_ups.bring_up_on', '>=', CarbonImmutable::parse($today)->subDays(30)->toDateString())));
        $confidential = (clone $bringUps)->where('memos.confidential', true)->count();
        $listed = $bringUps->where('memos.confidential', false)->leftJoin('users as bring_up_users', 'bring_up_users.id', '=', 'memo_bring_ups.user_id');

        return [
            'columns' => $this->columns(['date' => 'Bring-up date', 'status' => 'Status', 'officer' => 'Officer', 'reference' => 'Reference', 'subject' => 'Subject', 'reason' => 'Reason']),
            'rows' => (clone $listed)->orderBy('memo_bring_ups.bring_up_on')->limit($limit)
                ->get(['memos.id', 'memos.reference', 'memos.subject', 'memo_bring_ups.bring_up_on', 'memo_bring_ups.reason', 'bring_up_users.full_name'])
                ->map(fn ($row) => [
                    'memo_id' => $row->id,
                    'date' => CarbonImmutable::parse($row->bring_up_on)->format('j M Y'),
                    'status' => CarbonImmutable::parse($row->bring_up_on)->toDateString() === $today ? 'Due today' : 'Missed',
                    'officer' => $row->full_name,
                    'reference' => $row->reference,
                    'subject' => $row->subject,
                    'reason' => ucfirst(str_replace('_', ' ', (string) $row->reason)),
                ])->all(),
            'total' => (clone $listed)->count(),
            'confidential' => $confidential,
            'note' => 'Missed: the date passed in the last 30 days and the memo is still open.',
        ];
    }

    /** §5.4: offices without an explicit supervisor, where Thru suggestions and escalation climb the unit tree instead. */
    private function reportingLines(User $viewer, array $filters, int $limit): array
    {
        $scope = $this->scopeDepartments($viewer);
        $positions = Position::query()->with('organizationalUnit')->where('active', true)->whereNull('supervisor_position_id')
            ->when($scope !== null, fn ($query) => $query->whereHas('organizationalUnit', fn ($unit) => $unit->whereIn('department_id', $scope ?: [0])))
            ->when($filters['department'] ?? null, fn ($query, $department) => $query->whereHas('organizationalUnit', fn ($unit) => $unit->where('department_id', $department)))
            ->when($filters['division'] ?? null, fn ($query, $division) => $query->whereHas('organizationalUnit', fn ($unit) => $unit->where('division_id', $division)->orWhere('id', $division)))
            ->when($filters['unit'] ?? null, fn ($query, $unit) => $query->where('organizational_unit_id', $unit))
            ->orderBy('hierarchy_level')->orderBy('title')->get()
            ->filter(fn (Position $position) => $this->line->usesFallback($position));
        $labels = $this->offices->labelsFor($positions);

        return [
            'columns' => $this->columns(['office' => 'Office', 'unit' => 'Unit', 'fallback' => 'Supervisor used (from the unit tree)']),
            'rows' => $positions->take($limit)->map(fn (Position $position) => [
                'office' => $labels[$position->id] ?? $position->title,
                'unit' => $position->organizationalUnit?->name,
                'fallback' => ($supervisor = $this->line->supervisorOf($position)) === null ? 'None: escalation stops here' : $this->offices->label($supervisor),
            ])->values()->all(),
            'total' => $positions->count(),
            'note' => 'Set a supervisor on these positions (Positions & Titles) so the Thru chain and escalation follow the real reporting line.',
        ];
    }

    /**
     * Dispatched memos in the viewer's scope matching the filters.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<Memo>
     */
    private function memos(User $viewer, array $filters): Builder
    {
        $query = Memo::query()->select('memos.*')->whereNotNull('memos.dispatched_at');
        $scope = $this->scopeDepartments($viewer);
        if ($scope !== null) {
            $this->touching($query, fn (QueryBuilder $units) => $units->whereIn('organizational_units.department_id', $scope ?: [0]), $scope ?: [0]);
        }
        if ($department = $filters['department'] ?? null) {
            $this->touching($query, fn (QueryBuilder $units) => $units->where('organizational_units.department_id', $department), [(int) $department]);
        }
        if ($division = $filters['division'] ?? null) {
            $this->touching($query, fn (QueryBuilder $units) => $units->where(fn ($match) => $match->where('organizational_units.division_id', $division)->orWhere('organizational_units.id', $division)));
        }
        if ($unit = $filters['unit'] ?? null) {
            $this->touching($query, fn (QueryBuilder $units) => $units->where('organizational_units.id', $unit));
        }
        if ($office = $filters['office'] ?? null) {
            $query->where(fn (Builder $memos) => $memos->where('memos.origin_position_id', $office)
                ->orWhereExists(fn (QueryBuilder $parties) => $parties->from('memo_parties')->whereColumn('memo_parties.memo_id', 'memos.id')->where('memo_parties.position_id', $office)));
        }
        $query->when($filters['category'] ?? null, fn (Builder $memos, $category) => $memos->where('memos.category_id', $category))
            ->when($filters['priority'] ?? null, fn (Builder $memos, $priority) => $memos->where('memos.priority', $priority));
        [$from, $to] = $this->period($filters['period'] ?? null);
        $query->when($from, fn (Builder $memos) => $memos->where('memos.dispatched_at', '>=', $from))
            ->when($to, fn (Builder $memos) => $memos->where('memos.dispatched_at', '<', $to));

        return $query;
    }

    /**
     * Memos that start in, or pass through, an office of the matching units.
     *
     * @param  callable(QueryBuilder): mixed  $units
     * @param  list<int>|null  $departments  also match the memo's origin department
     */
    private function touching(Builder $query, callable $units, ?array $departments = null): void
    {
        $query->where(function (Builder $memos) use ($units, $departments) {
            if ($departments !== null) {
                $memos->whereIn('memos.origin_department_id', $departments);
            }
            $memos->orWhereExists(function (QueryBuilder $origin) use ($units) {
                $origin->from('organizational_units')->whereColumn('organizational_units.id', 'memos.origin_unit_id');
                $units($origin);
            })->orWhereExists(function (QueryBuilder $parties) use ($units) {
                $parties->from('memo_parties')->whereColumn('memo_parties.memo_id', 'memos.id')
                    ->join('positions as party_positions', 'party_positions.id', '=', 'memo_parties.position_id')
                    ->join('organizational_units', 'organizational_units.id', '=', 'party_positions.organizational_unit_id');
                $units($parties);
            });
        });
    }

    /** Open clocks on memos in scope (any period: open is open). */
    private function openClocks(User $viewer, array $filters): QueryBuilder
    {
        return DB::query()->fromSub($this->memos($viewer, [...$filters, 'period' => 'all'])->whereIn('memos.status', MemoStatus::openValues())->toBase(), 'memos')
            ->join('memo_clocks', 'memo_clocks.memo_id', '=', 'memos.id')->whereNull('memo_clocks.completed_at');
    }

    /** Clocks started in the period on memos in scope. */
    private function periodClocks(User $viewer, array $filters): QueryBuilder
    {
        [$from, $to] = $this->period($filters['period'] ?? null);

        return DB::query()->fromSub($this->memos($viewer, [...$filters, 'period' => 'all'])->toBase(), 'memos')
            ->join('memo_clocks', 'memo_clocks.memo_id', '=', 'memos.id')
            ->when($from, fn ($clocks) => $clocks->where('memo_clocks.started_at', '>=', $from))
            ->when($to, fn ($clocks) => $clocks->where('memo_clocks.started_at', '<', $to));
    }

    /** @return array{0: CarbonImmutable|null, 1: CarbonImmutable|null} in the application timezone */
    public function period(?string $period): array
    {
        $tz = config('ememo.timezone');
        $now = CarbonImmutable::now($tz);
        $period ??= $now->format('Y-m');
        $app = config('app.timezone');

        return match (true) {
            $period === 'all' => [null, null],
            $period === 'year' => [$now->startOfYear()->timezone($app), null],
            default => [
                ($start = CarbonImmutable::createFromFormat('Y-m-d H:i:s', "{$period}-01 00:00:00", $tz))->timezone($app),
                $start->addMonthNoOverflow()->timezone($app),
            ],
        };
    }

    public function periodLabel(?string $period): string
    {
        return match ($period ??= CarbonImmutable::now(config('ememo.timezone'))->format('Y-m')) {
            'all' => 'All time',
            'year' => 'This year',
            default => CarbonImmutable::createFromFormat('Y-m-d', "{$period}-01")->format('F Y'),
        };
    }

    /** Working minutes a clock ran, less its paused time. */
    private function taken(object $clock): int
    {
        $end = $clock->completed_at === null ? CarbonImmutable::now() : CarbonImmutable::parse($clock->completed_at);

        return max(0, $this->calendar->workingMinutesBetween(CarbonImmutable::parse($clock->started_at), $end) - (int) $clock->paused_minutes);
    }

    private function days(int $minutes): float
    {
        return round($minutes / max(1, $this->calendar->minutesPerDay()), 1);
    }

    /** @return array<int, string> */
    private function positionLabels(Collection $ids): array
    {
        $ids = $ids->filter()->unique()->values();

        return $ids->isEmpty() ? [] : $this->offices->labelsFor(Position::withTrashed()->whereIn('id', $ids)->get());
    }

    private function date(?CarbonInterface $date): ?string
    {
        return $date?->timezone(config('ememo.timezone'))->format('j M Y');
    }

    /**
     * @param  array<string, string>  $columns
     * @param  list<string>  $numeric
     * @return list<array{key: string, label: string, numeric: bool}>
     */
    private function columns(array $columns, array $numeric = []): array
    {
        return collect($columns)->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label, 'numeric' => in_array($key, $numeric, true)])->values()->all();
    }
}
