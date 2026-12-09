import EMemoLayout from '@/components/ememo/layout';
import { Link } from '@inertiajs/react';

interface Row {
    uuid: string;
    reference: string | null;
    subject: string;
    from: string | null;
    date: string | null;
    addressed: number;
    acknowledged: number;
    percent: number;
    mine_pending: boolean;
    url: string;
    coverage_url: string | null;
}

interface Props {
    rows: Row[];
    pagination: { total: number; page: number; last_page: number };
}

/** FR-6.4: circulars and memos asking for acknowledgement, with how far acknowledgement has got. */
export default function Circulars({ rows, pagination }: Props) {
    const pending = rows.filter((row) => row.mine_pending).length;

    return (
        <EMemoLayout title="Circulars" active="ememo-dashboard" folder="circulars">
            <div className="em-page-head">
                <div>
                    <h1>Circulars</h1>
                    <p className="em-sub">
                        {pagination.total} circular{pagination.total === 1 ? '' : 's'}
                        {pending > 0 ? ` · ${pending} waiting for your office to acknowledge` : ''}
                    </p>
                </div>
            </div>
            <section className="em-card em-list" aria-label="Circulars">
                {rows.length === 0 ? (
                    <p className="em-muted">No circulars have reached your offices yet.</p>
                ) : (
                    <div className="em-table-wrap">
                        <table className="em-table em-folder-table">
                            <thead>
                                <tr>
                                    <th scope="col">Circular</th>
                                    <th scope="col">From</th>
                                    <th scope="col">Sent</th>
                                    <th scope="col">Acknowledged</th>
                                    <th scope="col">
                                        <span className="em-sr">Actions</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((row) => (
                                    <tr key={row.uuid}>
                                        <td>
                                            <div className="em-row-subject">
                                                {row.mine_pending && <span className="em-tag em-tag-warn">Acknowledge</span>}
                                                <Link href={row.url} className="em-row-link">
                                                    {row.subject}
                                                </Link>
                                            </div>
                                            <div className="em-row-meta">
                                                <span className="em-ref">{row.reference}</span>
                                            </div>
                                        </td>
                                        <td>{row.from ?? '—'}</td>
                                        <td>{row.date ?? '—'}</td>
                                        <td>
                                            <div
                                                className="em-progress"
                                                role="progressbar"
                                                aria-valuenow={row.percent}
                                                aria-valuemin={0}
                                                aria-valuemax={100}
                                                aria-label={`${row.acknowledged} of ${row.addressed} offices`}
                                            >
                                                <span style={{ width: `${row.percent}%` }} />
                                            </div>
                                            <span className="em-row-meta">
                                                {row.acknowledged} of {row.addressed} · {row.percent}%
                                            </span>
                                        </td>
                                        <td>
                                            {row.coverage_url && (
                                                <Link href={row.coverage_url} className="em-btn em-btn-sm">
                                                    Coverage
                                                </Link>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                {pagination.last_page > 1 && (
                    <nav className="em-pager" aria-label="Pages">
                        {pagination.page > 1 ? (
                            <Link href={route('ememo.circulars.index')} data={{ page: pagination.page - 1 }} className="em-btn">
                                Previous
                            </Link>
                        ) : (
                            <span />
                        )}
                        <span>
                            Page {pagination.page} of {pagination.last_page}
                        </span>
                        {pagination.page < pagination.last_page ? (
                            <Link href={route('ememo.circulars.index')} data={{ page: pagination.page + 1 }} className="em-btn">
                                Next
                            </Link>
                        ) : (
                            <span />
                        )}
                    </nav>
                )}
            </section>
        </EMemoLayout>
    );
}
