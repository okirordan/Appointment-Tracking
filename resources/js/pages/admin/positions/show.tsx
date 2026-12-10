import AppShell from '@/components/ats/app-shell';
import EmptyState from '@/components/ats/empty-state';
import { ArrowLeft, UserPlus } from '@/components/icons';
import { useConfirm } from '@/hooks/use-confirm';
import { Link, router } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';
import AssignModal from './assign-modal';
import DatesModal from './dates-modal';
import EndModal, { type OpenAppointment } from './end-modal';
import MergeModal from './merge-modal';
import PositionFormModal from './position-form-modal';
import type { PositionFormOptions, PositionRecord } from './types';

interface Props {
    position: PositionRecord & { merged_into: { id: number; title: string } | null };
    appointments: OpenAppointment[];
    past: Pick<OpenAppointment, 'id' | 'name' | 'acting' | 'from' | 'to'>[];
    reports: { id: number; title: string; abbreviation: string | null }[];
    mergedFrom: { id: number; title: string }[];
    openMemos: number;
    blockers: string[];
    history: { when: string | null; what: string; who: string; reason: string | null }[];
    form: PositionFormOptions;
    today: string;
}

const STATES = { holder: 'Holder', acting: 'Acting', planned: 'Starts later' };

export default function PositionShow({ position, appointments, past, reports, mergedFrom, openMemos, blockers, history, form, today }: Props) {
    const [dialog, setDialog] = useState<'edit' | 'assign' | 'merge' | null>(null);
    const [staff, setStaff] = useState<{ action: 'dates' | 'another' | 'main' | 'end'; row: OpenAppointment } | null>(null);
    const closeStaff = () => setStaff(null);
    const confirm = useConfirm();
    const vacant = !appointments.some((row) => row.state === 'holder');
    const merged = position.merged_into !== null;

    const toggle = async () => {
        const ok = await confirm({
            title: position.active ? `Deactivate ${position.title}?` : `Activate ${position.title}?`,
            message: position.active
                ? 'Nobody can be assigned to it or send memos to it. Its records are kept.'
                : 'It can be assigned and addressed again.',
            confirmLabel: position.active ? 'Deactivate' : 'Activate',
            variant: position.active ? 'danger' : 'default',
        });
        if (ok) router.post(route('admin.positions.toggle', position.id), {}, { preserveScroll: true });
    };

    return (
        <AppShell title={position.title} appearance="flat">
            <div className="government-flat admin-users-flat">
                <div className="page-hd">
                    <div>
                        <Link href={route('admin.positions.index')} className="btn btn-ghost mb-3">
                            <ArrowLeft aria-hidden="true" /> Positions &amp; Titles
                        </Link>
                        <h1>{position.title}</h1>
                        <p className="page-subtitle">
                            {[position.abbreviation, position.office].filter(Boolean).join(' · ')}{' '}
                            {!merged && !position.active && <span className="badge st-archived">Not in use</span>}
                            {position.active && vacant && <span className="badge st-pending">Vacant</span>}
                        </p>
                    </div>
                    {!merged && (
                        <div className="flex flex-wrap gap-2">
                            {position.active && (
                                <button type="button" className="btn btn-primary" onClick={() => setDialog('assign')}>
                                    <UserPlus aria-hidden="true" /> Assign officer
                                </button>
                            )}
                            <button type="button" className="btn btn-ghost" onClick={() => setDialog('edit')}>
                                Edit
                            </button>
                            {position.active && (
                                <button type="button" className="btn btn-ghost" onClick={() => setDialog('merge')}>
                                    Merge
                                </button>
                            )}
                            <button
                                type="button"
                                className="btn btn-ghost"
                                disabled={blockers.length > 0}
                                aria-describedby={blockers.length > 0 ? 'position-blockers' : undefined}
                                onClick={toggle}
                            >
                                {position.active ? 'Deactivate' : 'Activate'}
                            </button>
                        </div>
                    )}
                </div>

                {position.merged_into && (
                    <p className="annotation">
                        Merged into <PostLink id={position.merged_into.id}>{position.merged_into.title}</PostLink>. Kept for old records.
                    </p>
                )}

                <Section title="Details">
                    <div className="meta-grid">
                        <Detail label="Abbreviation">{position.abbreviation ?? 'None'}</Detail>
                        <Detail label="Title on documents">{position.official_title ?? position.title}</Detail>
                        <Detail label="Grade">{position.level}</Detail>
                        <Detail label="Department">{position.department ?? 'None'}</Detail>
                        <Detail label="Office">
                            {position.office ?? 'None'}
                            {position.is_head && ' (head)'}
                        </Detail>
                        <Detail label="Reports to">
                            {position.supervisor_position_id ? (
                                <PostLink id={position.supervisor_position_id}>{position.supervisor}</PostLink>
                            ) : (
                                'Not set'
                            )}
                        </Detail>
                        <Detail label="System access">{position.role ?? 'None'}</Detail>
                        <Detail label="Number of holders">{position.capacity ?? 'No limit'}</Detail>
                        <Detail label="Open memos">{openMemos}</Detail>
                    </div>
                    {blockers.length > 0 && (
                        <div id="position-blockers" className="mt-3 text-sm text-[var(--label)]">
                            Before it can be deactivated:
                            <ul className="m-0 pl-4">
                                {blockers.map((blocker) => (
                                    <li key={blocker}>{blocker}</li>
                                ))}
                            </ul>
                        </div>
                    )}
                </Section>

                <Section title="Holders">
                    {appointments.length === 0 ? (
                        <EmptyState>Nobody holds this position</EmptyState>
                    ) : (
                        <div style={{ overflowX: 'auto' }}>
                            <table className="tbl">
                                <thead>
                                    <tr>
                                        <th>Officer</th>
                                        <th>Status</th>
                                        <th>From</th>
                                        <th>Until</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {appointments.map((row) => (
                                        <tr key={row.id}>
                                            <td>
                                                <Link href={route('admin.users.show', row.user_id)} className="text-[var(--pri)] underline">
                                                    {row.name}
                                                </Link>
                                            </td>
                                            <td>
                                                {STATES[row.state]}
                                                {!row.main && !row.acting && (
                                                    <small className="block text-[var(--label)]">Main post: {row.holds ?? 'none'}</small>
                                                )}
                                            </td>
                                            <td>{row.from ?? 'Not recorded'}</td>
                                            <td>{row.to ?? 'No end date'}</td>
                                            <td>
                                                <div className="admin-user-actions">
                                                    {row.editable && (
                                                        <button
                                                            type="button"
                                                            className="btn btn-ghost"
                                                            aria-label={`Edit dates of ${row.name}`}
                                                            onClick={() => setStaff({ action: 'dates', row })}
                                                        >
                                                            Edit dates
                                                        </button>
                                                    )}
                                                    {row.state === 'holder' && (
                                                        <button
                                                            type="button"
                                                            className="btn btn-ghost"
                                                            aria-label={`Assign ${row.name} another position`}
                                                            onClick={() => setStaff({ action: 'another', row })}
                                                        >
                                                            Another position
                                                        </button>
                                                    )}
                                                    {row.state === 'holder' && !row.main && position.active && (
                                                        <button
                                                            type="button"
                                                            className="btn btn-ghost"
                                                            aria-label={`Make this the main post of ${row.name}`}
                                                            onClick={() => setStaff({ action: 'main', row })}
                                                        >
                                                            Make main
                                                        </button>
                                                    )}
                                                    <button
                                                        type="button"
                                                        className="btn btn-ghost"
                                                        aria-label={`${row.state === 'planned' ? 'Cancel' : 'End'} appointment of ${row.name}`}
                                                        onClick={() => setStaff({ action: 'end', row })}
                                                    >
                                                        {row.state === 'planned' ? 'Cancel' : 'End'}
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </Section>

                {past.length > 0 && (
                    <Section title="Past holders">
                        <Lines>
                            {past.map((row) => (
                                <li key={row.id} className="border-t border-[var(--border)] py-2 first:border-t-0">
                                    {row.name}
                                    {row.acting && ' (acting)'}
                                    <small className="block text-[var(--label)]">
                                        {row.from ?? 'Start not recorded'} to {row.to ?? 'end not recorded'}
                                    </small>
                                </li>
                            ))}
                        </Lines>
                    </Section>
                )}

                {(reports.length > 0 || mergedFrom.length > 0) && (
                    <Section title="Related positions">
                        {reports.length > 0 && (
                            <p className="m-0 text-sm">
                                Reporting to this position:{' '}
                                {reports.map((row, index) => (
                                    <span key={row.id}>
                                        {index > 0 && ', '}
                                        <PostLink id={row.id}>{row.abbreviation ? `${row.title} (${row.abbreviation})` : row.title}</PostLink>
                                    </span>
                                ))}
                            </p>
                        )}
                        {mergedFrom.length > 0 && (
                            <p className="mt-2 mb-0 text-sm">Merged into this one: {mergedFrom.map((row) => row.title).join(', ')}</p>
                        )}
                    </Section>
                )}

                <Section title="History">
                    {history.length === 0 ? (
                        <EmptyState>No changes recorded yet</EmptyState>
                    ) : (
                        <Lines>
                            {history.map((row, index) => (
                                <li key={index} className="border-t border-[var(--border)] py-2 first:border-t-0">
                                    {row.what}
                                    <small className="block text-[var(--label)]">{[row.when, row.who, row.reason].filter(Boolean).join(' · ')}</small>
                                </li>
                            ))}
                        </Lines>
                    )}
                </Section>

                {dialog === 'edit' && <PositionFormModal position={position} options={form} onClose={() => setDialog(null)} />}
                {dialog === 'assign' && (
                    <AssignModal position={{ id: position.id, label: position.title }} officer={null} today={today} onClose={() => setDialog(null)} />
                )}
                {dialog === 'merge' && <MergeModal position={position} onClose={() => setDialog(null)} />}
                {staff?.action === 'dates' && <DatesModal appointment={staff.row} onClose={closeStaff} />}
                {staff?.action === 'end' && <EndModal appointment={staff.row} today={today} onClose={closeStaff} />}
                {(staff?.action === 'another' || staff?.action === 'main') && (
                    <AssignModal
                        position={staff.action === 'main' ? { id: position.id, label: position.title } : null}
                        officer={{ id: staff.row.user_id, label: staff.row.name, holds: staff.row.holds }}
                        today={today}
                        onClose={closeStaff}
                    />
                )}
            </div>
        </AppShell>
    );
}

function Section({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section className="card mb-4">
            <h2 className="mt-0 mb-3 text-base font-semibold text-[var(--title)]">{title}</h2>
            {children}
        </section>
    );
}

function Lines({ children }: { children: ReactNode }) {
    return <ul className="m-0 list-none p-0 text-sm">{children}</ul>;
}

function Detail({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div>
            <span>{label}</span>
            {children}
        </div>
    );
}

function PostLink({ id, children }: { id: number; children: ReactNode }) {
    return (
        <Link href={route('admin.positions.show', id)} className="text-[var(--pri)] underline">
            {children}
        </Link>
    );
}
