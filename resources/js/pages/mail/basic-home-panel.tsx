import { ClipboardList, FileEdit, LayoutDashboard } from '@/components/icons';
import type { SharedData } from '@/types';
import { Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { Props } from './index';
import { useMailUrl } from './mode';

type SearchScope = 'records' | 'memos';

export interface BasicHomePanelProps {
    q: string;
    results?: Props['results'];
    /** Registry staff may log new incoming mail. */
    canManageRegister?: boolean;
}

/**
 * The Basic-mode home page. Everyone sees the same layout; the search scope,
 * quick links and result categories only offer what the signed-in person can
 * use. Incoming/Outgoing Mail is limited to people with mail access; eMemo
 * and assignments are offered to everyone.
 */
export default function BasicHomePanel({ q, results, canManageRegister = false }: BasicHomePanelProps) {
    const mails = results?.mails ?? [];
    const url = useMailUrl();
    const { url: currentUrl, props: shared } = usePage<SharedData>();
    const canViewMail = shared.basicFeatures?.mail !== false;
    const [query, setQuery] = useState(q);
    const [scope, setScope] = useState<SearchScope>('records');
    const searchType = new URL(currentUrl, 'http://ats.local').searchParams.get('type') ?? 'all';
    const [showReference, setShowReference] = useState(() => {
        try {
            return window.localStorage.getItem('ats.basic.search.show-reference') !== '0';
        } catch {
            return true;
        }
    });
    const toggleReference = (next: boolean) => {
        setShowReference(next);
        try {
            window.localStorage.setItem('ats.basic.search.show-reference', next ? '1' : '0');
        } catch {
            // Storage can be unavailable (private mode); the toggle still works for this page.
        }
    };
    const clean = { view: null, section: null, page: null };
    const incoming = url(route('mail.incoming.index'), clean);
    const outgoing = url(route('mail.outgoing.index'), clean);
    const categories = ['all', ...(canViewMail ? ['mail'] : []), 'tasks', 'departments', 'staff', 'divisions', 'workstreams'];
    const recordsPlaceholder = canViewMail ? 'Search mail, correspondence, officers or tasks' : 'Search officers, tasks or departments';

    return (
        <>
            <section className="hero">
                <img className="hero-crest" src="/images/moes-crest.jpg" alt="" />
                <h1>Ministry of Education &amp; Sports</h1>
                <p className="sub">Assignment Tracking System</p>
                <form
                    className="home-search"
                    role="search"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (scope === 'memos') router.get(url(route('ememo.dashboard'), { ...clean, q: query, type: null }));
                        else router.get(url('/home?type=all', { view: null, q: query, page: null }));
                    }}
                >
                    <label htmlFor="home-q">{scope === 'memos' ? 'Search memos' : 'Search the system'}</label>
                    <div className="search-scope" role="radiogroup" aria-label="What to search">
                        {(['records', 'memos'] as const).map((option) => (
                            <button
                                key={option}
                                type="button"
                                role="radio"
                                aria-checked={scope === option}
                                className={scope === option ? 'is-selected' : undefined}
                                onClick={() => setScope(option)}
                            >
                                {option === 'records' ? (canViewMail ? 'Mail & records' : 'Records') : 'Memos'}
                            </button>
                        ))}
                    </div>
                    <div className="search-line">
                        <input
                            id="home-q"
                            type="search"
                            placeholder={scope === 'memos' ? 'Search memos by subject, sender or reference' : recordsPlaceholder}
                            value={query}
                            onChange={(event) => setQuery(event.target.value)}
                        />
                        <button className="btn p">Search</button>
                    </div>
                </form>
                <div className="quick-links" aria-label="Quick links">
                    {canViewMail ? (
                        <>
                            <Link className="btn p" href={incoming} prefetch="hover" cacheFor="5s">
                                View incoming mail
                            </Link>
                            <Link className="btn" href={outgoing} prefetch="hover" cacheFor="5s">
                                View outgoing mail
                            </Link>
                            {canManageRegister && (
                                <Link className="btn" href={url(route('mail.incoming.index'), { view: 'new', page: null })}>
                                    + Log incoming mail
                                </Link>
                            )}
                        </>
                    ) : (
                        <Link className="btn p" href={route('tasks.index')}>
                            <ClipboardList aria-hidden="true" /> My assignments
                        </Link>
                    )}
                </div>
                <div className="quick-links ememo-links" aria-label="eMemo">
                    <span className="quick-links-label">eMemo</span>
                    <Link className="btn" href={url(route('ememo.create'), clean)}>
                        <FileEdit aria-hidden="true" /> Create memo
                    </Link>
                    <Link className="btn" href={url(route('ememo.dashboard'), clean)}>
                        <LayoutDashboard aria-hidden="true" /> Memo dashboard
                    </Link>
                </div>
            </section>
            {results && (
                <section className="dashboard card pad">
                    <div className="section-head">
                        <h2>Search results ({results.total})</h2>
                        {mails.length > 0 && (
                            <label className="reference-toggle">
                                <input type="checkbox" checked={showReference} onChange={(event) => toggleReference(event.target.checked)} />
                                Show reference
                            </label>
                        )}
                    </div>
                    {mails.length > 0 && <p className="sub">Newest mail first</p>}
                    <div className="recent-list">
                        {mails.map((mail) => (
                            <Link key={mail.id} href={url(route('mail.show', mail.id), { view: null, section: 'details' })}>
                                <div>
                                    <strong>{mail.subject}</strong>
                                    <br />
                                    <span>
                                        {mail.basic_route_display?.original_from || mail.sender_display || mail.sender_name} ·{' '}
                                        {mail.mailbox_direction ?? mail.direction} · Mail / Correspondence
                                    </span>
                                    {showReference && (
                                        <span className="search-reference">Ref: {mail.correspondence_reference || 'Not provided'}</span>
                                    )}
                                </div>
                                <span>{mail.mail_date_label}</span>
                            </Link>
                        ))}
                    </div>
                    <nav className="acts" aria-label="Search categories">
                        {categories.map((type) => (
                            <Link
                                className="btn g"
                                key={type}
                                href={url('/home', { type, q: query, page: null, view: null })}
                                aria-current={searchType === type ? 'page' : undefined}
                            >
                                {type === 'all' ? 'All records' : type}
                            </Link>
                        ))}
                    </nav>
                    <div className="recent-list">
                        {results.tasks?.map((task) => (
                            <Link key={task.id} href={route('tasks.show', task.id)}>
                                <strong>{task.title}</strong>
                                <span>Task · {task.reference}</span>
                            </Link>
                        ))}
                        {results.departments?.map((department) => (
                            <Link key={department.id} href={route('tasks.index', { department: department.id })}>
                                <strong>{department.code || department.name}</strong>
                                <span>Department · {department.name}</span>
                            </Link>
                        ))}
                        {results.officers?.map((officer) => (
                            <Link key={officer.id} href={route('performance.show', officer.id)}>
                                <strong>{officer.full_name}</strong>
                                <span>Officer · {officer.title}</span>
                            </Link>
                        ))}
                        {results.divisions?.map((division) => (
                            <Link key={division.id} href={route('performance.index', { department: division.department_id, division: division.id })}>
                                <strong>{division.name}</strong>
                                <span>Division</span>
                            </Link>
                        ))}
                        {results.workstreams?.map((workstream) => (
                            <Link key={workstream.id} href={route('tasks.index', { workstream: workstream.id })}>
                                <strong>{workstream.code || workstream.name}</strong>
                                <span>Workstream · {workstream.name}</span>
                            </Link>
                        ))}
                    </div>
                    {results.total === 0 && <p>No records match your search.</p>}
                    {results.pagination && (
                        <div className="pager-controls">
                            <button
                                className="btn"
                                disabled={results.pagination.current_page <= 1}
                                onClick={() => router.get(url(`/home?type=${searchType}`, { page: results.pagination!.current_page - 1 }))}
                            >
                                Previous
                            </button>
                            <span>
                                Page {results.pagination.current_page} of {results.pagination.last_page}
                            </span>
                            <button
                                className="btn"
                                disabled={results.pagination.current_page >= results.pagination.last_page}
                                onClick={() => router.get(url(`/home?type=${searchType}`, { page: results.pagination!.current_page + 1 }))}
                            >
                                Next
                            </button>
                        </div>
                    )}
                </section>
            )}
        </>
    );
}
