import EmptyState from '@/components/ats/empty-state';
import { StatCard } from '@/components/ats/stat-card';
import { ArrowUpRight, ChevronDown, ChevronUp, FileSpreadsheet, FileText } from '@/components/icons';
import { Link } from '@inertiajs/react';
import { useMemo, useState } from 'react';

export interface PerformanceRow {
    id: number;
    full_name: string;
    title: string | null;
    active: boolean;
    department_id: number | null;
    department_name: string;
    division_name: string;
    assigned: number;
    completed: number;
    completed_on_time: number;
    in_progress: number;
    overdue: number;
    average_progress: number;
    on_time_rate: number | null;
    average_days_to_complete: number | null;
}

export interface PerformanceSummaryData {
    staff: number;
    assigned: number;
    completed: number;
    completed_on_time: number;
    overdue: number;
    on_time_rate: number | null;
    average_days_to_complete: number | null;
}

export interface PerformanceBlock {
    scope: { level: 'ministry' | 'department' | 'self'; label: string };
    can_view_staff: boolean;
    summary: PerformanceSummaryData | null;
    me: PerformanceRow | null;
    staff: PerformanceRow[] | null;
}

const rate = (value: number | null) => (value === null ? '—' : `${value}%`);
const days = (value: number | null) => (value === null ? '—' : `${value} ${value === 1 ? 'day' : 'days'}`);

/** Totals and on-time rate for everyone in the viewer's scope. */
export function PerformanceSummary({ summary, scopeLabel }: { summary: PerformanceSummaryData; scopeLabel: string }) {
    return (
        <section aria-labelledby="perf-summary-title">
            <div className="section-title" id="perf-summary-title">
                Performance summary <span className="perf-scope-label">· {scopeLabel}</span>
            </div>
            <div className="report-stat-grid">
                <StatCard label="Staff in scope" value={summary.staff} />
                <StatCard label="Assigned" value={summary.assigned} />
                <StatCard label="Completed" value={summary.completed} />
                <StatCard label="Completed on time" value={summary.completed_on_time} />
                <StatCard label="Overdue" value={summary.overdue} warn={summary.overdue > 0} />
                <StatCard label="On-time rate" value={rate(summary.on_time_rate)} />
                <StatCard label="Average time to complete" value={days(summary.average_days_to_complete)} />
            </div>
        </section>
    );
}

/** The viewer's own record: senior officers receive assignments too. */
export function MyPerformance({ me, detailHref }: { me: PerformanceRow | null; detailHref: string }) {
    return (
        <section className="card perf-me-card" aria-labelledby="perf-me-title">
            <div className="card-hd">
                <div>
                    <span className="result-eyebrow">Your record</span>
                    <h3 id="perf-me-title">My Performance</h3>
                </div>
                {me !== null && (
                    <Link className="btn btn-ghost" href={detailHref}>
                        View my assignments
                        <ArrowUpRight aria-hidden="true" />
                    </Link>
                )}
            </div>
            {me === null ? (
                <EmptyState>You have no assignments yet.</EmptyState>
            ) : (
                <div className="report-stat-grid">
                    <StatCard label="Assigned" value={me.assigned} />
                    <StatCard label="Completed" value={me.completed} />
                    <StatCard label="Completed on time" value={me.completed_on_time} />
                    <StatCard label="Overdue" value={me.overdue} warn={me.overdue > 0} />
                    <StatCard label="On-time rate" value={rate(me.on_time_rate)} />
                    <StatCard label="Average time to complete" value={days(me.average_days_to_complete)} />
                </div>
            )}
        </section>
    );
}

type SortKey =
    | 'full_name'
    | 'department_name'
    | 'assigned'
    | 'completed'
    | 'completed_on_time'
    | 'overdue'
    | 'on_time_rate'
    | 'average_days_to_complete';

const COLUMNS: { key: SortKey; label: string; numeric?: boolean }[] = [
    { key: 'full_name', label: 'Staff member' },
    { key: 'department_name', label: 'Department' },
    { key: 'assigned', label: 'Assigned', numeric: true },
    { key: 'completed', label: 'Completed', numeric: true },
    { key: 'completed_on_time', label: 'On time', numeric: true },
    { key: 'overdue', label: 'Overdue', numeric: true },
    { key: 'on_time_rate', label: 'On-time rate', numeric: true },
    { key: 'average_days_to_complete', label: 'Avg time to complete', numeric: true },
];

