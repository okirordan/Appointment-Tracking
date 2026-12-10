import AppShell from '@/components/ats/app-shell';
import EmptyState from '@/components/ats/empty-state';
import Pagination from '@/components/ats/pagination';
import { Plus } from '@/components/icons';
import { cn } from '@/lib/utils';
import type { PaginatedData } from '@/types';
import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import AssignModal from './assign-modal';
import PositionFormModal from './position-form-modal';
import TitlesTab, { type TitleRow } from './titles-tab';
import type { Option, PositionFormOptions, PositionRecord } from './types';
import WordsTab, { type WordRow } from './words-tab';

type Tab = 'positions' | 'staff' | 'titles' | 'words';

interface PositionRow extends PositionRecord {
    conflict: boolean;
    holders: string[];
    acting: string[];
}

interface StaffRow {
    id: number;
    name: string;
    title: string | null;
    department: string | null;
    office: string | null;
    suggestions: (Option & { vacant: boolean })[];
}

interface Props {
    tab: Tab;
    search: string;
    filter: string;
    department: number | null;
    counts: Record<'vacant' | 'conflict' | 'missing' | Tab, number>;
    rows: PaginatedData<unknown>;
    departments: { id: number; name: string }[];
    form: PositionFormOptions | null;
    wordTargets: Record<string, Option[]> | null;
    today: string;
}

const TABS: { key: Tab; label: string; search: string }[] = [
    { key: 'positions', label: 'Positions', search: 'Search position, abbreviation or holder' },
    { key: 'staff', label: 'Staff without a post', search: 'Search name or title' },
    { key: 'titles', label: 'Titles to match', search: 'Search title or abbreviation' },
    { key: 'words', label: 'Search words', search: 'Search words' },
];

