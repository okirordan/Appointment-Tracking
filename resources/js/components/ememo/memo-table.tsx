import { ConfidentialPill, PriorityPill, TagPill } from '@/components/ememo/tag-pill';
import { Paperclip } from '@/components/icons';
import type { MemoRow } from '@/types/ememo';
import { Link } from '@inertiajs/react';

/** The memo list used by folders and the dashboard. Unread rows are bold and say so in words. */
export default function MemoTable({
    rows,
    caption,
    dateColumn = 'date',
}: {
    rows: MemoRow[];
    caption: string;
    dateColumn?: 'date' | 'due' | 'bring_up_on';
}) {
    const dateLabel = { date: 'Date', due: 'Due', bring_up_on: 'Bring up on' }[dateColumn];

    return (
        <div className="em-table-wrap">
            <table className="em-table em-folder-table">
                <caption className="em-sr">{caption}</caption>
                <thead>
                    <tr>
                        <th scope="col">Subject</th>
                        <th scope="col">From</th>
                        <th scope="col">With</th>
                        <th scope="col">Status</th>
                        <th scope="col">{dateLabel}</th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map((row) => (
                        <tr key={row.uuid} className={row.unread ? 'em-unread' : undefined}>
                            <td>
                                <Link href={row.url} className="em-row-link">
                                    {row.unread && <span className="em-sr">Unread: </span>}
                                    {row.subject}
                                </Link>
                                <div className="em-row-meta">
                                    <span className="em-ref">{row.reference ?? 'Draft'}</span> · {row.type} <PriorityPill priority={row.priority} />{' '}
                                    <ConfidentialPill show={row.confidential} />
                                    {row.flagged && <span className="em-pill">Flagged</span>}
                                    {(row.attachments ?? 0) > 0 && (
                                        <span className="em-row-files">
                                            <Paperclip aria-hidden="true" />
                                            <span className="em-sr">Attachments: </span>
                                            {row.attachments}
                                        </span>
                                    )}
                                </div>
                            </td>
                            <td>{row.from ?? '—'}</td>
                            <td>{row.with ?? '—'}</td>
                            <td>
                                {row.status.label}
                                {row.tag.value !== 'grey' && (
                                    <>
                                        {' '}
                                        <TagPill tag={row.tag} />
                                    </>
                                )}
                                {row.paused && <span className="em-pill">Clock paused</span>}
                            </td>
                            <td>{row[dateColumn] ?? '—'}</td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
