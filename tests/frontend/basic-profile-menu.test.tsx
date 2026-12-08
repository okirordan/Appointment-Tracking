import BasicProfileMenu from '@/pages/mail/basic-profile-menu';
import { fireEvent, render, screen, within } from '@testing-library/react';
import type { AnchorHTMLAttributes } from 'react';
import { beforeEach, expect, it, vi } from 'vitest';

const { post, page } = vi.hoisted(() => ({
    post: vi.fn(),
    page: {
        props: {
            auth: {
                user: {
                    full_name: 'Secretary Example',
                    initials: 'SE',
                    title: 'Secretary',
                    role_label: 'Secretary',
                    department: { name: 'Basic Education' },
                    interfaces: [] as unknown[],
                },
            },
        },
    },
}));
vi.mock('@inertiajs/react', () => ({
    usePage: () => page,
    Link: (props: AnchorHTMLAttributes<HTMLAnchorElement>) => <a {...props} />,
    router: { post },
}));

beforeEach(() => {
    post.mockClear();
    page.props.auth.user.interfaces = [];
    vi.stubGlobal('route', (name: string, params?: Record<string, string>) => `/${name}${params?.mode ? `?mode=${params.mode}` : ''}`);
});

it('provides the Basic Mode avatar, identity, account settings, and logout', () => {
    render(<BasicProfileMenu />);
    const trigger = screen.getByRole('button', { name: 'Account menu for Secretary Example' });
    expect(trigger).toHaveAttribute('aria-expanded', 'false');
    fireEvent.click(trigger);
    expect(trigger).toHaveAttribute('aria-expanded', 'true');
    expect(screen.getByText('Secretary · Basic Education')).toBeInTheDocument();
    // Single-interface users get no role switch.
    expect(screen.queryByText('Switch role')).not.toBeInTheDocument();
    // Dark mode sits in the profile dropdown.
    expect(screen.getByText('Appearance')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /appearance/i })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Profile & settings' })).toHaveAttribute('href', '/notifications.settings?mode=basic');
    expect(screen.getByRole('link', { name: 'Change password' })).toHaveAttribute('href', '/password.change');
    expect(screen.getByRole('link', { name: 'Security & two-factor' })).toHaveAttribute('href', '/security.show');
    fireEvent.click(screen.getByRole('button', { name: 'Sign out' }));
    expect(post).toHaveBeenCalledWith('/logout');
});

it('offers only the roles the user holds, marks the current one, and switches', () => {
    page.props.auth.user.interfaces = [
        { key: 'officer', label: 'Officer Workspace', href: '/my/dashboard', current: true },
        { key: 'administration', label: 'System Admin Dashboard', href: '/admin/dashboard', current: false },
    ];
    render(<BasicProfileMenu />);
    fireEvent.click(screen.getByRole('button', { name: 'Account menu for Secretary Example' }));

    const roles = screen.getByRole('group', { name: 'Switch role' });
    expect(within(roles).getByRole('button', { name: 'Officer workspace' })).toHaveAttribute('aria-pressed', 'true');
    fireEvent.click(within(roles).getByRole('button', { name: 'System admin dashboard' }));

    expect(post).toHaveBeenCalledWith('/work-mode.update', { mode: 'administration' });
});

it('closes when clicking outside the menu', () => {
    render(
        <div>
            <p>Outside</p>
            <BasicProfileMenu />
        </div>,
    );
    const trigger = screen.getByRole('button', { name: 'Account menu for Secretary Example' });
    fireEvent.click(trigger);
    fireEvent.pointerDown(screen.getByText('Outside'));
    expect(trigger).toHaveAttribute('aria-expanded', 'false');
    expect(screen.queryByRole('link', { name: 'Profile & settings' })).not.toBeInTheDocument();
});
