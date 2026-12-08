import BasicSiteHeader from '@/pages/mail/basic-site-header';
import { act, fireEvent, render, screen } from '@testing-library/react';
import type { AnchorHTMLAttributes } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const state = vi.hoisted(() => ({
    mailMode: 'basic',
    canSwitchMailMode: true,
    mail: true,
    nav: [] as Array<{ key: string; label: string; icon: string; href: string; active: boolean }>,
    user: null as null | { can_switch_work_mode: boolean; work_mode: string },
}));

vi.mock('@/components/ats/theme-selector', () => ({ default: () => null }));
vi.mock('@/pages/mail/basic-profile-menu', () => ({ default: () => null }));
vi.mock('@inertiajs/react', () => ({
    Link: ({ children, ...props }: AnchorHTMLAttributes<HTMLAnchorElement>) => <a {...props}>{children}</a>,
    usePage: () => ({
        url: '/incoming-mail?mode=basic',
        props: {
            mailMode: state.mailMode,
            canSwitchMailMode: state.canSwitchMailMode,
            modePreferences: null,
            basicFeatures: { mail: state.mail, ememo: true },
            nav: state.nav,
            auth: { user: state.user },
        },
    }),
    router: { post: vi.fn(), on: () => () => undefined },
}));

function stubMedia(matching: string[]) {
    vi.stubGlobal(
        'matchMedia',
        (query: string) =>
            ({
                matches: matching.includes(query),
                media: query,
                addEventListener: () => undefined,
                removeEventListener: () => undefined,
            }) as unknown as MediaQueryList,
    );
}

beforeEach(() => {
    vi.stubGlobal('route', (name: string) => `/${name}`);
    state.mailMode = 'basic';
    state.canSwitchMailMode = true;
    state.mail = true;
    state.nav = [];
    state.user = null;
});
afterEach(() => vi.unstubAllGlobals());

