import {
    CalendarDays,
    ChevronDown,
    ChevronRight,
    ClipboardList,
    FileText,
    Inbox,
    LayoutDashboard,
    Mail,
    Plus,
    Search,
    Send,
} from '@/components/icons';
import type { SharedData } from '@/types';
import { Link, router, usePage } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';
import type { Props } from './index';
import { useMailUrl } from './mode';

type SearchScope = 'records' | 'memos';

export interface HomeSummary {
    mail: { incoming_today: number; assigned_to_you: number; outgoing_queue: number; awaiting_assignment: number } | null;
    assignments: { active: number; overdue: number; due_this_week: number };
}

export interface BasicHomePanelProps {
    q: string;
    results?: Props['results'];
    /** Registry staff may log new incoming mail. */
    canManageRegister?: boolean;
    /** Deferred: undefined while the quick-action counts are still loading. */
    summary?: HomeSummary;
}

interface QuickAction {
    icon: ReactNode;
    title: string;
    description: string;
    href: string;
    count?: string | null;
    primary?: boolean;
}

/** Greeting by the viewer's local time of day. */
export function greetingFor(date: Date): string {
    const hour = date.getHours();
    if (hour < 12) return 'Good morning';
    if (hour < 17) return 'Good afternoon';
    return 'Good evening';
}

/** A count badge such as "44,152 unassigned", or nothing while loading or at zero. */
export function countLabel(value: number | undefined, suffix: string): string | null {
    return value ? `${value.toLocaleString('en-GB')} ${suffix}` : null;
}

function ActionPanel({
    icon,
    title,
    subtitle,
    badge,
    actions,
}: {
    icon: ReactNode;
    title: string;
    subtitle: string;
    badge?: string;
    actions: QuickAction[];
}) {
    const headingId = `home-panel-${title.toLowerCase().replace(/[^a-z]+/g, '-')}`;
    return (
        <article className="home-panel" aria-labelledby={headingId}>
            <header className="home-panel-head">
                <span className="home-panel-icon">{icon}</span>
                <div>
                    <h3 id={headingId}>{title}</h3>
                    <p>{subtitle}</p>
                </div>
                {badge && <span className="home-panel-badge">{badge}</span>}
            </header>
            <ul className="home-actions">
                {actions.map((action) => (
                    <li key={action.title}>
                        <Link className={action.primary ? 'home-action is-primary' : 'home-action'} href={action.href} prefetch="hover" cacheFor="5s">
                            <span className="home-action-icon">{action.icon}</span>
                            {/* The count sits beside the title so it never squeezes the description. */}
                            <span className="home-action-text">
                                <span className="home-action-title">
                                    <strong>{action.title}</strong>
                                    {action.count && <span className="home-action-count">{action.count}</span>}
                                </span>
                                <span className="home-action-description">{action.description}</span>
                            </span>
                            <ChevronRight aria-hidden="true" className="home-action-chevron" />
                        </Link>
                    </li>
                ))}
            </ul>
        </article>
    );
}

/**
 * The Basic-mode home page. Everyone sees the same layout; the search scope,
 * cards, quick actions and result categories only offer what the signed-in
 * person can use. Incoming/Outgoing Mail is limited to people with mail
 * access; eMemo and assignments are offered to everyone.
 */
