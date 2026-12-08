import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import AppShell from '@/components/ats/app-shell';

const { page } = vi.hoisted(() => ({
    page: { props: { mailMode: 'basic' as string } },
}));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    usePage: () => page,
}));

vi.mock('@/pages/mail/basic-settings-shell', () => ({
    default: ({ title, children }: { title: string; children: React.ReactNode }) => (
        <main data-testid="basic-shell" data-title={title}>
            {children}
        </main>
    ),
}));
vi.mock('@/components/ats/sidebar', () => ({ default: () => <aside data-testid="sidebar" /> }));
vi.mock('@/components/ats/topbar', () => ({ default: () => <header data-testid="full-topbar" /> }));
vi.mock('@/components/ats/flash-bridge', () => ({ default: () => null }));
vi.mock('@/components/ats/temp-credential-modal', () => ({ default: () => null }));
vi.mock('@/components/ats/impersonation-banner', () => ({ default: () => null }));
vi.mock('@/pages/mail/mode-experience', () => ({ default: () => null }));

describe('AppShell layout', () => {
    it('renders every role page in the Basic layout in Basic mode', () => {
        page.props = { mailMode: 'basic' };
        render(
            <AppShell title="Admin Dashboard" appearance="flat">
                <p>content</p>
            </AppShell>,
        );

        expect(screen.getByTestId('basic-shell')).toHaveAttribute('data-title', 'Admin Dashboard');
        expect(screen.getByText('content').closest('.workspace-basic')).toBeInTheDocument();
        expect(screen.queryByTestId('sidebar')).not.toBeInTheDocument();
    });

    it('keeps the sidebar layout in Full mode', () => {
        page.props = { mailMode: 'full' };
        render(<AppShell title="Admin Dashboard">content</AppShell>);

        expect(screen.getByTestId('sidebar')).toBeInTheDocument();
        expect(screen.getByTestId('full-topbar')).toBeInTheDocument();
        expect(screen.queryByTestId('basic-shell')).not.toBeInTheDocument();
    });
});
