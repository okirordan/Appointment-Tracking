<?php

namespace App\Http\Controllers\Oversight;

use App\Enums\Priority;
use App\Enums\Role;
use App\Enums\TaskStatus;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Performance\PerformanceAccess;
use App\Services\Performance\PerformanceReport;
use App\Services\Performance\StaffPerformanceExport;
use App\Services\ReportService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function __construct(
        private ReportService $reports,
        private AuditLogger $audit,
        private PerformanceAccess $access,
        private PerformanceReport $performance,
    ) {}

    public function index(Request $request): Response
    {
        $filters = $this->filters($request);

        return Inertia::render('oversight/reports', [
            'filters' => $filters,
            ...$this->filterOptions($request->user()),
            'generatedAt' => now()->format('d/m/Y H:i'),
            'performance' => $this->performance->build($request->user(), $filters),
            ...$this->reports->build($request->user(), $filters),
        ]);
    }

    /**
     * Staff performance table as Excel or PDF. Same scope and filters as the
     * screen; every export is audited (RPT-007).
     */
    public function staffExport(Request $request): StreamedResponse|HttpResponse
    {
        $format = $request->validate(['format' => ['required', Rule::in(['xlsx', 'pdf'])]])['format'];
        $filters = $this->filters($request);
        $viewer = $request->user();
        $rows = $this->performance->staffRows($viewer, $filters);

        $this->audit->log('report', 'Exported staff performance to '.strtoupper($format), $viewer, null, null, [
            'rows' => count($rows),
            'parameters' => array_filter($filters, fn (string $value) => $value !== ''),
        ]);

        $export = new StaffPerformanceExport(
            $rows,
            $this->access->scopeLabel($viewer),
            $this->periodLabel($filters),
        );
        $name = 'ats-staff-performance-'.now()->format('Ymd-Hi');

        return $format === 'xlsx'
            ? response()->streamDownload(fn () => $export->writeXlsx('php://output'), $name.'.xlsx', [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])
            : response($export->pdf(), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$name.'.pdf"',
            ]);
    }

    /** @param array<string, string> $filters */
    private function periodLabel(array $filters): string
    {
        if ($filters['fy'] !== '') {
            return PerformanceReport::financialYearLabel((int) $filters['fy']);
        }
        if ($filters['from'] === '' && $filters['to'] === '') {
            return 'All time';
        }

        return ($filters['from'] ?: 'Earliest').' to '.($filters['to'] ?: 'today');
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = $this->filters($request);

        $rows = $this->reports->exportRows($request->user(), $filters);

        // RPT-007: every export is audited.
        $this->audit->log('report', 'Exported task report to CSV', $request->user(), null, null, [
            'rows' => count($rows),
            'parameters' => array_filter($filters, fn (string $value) => $value !== ''),
        ]);

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');

            $header = $rows === []
                ? ['Reference', 'Title', 'Level', 'Assignee', 'Department', 'Priority', 'Due Date', 'Status', 'Progress', 'Created At', 'Completed At']
                : array_keys($rows[0]);

            fputcsv($out, $header);

            foreach ($rows as $row) {
                fputcsv($out, array_map($this->escapeCell(...), array_values($row)));
            }

            fclose($out);
        }, 'ats-report-'.now()->format('Ymd-Hi').'.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * RPT-006: neutralise spreadsheet formula injection by prefixing
     * dangerous leading characters with a quote.
     */
    private function escapeCell(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }

    /**
     * Staff and department filters are checked against the viewer's scope:
     * a value outside it is refused, so editing the URL can never load
     * another department's data. People who see only their own record get
     * no staff or department filter at all.
     *
     * @return array{from: string, to: string, fy: string, department: string, officer: string, status: string, priority: string, timeliness: string}
     */
    private function filters(Request $request): array
    {
        $viewer = $request->user();
        $departments = $this->access->departmentIds($viewer);
        $ownOnly = ! $this->access->canViewStaff($viewer);

        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'fy' => ['nullable', 'integer', 'between:2000,2100'],
            'department' => $ownOnly ? ['prohibited'] : [
                'nullable',
                'integer',
                Rule::exists('departments', 'id')->withoutTrashed(),
                ...($departments === null ? [] : [Rule::in($departments)]),
            ],
            'officer' => $ownOnly ? ['prohibited'] : [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->withoutTrashed(),
                function (string $attribute, mixed $value, Closure $fail) use ($viewer) {
                    if (! $this->access->staff($viewer)->whereKey((int) $value)->exists()) {
                        $fail('That member of staff is outside your reporting scope.');
                    }
                },
            ],
            'status' => ['nullable', Rule::enum(TaskStatus::class)],
            'priority' => ['nullable', Rule::enum(Priority::class)],
            'timeliness' => ['nullable', Rule::in(['overdue', 'due_soon', 'no_due_date'])],
        ], [
            'department.in' => 'That department is outside your reporting scope.',
            'department.prohibited' => 'Your reports cover your own assignments only.',
            'officer.prohibited' => 'Your reports cover your own assignments only.',
        ]);

        $filters = collect(['from', 'to', 'fy', 'department', 'officer', 'status', 'priority', 'timeliness'])
            ->mapWithKeys(fn (string $key) => [$key => isset($validated[$key]) ? (string) $validated[$key] : ''])
            ->all();

        // A financial year sets the period (1 July to 30 June).
        if ($filters['fy'] !== '') {
            $filters = [...$filters, ...PerformanceReport::financialYearRange((int) $filters['fy'])];
        }

        return $filters;
    }

    /** @return array<string, mixed> */
    private function filterOptions(User $viewer): array
    {
        $ownOnly = ! $this->access->canViewStaff($viewer);
        $scope = $this->access->departmentIds($viewer);

        $departmentOptions = $ownOnly ? collect() : Department::query()
            ->when($scope !== null, fn ($query) => $query->whereKey($scope))
            ->orderBy('name')
            ->get(['id', 'name', 'active']);

        $officerOptions = $ownOnly ? collect() : $this->access->staff($viewer)
            ->whereIn('role', [Role::Officer->value, Role::Secretary->value, Role::Commissioner->value, Role::Clerk->value])
            ->with('department:id,name')
            ->orderBy('full_name')
            ->get(['id', 'full_name', 'department_id', 'active'])
            ->map(fn (User $officer) => [
                'id' => $officer->id,
                'name' => $officer->full_name,
                'department_id' => $officer->department_id,
                'department_name' => $officer->department?->name ?? 'Central / Office of the PS',
                'active' => $officer->active,
            ]);

        return [
            'financialYearOptions' => PerformanceReport::financialYearOptions(),
            'departmentOptions' => $departmentOptions,
            'officerOptions' => $officerOptions,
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
