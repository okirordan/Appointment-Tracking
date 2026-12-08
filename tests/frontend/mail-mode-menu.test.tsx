import MailModeMenu from '@/components/ats/mail-mode-menu';
import BasicProfileMenu from '@/pages/mail/basic-profile-menu';
import type { ModePreferences } from '@/pages/mail/mode-preferences-api';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import type { AnchorHTMLAttributes } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const preferences: ModePreferences = {
    user_id: 7,
    active_mode: 'basic',
    default_mode: 'basic',
    prompt: null,
    basic_tried: true,
    tips_enabled: true,
    tips_dismissed: false,
    login_sequence: 2,
    tip_eligible: false,
};

const state = vi.hoisted(() => ({
    page: { url: '/incoming-mail?mode=basic', props: {} as Record<string, unknown> },
    visit: vi.fn(),
    post: vi.fn(),
}));
const toasts = vi.hoisted(() => ({ push: vi.fn() }));

vi.mock('@inertiajs/react', () => ({
    usePage: () => state.page,
    Link: (props: AnchorHTMLAttributes<HTMLAnchorElement>) => <a {...props} />,
    router: { visit: state.visit, post: state.post },
}));
vi.mock('@/lib/toast', () => ({ pushToast: toasts.push }));
vi.mock('@/components/ats/theme-selector', () => ({ default: () => null }));

const reply = (data: unknown) => ({ ok: true, headers: new Headers({ 'Content-Type': 'application/json' }), json: async () => data });

beforeEach(() => {
    state.page = {
        url: '/incoming-mail?mode=basic',
        props: {
            canSwitchMailMode: true,
            mailMode: 'basic',
            modePreferences: { ...preferences },
            auth: { user: { full_name: 'Secretary Example', initials: 'SE', role_label: 'Secretary', interfaces: [] } },
        },
    };
    state.visit.mockReset();
    toasts.push.mockReset();
    vi.stubGlobal('route', (name: string) => `/${name.replace('.', '/')}`);
    vi.stubGlobal('fetch', vi.fn());
});
afterEach(() => vi.unstubAllGlobals());

/** The section starts collapsed: open it from its heading. */
const openModes = () => fireEvent.click(screen.getByRole('button', { name: /^Mail mode/ }));

describe('Mail mode in the profile menu', () => {
    it('starts collapsed, showing only the current mode, and opens and closes from its heading', () => {
        render(<MailModeMenu />);
        const toggle = screen.getByRole('button', { name: /^Mail mode/ });
        expect(toggle).toHaveAttribute('aria-expanded', 'false');
        expect(toggle).toHaveTextContent('Mail modeBasic');
        expect(screen.queryByRole('button', { name: /^Full/ })).not.toBeInTheDocument();

        fireEvent.click(toggle);
        expect(toggle).toHaveAttribute('aria-expanded', 'true');
        expect(screen.getByRole('button', { name: /^Full/ })).toBeInTheDocument();

        fireEvent.click(toggle);
        expect(toggle).toHaveAttribute('aria-expanded', 'false');
        expect(screen.queryByRole('button', { name: /^Full/ })).not.toBeInTheDocument();
    });

    it('shows both modes under a Mail mode label with the active one checked', () => {
        render(<MailModeMenu />);
        openModes();
        const group = screen.getByRole('group', { name: 'Mail mode' });
        const basic = within(group).getByRole('button', { name: /^Basic/ });
        const full = within(group).getByRole('button', { name: /^Full/ });
        expect(basic).toHaveAttribute('aria-pressed', 'true');
        expect(basic).toHaveClass('is-active');
        expect(basic.querySelector('.mail-mode-option-check')).not.toBeNull();
        expect(full).toHaveAttribute('aria-pressed', 'false');
        expect(full.querySelector('.mail-mode-option-check')).toBeNull();
    });

    it('is hidden for people who cannot switch modes', () => {
        state.page.props.canSwitchMailMode = false;
        const { container } = render(<MailModeMenu />);
        expect(container).toBeEmptyDOMElement();
    });

    it('saves the choice on the profile, opens the matching dashboard and confirms with a toast', async () => {
        vi.mocked(fetch).mockResolvedValue(
            reply({
                preferences: { ...preferences, active_mode: 'full', default_mode: 'full' },
                redirect: '/secretary-office/dashboard?mode=full',
            }) as Response,
        );
        const onSwitch = vi.fn();
        render(<MailModeMenu onSwitch={onSwitch} />);
        openModes();
        fireEvent.click(screen.getByRole('button', { name: /^Full/ }));

        await waitFor(() => expect(state.visit).toHaveBeenCalledOnce());
        const [url, init] = vi.mocked(fetch).mock.calls[0];
        expect(url).toBe('/mode-preferences/switch');
        expect(init?.method).toBe('POST');
        expect(JSON.parse(init!.body as string)).toEqual({ mode: 'full' });

        // An Inertia visit, not a full page reload.
        const [target, options] = state.visit.mock.calls[0];
        expect(target).toBe('/secretary-office/dashboard?mode=full');
        expect(onSwitch).toHaveBeenCalled();
        (options as { onSuccess: () => void }).onSuccess();
        expect(toasts.push).toHaveBeenCalledWith('success', 'Switched to Full mode');
    });

    it('keeps the current mode and explains when the choice cannot be saved', async () => {
        vi.mocked(fetch).mockResolvedValue({ ok: false, headers: new Headers(), json: async () => ({}) } as Response);
        render(<MailModeMenu />);
        openModes();
        fireEvent.click(screen.getByRole('button', { name: /^Full/ }));
        await waitFor(() => expect(toasts.push).toHaveBeenCalledWith('error', expect.stringContaining('could not be saved')));
        expect(state.visit).not.toHaveBeenCalled();
    });

    it('choosing the active mode just closes the menu', () => {
        const onSwitch = vi.fn();
        render(<MailModeMenu onSwitch={onSwitch} />);
        openModes();
        fireEvent.click(screen.getByRole('button', { name: /^Basic/ }));
        expect(onSwitch).toHaveBeenCalledOnce();
        expect(fetch).not.toHaveBeenCalled();
        expect(state.visit).not.toHaveBeenCalled();
    });

    it('switches for this session only while someone else operates the account', async () => {
        state.page.props.modePreferences = null;
        render(<MailModeMenu />);
        openModes();
        fireEvent.click(screen.getByRole('button', { name: /^Full/ }));
        await waitFor(() => expect(state.visit).toHaveBeenCalledOnce());
        expect(fetch).not.toHaveBeenCalled();
        expect(state.visit.mock.calls[0][0]).toBe('/incoming-mail?mode=full');
    });

    it('sits in the Basic profile menu above the account links and sign out', () => {
        render(<BasicProfileMenu />);
        fireEvent.click(screen.getByRole('button', { name: 'Account menu for Secretary Example' }));
        const group = screen.getByRole('group', { name: 'Mail mode' });
        const signOut = screen.getByRole('button', { name: 'Sign out' });
        expect(group.compareDocumentPosition(signOut) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
        // Native buttons: reachable with Tab and activated with Enter or Space.
        within(group)
            .getAllByRole('button')
            .forEach((button) => expect(button.tagName).toBe('BUTTON'));
    });
});
