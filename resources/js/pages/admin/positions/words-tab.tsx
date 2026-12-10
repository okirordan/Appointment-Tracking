import EmptyState from '@/components/ats/empty-state';
import FormErrorSummary from '@/components/ats/form-error-summary';
import Modal from '@/components/ats/modal';
import { Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import LookupField from './lookup-field';
import type { Option } from './types';

export interface WordRow {
    id: number;
    alias: string;
    target_type: string;
    target_id: number;
    target: string;
    active: boolean;
    updated_by: string;
    updated_at: string | null;
    person: boolean;
    post: Option | null;
}

const TYPES: Record<string, string> = {
    position: 'Position',
    department: 'Department',
    directorate: 'Directorate or division',
    unit: 'Unit or office',
    officer: 'Person',
};

/** Extra words that find a post or office, besides a post's own abbreviation. */
export default function WordsTab({ rows, targets }: { rows: WordRow[]; targets: Record<string, Option[]> }) {
    const [editing, setEditing] = useState<WordRow | 'new' | null>(null);

    return (
        <>
            <div className="mb-3 flex flex-wrap items-center justify-between gap-3">
                <p className="m-0 text-sm text-[var(--label)]">
                    Extra words that find a position, department or unit. A position’s own abbreviation is edited on the position.
                </p>
                <button type="button" className="btn btn-primary" onClick={() => setEditing('new')}>
                    Add search word
                </button>
            </div>
            {rows.length === 0 ? (
                <EmptyState>No matching search words</EmptyState>
            ) : (
                <div className="card" style={{ overflowX: 'auto' }}>
                    <table className="tbl">
                        <thead>
                            <tr>
                                <th>Word</th>
                                <th>Finds</th>
                                <th>Last changed</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((row) => (
                                <tr key={row.id}>
                                    <td>
                                        <strong>{row.alias}</strong> {!row.active && <span className="badge st-archived">Off</span>}
                                    </td>
                                    <td>
                                        {row.target}
                                        <small className="block text-[var(--label)]">{TYPES[row.target_type]}</small>
                                        {row.person && row.active && <PersonNote post={row.post} />}
                                    </td>
                                    <td>
                                        {row.updated_at}
                                        <small className="block text-[var(--label)]">{row.updated_by}</small>
                                    </td>
                                    <td>
                                        <div className="admin-user-actions">
                                            <button
                                                type="button"
                                                className="btn btn-ghost"
                                                aria-label={`Edit ${row.alias}`}
                                                onClick={() => setEditing(row)}
                                            >
                                                Edit
                                            </button>
                                            <button
                                                type="button"
                                                className="btn btn-ghost"
                                                aria-label={`Turn ${row.active ? 'off' : 'on'} ${row.alias}`}
                                                onClick={() =>
                                                    router.post(route('admin.recipient-aliases.toggle', row.id), {}, { preserveScroll: true })
                                                }
                                            >
                                                Turn {row.active ? 'off' : 'on'}
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {editing && <WordModal word={editing === 'new' ? null : editing} targets={targets} onClose={() => setEditing(null)} />}
        </>
    );
}

/** Shorthand kept against a person stops being right when they move. */
function PersonNote({ post }: { post: Option | null }) {
    return (
        <small className="block">
            {post ? (
                <>
                    Belongs on their post:{' '}
                    <Link href={route('admin.positions.show', post.id)} className="text-[var(--pri)] underline">
                        {post.label}
                    </Link>
                </>
            ) : (
                'This person holds no post yet'
            )}
        </small>
    );
}

function WordModal({ word, targets, onClose }: { word: WordRow | null; targets: Record<string, Option[]>; onClose: () => void }) {
    const [position, setPosition] = useState<Option | null>(
        word?.target_type === 'position' ? { id: word.target_id, label: word.target } : (word?.post ?? null),
    );
    const form = useForm({
        alias: word?.alias ?? '',
        target_type: word === null || word.person ? 'position' : word.target_type,
        target_id: word === null ? '' : String(word.person ? (word.post?.id ?? '') : word.target_id),
    });
    const save = () => {
        const visit = { preserveScroll: true, onSuccess: onClose };
        if (word === null) form.post(route('admin.recipient-aliases.store'), visit);
        else form.put(route('admin.recipient-aliases.update', word.id), visit);
    };

    return (
        <Modal
            title={word === null ? 'Add search word' : `Edit ${word.alias}`}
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
                <label htmlFor="word-alias">Word *</label>
                <input id="word-alias" maxLength={100} value={form.data.alias} onChange={(event) => form.setData('alias', event.target.value)} />
            </div>
            <div className="field">
                <label htmlFor="word-type">Finds a *</label>
                <select
                    id="word-type"
                    value={form.data.target_type}
                    onChange={(event) => {
                        form.setData((current) => ({ ...current, target_type: event.target.value, target_id: '' }));
                        setPosition(null);
                    }}
                >
                    {['position', ...Object.keys(targets)].map((type) => (
                        <option key={type} value={type}>
                            {TYPES[type]}
                        </option>
                    ))}
                </select>
            </div>
            {form.data.target_type === 'position' ? (
                <LookupField
                    label="Position *"
                    endpoint={route('admin.positions.search')}
                    value={position}
                    onChange={(option) => {
                        setPosition(option);
                        form.setData('target_id', option ? String(option.id) : '');
                    }}
                    placeholder="Search by position, abbreviation or holder"
                />
            ) : (
                <div className="field">
                    <label htmlFor="word-target">{TYPES[form.data.target_type]} *</label>
                    <select id="word-target" value={form.data.target_id} onChange={(event) => form.setData('target_id', event.target.value)}>
                        <option value="">Select</option>
                        {(targets[form.data.target_type] ?? []).map((option) => (
                            <option key={option.id} value={option.id}>
                                {option.label}
                            </option>
                        ))}
                    </select>
                </div>
            )}
        </Modal>
    );
}
