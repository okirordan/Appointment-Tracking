import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import InterfaceSwitcher from '@/components/ats/interface-switcher';

const { router, page } = vi.hoisted(() => ({
    router: { post: vi.fn() },
    page: { props: { auth: { user: { interfaces: [] as unknown[] } } } },
}));

vi.stubGlobal('route', (name: string) => `/${name}`);

vi.mock('@inertiajs/react', () => ({
    router,
    usePage: () => page,
}));

describe('interface switcher', () => {
    beforeEach(() => router.post.mockClear());

    it('renders nothing for single-interface users', () => {
        page.props.auth.user.interfaces = [];
        const { container } = render(<InterfaceSwitcher />);

        expect(container).toBeEmptyDOMElement();
    });

    it('lists every interface, marks the current one, and switches in one click', () => {
        page.props.auth.user.interfaces = [
            { key: 'officer', label: 'Officer Workspace', href: '/my/dashboard', current: true },
            { key: 'administration', label: 'System Admin Dashboard', href: '/admin/dashboard', current: false },
        ];
        render(<InterfaceSwitcher />);

        expect(screen.getByRole('group', { name: 'Switch interface' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /Officer Workspace/ })).toHaveAttribute('aria-current', 'true');
        const admin = screen.getByRole('button', { name: /System Admin Dashboard/ });
        expect(admin).not.toHaveAttribute('aria-current');

        fireEvent.click(admin);

        expect(router.post).toHaveBeenCalledWith('/work-mode.update', { mode: 'administration' });
    });
});

describe('interface switcher short labels', () => {
    it('shows Officer / Sys Admin while keeping the full names for assistive technology', () => {
        page.props.auth.user.interfaces = [
            { key: 'officer', label: 'Officer Workspace', href: '/my/dashboard', current: false },
            { key: 'administration', label: 'System Admin Dashboard', href: '/admin/dashboard', current: true },
        ];
        render(<InterfaceSwitcher short />);

        expect(screen.getByText('Officer')).toBeInTheDocument();
        expect(screen.getByText('Sys Admin')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'System Admin Dashboard' })).toHaveAttribute('aria-current', 'true');
    });
});
