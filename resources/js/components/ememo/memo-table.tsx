import MemoWhen from '@/components/ememo/memo-when';
import { ConfidentialPill, PriorityPill, TagPill } from '@/components/ememo/tag-pill';
import { Paperclip } from '@/components/icons';
import { cn } from '@/lib/utils';
import type { MemoRow } from '@/types/ememo';
import { Link } from '@inertiajs/react';

/**
 * The memo list used by folders and the dashboard, laid out as in the
 * prototype: Status, Subject, From, With, then the date and time the memo
 * was received, sent or saved. Unread rows are bold and say so in words.
 */
export default function MemoTable({
    rows,
    caption,
    dateColumn = 'date',
}: {
    rows: MemoRow[];
    caption: string;
    dateColumn?: 'date' | 'due' | 'bring_up_on';
}) {
    const dateNote = { date: null, due: 'Due', bring_up_on: 'Brings up' }[dateColumn];

    return (
        <div className="em-table-wrap">
            <table className="em-table em-folder-table">
                <caption className="em-sr">{caption}</caption>
                <thead>
                    <tr>
                        <th scope="col">Status</th>
                        <th scope="col">Subject</th>
                        <th scope="col">From</th>
                        <th scope="col">With</th>
                        <th scope="col" className="em-when-col">
                            Date &amp; time
                        </th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map((row) => (
                        <tr key={row.uuid} className={cn(row.unread && 'em-unread')}>
                            <td>
                                <TagPill tag={row.tag} />
                                <div className="em-row-meta">{row.status.label}</div>
                                {row.paused && <span className="em-pill">Clock paused</span>}
                            </td>
                            <td>
                                <div className="em-row-subject">
                                    <ConfidentialPill show={row.confidential} /> <PriorityPill priority={row.priority} />{' '}
                                    <Link href={row.url} className="em-row-link">
                                        {row.unread && <span className="em-sr">Unread: </span>}
                                        {row.subject}
                                    </Link>
                                </div>
                                <div className="em-row-meta">
                                    <span className="em-ref">{row.reference ?? 'Draft'}</span>
                                    {row.type !== 'Internal Memo' && <> · {row.type}</>}
                                    {(row.attachments ?? 0) > 0 && (
                                        <span className="em-row-files">
                                            {' · '}
                                            <Paperclip aria-hidden="true" />
                                            {row.attachments} attachment{row.attachments === 1 ? '' : 's'}
                                        </span>
                                    )}
                                    {dateNote && row[dateColumn] && (
                                        <>
                                            {' · '}
                                            {dateNote} {row[dateColumn]}
                                        </>
                                    )}
                                    {row.flagged && (
                                        <>
                                            {' '}
                                            <span className="em-pill">Flagged</span>
                                        </>
                                    )}
                                </div>
                            </td>
                            <td>{row.from ?? '—'}</td>
                            <td>{row.with ?? '—'}</td>
                            <td className="em-when-col">
                                <MemoWhen when={row.when} />
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
