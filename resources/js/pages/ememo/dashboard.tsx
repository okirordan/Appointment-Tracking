import EMemoLayout from '@/components/ememo/layout';
import { ConfidentialPill, PriorityPill, TagPill } from '@/components/ememo/tag-pill';
import { Plus } from '@/components/icons';
import type { MemoRow } from '@/types/ememo';
import { Link } from '@inertiajs/react';

interface Props {
    query: string | null;
    canCompose: boolean;
    drafts: MemoRow[];
    needsAction: MemoRow[];
    recent: MemoRow[];
}

/** e-Memo home. Folders, filters and search replace these lists in phase 3. */
export default function EMemoDashboard({ query, canCompose, drafts, needsAction, recent }: Props) {
    return (
        <EMemoLayout title="Memos" active="ememo-dashboard">
            <div className="em-page-head">
                <div>
                    <h1>Memos</h1>
                    <p className="em-sub">Memos for your offices, newest first.</p>
                </div>
                {canCompose && (
                    <Link className="em-btn em-btn-primary" href={route('ememo.create')}>
                        <Plus aria-hidden="true" /> New memo
                    </Link>
                )}
            </div>
            {query && (
                <p className="em-note" role="status">
                    Memo search arrives with the folders. Showing your memo lists instead of results for “{query}”.
                </p>
            )}
            <MemoTable title="Needs my action" rows={needsAction} empty="Nothing is waiting for your offices." showDue />
            <MemoTable title="Drafts and reviews" rows={drafts} empty="You have no drafts." />
            <MemoTable title="Recent memos" rows={recent} empty="No memos yet." />
        </EMemoLayout>
    );
}

function MemoTable({ title, rows, empty, showDue }: { title: string; rows: MemoRow[]; empty: string; showDue?: boolean }) {
    const id = title.toLowerCase().replace(/[^a-z]+/g, '-');
    return (
        <section className="em-card em-list" aria-labelledby={id}>
            <h2 id={id}>
                {title} <span className="em-count">{rows.length}</span>
            </h2>
            {rows.length === 0 ? (
                <p className="em-muted">{empty}</p>
            ) : (
                <div className="em-table-wrap">
                    <table className="em-table">
                        <thead>
                            <tr>
                                <th scope="col">Subject</th>
                                <th scope="col">From</th>
                                <th scope="col">Status</th>
                                <th scope="col">{showDue ? 'Due' : 'Date'}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((row) => (
                                <tr key={row.uuid}>
                                    <td>
                                        <Link href={row.url} className="em-row-link">
                                            {row.subject}
                                        </Link>
                                        <div className="em-row-meta">
                                            <span className="em-ref">{row.reference ?? 'Draft'}</span> · {row.type}{' '}
                                            <PriorityPill priority={row.priority} /> <ConfidentialPill show={row.confidential} />
                                        </div>
                                    </td>
                                    <td>{row.from ?? '—'}</td>
                                    <td>
                                        {row.status.label}
                                        {row.tag.value !== 'grey' && (
                                            <>
                                                {' '}
                                                <TagPill tag={row.tag} />
                                            </>
                                        )}
                                    </td>
                                    <td>{(showDue ? row.due : row.date) ?? '—'}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </section>
    );
}
