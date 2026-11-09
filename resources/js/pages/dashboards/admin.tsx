import AppShell from '@/components/ats/app-shell';
import EmptyState from '@/components/ats/empty-state';
import Pagination from '@/components/ats/pagination';
import { StatCard, StatGrid } from '@/components/ats/stat-card';
import { Timeline, TimelineItem } from '@/components/ats/timeline';
import { Activity, FileSpreadsheet, KeyRound, Network, Settings, UserPlus } from '@/components/icons';
import type { PaginatedData } from '@/types';
import { Link, router } from '@inertiajs/react';

interface Props {
    stats: {
        total_users: number;
        active_users: number;
        inactive_users?: number;
        locked_users?: number;
        password_pending?: number;
        never_signed_in?: number;
        signed_in_7_days?: number;
        unplaced_users?: number;
        failed_sign_ins_7_days?: number;
        departments: number;
        tasks: number;
    };
    roles?: Array<{ role: string; label: string; count: number }>;
    generated_at?: string;
    recent_activity: PaginatedData<{ id?: number; text: string; category?: string; outcome?: string; who: string; when_label: string }>;
    departments: PaginatedData<{ id?: number; name: string; code: string; officer_count: number; staff_count?: number }>;
}

const users = (status?: string) => route('admin.users.index', status ? { status } : {});
const percent = (part: number, whole: number) => (whole > 0 ? Math.round((part / whole) * 100) : 0);

