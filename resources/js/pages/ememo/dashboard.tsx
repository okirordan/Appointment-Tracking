import EMemoLayout from '@/components/ememo/layout';
import MemoTable from '@/components/ememo/memo-table';
import { Search } from '@/components/icons';
import type { MemoRow } from '@/types/ememo';
import { Link, router } from '@inertiajs/react';
import { useState } from 'react';

interface Props {
    query: string | null;
    results: MemoRow[] | null;
    cards: { overdue: number; due_soon: number; on_track: number; bring_ups_today: number };
    needsAction: MemoRow[];
    waiting: MemoRow[];
}

/** e-Memo home: deadline cards, what needs your action, and what you are waiting for (FR-10.1). */
export default function EMemoDashboard({ query, results, cards, needsAction, waiting }: Props) {
    const [term, setTerm] = useState(query ?? '');
    const pending = route('ememo.folders.show', 'pending');

    return (
        <EMemoLayout title="Memos" active="ememo-dashboard" folder="dashboard">
            <div className="em-page-head">
                <div>
                    <h1>Memos</h1>
                    <p className="em-sub">What needs your offices’ action, and what you are waiting for.</p>
                </div>
                <form
                    role="search"
                    className="em-search"
                    onSubmit={(event) => {
                        event.preventDefault();
                        router.get(route('ememo.dashboard'), term.trim() ? { q: term.trim() } : {});
                    }}
                >
                    <label htmlFor="em-search" className="em-sr">
                        Search memos by subject, reference or sender
                    </label>
                    <input
                        id="em-search"
                        type="search"
                        placeholder="Search subject, reference or sender"
                        maxLength={100}
                        value={term}
                        onChange={(event) => setTerm(event.target.value)}
                    />
                    <button type="submit" className="em-btn">
                        <Search aria-hidden="true" /> Search
                    </button>
                </form>
            </div>

            {results !== null && (
                <section className="em-card em-list" aria-labelledby="em-search-results">
                    <h2 id="em-search-results">
                        Results for “{query}” <span className="em-count">{results.length}</span>
                    </h2>
                    {results.length === 0 ? (
                        <p className="em-muted">No memo you can open matches.</p>
                    ) : (
                        <MemoTable rows={results} caption={`Results for ${query}`} />
                    )}
                </section>
            )}

            <ul className="em-cards" aria-label="Deadlines on memos needing your action">
                <DeadlineCard label="Overdue" count={cards.overdue} tone="bad" href={`${pending}?tag=red`} />
                <DeadlineCard label="Due soon" count={cards.due_soon} tone="warn" href={`${pending}?tag=orange`} />
                <DeadlineCard label="On track" count={cards.on_track} tone="good" href={`${pending}?tag=green`} />
                <DeadlineCard label="Bring-ups today" count={cards.bring_ups_today} href={route('ememo.folders.show', 'bu')} />
            </ul>

            <section className="em-card em-list" aria-labelledby="em-needs-action">
                <h2 id="em-needs-action">
                    Needs my action <span className="em-count">{needsAction.length}</span>
                </h2>
                {needsAction.length === 0 ? (
                    <p className="em-muted">Nothing is waiting for your offices.</p>
                ) : (
                    <>
                        <MemoTable rows={needsAction} caption="Needs my action, oldest deadline first" dateColumn="due" />
                        <Link className="em-link" href={pending}>
                            Open the Needs my action folder
                        </Link>
                    </>
                )}
            </section>

            <section className="em-card em-list" aria-labelledby="em-waiting">
                <h2 id="em-waiting">
                    Waiting on others <span className="em-count">{waiting.length}</span>
                </h2>
                {waiting.length === 0 ? (
                    <p className="em-muted">No memo you sent or minuted is waiting on another office.</p>
                ) : (
                    <MemoTable rows={waiting} caption="Memos waiting on other offices" dateColumn="due" />
                )}
            </section>
        </EMemoLayout>
    );
}

function DeadlineCard({ label, count, tone, href }: { label: string; count: number; tone?: 'bad' | 'warn' | 'good'; href: string }) {
    return (
        <li>
            <Link href={href} className={`em-card em-stat${tone ? ` em-stat-${tone}` : ''}`}>
                <strong>{count}</strong>
                <span>{label}</span>
            </Link>
        </li>
    );
}
