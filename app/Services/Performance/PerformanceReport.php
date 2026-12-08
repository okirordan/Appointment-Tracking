<?php

namespace App\Services\Performance;

use App\Models\Task;
use App\Models\User;
use App\Services\PerformanceService;
use Illuminate\Support\Carbon;

/**
 * The performance part of the Reports page: a summary for the viewer's
 * scope, their own record, and (oversight roles only) one row per member
 * of staff. Every query starts from PerformanceAccess, so URL parameters
 * can narrow the scope but never widen it.
 */
class PerformanceReport
{
    public function __construct(
        private PerformanceAccess $access,
        private PerformanceService $performance,
    ) {}

    /**
     * @param  array<string, string>  $filters  validated report filters
     * @return array<string, mixed>
     */
    public function build(User $viewer, array $filters): array
    {
        $period = $this->period($filters);
        $canViewStaff = $this->access->canViewStaff($viewer);

        $hasAssignments = Task::query()->where('assigned_to_user_id', $viewer->id)->exists();
        $me = $hasAssignments
            ? $this->performance->metricsForMany(collect([$viewer->loadMissing(['department:id,name', 'division:id,name,department_id'])]), $period)[0]
            : null;

        if (! $canViewStaff) {
            return [
                'scope' => ['level' => PerformanceAccess::SELF, 'label' => $this->access->scopeLabel($viewer)],
                'can_view_staff' => false,
                'summary' => $me === null ? null : $this->summaryOf([$me]),
                'me' => $me,
                'staff' => null,
            ];
        }

        $rows = $this->staffRows($viewer, $filters);

        return [
            'scope' => ['level' => $this->access->scope($viewer), 'label' => $this->access->scopeLabel($viewer)],
            'can_view_staff' => true,
            'summary' => $this->summaryOf($rows),
            'me' => $me,
            'staff' => $rows,
        ];
    }

    /**
     * One row per member of staff in scope. Inactive accounts appear only
     * when they had assignments in the period.
     *
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function staffRows(User $viewer, array $filters): array
    {
        $staff = $this->access->staff($viewer)
            ->with(['department:id,name', 'division:id,name,department_id'])
            ->when(($filters['department'] ?? '') !== '', fn ($query) => $query->where('department_id', (int) $filters['department']))
            ->when(($filters['officer'] ?? '') !== '', fn ($query) => $query->whereKey((int) $filters['officer']))
            ->orderBy('full_name')
            ->get();

        return collect($this->performance->metricsForMany($staff, $this->period($filters)))
            ->filter(fn (array $row) => $row['active'] || $row['assigned'] > 0)
            ->values()
            ->all();
    }

    /**
     * Uganda's financial year runs 1 July to 30 June; "2025" is FY 2025/26.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function financialYearOptions(): array
    {
        $current = self::financialYearOf(Carbon::today());
        $earliest = Task::query()->min('created_at');
        $first = $earliest === null ? $current : min($current, self::financialYearOf(Carbon::parse($earliest)));

        return collect(range($current, $first))
            ->map(fn (int $year) => ['value' => (string) $year, 'label' => self::financialYearLabel($year)])
            ->all();
    }

    public static function financialYearLabel(int $year): string
    {
        return sprintf('FY %d/%02d', $year, ($year + 1) % 100);
    }

    /** @return array{from: string, to: string} */
    public static function financialYearRange(int $year): array
    {
        return ['from' => sprintf('%d-07-01', $year), 'to' => sprintf('%d-06-30', $year + 1)];
    }

    private static function financialYearOf(Carbon $date): int
    {
        return $date->month >= 7 ? $date->year : $date->year - 1;
    }

    /**
     * Performance figures use the reporting period only; status, priority
     * and deadline filters belong to the assignment report.
     *
     * @param  array<string, string>  $filters
     * @return array{from: string, to: string}
     */
    private function period(array $filters): array
    {
        return ['from' => $filters['from'] ?? '', 'to' => $filters['to'] ?? ''];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function summaryOf(array $rows): array
    {
        $rows = collect($rows);
        $completed = (int) $rows->sum('completed');
        $onTime = (int) $rows->sum('completed_on_time');
        $timed = $rows->filter(fn (array $row) => $row['average_days_to_complete'] !== null);
        $timedCompletions = (int) $timed->sum('completed');

        return [
            'staff' => $rows->count(),
            'assigned' => (int) $rows->sum('assigned'),
            'completed' => $completed,
            'completed_on_time' => $onTime,
            'overdue' => (int) $rows->sum('overdue'),
            'on_time_rate' => $completed === 0 ? null : (int) round($onTime / $completed * 100),
            // Weighted by completions, so one fast officer cannot skew a department.
            'average_days_to_complete' => $timedCompletions === 0 ? null : round(
                $timed->sum(fn (array $row) => $row['average_days_to_complete'] * $row['completed']) / $timedCompletions,
                1,
            ),
        ];
    }
}