export default function BasicHomePanel({ q, results, canManageRegister = false, summary }: BasicHomePanelProps) {
    const mails = results?.mails ?? [];
    const url = useMailUrl();
    const { url: currentUrl, props: shared } = usePage<SharedData>();
    const canViewMail = shared.basicFeatures?.mail !== false;
    const firstName = shared.auth?.user?.first_name || shared.auth?.user?.full_name;
    const [today] = useState(() => new Date());
    const greeting = greetingFor(today);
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
    // Quick actions start collapsed; opening them is remembered on this device.
    const [actionsOpen, setActionsOpen] = useState(() => {
        try {
            return window.localStorage.getItem('ats.basic.home.quick-actions') === 'open';
        } catch {
            return false;
        }
    });
    const toggleActions = (next: boolean) => {
        setActionsOpen(next);
        try {
            window.localStorage.setItem('ats.basic.home.quick-actions', next ? 'open' : 'collapsed');
        } catch {
            // Storage can be unavailable (private mode); the toggle still works for this page.
        }
    };
    const clean = { view: null, section: null, page: null };
    const incoming = url(route('mail.incoming.index'), clean);
    const outgoing = url(route('mail.outgoing.index'), clean);
    const categories = ['all', ...(canViewMail ? ['mail'] : []), 'tasks', 'departments', 'staff', 'divisions', 'workstreams'];
    const recordsPlaceholder = canViewMail ? 'Search by reference no., subject, sender or officer' : 'Search by officer, task or department';
    const mail = summary?.mail;
    const assignments = summary?.assignments;
    const mailActions: QuickAction[] = [
        {
            icon: <Inbox aria-hidden="true" />,
            title: 'Incoming mail',
            description: 'Received letters and their action points',
            href: incoming,
            count: countLabel(mail?.awaiting_assignment, 'unassigned'),
        },
        {
            icon: <Send aria-hidden="true" />,
            title: 'Outgoing mail',
            description: 'Letters dispatched by the Ministry',
            href: outgoing,
            count: countLabel(mail?.outgoing_queue, 'in queue'),
        },
        ...(canManageRegister
            ? [
                  {
                      icon: <Plus aria-hidden="true" />,
                      title: 'Log incoming mail',
                      description: 'Register a new letter received',
                      href: url(route('mail.incoming.index'), { view: 'new', page: null }),
                      primary: true,
                  },
              ]
            : []),
    ];
    const assignmentActions: QuickAction[] = [
        {
            icon: <ClipboardList aria-hidden="true" />,
            title: 'My assignments',
            description: 'Tasks and instructions assigned to you',
            href: route('tasks.index'),
            count: countLabel(assignments?.active, 'active'),
        },
    ];
    const memoActions: QuickAction[] = [
        {
            icon: <Inbox aria-hidden="true" />,
            title: 'Memo inbox',
            description: 'Memos sent to you or your department',
            href: url(route('ememo.inbox'), clean),
        },
        {
            icon: <LayoutDashboard aria-hidden="true" />,
            title: 'Memo dashboard',
            description: 'Track memo status across the Ministry',
            href: url(route('ememo.dashboard'), clean),
        },
        {
            icon: <Plus aria-hidden="true" />,
            title: 'Create memo',
            description: 'Draft a memo or loose minute',
            href: url(route('ememo.create'), clean),
            primary: true,
        },
    ];

    return (
        <>
            <section className="home-hero">
                <span className="home-crest">
                    <img src="/images/moes-crest.jpg" alt="" />
                </span>
                <h1 className="home-title">Ministry of Education &amp; Sports</h1>
                <p className="home-subtitle">Assignment Tracking System — {canViewMail ? 'Registry' : 'Assignments'} &amp; eMemo Portal</p>
                <div className="home-greeting">
                    <div>
                        <p className="home-greeting-hello">{firstName ? `${greeting}, ${firstName}.` : `${greeting}.`}</p>
                        <p className="home-greeting-sub">Here&rsquo;s what needs your attention today.</p>
                    </div>
                    <p className="home-greeting-date">
                        <CalendarDays aria-hidden="true" />
                        <time dateTime={today.toISOString().slice(0, 10)}>
                            {today.toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })}
                        </time>
                    </p>
                </div>
                <form
                    className="home-search"
                    role="search"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (scope === 'memos') router.get(url(route('ememo.dashboard'), { ...clean, q: query, type: null }));
                        else router.get(url('/home?type=all', { view: null, q: query, page: null }));
                    }}
                >
                    <div className="home-search-bar">
                        <span className="home-search-scope">
                            <label htmlFor="home-scope" className="sr-only">
                                What to search
                            </label>
                            <select id="home-scope" value={scope} onChange={(event) => setScope(event.target.value as SearchScope)}>
                                <option value="records">{canViewMail ? 'Mail & records' : 'Records'}</option>
                                <option value="memos">Memos</option>
                            </select>
                            <ChevronDown aria-hidden="true" className="home-search-scope-chevron" />
                        </span>
                        <Search aria-hidden="true" className="home-search-icon" />
                        <label htmlFor="home-q" className="sr-only">
                            {scope === 'memos' ? 'Search memos' : 'Search the system'}
                        </label>
                        <input
                            id="home-q"
                            type="search"
                            placeholder={scope === 'memos' ? 'Search memos by reference no., subject or sender' : recordsPlaceholder}
                            value={query}
                            onChange={(event) => setQuery(event.target.value)}
                        />
                        <button className="btn p">Search</button>
                    </div>
                </form>
            </section>

            <section className="home-section" aria-labelledby="home-actions-heading">
                <h2 id="home-actions-heading" className="home-section-title">
                    <button
                        type="button"
                        className="home-section-toggle"
                        aria-expanded={actionsOpen}
                        aria-controls="home-actions-panels"
                        onClick={() => toggleActions(!actionsOpen)}
                    >
                        Quick actions
                        <ChevronDown aria-hidden="true" className="home-section-toggle-icon" />
                    </button>
                </h2>
                <div className="home-panels" id="home-actions-panels" hidden={!actionsOpen}>
                    {canViewMail ? (
                        <ActionPanel
                            icon={<Mail aria-hidden="true" />}
                            title="Mail"
                            subtitle="Incoming and outgoing correspondence"
                            actions={mailActions}
                        />
                    ) : (
                        <ActionPanel
                            icon={<ClipboardList aria-hidden="true" />}
                            title="Assignments"
                            subtitle="Tasks and instructions assigned to you"
                            actions={assignmentActions}
                        />
                    )}
                    <ActionPanel
                        icon={<FileText aria-hidden="true" />}
                        title="eMemo"
                        subtitle="Internal memos and loose minutes"
                        badge="Coming soon"
                        actions={memoActions}
                    />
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
