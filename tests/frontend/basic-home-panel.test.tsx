import BasicHomePanel, { countLabel, greetingFor, longDate, shortDate } from '@/pages/mail/basic-home-panel';
import { fireEvent, render, screen, within } from '@testing-library/react';
import type { AnchorHTMLAttributes } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const state = vi.hoisted(() => ({ mail: true, shortcuts: false, logIncoming: false }));
const { get } = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock('@inertiajs/react', () => ({
    // eslint-disable-next-line @typescript-eslint/no-unused-vars
    Link: ({ children, prefetch, cacheFor, ...props }: AnchorHTMLAttributes<HTMLAnchorElement> & { prefetch?: string; cacheFor?: string }) => (
        <a {...props}>{children}</a>
    ),
    usePage: () => ({
        url: '/home?mode=basic',
        props: {
            mailMode: 'basic',
            basicFeatures: { mail: state.mail, ememo: true, registryShortcuts: state.shortcuts, logIncoming: state.logIncoming },
            auth: { user: { first_name: 'Amina', full_name: 'Amina Nakato' } },
        },
    }),
    router: { get },
}));

const results = {
    total: 1,
    mails: [],
    tasks: [{ id: 7, title: 'Prepare budget', reference: 'T-7' }],
    pagination: null,
};

beforeEach(() => {
    vi.stubGlobal('route', (name: string, params?: unknown) =>
        params === undefined
            ? `/${name}`
            : typeof params === 'object'
              ? `/${name}?${new URLSearchParams(params as Record<string, string>).toString()}`
              : `/${name}/${String(params)}`,
    );
    get.mockReset();
    state.shortcuts = false;
    state.logIncoming = false;
    window.localStorage.clear();
});

const loaded = (overrides: Partial<NonNullable<Parameters<typeof BasicHomePanel>[0]['summary']>> = {}) => ({
    mail: { incoming_today: 18, assigned_to_you: 12, outgoing_queue: 8, awaiting_assignment: 3 },
    assignments: { active: 7, overdue: 2, due_this_week: 3, new_this_week: 1, next_due: '2026-12-10', oldest_overdue_days: 5 },
    memos: null,
    ...overrides,
});

