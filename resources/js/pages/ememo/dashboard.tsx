import EMemoLayout from '@/components/ememo/layout';
import MemoTable from '@/components/ememo/memo-table';
import MemoWhen from '@/components/ememo/memo-when';
import { ConfidentialPill, PriorityPill, TagPill } from '@/components/ememo/tag-pill';
import { Plus, Search } from '@/components/icons';
import { daysLabel, shortReference } from '@/lib/ememo';
import type { MemoRow } from '@/types/ememo';
import { Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';

interface Props {
    greeting: { salutation: string; name: string; today: string };
    canCompose: boolean;
    query: string | null;
    results: MemoRow[] | null;
    cards: { overdue: number; due_soon: number; on_track: number; bring_ups_today: number };
    needsAction: MemoRow[];
    waiting: MemoRow[];
}

/** e-Memo home: deadline cards, what needs your action, and what you are waiting for (FR-10.1). */
export default function EMemoDashboard({ greeting, canCompose, query, results, cards, needsAction, waiting }: Props) {
    const [term, setTerm] = useState(query ?? '');
    const viewOnly = Boolean(usePage().props.impersonation);
    const pending = route('ememo.folders.show', 'pending');

    return (
        <EMemoLayout title="Memos" active="ememo-dashboard" folder="dashboard">
            <form
                role="search"
                className="em-topsearch"
                onSubmit={(event) => {
                    event.preventDefault();
                    router.get(route('ememo.dashboard'), term.trim() ? { q: term.trim() } : {});
                }}
            >
                <Search aria-hidden="true" />
                <label htmlFor="em-search" className="em-sr">
                    Search memos by subject, reference or sender
                </label>
                <input
                    id="em-search"
                    type="search"
                    placeholder="Search memos, references, senders…"
                    maxLength={100}
                    value={term}
                    onChange={(event) => setTerm(event.target.value)}
                />
            </form>

            <div className="em-page-head em-dash-head">
                <div>
                    <h1>
                        {greeting.salutation}, {greeting.name}
                    </h1>
                    <p className="em-sub">{greeting.today}</p>
                </div>
                {canCompose ? (
                    <Link className="em-btn em-btn-primary" href={route('ememo.create')}>
                        <Plus aria-hidden="true" /> New memo
                    </Link>
                ) : (
                    viewOnly && (
                        <button type="button" className="em-btn em-btn-primary" disabled title="Not available during Login As">
                            <Plus aria-hidden="true" /> New memo
                        </button>
                    )
                )}
            </div>

            {results !== null && (
                <section className="em-dcard em-dcard-results" aria-labelledby="em-search-results">
                    <div className="em-dcard-head">
                        <h3 id="em-search-results">
                            Results for “{query}” <span className="em-count">{results.length}</span>
                        </h3>
                        <Link className="em-btn em-btn-sm" href={route('ememo.dashboard')}>
                            Clear search
                        </Link>
                    </div>
                    {results.length === 0 ? (
                        <p className="em-empty">No memo you can open matches.</p>
                    ) : (
                        <MemoTable rows={results} caption={`Results for ${query}`} />
                    )}
                </section>
            )}

            <ul className="em-kpis" aria-label="Deadlines on memos needing your action">
                <Kpi label="Overdue" count={cards.overdue} tone="bad" href={`${pending}?tag=red`} />
                <Kpi label="Due soon" count={cards.due_soon} tone="warn" href={`${pending}?tag=orange`} />
                <Kpi label="On track" count={cards.on_track} tone="good" href={`${pending}?tag=green`} />
                <Kpi label="Bring-ups today" count={cards.bring_ups_today} tone="ter" href={route('ememo.folders.show', 'bu')} />
            </ul>

            <div className="em-dash-grid">
                <section className="em-dcard" aria-labelledby="em-needs-action">
                    <div className="em-dcard-head">
                        <h3 id="em-needs-action">Needs my action</h3>
                        <Link className="em-btn em-btn-sm" href={pending}>
                            View all
                        </Link>
                    </div>
                    {needsAction.length === 0 ? (
                        <p className="em-empty">Nothing is waiting for your offices.</p>
                    ) : (
                        <div className="em-table-wrap">
                            <table className="em-table em-dash-table">
                                <caption className="em-sr">Needs my action, oldest deadline first</caption>
                                <thead>
                                    <tr>
                                        <th scope="col">Status</th>
                                        <th scope="col">Subject</th>
                                        <th scope="col">From</th>
                                        <th scope="col" className="em-when-col">
                                            Date &amp; time
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {needsAction.map((row) => (
                                        <tr key={row.uuid} className={row.unread ? 'em-unread' : undefined}>
                                            <td>
                                                {row.tag.value === 'grey' ? (
                                                    <span className="em-pill">{row.status.label}</span>
                                                ) : (
                                                    <TagPill tag={row.tag} />
                                                )}
                                            </td>
                                            <td>
                                                <Link href={row.url} className="em-row-link">
                                                    {row.unread && <span className="em-sr">Unread: </span>}
                                                    <ConfidentialPill show={row.confidential} /> <PriorityPill priority={row.priority} />{' '}
                                                    {row.subject}
                                                </Link>
                                                <div className="em-row-meta em-mono">
                                                    {row.reference ?? 'Draft'}
                                                    {row.type !== 'Internal Memo' && ` · ${row.type}`}
                                                    {(row.attachments ?? 0) > 0 &&
                                                        ` · ${row.attachments} attachment${row.attachments === 1 ? '' : 's'}`}
                                                </div>
                                            </td>
                                            <td className={row.unread ? 'em-strong' : undefined}>{row.from ?? '—'}</td>
                                            <td className="em-when-col">
                                                <MemoWhen when={row.when} />
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>

                <section className="em-dcard" aria-labelledby="em-waiting">
                    <div className="em-dcard-head">
                        <h3 id="em-waiting">Waiting on others</h3>
                    </div>
                    {waiting.length === 0 ? (
                        <p className="em-empty">No memo you sent or minuted is waiting on another office.</p>
                    ) : (
                        <ul className="em-waiting">
                            {waiting.map((row) => (
                                <li key={row.uuid}>
                                    <Link href={row.url}>
                                        <span className="em-waiting-main">
                                            <span className="em-waiting-office">{row.with ?? row.status.label}</span>
                                            <span className="em-waiting-sub">
                                                {shortReference(row.reference, row.subject)} · {row.status.label.toLowerCase()}
                                            </span>
                                        </span>
                                        {row.tag.value === 'red' || row.tag.value === 'orange' ? (
                                            <TagPill tag={row.tag} />
                                        ) : (
                                            row.waiting_days !== null &&
                                            row.waiting_days !== undefined && <span className="em-pill">{daysLabel(row.waiting_days)}</span>
                                        )}
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>
        </EMemoLayout>
    );
}

function Kpi({ label, count, tone, href }: { label: string; count: number; tone: 'bad' | 'warn' | 'good' | 'ter'; href: string }) {
    return (
        <li>
            <Link href={href} className={`em-kpi em-kpi-${tone}`}>
                <span className="em-kpi-label">{label}</span>
                <strong className="em-kpi-count">{count}</strong>
            </Link>
        </li>
    );
}
