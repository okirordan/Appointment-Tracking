import { StatusBadge } from '@/components/ats/badges';
import { CountValue } from '@/components/ats/stat-card';
import BasicSettingsShell from '@/pages/mail/basic-settings-shell';
import type { SharedData, TaskRow } from '@/types';
import { Link, usePage } from '@inertiajs/react';

interface Props {
    stats: { total: number; completed: number; overdue: number; active: number };
    upcoming: TaskRow[];
}

/**
 * Officer Workspace dashboard, rendered in the Basic layout so it shares the
 * header, colours and footer with the rest of the interface.
 */
export default function OfficerDashboard({ stats, upcoming }: Props) {
    const { auth } = usePage<SharedData>().props;
    const user = auth.user!;
    const metrics = [
        { key: 'total', label: 'Assigned to Me', value: stats.total },
        { key: 'active', label: 'Active', value: stats.active },
        { key: 'completed', label: 'Completed', value: stats.completed },
        { key: 'overdue', label: 'Overdue', value: stats.overdue, warn: stats.overdue > 0 },
    ];

    return (
        <BasicSettingsShell title="My Dashboard" active="officer-dashboard">
            <div className="officer-basic-dashboard">
                <div className="head">
                    <div>
                        <h1>My Dashboard</h1>
                        <p className="sub">
                            {user.title ?? user.role_label} · {user.department?.name ?? 'Central / Office of the PS'}
                        </p>
                    </div>
                    <Link className="btn" href={route('tasks.index')}>
                        View all my tasks
                    </Link>
                </div>

                <section className="metric-grid officer-metrics" aria-label="My assignment summary">
                    {metrics.map((metric) => (
                        <div key={metric.key} className={metric.warn ? 'card metric is-warn' : 'card metric'}>
                            <span>{metric.label}</span>
                            <strong>
                                <CountValue value={metric.value} />
                            </strong>
                        </div>
                    ))}
                </section>

                <section className="card pad" aria-labelledby="officer-deadlines-heading">
                    <div className="section-head">
                        <h2 id="officer-deadlines-heading">Upcoming deadlines</h2>
                        <span className="sub">Next 7 days</span>
                    </div>
                    {upcoming.length === 0 ? (
                        <p className="empty">No upcoming deadlines.</p>
                    ) : (
                        <div className="tw">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Due</th>
                                        <th>Reference</th>
                                        <th>Title</th>
                                        <th>Status</th>
                                        <th>Progress</th>
                                        <th>
                                            <span className="sr-only">Action</span>
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {upcoming.map((task) => (
                                        <tr key={task.id}>
                                            <td className="due">{task.due_label}</td>
                                            <td className="ref">{task.reference}</td>
                                            <td>
                                                <Link className="table-link" href={route('tasks.show', task.id)}>
                                                    {task.title}
                                                </Link>
                                            </td>
                                            <td>
                                                <StatusBadge label={task.status} badgeClass={task.status_class} />
                                            </td>
                                            <td>{task.progress}%</td>
                                            <td>
                                                <Link className="btn" href={route('tasks.show', task.id)}>
                                                    Update
                                                </Link>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>
            </div>
        </BasicSettingsShell>
    );
}
