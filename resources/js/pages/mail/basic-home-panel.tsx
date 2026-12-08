import HeroPhoto from '@/components/ats/hero-photo';
import { CalendarDays, ChevronDown, ChevronRight, ClipboardList, FileText, Inbox, LayoutDashboard, Plus, Search, Send } from '@/components/icons';
import type { SharedData } from '@/types';
import { Link, router, usePage } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';
import type { Props } from './index';
import { useMailUrl } from './mode';

/** What the home search looks in. Everything but memos uses the global search. */
type SearchScope = 'all' | 'tasks' | 'memos' | 'staff' | 'departments';

const SCOPES: { value: SearchScope; label: string }[] = [
    { value: 'all', label: 'All records' },
    { value: 'tasks', label: 'Assignments' },
    { value: 'memos', label: 'Memos' },
    { value: 'staff', label: 'Officers' },
    { value: 'departments', label: 'Departments' },
];

export interface HomeSummary {
    mail: { incoming_today: number; assigned_to_you: number; outgoing_queue: number; awaiting_assignment: number } | null;
    assignments: {
        active: number;
        overdue: number;
        due_this_week: number;
        new_this_week?: number;
        /** Nearest due date from today on, Y-m-d. */
        next_due?: string | null;
        oldest_overdue_days?: number | null;
    };
    /** Null until the eMemo module has memo records to count. */
    memos?: { awaiting: number; urgent: number } | null;
}

