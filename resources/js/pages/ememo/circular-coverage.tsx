import EMemoLayout from '@/components/ememo/layout';
import { cn } from '@/lib/utils';
import type { CoverageData } from '@/types/ememo';
import { Link } from '@inertiajs/react';

interface Props {
    memo: { uuid: string; reference: string | null; subject: string; type: string; url: string };
    coverage: CoverageData;
}

/** FR-6.4: who has acknowledged a circular, and who has not. */
export default function CircularCoverage({ memo, coverage }: Props) {
    return (
        <EMemoLayout title={`Acknowledgements · ${memo.reference ?? memo.subject}`} active="ememo-dashboard">
            <nav className="em-crumbs" aria-label="Breadcrumb">
                <Link href={route('ememo.dashboard')}>e-Memo</Link> › <Link href={memo.url}>{memo.reference ?? 'Memo'}</Link> › Acknowledgements
            </nav>
            <div className="em-page-head">
                <div>
                    <h1>Acknowledgements</h1>
                    <p className="em-sub">
                        {memo.type} · <span className="em-ref">{memo.reference}</span> · {memo.subject}
                    </p>
                </div>
            </div>
            <ul className="em-cards" aria-label="Coverage">
                <li className="em-card em-stat">
                    <strong>{coverage.addressed}</strong>
                    <span>Offices addressed</span>
                </li>
                <li className="em-card em-stat em-stat-good">
                    <strong>{coverage.acknowledged}</strong>
                    <span>Acknowledged</span>
                </li>
                <li className={cn('em-card em-stat', coverage.pending > 0 && 'em-stat-warn')}>
                    <strong>{coverage.pending}</strong>
                    <span>Pending</span>
                </li>
                <li className="em-card em-stat">
                    <strong>{coverage.percent}%</strong>
                    <span>Coverage</span>
                </li>
            </ul>
            <section className="em-card em-list" aria-labelledby="em-coverage-offices">
                <h2 id="em-coverage-offices">Offices</h2>
                <div className="em-table-wrap">
                    <table className="em-table">
                        <thead>
                            <tr>
                                <th scope="col">Office</th>
                                <th scope="col">Status</th>
                                <th scope="col">Acknowledged by</th>
                                <th scope="col">When</th>
                            </tr>
                        </thead>
                        <tbody>
                            {coverage.offices.map((office, index) => (
                                <tr key={`${office.office}-${index}`}>
                                    <td>
                                        {office.office} {office.role === 'Cc' && <span className="em-pill">Cc</span>}
                                    </td>
                                    <td>
                                        <span className={`em-tag ${office.acknowledged ? 'em-tag-good' : 'em-tag-warn'}`}>
                                            {office.acknowledged ? 'Acknowledged' : 'Pending'}
                                        </span>
                                    </td>
                                    <td>{office.by ?? '—'}</td>
                                    <td>{office.when ?? '—'}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <p className="em-hint">Reminders to pending offices are sent automatically once notifications are switched on.</p>
            </section>
        </EMemoLayout>
    );
}
