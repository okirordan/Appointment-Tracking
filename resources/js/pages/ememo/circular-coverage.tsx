import EMemoLayout from '@/components/ememo/layout';
import { Bell, Check } from '@/components/icons';
import { cn } from '@/lib/utils';
import type { CoverageData } from '@/types/ememo';
import { Link, router } from '@inertiajs/react';
import { useState } from 'react';

interface Props {
    memo: { uuid: string; reference: string | null; subject: string; type: string; url: string };
    coverage: CoverageData;
    canAcknowledge?: boolean;
    canRemind?: boolean;
}

/** FR-6.4: who has acknowledged a circular, and who has not (prototype "Circulars"). */
export default function CircularCoverage({ memo, coverage, canAcknowledge = false, canRemind = false }: Props) {
    const [processing, setProcessing] = useState(false);
    const stats: { label: string; value: string | number; tone: string }[] = [
        { label: 'Offices addressed', value: coverage.addressed, tone: 'ter' },
        { label: 'Acknowledged', value: coverage.acknowledged, tone: 'good' },
        { label: 'Pending', value: coverage.pending, tone: coverage.pending > 0 ? 'warn' : 'good' },
        { label: 'Coverage', value: `${coverage.percent}%`, tone: 'ter' },
    ];

    return (
        <EMemoLayout title={`Acknowledgements · ${memo.reference ?? memo.subject}`} active="ememo-dashboard">
            <nav className="em-crumbs" aria-label="Breadcrumb">
                <Link href={route('ememo.dashboard')}>e-Memo</Link> › <Link href={memo.url}>{memo.reference ?? 'Memo'}</Link> › Acknowledgements
            </nav>
            <div className="em-page-head">
                <div>
                    <h1>Acknowledgements</h1>
                    <p className="em-sub">
                        <span className="em-ref">{memo.reference}</span> · {memo.subject}
                    </p>
                </div>
                {(canAcknowledge || (canRemind && coverage.pending > 0)) && (
                    <div className="em-actions">
                        {canRemind && coverage.pending > 0 && (
                            <button
                                type="button"
                                className="em-btn"
                                disabled={processing}
                                onClick={() => {
                                    setProcessing(true);
                                    router.post(
                                        route('ememo.circulars.remind', memo.uuid),
                                        {},
                                        { preserveScroll: true, onFinish: () => setProcessing(false) },
                                    );
                                }}
                            >
                                <Bell aria-hidden="true" /> Remind pending
                            </button>
                        )}
                        {canAcknowledge && (
                            <button
                                type="button"
                                className="em-btn em-btn-primary"
                                disabled={processing}
                                onClick={() => {
                                    setProcessing(true);
                                    router.post(
                                        route('ememo.actions.acknowledge', memo.uuid),
                                        {},
                                        { preserveScroll: true, onFinish: () => setProcessing(false) },
                                    );
                                }}
                            >
                                <Check aria-hidden="true" /> Acknowledge for my office
                            </button>
                        )}
                    </div>
                )}
            </div>
            <ul className="em-kpis" aria-label="Coverage">
                {stats.map((stat) => (
                    <li key={stat.label} className={cn('em-kpi em-kpi-static', `em-kpi-${stat.tone}`)}>
                        <span className="em-kpi-label">{stat.label}</span>
                        <strong className="em-kpi-count">{stat.value}</strong>
                    </li>
                ))}
            </ul>
            <section className="em-card em-list" aria-labelledby="em-coverage-offices">
                <h3 id="em-coverage-offices" className="em-sr">
                    Offices
                </h3>
                <div className="em-table-wrap">
                    <table className="em-table em-folder-table">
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
                                        <span className={cn('em-tag', office.acknowledged ? 'em-tag-good' : 'em-tag-warn')}>
                                            {office.acknowledged && <Check aria-hidden="true" />} {office.acknowledged ? 'Acknowledged' : 'Pending'}
                                        </span>
                                    </td>
                                    <td>{office.by ?? '—'}</td>
                                    <td>{office.when ?? '—'}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <p className="em-hint">Pending offices are reminded each morning, from the first working day after dispatch.</p>
            </section>
        </EMemoLayout>
    );
}