describe('Basic home page', () => {
    it('greets the person by first name for the time of day, without the old crest hero', () => {
        state.mail = true;
        render(<BasicHomePanel q="" />);
        expect(screen.getByRole('heading', { level: 1, name: new RegExp(`^${greetingFor(new Date())}, Amina\\.$`) })).toBeInTheDocument();
        expect(screen.queryByText(/Ministry of Education & Sports/)).not.toBeInTheDocument();
        expect(screen.queryByText(/eMemo Portal/)).not.toBeInTheDocument();
        expect(greetingFor(new Date(2026, 0, 1, 9))).toBe('Good morning');
        expect(greetingFor(new Date(2026, 0, 1, 14))).toBe('Good afternoon');
        expect(greetingFor(new Date(2026, 0, 1, 19))).toBe('Good evening');
    });

    it('formats the date pill and next due date', () => {
        expect(longDate(new Date(2026, 11, 8))).toBe('Tuesday, 8 December 2026');
        expect(shortDate('2026-12-10')).toBe('Thu 10 Dec');
    });

    it('says how much is overdue, in bold, or that everything is caught up', () => {
        state.mail = false;
        const { unmount } = render(<BasicHomePanel q="" summary={loaded()} />);
        const overdue = screen.getByText('2 overdue');
        expect(overdue.tagName).toBe('STRONG');
        expect(overdue).toHaveClass('is-overdue');
        expect(overdue.closest('p')).toHaveTextContent('You have 2 overdue assignments.');
        unmount();

        render(<BasicHomePanel q="" summary={loaded({ assignments: { active: 1, overdue: 0, due_this_week: 0 } })} />);
        expect(screen.getByText('You’re all caught up.')).toBeInTheDocument();
    });

    it('shows four linked summary tiles with real figures and no invented memo numbers', () => {
        state.mail = false;
        render(<BasicHomePanel q="" summary={loaded()} />);
        const tiles = screen.getByRole('region', { name: 'My summary' });
        const links = within(tiles).getAllByRole('link');
        expect(links).toHaveLength(4);
        expect(links[0]).toHaveTextContent('Assigned to me71 new this week');
        expect(links[1]).toHaveTextContent('Due this week3Next: Thu 10 Dec');
        expect(links[2]).toHaveTextContent('Overdue2Oldest: 5 days late');
        expect(links[2]).toHaveClass('is-alert');
        expect(links[2]).toHaveAttribute('href', '/tasks.index?status=overdue');
        expect(links[3]).toHaveTextContent('Memos awaiting action—Available soon');
    });

    it('holds the tiles in a loading state until the deferred figures arrive', () => {
        state.mail = false;
        window.localStorage.setItem('ats.basic.home.quick-actions', 'open');
        render(<BasicHomePanel q="" />);
        const tiles = screen.getByRole('region', { name: 'My summary' });
        expect(tiles).toHaveAttribute('aria-busy', 'true');
        expect(screen.getByRole('link', { name: /My assignments/ })).not.toHaveTextContent(/\d/);
    });

    it('lays out Assignments and eMemo quick actions, with mail actions for mail users', () => {
        state.mail = true;
        window.localStorage.setItem('ats.basic.home.quick-actions', 'open');
        render(<BasicHomePanel q="" canManageRegister summary={loaded()} />);
        const assignments = screen.getByRole('article', { name: 'Assignments' });
        expect(within(assignments).getByRole('link', { name: /My assignments/ })).toHaveAttribute('href', '/tasks.index');
        expect(within(assignments).getByRole('link', { name: /Incoming mail/ })).toHaveTextContent('3 unassigned');
        expect(within(assignments).getByRole('link', { name: /Outgoing mail/ })).toHaveTextContent('8 in queue');
        expect(within(assignments).getByRole('link', { name: /Log incoming mail/ })).toBeInTheDocument();
        const ememo = screen.getByRole('article', { name: 'eMemo' });
        expect(within(ememo).getByRole('link', { name: /Create memo/ })).toHaveAttribute('href', '/ememo.create?mode=basic');
        expect(within(ememo).getByRole('link', { name: /Memo inbox/ })).toHaveAttribute('href', '/ememo.inbox?mode=basic');
        // eMemo has no data yet: no invented figures.
        expect(ememo).not.toHaveTextContent(/\d/);
    });

    it('starts with Quick actions collapsed and remembers when they are opened', () => {
        state.mail = true;
        const { unmount } = render(<BasicHomePanel q="" />);
        const toggle = screen.getByRole('button', { name: 'Quick actions' });
        expect(toggle).toHaveAttribute('aria-expanded', 'false');
        expect(screen.queryByRole('link', { name: /Memo inbox/ })).not.toBeInTheDocument();

        fireEvent.click(toggle);
        expect(toggle).toHaveAttribute('aria-expanded', 'true');
        expect(screen.getByRole('link', { name: /Memo inbox/ })).toBeVisible();
        unmount();

        // Still open on the next visit, and can be closed again.
        render(<BasicHomePanel q="" />);
        const again = screen.getByRole('button', { name: 'Quick actions' });
        expect(again).toHaveAttribute('aria-expanded', 'true');
        fireEvent.click(again);
        expect(again).toHaveAttribute('aria-expanded', 'false');
        expect(window.localStorage.getItem('ats.basic.home.quick-actions')).toBe('collapsed');
    });

    it('shows the same page without mail features to people without mail access', () => {
        state.mail = false;
        render(<BasicHomePanel q="budget" results={results} />);
        expect(screen.queryByRole('link', { name: /Incoming mail/ })).not.toBeInTheDocument();
        expect(screen.queryByRole('link', { name: /Outgoing mail/ })).not.toBeInTheDocument();
        const categories = screen.getByRole('navigation', { name: 'Search categories' });
        expect(categories).not.toHaveTextContent(/\bmail\b/);
        expect(screen.getByRole('link', { name: /Prepare budget/ })).toBeInTheDocument();
    });

    it('offers the search scopes and sends the chosen scope to the search route', () => {
        state.mail = false;
        render(<BasicHomePanel q="" />);
        const scope = screen.getByRole('combobox', { name: 'What to search' });
        expect(
            within(scope)
                .getAllByRole('option')
                .map((option) => option.textContent),
        ).toEqual(['All records', 'Assignments', 'Memos', 'Officers', 'Departments']);
        const input = screen.getByRole('searchbox', { name: 'Search the system' });
        expect(input).toHaveAttribute('placeholder', 'Search by assignment title, officer or department');
        fireEvent.change(input, { target: { value: 'circular' } });
        fireEvent.click(screen.getByRole('button', { name: 'Search' }));
        expect(get).toHaveBeenLastCalledWith(expect.stringMatching(/^\/home\?.*type=all.*q=circular|^\/home\?.*q=circular.*type=all/));

        fireEvent.change(scope, { target: { value: 'staff' } });
        fireEvent.click(screen.getByRole('button', { name: 'Search' }));
        expect(get).toHaveBeenLastCalledWith(expect.stringMatching(/type=staff/));

        fireEvent.change(scope, { target: { value: 'memos' } });
        expect(screen.getByLabelText('Search memos')).toBe(input);
        fireEvent.click(screen.getByRole('button', { name: 'Search' }));
        expect(get).toHaveBeenLastCalledWith(expect.stringMatching(/^\/ememo\.dashboard\?.*q=circular/));
    });

    it('shows the three registry buttons below Quick actions, even while it is collapsed', () => {
        state.mail = true;
        state.shortcuts = true;
        state.logIncoming = true;
        render(<BasicHomePanel q="" />);
        expect(screen.getByRole('button', { name: 'Quick actions' })).toHaveAttribute('aria-expanded', 'false');
        const shortcuts = screen.getByRole('navigation', { name: 'Mail registers' });
        expect(
            within(shortcuts)
                .getAllByRole('link')
                .map((link) => link.textContent),
        ).toEqual(['Incoming Mail', 'Outgoing Mail', 'Log Incoming']);
        expect(within(shortcuts).getByRole('link', { name: 'Incoming Mail' })).toHaveAttribute('href', '/mail.incoming.index?mode=basic');
        expect(within(shortcuts).getByRole('link', { name: 'Outgoing Mail' })).toHaveAttribute('href', '/mail.outgoing.index?mode=basic');
        expect(within(shortcuts).getByRole('link', { name: 'Log Incoming' })).toHaveAttribute('href', '/mail.incoming.index?mode=basic&view=new');
        // The shortcuts come after the Quick actions section.
        const section = screen.getByRole('button', { name: 'Quick actions' }).closest('section')!;
        expect(section.compareDocumentPosition(shortcuts) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    });

    it('leaves Log Incoming out for people who cannot record mail, and hides the buttons from other roles', () => {
        state.mail = true;
        state.shortcuts = true;
        const { unmount } = render(<BasicHomePanel q="" />);
        const shortcuts = screen.getByRole('navigation', { name: 'Mail registers' });
        expect(within(shortcuts).queryByRole('link', { name: 'Log Incoming' })).not.toBeInTheDocument();
        unmount();

        state.shortcuts = false;
        render(<BasicHomePanel q="" />);
        expect(screen.queryByRole('navigation', { name: 'Mail registers' })).not.toBeInTheDocument();
    });

    it('formats large counts with thousands separators', () => {
        expect(countLabel(44152, 'unassigned')).toBe('44,152 unassigned');
        expect(countLabel(0, 'unassigned')).toBeNull();
        expect(countLabel(undefined, 'unassigned')).toBeNull();
    });
});
