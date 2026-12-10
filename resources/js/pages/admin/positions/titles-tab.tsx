import EmptyState from '@/components/ats/empty-state';
import FormErrorSummary from '@/components/ats/form-error-summary';
import Modal from '@/components/ats/modal';
import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import LookupField from './lookup-field';
import type { Option } from './types';

export interface TitleRow {
    id: number;
    shorthand: string;
    full_title: string;
    active: boolean;
    mail_label: boolean;
    added_by: string;
    position: Option | null;
    suggestions: Option[];
}

/** Titles people typed while recording mail: each names a post, or is only a label. */
export default function TitlesTab({ rows }: { rows: TitleRow[] }) {
    const [linking, setLinking] = useState<TitleRow | null>(null);
    const [editing, setEditing] = useState<TitleRow | 'new' | null>(null);
    const match = (row: TitleRow, positionId: number | null, mailLabel: boolean) =>
        router.post(
            route('admin.annotation-titles.match', row.id),
            { position_id: positionId, mail_label: mailLabel },
            { preserveScroll: true, onSuccess: () => setLinking(null) },
        );

    return (
        <>
            <div className="mb-3 flex flex-wrap items-center justify-between gap-3">
                <p className="m-0 text-sm text-[var(--label)]">
                    Typed when recording mail. Link each to its position, keep it as a mail label, or retire it. Old letters do not change.
                </p>
                <button type="button" className="btn btn-ghost" onClick={() => setEditing('new')}>
                    Add mail label
                </button>
            </div>
            {rows.length === 0 ? (
                <EmptyState>No titles here</EmptyState>
            ) : (
                <div className="card" style={{ overflowX: 'auto' }}>
                    <table className="tbl">
                        <thead>
                            <tr>
                                <th>Title used in mail</th>
                                <th>Position</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((row) => (
                                <tr key={row.id}>
                                    <td>
                                        <strong>{row.shorthand}</strong>
                                        <small className="block text-[var(--label)]">{row.full_title}</small>
                                        <small className="block text-[var(--label)]">Added by {row.added_by}</small>
                                    </td>
                                    <td>
                                        <MatchCell row={row} onLink={(option) => match(row, option.id, false)} />
                                    </td>
                                    <td>
                                        <div className="admin-user-actions">
                                            {row.active && (row.position || row.mail_label) && (
                                                <button type="button" className="btn btn-ghost" onClick={() => match(row, null, false)}>
                                                    Undo
                                                </button>
                                            )}
                                            {row.active && !row.position && !row.mail_label && (
                                                <>
                                                    <button type="button" className="btn btn-ghost" onClick={() => setLinking(row)}>
                                                        Choose position
                                                    </button>
                                                    <button type="button" className="btn btn-ghost" onClick={() => match(row, null, true)}>
                                                        Keep as label
                                                    </button>
                                                </>
                                            )}
                                            {row.active && !row.position && (
                                                <button type="button" className="btn btn-ghost" onClick={() => setEditing(row)}>
                                                    Edit
                                                </button>
                                            )}
                                            <button
                                                type="button"
                                                className="btn btn-ghost"
                                                onClick={() =>
                                                    router.post(route('admin.annotation-titles.toggle', row.id), {}, { preserveScroll: true })
                                                }
                                            >
                                                {row.active ? 'Retire' : 'Use again'}
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {linking && (
                <Modal
                    title={`Link ${linking.shorthand}`}
                    description={linking.full_title}
                    className="government-flat admin-flat-modal"
                    onClose={() => setLinking(null)}
                >
                    <LookupField
                        label="Position"
                        endpoint={route('admin.positions.search')}
                        value={null}
                        onChange={(option) => option && match(linking, option.id, false)}
                        placeholder="Search by position, abbreviation or holder"
                    />
                </Modal>
            )}
            {editing && <LabelModal title={editing === 'new' ? null : editing} onClose={() => setEditing(null)} />}
        </>
    );
}

function MatchCell({ row, onLink }: { row: TitleRow; onLink: (option: Option) => void }) {
    if (row.position) {
        return (
            <>
                {row.position.label}
                <small className="block text-[var(--label)]">{row.position.detail}</small>
            </>
        );
    }
    if (row.mail_label) return <>Mail label</>;
    if (!row.active || row.suggestions.length === 0) return <span className="text-[var(--label)]">No match found</span>;

    return (
        <div className="flex flex-col items-start gap-1">
            {row.suggestions.map((option) => (
                <button
                    key={option.id}
                    type="button"
                    className="cursor-pointer border-0 bg-transparent p-0 text-left text-sm text-[var(--pri)] underline"
                    aria-label={`Link ${row.shorthand} to ${option.label}, ${option.detail}`}
                    onClick={() => onLink(option)}
                >
                    Link to {option.label} · {option.detail}
                </button>
            ))}
        </div>
    );
}

function LabelModal({ title, onClose }: { title: TitleRow | null; onClose: () => void }) {
    const form = useForm({ shorthand: title?.shorthand ?? '', full_title: title?.full_title ?? '' });
    const save = () => {
        const visit = { preserveScroll: true, onSuccess: onClose };
        if (title === null) form.post(route('admin.annotation-titles.store'), visit);
        else form.put(route('admin.annotation-titles.update', title.id), visit);
    };

    return (
        <Modal
            title={title === null ? 'Add mail label' : `Edit ${title.shorthand}`}
            description="For an addressee that is not a post, such as Stores. Add posts on the Positions tab."
            className="government-flat admin-flat-modal"
            onClose={onClose}
            footer={
                <>
                    <button type="button" className="btn btn-ghost" onClick={onClose}>
                        Cancel
                    </button>
                    <button type="button" className="btn btn-primary" disabled={form.processing} onClick={save}>
                        Save
                    </button>
                </>
            }
        >
            <FormErrorSummary errors={form.errors} />
            <div className="field">
                <label htmlFor="label-short">Short form *</label>
                <input
                    id="label-short"
                    maxLength={100}
                    value={form.data.shorthand}
                    onChange={(event) => form.setData('shorthand', event.target.value)}
                />
            </div>
            <div className="field">
                <label htmlFor="label-full">Full name *</label>
                <input
                    id="label-full"
                    maxLength={255}
                    value={form.data.full_title}
                    onChange={(event) => form.setData('full_title', event.target.value)}
                />
            </div>
        </Modal>
    );
}