export default function AdminDashboard({ stats, roles = [], generated_at, recent_activity, departments }: Props) {
    const activeTotal = stats.active_users;
    const roleTotal = roles.reduce((sum, role) => sum + role.count, 0);

    return (
        <AppShell title="Admin Dashboard" appearance="flat">
            <div className="flat-dashboard admin-dashboard">
                <div className="page-hd flat-dashboard-heading">
                    <div>
                        <h1>Admin Dashboard</h1>
                        <div className="page-sub">
                            System accounts, organizational structure and operational activity
                            {generated_at ? ` · Figures as at ${generated_at}` : ''}
                        </div>
                    </div>
                </div>

                <h2 className="admin-metric-heading">Accounts</h2>
                <div className="admin-dashboard-metrics">
                    <StatGrid>
                        <StatCard label="Total User Accounts" value={stats.total_users} href={users()} />
                        <StatCard
                            label="Active Accounts"
                            value={stats.active_users}
                            hint={`${percent(stats.active_users, stats.total_users)}% of all accounts`}
                            href={users('active')}
                        />
                        <StatCard label="Deactivated Accounts" value={stats.inactive_users ?? 0} href={users('inactive')} />
                        <StatCard label="Active Departments" value={stats.departments} href={route('admin.organization-structure.index')} />
                    </StatGrid>
                </div>

                <h2 className="admin-metric-heading">Access &amp; security</h2>
                <div className="admin-dashboard-metrics">
                    <StatGrid>
                        <StatCard
                            label="Never Signed In"
                            value={stats.never_signed_in ?? 0}
                            warn={(stats.never_signed_in ?? 0) > 0}
                            hint={`${percent(stats.never_signed_in ?? 0, activeTotal)}% of active accounts`}
                            href={users('never_signed_in')}
                        />
                        <StatCard
                            label="Password Change Pending"
                            value={stats.password_pending ?? 0}
                            warn={(stats.password_pending ?? 0) > 0}
                            href={users('password')}
                        />
                        <StatCard
                            label="Locked Accounts"
                            value={stats.locked_users ?? 0}
                            warn={(stats.locked_users ?? 0) > 0}
                            hint={`${stats.failed_sign_ins_7_days ?? 0} failed sign-ins in 7 days`}
                            href={users('locked')}
                        />
                        <StatCard
                            label="No Organizational Placement"
                            value={stats.unplaced_users ?? 0}
                            warn={(stats.unplaced_users ?? 0) > 0}
                            hint={`${stats.signed_in_7_days ?? 0} accounts signed in this week`}
                            href={users('unplaced')}
                        />
                    </StatGrid>
                </div>

                <div className="admin-dashboard-stack">
                    <div className="card flat-dashboard-section">
                        <div className="card-hd">
                            <div>
                                <h2 className="admin-section-heading">Quick Actions</h2>
                                <p className="admin-dashboard-section-copy">Common account, structure and audit actions.</p>
                            </div>
                        </div>
                        <div className="admin-quick-actions">
                            <button type="button" className="btn btn-ghost" onClick={() => router.get(route('admin.users.index'), { new: 1 })}>
                                <UserPlus aria-hidden="true" />
                                Create User Account
                            </button>
                            <button type="button" className="btn btn-ghost" onClick={() => router.get(users('password'))}>
                                <KeyRound aria-hidden="true" />
                                Manage Passwords
                            </button>
                            <button type="button" className="btn btn-ghost" onClick={() => router.get(route('admin.organization-structure.index'))}>
                                <Network aria-hidden="true" />
                                Organization Structure
                            </button>
                            <button type="button" className="btn btn-ghost" onClick={() => router.get(route('admin.audit.index'))}>
                                <Activity aria-hidden="true" />
                                Audit Log
                            </button>
                            <button type="button" className="btn btn-ghost" onClick={() => router.get(route('admin.imports.index'))}>
                                <FileSpreadsheet aria-hidden="true" />
                                Data Imports
                            </button>
                            <button type="button" className="btn btn-ghost" onClick={() => router.get(route('admin.settings.index'))}>
                                <Settings aria-hidden="true" />
                                System Settings
                            </button>
                        </div>
                    </div>

                    <div className="admin-dashboard-columns">
                        <div className="card flat-dashboard-section admin-dashboard-list-card">
                            <div className="card-hd">
                                <div>
                                    <h2 className="admin-section-heading">Accounts by Role</h2>
                                    <p className="admin-dashboard-section-copy">Active accounts grouped by system role.</p>
                                </div>
                            </div>
                            <div className="admin-role-report">
                                {roles.map((role) => (
                                    <div key={role.role} className="admin-role-row">
                                        <div className="admin-role-copy">
                                            <span>{role.label}</span>
                                            <strong>{role.count}</strong>
                                        </div>
                                        <div
                                            className="admin-role-track"
                                            role="img"
                                            aria-label={`${role.label}: ${role.count} accounts, ${percent(role.count, roleTotal)}%`}
                                        >
                                            <span style={{ width: `${Math.max(2, percent(role.count, roleTotal))}%` }} />
                                        </div>
                                    </div>
                                ))}
                            </div>
                            {roles.length === 0 && <EmptyState>No active accounts</EmptyState>}
                        </div>

                        <div className="card flat-dashboard-section admin-dashboard-list-card">
                            <div className="card-hd">
                                <div>
                                    <h2 className="admin-section-heading">Recent Administrative Activity</h2>
                                    <p className="admin-dashboard-section-copy">
                                        Account, structure, role and settings changes. Sign-ins are in the audit log.
                                    </p>
                                </div>
                                <Link className="btn btn-ghost" href={route('admin.audit.index', { tab: 'activity' })}>
                                    View audit log
                                </Link>
                            </div>
                            <Timeline>
                                {recent_activity.data.map((activity, index) => (
                                    <TimelineItem
                                        key={activity.id ?? `${activity.when_label}-${index}`}
                                        text={activity.text}
                                        meta={[activity.category, activity.who, activity.when_label, activity.outcome === 'failure' ? 'Failed' : null]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    />
                                ))}
                            </Timeline>
                            {recent_activity.data.length === 0 && <EmptyState>No recent administrative activity</EmptyState>}
                            <Pagination meta={recent_activity.meta} pageParam="activity_page" only={['recent_activity']} />
                        </div>
                    </div>

                    <div className="card flat-dashboard-section admin-dashboard-list-card">
                        <div className="card-hd">
                            <div>
                                <h2 className="admin-section-heading">Departments</h2>
                                <p className="admin-dashboard-section-copy">Active departments with their active staff and officer counts.</p>
                            </div>
                        </div>
                        <div className="admin-department-list">
                            {departments.data.map((department) => (
                                <div key={department.id ?? department.code} className="list-row">
                                    <div className="admin-department-copy">
                                        <div className="admin-department-name">{department.name}</div>
                                        <div className="ref">{department.code}</div>
                                    </div>
                                    <span className="admin-department-count">
                                        {department.staff_count !== undefined && (
                                            <>
                                                <strong>{department.staff_count}</strong> staff ·{' '}
                                            </>
                                        )}
                                        {department.officer_count} {department.officer_count === 1 ? 'officer' : 'officers'}
                                    </span>
                                </div>
                            ))}
                        </div>
                        {departments.data.length === 0 && <EmptyState>No active departments</EmptyState>}
                        <Pagination meta={departments.meta} pageParam="department_page" only={['departments']} />
                    </div>
                </div>
            </div>
        </AppShell>
    );
}
