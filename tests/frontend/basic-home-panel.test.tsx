import BasicHomePanel, { countLabel, greetingFor } from '@/pages/mail/basic-home-panel';
import { fireEvent, render, screen, within } from '@testing-library/react';
import type { AnchorHTMLAttributes } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const state = vi.hoisted(() => ({ mail: true }));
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
            basicFeatures: { mail: state.mail, ememo: true },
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
    vi.stubGlobal('route', (name: string, params?: unknown) => (params === undefined ? `/${name}` : `/${name}/${String(params)}`));
    get.mockReset();
    window.localStorage.clear();
    // Most checks need the quick actions open; the collapse test resets this.
    window.localStorage.setItem('ats.basic.home.quick-actions', 'open');
});

describe('Basic home page', () => {
    it('greets the person by first name for the time of day', () => {
        state.mail = true;
        render(<BasicHomePanel q="" />);
        expect(screen.getByText(new RegExp(`^${greetingFor(new Date())}, Amina\\.$`))).toBeInTheDocument();
        expect(screen.getByText('Here’s what needs your attention today.')).toBeInTheDocument();
        expect(greetingFor(new Date(2026, 0, 1, 9))).toBe('Good morning');
        expect(greetingFor(new Date(2026, 0, 1, 14))).toBe('Good afternoon');
        expect(greetingFor(new Date(2026, 0, 1, 19))).toBe('Good evening');
    });

    it('offers mail features and eMemo to people with mail access', () => {
        state.mail = true;
        render(<BasicHomePanel q="" canManageRegister />);
        expect(screen.getByRole('link', { name: /Incoming mail/ })).toHaveAttribute('href', '/mail.incoming.index?mode=basic');
        expect(screen.getByRole('link', { name: /Outgoing mail/ })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: /Log incoming mail/ })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: /Create memo/ })).toHaveAttribute('href', '/ememo.create?mode=basic');
        expect(screen.getByRole('link', { name: /Memo dashboard/ })).toHaveAttribute('href', '/ememo.dashboard?mode=basic');
        expect(screen.getByRole('link', { name: /Memo inbox/ })).toHaveAttribute('href', '/ememo.inbox?mode=basic');
        expect(screen.getByRole('combobox', { name: 'What to search' })).toHaveDisplayValue('Mail & records');
        expect(screen.getByPlaceholderText('Search by reference no., subject, sender or officer')).toBeInTheDocument();
    });

    it('shows the same page without mail features to people without mail access', () => {
        state.mail = false;
        render(<BasicHomePanel q="budget" results={results} />);
        expect(screen.queryByRole('link', { name: /Incoming mail/ })).not.toBeInTheDocument();
        expect(screen.queryByRole('link', { name: /Outgoing mail/ })).not.toBeInTheDocument();
        expect(screen.queryByText('Mail awaiting my action')).not.toBeInTheDocument();
        expect(screen.getByRole('link', { name: /My assignments/ })).toHaveAttribute('href', '/tasks.index');
        expect(screen.getByRole('link', { name: /Create memo/ })).toBeInTheDocument();
        expect(screen.getByRole('option', { name: 'Records' })).toBeInTheDocument();
        expect(screen.getByPlaceholderText('Search by officer, task or department')).toBeInTheDocument();
        // Mail is not offered as a search category.
        const categories = screen.getByRole('navigation', { name: 'Search categories' });
        expect(categories).not.toHaveTextContent(/\bmail\b/);
        expect(screen.getByRole('link', { name: /Prepare budget/ })).toBeInTheDocument();
    });

    it('searches memos on the memo dashboard and records on the home page', () => {
        state.mail = false;
        render(<BasicHomePanel q="" />);
        const input = screen.getByRole('searchbox');
        fireEvent.change(input, { target: { value: 'circular' } });
        fireEvent.click(screen.getByRole('button', { name: 'Search' }));
        expect(get).toHaveBeenLastCalledWith(expect.stringMatching(/^\/home\?.*q=circular/));

        fireEvent.change(screen.getByRole('combobox', { name: 'What to search' }), { target: { value: 'memos' } });
        expect(screen.getByLabelText('Search memos')).toBe(input);
        fireEvent.click(screen.getByRole('button', { name: 'Search' }));
        expect(get).toHaveBeenLastCalledWith(expect.stringMatching(/^\/ememo\.dashboard\?.*q=circular/));
    });

    it('shows counts on the quick actions once loaded, without the At a glance cards', () => {
        state.mail = true;
        render(
            <BasicHomePanel
                q=""
                summary={{
                    mail: { incoming_today: 18, assigned_to_you: 12, outgoing_queue: 8, awaiting_assignment: 3 },
                    assignments: { active: 5, overdue: 1, due_this_week: 2 },
                }}
            />,
        );
        expect(screen.queryByRole('region', { name: 'At a glance' })).not.toBeInTheDocument();
        expect(screen.queryByText('Mail awaiting my action')).not.toBeInTheDocument();
        const mailPanel = screen.getByRole('article', { name: 'Mail' });
        expect(within(mailPanel).getByRole('link', { name: /Incoming mail/ })).toHaveTextContent('3 unassigned');
        expect(within(mailPanel).getByRole('link', { name: /Outgoing mail/ })).toHaveTextContent('8 in queue');
        // eMemo has no data yet: no invented figures.
        expect(screen.getByRole('article', { name: 'eMemo' })).not.toHaveTextContent(/\d/);
        // The recent items list is no longer shown on the home page.
        expect(screen.queryByRole('region', { name: /Recent/ })).not.toBeInTheDocument();
    });

    it('leaves counts off the quick actions until the deferred figures arrive', () => {
        state.mail = false;
        render(<BasicHomePanel q="" />);
        expect(screen.getByRole('link', { name: /My assignments/ })).not.toHaveTextContent(/\d/);
    });

    it('starts with Quick actions collapsed and remembers when they are opened', () => {
        state.mail = true;
        window.localStorage.clear();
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

    it('formats large counts with thousands separators', () => {
        expect(countLabel(44152, 'unassigned')).toBe('44,152 unassigned');
        expect(countLabel(0, 'unassigned')).toBeNull();
        expect(countLabel(undefined, 'unassigned')).toBeNull();
    });
});
