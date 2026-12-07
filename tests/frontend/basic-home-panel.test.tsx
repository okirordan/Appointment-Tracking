import BasicHomePanel from '@/pages/mail/basic-home-panel';
import { fireEvent, render, screen } from '@testing-library/react';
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
        props: { mailMode: 'basic', basicFeatures: { mail: state.mail, ememo: true } },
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
});

describe('Basic home page', () => {
    it('offers mail features and eMemo to people with mail access', () => {
        state.mail = true;
        render(<BasicHomePanel q="" canManageRegister />);
        expect(screen.getByRole('link', { name: 'View incoming mail' })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'View outgoing mail' })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: '+ Log incoming mail' })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: /Create memo/ })).toHaveAttribute('href', '/ememo.create?mode=basic');
        expect(screen.getByRole('link', { name: /Memo dashboard/ })).toHaveAttribute('href', '/ememo.dashboard?mode=basic');
        expect(screen.getByRole('radio', { name: 'Mail & records' })).toHaveAttribute('aria-checked', 'true');
        expect(screen.getByPlaceholderText('Search mail, correspondence, officers or tasks')).toBeInTheDocument();
    });

    it('shows the same page without mail features to people without mail access', () => {
        state.mail = false;
        render(<BasicHomePanel q="budget" results={results} />);
        expect(screen.queryByRole('link', { name: 'View incoming mail' })).not.toBeInTheDocument();
        expect(screen.queryByRole('link', { name: 'View outgoing mail' })).not.toBeInTheDocument();
        expect(screen.getByRole('link', { name: /My assignments/ })).toHaveAttribute('href', '/tasks.index');
        expect(screen.getByRole('link', { name: /Create memo/ })).toBeInTheDocument();
        expect(screen.getByRole('radio', { name: 'Records' })).toBeInTheDocument();
        expect(screen.getByPlaceholderText('Search officers, tasks or departments')).toBeInTheDocument();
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

        fireEvent.click(screen.getByRole('radio', { name: 'Memos' }));
        expect(screen.getByLabelText('Search memos')).toBe(input);
        fireEvent.click(screen.getByRole('button', { name: 'Search' }));
        expect(get).toHaveBeenLastCalledWith(expect.stringMatching(/^\/ememo\.dashboard\?.*q=circular/));
    });
});
