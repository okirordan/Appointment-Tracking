import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import WorkspaceShell from '@/components/ats/workspace-shell';

const { page } = vi.hoisted(() => ({
    page: { props: { mailMode: 'basic', nav: [] as Array<{ key: string }> } },
}));

vi.mock('@inertiajs/react', () => ({
    usePage: () => page,
}));

vi.mock('@/components/ats/app-shell', () => ({
    default: ({ children }: { children: React.ReactNode }) => <main data-testid="full-shell">{children}</main>,
}));

vi.mock('@/pages/mail/basic-settings-shell', () => ({
    default: ({ active, children }: { active?: string; children: React.ReactNode }) => (
        <main data-testid="basic-shell" data-active={active}>
            {children}
        </main>
    ),
}));

describe('workspace shell', () => {
    it('uses the Basic layout for Officer Workspace users in Basic mode', () => {
        page.props = { mailMode: 'basic', nav: [{ key: 'officer' }, { key: 'tasks' }] };
        render(
            <WorkspaceShell title="My Tasks" active="tasks">
                <p>content</p>
            </WorkspaceShell>,
        );

        expect(screen.getByTestId('basic-shell')).toHaveAttribute('data-active', 'tasks');
        expect(screen.getByText('content').closest('.workspace-basic')).toBeInTheDocument();
    });

    it('keeps the Full sidebar layout for roles without a personal dashboard', () => {
        page.props = { mailMode: 'basic', nav: [{ key: 'tasks' }, { key: 'mail' }] };
        render(<WorkspaceShell title="All Assignments">content</WorkspaceShell>);

        expect(screen.getByTestId('full-shell')).toBeInTheDocument();
        expect(screen.queryByTestId('basic-shell')).not.toBeInTheDocument();
    });

    it('keeps the Full layout when Full mode is chosen', () => {
        page.props = { mailMode: 'full', nav: [{ key: 'officer' }] };
        render(<WorkspaceShell title="My Tasks">content</WorkspaceShell>);

        expect(screen.getByTestId('full-shell')).toBeInTheDocument();
    });
});