export default function PositionsIndex(props: Props) {
    const { tab, search, filter, department, counts, departments, today } = props;
    const [q, setQ] = useState(search);
    const [creating, setCreating] = useState(false);
    const [editing, setEditing] = useState<PositionRow | null>(null);
    const [filling, setFilling] = useState<PositionRow | null>(null);
    const [assigning, setAssigning] = useState<StaffRow | null>(null);
    const searchLabel = TABS.find((item) => item.key === tab)?.search ?? 'Search';

    const visit = (next: { tab?: Tab; q?: string; filter?: string; department?: string }) => {
        const params = { tab, q, filter, department: department ? String(department) : '', ...next };
        router.get(route('admin.positions.index'), Object.fromEntries(Object.entries(params).filter(([, value]) => value !== '')), {
            preserveState: next.tab === undefined,
        });
    };
    const filters: { value: string; label: string }[] =
        tab === 'positions'
            ? [
                  { value: '', label: 'All in use' },
                  { value: 'vacant', label: `Vacant (${counts.vacant})` },
                  { value: 'conflict', label: `Too many holders (${counts.conflict})` },
                  { value: 'missing', label: `No abbreviation (${counts.missing})` },
                  { value: 'inactive', label: 'Not in use' },
              ]
            : tab === 'titles'
              ? [
                    { value: '', label: 'To match' },
                    { value: 'linked', label: 'Linked to a position' },
                    { value: 'labels', label: 'Mail labels' },
                    { value: 'retired', label: 'Retired' },
                ]
              : [];

    return (
        <AppShell title="Positions & Titles" appearance="flat">
            <div className="government-flat admin-users-flat">
                <div className="page-hd">
                    <div>
                        <h1>Positions &amp; Titles</h1>
                        <p className="page-subtitle">Posts, their titles and abbreviations, and who holds them.</p>
                    </div>
                    {tab === 'positions' && (
                        <button type="button" className="btn btn-primary" onClick={() => setCreating(true)}>
                            <Plus aria-hidden="true" /> Add position
                        </button>
                    )}
                </div>

                {/* Not a <nav>: on phones the shell hides those, as it does its own menu. */}
                <div role="navigation" className="correspondence-view-tabs mb-4" aria-label="Positions and titles">
                    {TABS.map((item) => (
                        <button
                            key={item.key}
                            type="button"
                            className={cn(item.key === tab && 'active')}
                            aria-current={item.key === tab ? 'page' : undefined}
                            onClick={() => visit({ tab: item.key, q: '', filter: '', department: '' })}
                        >
                            {item.label} <strong>{counts[item.key]}</strong>
                        </button>
                    ))}
                </div>

                <div className="filters-bar">
                    <input
                        className="input"
                        style={{ width: 300 }}
                        type="search"
                        placeholder={`${searchLabel}…`}
                        aria-label={searchLabel}
                        value={q}
                        onChange={(event) => setQ(event.target.value)}
                        onKeyDown={(event) => event.key === 'Enter' && visit({})}
                    />
                    <button type="button" className="btn btn-ghost" onClick={() => visit({})}>
                        Search
                    </button>
                    {filters.length > 0 && (
                        <select className="input" aria-label="Show" value={filter} onChange={(event) => visit({ filter: event.target.value })}>
                            {filters.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </select>
                    )}
                    {(tab === 'positions' || tab === 'staff') && (
                        <select
                            className="input"
                            style={{ maxWidth: 320 }}
                            aria-label="Department"
                            value={department ?? ''}
                            onChange={(event) => visit({ department: event.target.value })}
                        >
                            <option value="">All departments</option>
                            {departments.map((item) => (
                                <option key={item.id} value={item.id}>
                                    {item.name}
                                </option>
                            ))}
                        </select>
                    )}
                    <span className="page-subtitle" aria-live="polite">
                        {props.rows.meta.total} found
                    </span>
                </div>

                {tab === 'positions' && <PositionsTable rows={props.rows.data as PositionRow[]} onEdit={setEditing} onAssign={setFilling} />}
                {tab === 'staff' && <StaffTable rows={props.rows.data as StaffRow[]} onAssign={setAssigning} />}
                {tab === 'titles' && <TitlesTab rows={props.rows.data as TitleRow[]} />}
                {tab === 'words' && <WordsTab rows={props.rows.data as WordRow[]} targets={props.wordTargets ?? {}} />}
                <Pagination meta={props.rows.meta} />

                {creating && props.form && <PositionFormModal position={null} options={props.form} onClose={() => setCreating(false)} />}
                {editing && props.form && <PositionFormModal position={editing} options={props.form} onClose={() => setEditing(null)} />}
                {filling && (
                    <AssignModal position={{ id: filling.id, label: filling.title }} officer={null} today={today} onClose={() => setFilling(null)} />
                )}
                {assigning && (
                    <AssignModal
                        position={null}
                        officer={{ id: assigning.id, label: assigning.name }}
                        suggestions={assigning.suggestions}
                        today={today}
                        onClose={() => setAssigning(null)}
                    />
                )}
            </div>
        </AppShell>
    );
}

function PositionsTable({
    rows,
    onEdit,
    onAssign,
}: {
    rows: PositionRow[];
    onEdit: (row: PositionRow) => void;
    onAssign: (row: PositionRow) => void;
}) {
    if (rows.length === 0) return <EmptyState>No matching positions</EmptyState>;

    return (
        <div className="card" style={{ overflowX: 'auto' }}>
            <table className="tbl">
                <thead>
                    <tr>
                        <th>Position</th>
                        <th>Abbreviation</th>
                        <th>Office</th>
                        <th>Held by</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map((row) => (
                        <tr key={row.id}>
                            <td>
                                <Link href={route('admin.positions.show', row.id)} className="font-semibold text-[var(--pri)] underline">
                                    {row.title}
                                </Link>
                            </td>
                            <td>{row.abbreviation ?? <span className="text-[var(--label)]">None</span>}</td>
                            <td>
                                {row.office ?? 'No office'}
                                {row.department && row.department !== row.office && (
                                    <small className="block text-[var(--label)]">{row.department}</small>
                                )}
                            </td>
                            <td>
                                {row.holders.join(', ')}
                                {row.holders.length === 0 && (
                                    <span className={cn('badge', row.active ? 'st-pending' : 'st-archived')}>
                                        {row.active ? 'Vacant' : 'Not in use'}
                                    </span>
                                )}
                                {row.conflict && <span className="badge pr-urgent ml-2">Too many holders</span>}
                                {row.acting.length > 0 && <small className="block text-[var(--label)]">Acting: {row.acting.join(', ')}</small>}
                            </td>
                            <td>
                                <div className="flex justify-end gap-2">
                                    <button type="button" className="btn btn-ghost" onClick={() => onEdit(row)} aria-label={`Edit ${row.title}`}>
                                        Edit
                                    </button>
                                    {row.active && (
                                        <button
                                            type="button"
                                            className="btn btn-ghost"
                                            onClick={() => onAssign(row)}
                                            aria-label={`Assign an officer to ${row.title}`}
                                        >
                                            Assign
                                        </button>
                                    )}
                                </div>
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

function StaffTable({ rows, onAssign }: { rows: StaffRow[]; onAssign: (row: StaffRow) => void }) {
    if (rows.length === 0) return <EmptyState>Nobody found without a post</EmptyState>;

    return (
        <div className="card" style={{ overflowX: 'auto' }}>
            <table className="tbl">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Title on the account</th>
                        <th>Office</th>
                        <th>Suggested position</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map((row) => (
                        <tr key={row.id}>
                            <td className="font-semibold">{row.name}</td>
                            <td>{row.title ?? 'None'}</td>
                            <td>{row.office ?? row.department ?? 'None'}</td>
                            <td>
                                {row.suggestions.length === 0 ? (
                                    <span className="text-[var(--label)]">No match in this department</span>
                                ) : (
                                    <>
                                        {row.suggestions[0].label}
                                        <small className="block text-[var(--label)]">
                                            {row.suggestions[0].detail} · {row.suggestions[0].vacant ? 'vacant' : 'held'}
                                        </small>
                                    </>
                                )}
                            </td>
                            <td>
                                <button type="button" className="btn btn-ghost" onClick={() => onAssign(row)} aria-label={`Assign ${row.name}`}>
                                    Assign
                                </button>
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