export interface BasicHomePanelProps {
    q: string;
    results?: Props['results'];
    /** Registry staff may log new incoming mail. */
    canManageRegister?: boolean;
    /** Deferred: undefined while the figures are still loading. */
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

/** "Tuesday, 8 December 2026". */
export function longDate(date: Date): string {
    const weekday = date.toLocaleDateString('en-GB', { weekday: 'long' });
    return `${weekday}, ${date.toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric' })}`;
}

/** "Thu 10 Dec" from a Y-m-d date, read as a local calendar date. */
export function shortDate(ymd: string): string {
    const [year, month, day] = ymd.split('-').map(Number);
    const date = new Date(year, month - 1, day);
    return `${date.toLocaleDateString('en-GB', { weekday: 'short' })} ${date.toLocaleDateString('en-GB', { day: 'numeric', month: 'short' })}`;
}

function plural(count: number, one: string, many: string): string {
    return count === 1 ? one : many;
}

/** The sentence under the greeting: what is waiting, or "all caught up". */
function AttentionLine({ summary }: { summary?: HomeSummary }) {
    if (!summary) {
        return <p className="ats-home-attention">Checking what needs your attention…</p>;
    }
    const overdue = summary.assignments.overdue;
    const memos = summary.memos?.awaiting ?? null;
    if (overdue === 0 && !memos) {
        return <p className="ats-home-attention">You&rsquo;re all caught up.</p>;
    }
    return (
        <p className="ats-home-attention">
            You have <strong className={overdue > 0 ? 'is-overdue' : undefined}>{overdue.toLocaleString('en-GB')} overdue</strong>{' '}
            {plural(overdue, 'assignment', 'assignments')}
            {memos !== null ? ` and ${memos.toLocaleString('en-GB')} ${plural(memos, 'memo', 'memos')} waiting for action.` : '.'}
        </p>
    );
}

interface Tile {
    key: string;
    label: string;
    value: string;
    footer: string;
    href: string;
    alert?: boolean;
}

function SummaryTiles({ tiles, loading }: { tiles: Tile[]; loading: boolean }) {
    return (
        <section className="ats-home-tiles" aria-label="My summary" aria-busy={loading || undefined}>
            {tiles.map((tile) => (
                <Link key={tile.key} href={tile.href} className={tile.alert ? 'ats-home-tile is-alert' : 'ats-home-tile'} data-tile={tile.key}>
                    <span className="ats-home-tile-label">{tile.label}</span>
                    <strong className="ats-home-tile-value">{tile.value}</strong>
                    <span className="ats-home-tile-footer">{tile.footer}</span>
                </Link>
            ))}
        </section>
    );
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
 * The Basic-mode home page: greeting, four summary tiles, search, then the
 * Assignments and eMemo quick actions. Everything is limited to what the
 * signed-in person can use; Incoming/Outgoing Mail only for mail access.
 */
export default function BasicHomePanel({ q, results, canManageRegister = false, summary }: BasicHomePanelProps) {
    const mails = results?.mails ?? [];
    const url = useMailUrl();
    const { url: currentUrl, props: shared } = usePage<SharedData>();
    const canViewMail = shared.basicFeatures?.mail !== false;
    const canViewPerformance = shared.can?.viewPerformance ?? false;
    const firstName = shared.auth?.user?.first_name || shared.auth?.user?.full_name;
    const heroImage = shared.branding?.hero_image_url ?? null;
    const [today] = useState(() => new Date());
    const greeting = greetingFor(today);
    const [query, setQuery] = useState(q);
    const searchType = new URL(currentUrl, 'http://ats.local').searchParams.get('type') ?? 'all';
    const [scope, setScope] = useState<SearchScope>(() =>
        SCOPES.some((option) => option.value === searchType) ? (searchType as SearchScope) : 'all',
    );
    const [showReference, setShowReference] = useState(() => {
        try {
            return window.localStorage.getItem('ats.basic.search.show-reference') !== '0';
        } catch {
            return true;
        }
    });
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
    const mail = summary?.mail;
    const assignments = summary?.assignments;
    const memos = summary?.memos ?? null;
    const loading = summary === undefined;
    const figure = (value: number | undefined) => (value === undefined ? '…' : value.toLocaleString('en-GB'));

    // Each tile opens the matching list. The task list has no "assigned to
    // me" or "due this week" filter yet, so those two open the full list
    // (status= clears filters remembered from an earlier visit).
    // TODO: link to filtered lists once the task list supports them.
    const tiles: Tile[] = [
        {
            key: 'assigned',
            label: 'Assigned to me',
            value: figure(assignments?.active),
            footer: loading ? ' ' : `${(assignments?.new_this_week ?? 0).toLocaleString('en-GB')} new this week`,
            href: route('tasks.index', { status: '' }),
        },
        {
            key: 'due',
            label: 'Due this week',
            value: figure(assignments?.due_this_week),
            footer: loading ? ' ' : assignments?.next_due ? `Next: ${shortDate(assignments.next_due)}` : 'Nothing due',
            href: route('tasks.index', { status: '' }),
        },
        {
            key: 'overdue',
            label: 'Overdue',
            value: figure(assignments?.overdue),
            footer: loading
                ? ' '
                : assignments?.oldest_overdue_days
                  ? `Oldest: ${assignments.oldest_overdue_days} ${plural(assignments.oldest_overdue_days, 'day', 'days')} late`
                  : 'None overdue',
            href: route('tasks.index', { status: 'overdue' }),
            alert: (assignments?.overdue ?? 0) > 0,
        },
        {
            key: 'memos',
            label: 'Memos awaiting action',
            value: loading ? '…' : memos ? memos.awaiting.toLocaleString('en-GB') : '—',
            footer: loading ? ' ' : memos ? `${memos.urgent.toLocaleString('en-GB')} marked urgent` : 'Available soon',
            href: url(route('ememo.inbox'), clean),
        },
    ];

    const assignmentActions: QuickAction[] = [
        {
            icon: <ClipboardList aria-hidden="true" />,
            title: 'My assignments',
            description: 'Tasks and instructions assigned to you',
            href: route('tasks.index'),
            count: countLabel(assignments?.active, 'active'),
        },
        ...(canViewMail
            ? [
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
              ]
            : []),
        ...(canViewMail && canManageRegister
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
        <div className="ats-home">
            <section className={heroImage ? 'ats-home-greeting has-hero-image' : 'ats-home-greeting'} aria-labelledby="ats-home-hello">
                {heroImage && <HeroPhoto url={heroImage} />}
                <div>
                    <h1 id="ats-home-hello">{firstName ? `${greeting}, ${firstName}.` : `${greeting}.`}</h1>
                    <AttentionLine summary={summary} />
                </div>
                <p className="ats-home-date">
                    <CalendarDays aria-hidden="true" />
                    <time dateTime={today.toISOString().slice(0, 10)}>{longDate(today)}</time>
                </p>
            </section>

            <SummaryTiles tiles={tiles} loading={loading} />

            <form
                className="ats-home-search"
                role="search"
                aria-label="Search the system"
                onSubmit={(event) => {
                    event.preventDefault();
                    if (scope === 'memos') router.get(url(route('ememo.dashboard'), { ...clean, q: query, type: null }));
                    else router.get(url('/home', { type: scope, view: null, q: query, page: null }));
                }}
            >
                <div className="ats-home-search-bar">
                    <span className="ats-home-search-scope">
                        <label htmlFor="home-scope" className="sr-only">
                            What to search
                        </label>
                        <select id="home-scope" value={scope} onChange={(event) => setScope(event.target.value as SearchScope)}>
                            {SCOPES.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </select>
                        <ChevronDown aria-hidden="true" className="ats-home-search-chevron" />
                    </span>
                    <span className="ats-home-search-field">
                        <Search aria-hidden="true" className="ats-home-search-icon" />
                        <label htmlFor="home-q" className="sr-only">
                            {scope === 'memos' ? 'Search memos' : 'Search the system'}
                        </label>
                        <input
                            id="home-q"
                            type="search"
                            placeholder="Search by assignment title, officer or department"
                            value={query}
                            onChange={(event) => setQuery(event.target.value)}
                        />
                    </span>
                    <button type="submit" className="ats-home-search-button">
                        Search
                    </button>
                </div>
            </form>

            <section className="ats-home-actions" aria-labelledby="home-actions-heading">
                <h2 id="home-actions-heading" className="ats-home-actions-title">
                    <button
                        type="button"
                        className="ats-home-actions-toggle"
                        aria-expanded={actionsOpen}
                        aria-controls="home-actions-panels"
                        onClick={() => toggleActions(!actionsOpen)}
                    >
                        Quick actions
                        <ChevronDown aria-hidden="true" className="ats-home-actions-icon" />
                    </button>
                </h2>
                <div className="ats-home-columns" id="home-actions-panels" hidden={!actionsOpen}>
                    <ActionPanel
                        icon={<ClipboardList aria-hidden="true" />}
                        title="Assignments"
                        subtitle={canViewMail ? 'Your assignments and the mail registers' : 'Tasks and instructions assigned to you'}
                        actions={assignmentActions}
                    />
                    <ActionPanel
                        icon={<FileText aria-hidden="true" />}
                        title="eMemo"
                        subtitle="Internal memos and loose minutes"
                        badge="Coming soon"
                        actions={memoActions}
                    />
                </div>
            </section>

            {/* Registry shortcuts for secretaries, registry and data-entry staff;
                shown whether or not Quick actions is open. */}
            {shared.basicFeatures?.registryShortcuts && (
                <nav className="ats-home-shortcuts" aria-label="Mail registers">
                    <Link className="ats-home-shortcut" href={incoming}>
                        <Inbox aria-hidden="true" />
                        Incoming Mail
                    </Link>
                    <Link className="ats-home-shortcut" href={outgoing}>
                        <Send aria-hidden="true" />
                        Outgoing Mail
                    </Link>
                    {shared.basicFeatures.logIncoming && (
                        <Link className="ats-home-shortcut is-primary" href={url(route('mail.incoming.index'), { view: 'new', page: null })}>
                            <Plus aria-hidden="true" />
                            Log Incoming
                        </Link>
                    )}
                </nav>
            )}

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
                            <Link
                                key={officer.id}
                                href={
                                    canViewPerformance
                                        ? route('performance.show', officer.id)
                                        : route('lookup.index', { q: officer.full_name, officer: officer.id })
                                }
                            >
                                <strong>{officer.full_name}</strong>
                                <span>Officer · {officer.title}</span>
                            </Link>
                        ))}
                        {results.divisions?.map((division) => (
                            <Link
                                key={division.id}
                                href={
                                    canViewPerformance
                                        ? route('performance.index', { department: division.department_id, division: division.id })
                                        : route('tasks.index', { department: division.department_id })
                                }
                            >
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
        </div>
    );
}
