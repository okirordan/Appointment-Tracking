import { StatusBadge } from '@/components/ats/badges';
import PageHero from '@/components/ats/page-hero';
import { CountValue } from '@/components/ats/stat-card';
import BasicSettingsShell from '@/pages/mail/basic-settings-shell';
import type { SharedData, TaskRow } from '@/types';
import { Link, usePage } from '@inertiajs/react';
import { useState } from 'react';

type AssignmentState = 'active' | 'overdue' | 'completed';
type AssignmentRow = TaskRow & { state: AssignmentState };
type Filter = 'all' | AssignmentState;

interface Props {
    stats: { total: number; completed: number; overdue: number; active: number };
    upcoming: TaskRow[];
    assignments?: AssignmentRow[];
}

const FILTERS: { key: Filter; label: string }[] = [
    { key: 'all', label: 'All' },
    { key: 'active', label: 'Active' },
    { key: 'overdue', label: 'Overdue' },
    { key: 'completed', label: 'Completed' },
];

function share(value: number, total: number): number {
    return total > 0 ? Math.round((value / total) * 100) : 0;
}

/**
 * Officer Workspace dashboard, rendered in the Basic layout so it shares the
 * header, colours and footer with the rest of the interface.
 */
export default function OfficerDashboard({ stats, upcoming, assignments = [] }: Props) {
    const { auth } = usePage<SharedData>().props;
    const user = auth.user!;
    const [filter, setFilter] = useState<Filter>('all');
    const metrics = [
        { key: 'total', label: 'Assigned to Me', value: stats.total, pct: stats.total > 0 ? 100 : 0, note: 'All assignments' },
        { key: 'active', label: 'Active', value: stats.active, pct: share(stats.active, stats.total), note: 'of assigned' },
        { key: 'completed', label: 'Completed', value: stats.completed, pct: share(stats.completed, stats.total), note: 'of assigned' },
        {
            key: 'overdue',
            label: 'Overdue',
            value: stats.overdue,
            pct: share(stats.overdue, stats.total),
            note: 'of assigned',
            warn: stats.overdue > 0,
        },
    ];
    const counts: Record<Filter, number> = {
        all: assignments.length,
        active: assignments.filter((row) => row.state === 'active').length,
        overdue: assignments.filter((row) => row.state === 'overdue').length,
        completed: assignments.filter((row) => row.state === 'completed').length,
    };
    const rows = filter === 'all' ? assignments : assignments.filter((row) => row.state === filter);

    return (
        <BasicSettingsShell title="My Dashboard" active="officer-dashboard">
            <div className="officer-basic-dashboard">
                <PageHero
                    illustration="envelope-checklist"
                    title="My Dashboard"
                    subtitle={`${user.title ?? user.role_label} · ${user.department?.name ?? 'Central / Office of the PS'}`}
                    actions={
                        <Link className="btn" href={route('tasks.index')}>
                            View all my tasks
                        </Link>
                    }
                />

                <section className="metric-grid officer-metrics" aria-label="My assignment summary">
                    {metrics.map((metric) => (
                        <div key={metric.key} data-kpi={metric.key} className={metric.warn ? 'card metric is-warn' : 'card metric'}>
                            <span>{metric.label}</span>
                            <strong>
                                <CountValue value={metric.value} />
                            </strong>
                            <div
                                className="metric-bar"
                                role="progressbar"
                                aria-label={`${metric.label}: ${metric.pct}% ${metric.note}`}
                                aria-valuemin={0}
                                aria-valuemax={100}
                                aria-valuenow={metric.pct}
                            >
                                <i style={{ width: `${metric.pct}%` }} />
                            </div>
                            <small className="metric-note">{metric.key === 'total' ? metric.note : `${metric.pct}% ${metric.note}`}</small>
                        </div>
                    ))}
                </section>

                <div className="officer-board">
                    <section className="card pad officer-assignments" aria-labelledby="officer-assignments-heading">
                        <div className="section-head">
                            <h2 id="officer-assignments-heading">My assignments</h2>
                            <div className="filter-tabs" role="tablist" aria-label="Filter assignments">
                                {FILTERS.map((item) => (
                                    <button
                                        key={item.key}
                                        type="button"
                                        role="tab"
                                        id={`officer-tab-${item.key}`}
                                        aria-selected={filter === item.key}
                                        aria-controls="officer-assignments-panel"
                                        className={filter === item.key ? 'filter-tab is-active' : 'filter-tab'}
                                        onClick={() => setFilter(item.key)}
                                    >
                                        {item.label}
                                        <span className="filter-count">{counts[item.key]}</span>
                                    </button>
                                ))}
                            </div>
                        </div>
                        <div id="officer-assignments-panel" role="tabpanel" aria-labelledby={`officer-tab-${filter}`}>
                            {rows.length === 0 ? (
                                <p className="empty">{filter === 'all' ? 'No assignments yet.' : `No ${filter} assignments.`}</p>
                            ) : (
                                <div className="tw">
                                    <table>
                                        <thead>
                                            <tr>
                                                <th>Reference</th>
                                                <th>Title</th>
                                                <th>Status</th>
                                                <th>Due</th>
                                                <th>Progress</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {rows.map((task) => (
                                                <tr key={task.id}>
                                                    <td className="ref">{task.reference}</td>
                                                    <td>
                                                        <Link className="table-link" href={route('tasks.show', task.id)}>
                                                            {task.title}
                                                        </Link>
                                                    </td>
                                                    <td>
                                                        <StatusBadge label={task.status} badgeClass={task.status_class} />
                                                    </td>
                                                    <td className={task.state === 'overdue' ? 'due is-overdue' : 'due'}>{task.due_label}</td>
                                                    <td>
                                                        <span className="row-progress" aria-hidden="true">
                                                            <i style={{ width: `${task.progress}%` }} />
                                                        </span>
                                                        <span className="num">{task.progress}%</span>
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </div>
                    </section>

                    <aside className="card pad officer-deadlines" aria-labelledby="officer-deadlines-heading">
                        <div className="section-head">
                            <h2 id="officer-deadlines-heading">Upcoming deadlines</h2>
                            <span className="sub">Next 7 days</span>
                        </div>
                        {upcoming.length === 0 ? (
                            <p className="empty">No upcoming deadlines.</p>
                        ) : (
                            <ul className="deadline-list">
                                {upcoming.map((task) => (
                                    <li key={task.id}>
                                        <span className="due">{task.due_label}</span>
                                        <span className="deadline-body">
                                            <span className="ref">{task.reference}</span>
                                            <Link className="table-link" href={route('tasks.show', task.id)}>
                                                {task.title}
                                            </Link>
                                        </span>
                                        <Link className="btn" href={route('tasks.show', task.id)} aria-label={`Update ${task.reference}`}>
                                            Update
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </aside>
                </div>
            </div>
        </BasicSettingsShell>
    );
}