describe('Basic mode navigation', () => {
    it('groups the items into Mails, Mail Mode and eMemo menus that open on click', () => {
        stubMedia([]);
        render(<BasicSiteHeader active="incoming" />);

        expect(screen.getByRole('link', { name: 'Home' })).toBeInTheDocument();
        const mails = screen.getByRole('button', { name: 'Mails' });
        expect(mails).toHaveAttribute('aria-haspopup', 'menu');
        expect(mails).toHaveAttribute('aria-expanded', 'false');
        // Parent highlighted because Incoming Mail sits under it.
        expect(mails).toHaveClass('is-active');

        fireEvent.click(mails);
        expect(mails).toHaveAttribute('aria-expanded', 'true');
        expect(screen.getByRole('menuitem', { name: 'Incoming Mail' })).toHaveAttribute('aria-current', 'page');
        expect(screen.getByRole('menuitem', { name: 'Outgoing Mail' })).toHaveAttribute('href', '/mail.outgoing.index?mode=basic');

        // Opening another menu closes the first.
        fireEvent.click(screen.getByRole('button', { name: 'eMemo' }));
        expect(mails).toHaveAttribute('aria-expanded', 'false');
        expect(screen.getByRole('menuitem', { name: 'Create Memo' })).toHaveAttribute('href', '/ememo.create?mode=basic');
        expect(screen.getByRole('menuitem', { name: 'Memo Dashboard' })).toHaveAttribute('href', '/ememo.dashboard?mode=basic');
        expect(screen.getAllByRole('menuitem').map((item) => item.textContent)).toEqual(['Create Memo', 'Memo Dashboard']);
    });

    it('marks the active mail mode', () => {
        stubMedia([]);
        render(<BasicSiteHeader active="home" />);
        fireEvent.click(screen.getByRole('button', { name: 'Mail Mode' }));
        const basic = screen.getByRole('menuitemradio', { name: /Basic/ });
        const full = screen.getByRole('menuitemradio', { name: /Full/ });
        expect(basic).toHaveAttribute('aria-checked', 'true');
        expect(full).toHaveAttribute('aria-checked', 'false');
        expect(basic.getAttribute('href')).toContain('mode=basic');
        expect(full.getAttribute('href')).toContain('mode=full');
    });

    it('supports keyboard opening, arrow navigation and Esc', () => {
        stubMedia([]);
        render(<BasicSiteHeader active="incoming" />);
        const mails = screen.getByRole('button', { name: 'Mails' });

        // Enter/Space activation arrives as a click with detail 0.
        fireEvent.click(mails, { detail: 0 });
        expect(screen.getByRole('menuitem', { name: 'Incoming Mail' })).toHaveFocus();
        fireEvent.keyDown(screen.getByRole('menu'), { key: 'ArrowDown' });
        expect(screen.getByRole('menuitem', { name: 'Outgoing Mail' })).toHaveFocus();
        fireEvent.keyDown(screen.getByRole('menu'), { key: 'ArrowDown' });
        expect(screen.getByRole('menuitem', { name: 'Incoming Mail' })).toHaveFocus();
        fireEvent.keyDown(screen.getByRole('menu'), { key: 'End' });
        expect(screen.getByRole('menuitem', { name: 'Outgoing Mail' })).toHaveFocus();
        fireEvent.keyDown(screen.getByRole('menu'), { key: 'Escape' });
        expect(mails).toHaveAttribute('aria-expanded', 'false');
        expect(mails).toHaveFocus();

        fireEvent.keyDown(mails, { key: 'ArrowUp' });
        expect(screen.getByRole('menuitem', { name: 'Outgoing Mail' })).toHaveFocus();
    });

    it('closes when clicking outside or pressing Esc anywhere', () => {
        stubMedia([]);
        render(<BasicSiteHeader active="incoming" />);
        const ememo = screen.getByRole('button', { name: 'eMemo' });
        fireEvent.click(ememo);
        fireEvent.pointerDown(document.body);
        expect(ememo).toHaveAttribute('aria-expanded', 'false');

        fireEvent.click(ememo);
        fireEvent.keyDown(document, { key: 'Escape' });
        expect(ememo).toHaveAttribute('aria-expanded', 'false');
    });

    it('opens on hover with a mouse, and a click after hovering keeps it open', () => {
        vi.useFakeTimers();
        stubMedia(['(hover: hover) and (pointer: fine)']);
        render(<BasicSiteHeader active="home" />);
        const mails = screen.getByRole('button', { name: 'Mails' });
        const wrapper = mails.parentElement!;

        fireEvent.mouseEnter(wrapper);
        expect(mails).toHaveAttribute('aria-expanded', 'true');
        fireEvent.click(mails);
        expect(mails).toHaveAttribute('aria-expanded', 'true');
        fireEvent.mouseLeave(wrapper);
        act(() => vi.advanceTimersByTime(300));
        // Pinned by the click, so leaving does not close it.
        expect(mails).toHaveAttribute('aria-expanded', 'true');

        fireEvent.click(mails);
        expect(mails).toHaveAttribute('aria-expanded', 'false');
        fireEvent.mouseEnter(wrapper);
        fireEvent.mouseLeave(wrapper);
        act(() => vi.advanceTimersByTime(300));
        expect(mails).toHaveAttribute('aria-expanded', 'false');
        vi.useRealTimers();
    });

    it('puts every dropdown inside the collapsed mobile menu', () => {
        stubMedia(['(max-width: 720px)']);
        render(<BasicSiteHeader active="outgoing" />);
        const toggle = screen.getByRole('button', { name: 'Open navigation menu' });
        expect(screen.queryByRole('navigation', { name: 'Mail navigation' })).not.toBeInTheDocument();

        fireEvent.click(toggle);
        expect(toggle).toHaveAttribute('aria-expanded', 'true');
        expect(screen.getByRole('navigation', { name: 'Mail navigation' })).toBeVisible();
        for (const name of ['Mails', 'Mail Mode', 'eMemo']) {
            expect(screen.getByRole('button', { name })).toBeInTheDocument();
        }
        // Hover is disabled on touch/mobile; tapping opens the menu.
        fireEvent.mouseEnter(screen.getByRole('button', { name: 'Mails' }).parentElement!);
        expect(screen.getByRole('button', { name: 'Mails' })).toHaveAttribute('aria-expanded', 'false');
        fireEvent.click(screen.getByRole('button', { name: 'Mails' }));
        expect(screen.getByRole('menuitem', { name: 'Outgoing Mail' })).toHaveAttribute('aria-current', 'page');

        fireEvent.keyDown(document, { key: 'Escape' });
        fireEvent.keyDown(document, { key: 'Escape' });
        expect(screen.getByRole('button', { name: 'Open navigation menu' })).toHaveAttribute('aria-expanded', 'false');
    });

    it('hides Mail Mode for people who cannot switch modes', () => {
        stubMedia([]);
        state.canSwitchMailMode = false;
        render(<BasicSiteHeader />);
        expect(screen.queryByRole('button', { name: 'Mail Mode' })).not.toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Mails' })).not.toHaveClass('is-active');
    });

    it('hides Mails for people without mail access but keeps eMemo', () => {
        stubMedia([]);
        state.mail = false;
        state.canSwitchMailMode = false;
        render(<BasicSiteHeader active="home" />);
        expect(screen.queryByRole('button', { name: 'Mails' })).not.toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'eMemo' })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Home' })).toHaveAttribute('aria-current', 'page');
    });

    it('offers the role destinations under My Work, leaving Home and mail to their own menus', () => {
        stubMedia([]);
        state.nav = [
            { key: 'search', label: 'Search Mail', icon: 'search', href: '/home', active: false },
            { key: 'mail', label: 'Mails', icon: 'mail', href: '/incoming-mail', active: false },
            { key: 'tasks', label: 'All Assignments', icon: 'clipboard-list', href: '/tasks', active: true },
            { key: 'reports', label: 'Reports', icon: 'bar-chart-3', href: '/reports', active: false },
            { key: 'filed', label: 'Filed Correspondence', icon: 'archive', href: '/filed-mail', active: false },
        ];
        render(<BasicSiteHeader />);

        const work = screen.getByRole('button', { name: 'My Work' });
        expect(work).toHaveClass('is-active');
        fireEvent.click(work);
        expect(screen.getAllByRole('menuitem').map((item) => item.textContent)).toEqual(['All Assignments', 'Reports']);
        expect(screen.getByRole('menuitem', { name: 'All Assignments' })).toHaveAttribute('aria-current', 'page');

        fireEvent.click(screen.getByRole('button', { name: 'Mails' }));
        expect(screen.getByRole('menuitem', { name: 'Filed Correspondence' })).toHaveAttribute('href', '/filed-mail');
    });

    it('labels the menu Administration while a System Administrator works in the admin interface', () => {
        stubMedia([]);
        state.nav = [{ key: 'admin', label: 'Admin Dashboard', icon: 'layout-dashboard', href: '/admin/dashboard', active: false }];
        state.user = { can_switch_work_mode: true, work_mode: 'administration' };
        render(<BasicSiteHeader />);

        expect(screen.getByRole('button', { name: 'Administration' })).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'My Work' })).not.toBeInTheDocument();
    });

    it('shows no My Work menu when the role has nothing beyond Home and mail', () => {
        stubMedia([]);
        render(<BasicSiteHeader />);

        expect(screen.queryByRole('button', { name: 'My Work' })).not.toBeInTheDocument();
    });

    it('shows the full ministry name and system title as the brand', () => {
        stubMedia([]);
        render(<BasicSiteHeader />);

        const brand = screen.getByRole('link', { name: /Ministry of Education and Sports/ });
        expect(brand).toHaveTextContent('Assignment Tracking System');
        expect(brand).not.toHaveTextContent('MoES');
    });
});