interface StaffTableProps {
    rows: PerformanceRow[];
    /** Drill-down link for one member of staff (keeps the period). */
    detailHref: (row: PerformanceRow) => string;
    /** Export link for a format, with the current filters. */
    exportHref: (format: 'xlsx' | 'pdf') => string;
}

/** One sortable row per member of staff in scope (oversight roles only). */
export function StaffPerformanceTable({ rows, detailHref, exportHref }: StaffTableProps) {
    const [sort, setSort] = useState<{ key: SortKey; dir: 'asc' | 'desc' }>({ key: 'assigned', dir: 'desc' });
    const [showIdle, setShowIdle] = useState(false);

    const idleCount = rows.filter((row) => row.assigned === 0).length;
    const sorted = useMemo(() => {
        const visible = showIdle ? rows : rows.filter((row) => row.assigned > 0);
        const factor = sort.dir === 'asc' ? 1 : -1;

        return [...visible].sort((a, b) => {
            const left = a[sort.key];
            const right = b[sort.key];
            // Blank values (no completions yet) always sort last.
            if (left === null && right === null) return a.full_name.localeCompare(b.full_name);
            if (left === null) return 1;
            if (right === null) return -1;
            const order = typeof left === 'number' && typeof right === 'number' ? left - right : String(left).localeCompare(String(right));

            return order === 0 ? a.full_name.localeCompare(b.full_name) : order * factor;
        });
    }, [rows, showIdle, sort]);

    const toggleSort = (key: SortKey, numeric?: boolean) =>
        setSort((current) => (current.key === key ? { key, dir: current.dir === 'asc' ? 'desc' : 'asc' } : { key, dir: numeric ? 'desc' : 'asc' }));

    return (
        <section className="card perf-staff-card" aria-labelledby="perf-staff-title">
            <div className="card-hd">
                <div>
                    <span className="result-eyebrow">Individual staff</span>
                    <h3 id="perf-staff-title">Staff Performance</h3>
                </div>
                <div className="perf-staff-actions">
                    {idleCount > 0 && (
                        <label className="perf-idle-toggle">
                            <input type="checkbox" checked={showIdle} onChange={(event) => setShowIdle(event.target.checked)} />
                            Show {idleCount} with no assignments
                        </label>
                    )}
                    <a className="btn btn-ghost" href={exportHref('xlsx')}>
                        <FileSpreadsheet aria-hidden="true" />
                        Excel
                    </a>
                    <a className="btn btn-ghost" href={exportHref('pdf')}>
                        <FileText aria-hidden="true" />
                        PDF
                    </a>
                </div>
            </div>
            {sorted.length === 0 ? (
                <EmptyState>No staff had assignments in this period.</EmptyState>
            ) : (
                <div className="table-scroll">
                    <table className="tbl perf-staff-table">
                        <thead>
                            <tr>
                                {COLUMNS.map((column) => {
                                    const active = sort.key === column.key;
                                    return (
                                        <th
                                            key={column.key}
                                            className={column.numeric ? 'num' : undefined}
                                            aria-sort={active ? (sort.dir === 'asc' ? 'ascending' : 'descending') : 'none'}
                                        >
                                            <button type="button" className="perf-sort" onClick={() => toggleSort(column.key, column.numeric)}>
                                                {column.label}
                                                {active &&
                                                    (sort.dir === 'asc' ? <ChevronUp aria-hidden="true" /> : <ChevronDown aria-hidden="true" />)}
                                            </button>
                                        </th>
                                    );
                                })}
                                <th>
                                    <span className="sr-only">Details</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {sorted.map((row) => (
                                <tr key={row.id}>
                                    <td>
                                        <strong>{row.full_name}</strong>
                                        {!row.active && <span className="badge muted perf-inactive">Inactive</span>}
                                        {row.title && <div className="perf-staff-title">{row.title}</div>}
                                    </td>
                                    <td>{row.department_name}</td>
                                    <td className="num">{row.assigned}</td>
                                    <td className="num">{row.completed}</td>
                                    <td className="num">{row.completed_on_time}</td>
                                    <td className={row.overdue > 0 ? 'num perf-overdue' : 'num'}>{row.overdue}</td>
                                    <td className="num">{rate(row.on_time_rate)}</td>
                                    <td className="num">{days(row.average_days_to_complete)}</td>
                                    <td>
                                        <Link
                                            className="btn btn-ghost perf-detail"
                                            href={detailHref(row)}
                                            aria-label={`Assignments of ${row.full_name}`}
                                        >
                                            Details
                                        </Link>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </section>
    );
}
