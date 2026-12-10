import { fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import TypeSpecimen from '@/components/ats/type-specimen';
import OfficerDashboard from '@/pages/dashboards/officer';

vi.stubGlobal('route', (name: string, id?: number) => `/${name}${id ? `/${id}` : ''}`);

vi.mock('@inertiajs/react', () => ({
    Link: ({ children, ...props }: React.AnchorHTMLAttributes<HTMLAnchorElement>) => <a {...props}>{children}</a>,
    router: { get: vi.fn(), post: vi.fn() },
    usePage: () => ({ props: { auth: { user: { full_name: 'Test Officer', role_label: 'Officer', department: null } } } }),
}));

vi.mock('@/pages/mail/basic-settings-shell', () => ({
    default: ({ children }: { children: React.ReactNode }) => <main>{children}</main>,
}));

const row = (id: number, state: 'active' | 'overdue' | 'completed', title: string) => ({
    id,
    reference: `ATS-${String(id).padStart(4, '0')}`,
    title,
    assigned_to_name: 'Test Officer',
    department_name: null,
    priority: 'Normal',
    priority_class: '',
    status: state,
    status_class: '',
    progress: 40,
    progress_class: '',
    due_label: '14/12/2026',
    overdue: state === 'overdue',
    days_overdue_label: null,
    updated_at: '',
    state,
});

describe('officer dashboard board', () => {
    const assignments = [row(1, 'active', 'Budget review'), row(2, 'overdue', 'School census'), row(3, 'completed', 'Staff audit')];

    it('shows each KPI as a share of everything assigned', () => {
        render(<OfficerDashboard stats={{ total: 4, completed: 1, overdue: 1, active: 3 }} upcoming={[]} assignments={assignments} />);

        expect(screen.getByRole('progressbar', { name: /Active: 75%/ })).toHaveAttribute('aria-valuenow', '75');
        expect(screen.getByRole('progressbar', { name: /Completed: 25%/ })).toHaveAttribute('aria-valuenow', '25');
    });

    it('filters the assignments table with the tabs', () => {
        render(<OfficerDashboard stats={{ total: 3, completed: 1, overdue: 1, active: 2 }} upcoming={[]} assignments={assignments} />);
        const panel = screen.getByRole('tabpanel');

        expect(within(panel).getAllByRole('row')).toHaveLength(4);
        fireEvent.click(screen.getByRole('tab', { name: /Overdue/ }));

        expect(screen.getByRole('tab', { name: /Overdue/ })).toHaveAttribute('aria-selected', 'true');
        expect(within(panel).getByText('School census')).toBeInTheDocument();
        expect(within(panel).queryByText('Budget review')).not.toBeInTheDocument();
    });

    it('lists upcoming deadlines beside the table', () => {
        render(
            <OfficerDashboard
                stats={{ total: 1, completed: 0, overdue: 0, active: 1 }}
                upcoming={[row(9, 'active', 'Term report')]}
                assignments={[]}
            />,
        );

        const deadlines = screen.getByRole('complementary', { name: 'Upcoming deadlines' });
        expect(within(deadlines).getByText('Term report')).toBeInTheDocument();
        expect(within(deadlines).getByRole('link', { name: 'Update ATS-0009' })).toBeInTheDocument();
    });
});

describe('type specimen', () => {
    it('names the three typefaces and their roles', () => {
        render(<TypeSpecimen systemTitle="ATS" />);

        expect(screen.getByText('Mulish 700–800')).toBeInTheDocument();
        expect(screen.getByText('Instrument Sans')).toBeInTheDocument();
        expect(screen.getByText('Source Code Pro')).toBeInTheDocument();
    });
});
