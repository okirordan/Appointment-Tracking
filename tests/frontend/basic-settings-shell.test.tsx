import BasicSettingsShell from '@/pages/mail/basic-settings-shell';
import { fireEvent, render, screen } from '@testing-library/react';
import type { AnchorHTMLAttributes } from 'react';
import { expect, it, vi } from 'vitest';

vi.mock('@/components/ats/flash-bridge', () => ({ default: () => null }));
vi.mock('@/components/ats/impersonation-banner', () => ({ default: () => null }));
vi.mock('@/components/ats/theme-selector', () => ({ default: () => null }));
vi.mock('@/pages/mail/mode-experience', () => ({ default: () => null }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: (props: AnchorHTMLAttributes<HTMLAnchorElement>) => <a {...props} />,
    usePage: () => ({
        url: '/notification-settings?mode=basic',
        props: {
            mailMode: 'basic',
            canSwitchMailMode: true,
            modePreferences: null,
            auth: { user: { full_name: 'Secretary Example', initials: 'SE', title: 'Secretary' } },
        },
    }),
    router: { post: vi.fn(), on: () => () => undefined },
}));

it('renders Settings inside the existing Basic header, navigation, and profile menu', () => {
    vi.stubGlobal('route', (name: string, params?: Record<string, string>) => `/${name}${params?.mode ? `?mode=${params.mode}` : ''}`);
    const { container } = render(
        <BasicSettingsShell title="Notification settings">
            <h1>Settings</h1>
        </BasicSettingsShell>,
    );
    expect(container.querySelector('.mail-basic')).toBeInTheDocument();
    expect(screen.getByRole('navigation', { name: 'Main navigation' })).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Mails' }));
    expect(screen.getByRole('menuitem', { name: 'Incoming Mail' })).toHaveAttribute('href', '/mail.incoming.index?mode=basic');
    expect(screen.getByRole('heading', { name: 'Settings' })).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Account menu for Secretary Example' }));
    expect(screen.getByRole('link', { name: 'Profile & settings' })).toHaveAttribute('href', '/notifications.settings?mode=basic');
    vi.unstubAllGlobals();
});

it('shows the one-time temporary password for copying after an admin reset', async () => {
    vi.stubGlobal('route', (name: string) => `/${name}`);
    const { pushCredential } = await import('@/lib/credential');
    const { act } = await import('@testing-library/react');
    render(
        <BasicSettingsShell title="User management">
            <h1>Users</h1>
        </BasicSettingsShell>,
    );

    act(() => pushCredential({ name: 'Jane Officer', username: 'jane', password: 'Temp#12345', context: 'reset' }));

    expect(screen.getByText('Password reset')).toBeInTheDocument();
    expect(screen.getByDisplayValue('Temp#12345')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /Copy password/ })).toBeInTheDocument();
    vi.unstubAllGlobals();
});
