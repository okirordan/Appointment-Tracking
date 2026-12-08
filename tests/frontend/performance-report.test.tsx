import { MyPerformance, StaffPerformanceTable, type PerformanceRow } from '@/components/ats/performance-report';
import { fireEvent, render, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, ...rest }: { href: string; children: ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
}));

const row = (overrides: Partial<PerformanceRow>): PerformanceRow => ({
    id: 1,
    full_name: 'Officer',
    title: null,
    active: true,
    department_id: 1,
    department_name: 'Basic Education',
    division_name: 'No division assigned',
    assigned: 0,
    completed: 0,
    completed_on_time: 0,
    in_progress: 0,
    overdue: 0,
    average_progress: 0,
    on_time_rate: null,
    average_days_to_complete: null,
    ...overrides,
});

const rows = [
    row({ id: 1, full_name: 'Amina', assigned: 2, completed: 2, completed_on_time: 2, on_time_rate: 100 }),
    row({ id: 2, full_name: 'Brian', assigned: 5, completed: 1, overdue: 3, on_time_rate: 0 }),
    row({ id: 3, full_name: 'Carol' }),
];

const names = () =>
    within(screen.getByRole('table'))
        .getAllByRole('row')
        .slice(1)
        .map((tableRow) => within(tableRow).getAllByRole('cell')[0].querySelector('strong')?.textContent);

describe('Staff Performance table', () => {
    it('lists busiest staff first, hides staff with no assignments, and links drill-down and exports', () => {
        render(<StaffPerformanceTable rows={rows} detailHref={(r) => `/officer-performance/${r.id}`} exportHref={(f) => `/export?format=${f}`} />);

        expect(names()).toEqual(['Brian', 'Amina']);
        expect(screen.getByRole('link', { name: 'Assignments of Brian' })).toHaveAttribute('href', '/officer-performance/2');
        expect(screen.getByRole('link', { name: /Excel/ })).toHaveAttribute('href', '/export?format=xlsx');
        expect(screen.getByRole('link', { name: /PDF/ })).toHaveAttribute('href', '/export?format=pdf');

        fireEvent.click(screen.getByLabelText('Show 1 with no assignments'));
        expect(names()).toEqual(['Brian', 'Amina', 'Carol']);
    });

    it('sorts by a column and reverses on a second click', () => {
        render(<StaffPerformanceTable rows={rows} detailHref={() => '#'} exportHref={() => '#'} />);

        fireEvent.click(screen.getByRole('button', { name: 'On-time rate' }));
        expect(names()).toEqual(['Amina', 'Brian']);
        expect(screen.getByRole('columnheader', { name: /On-time rate/ })).toHaveAttribute('aria-sort', 'descending');

        fireEvent.click(screen.getByRole('button', { name: /On-time rate/ }));
        expect(names()).toEqual(['Brian', 'Amina']);
        expect(screen.getByRole('columnheader', { name: /On-time rate/ })).toHaveAttribute('aria-sort', 'ascending');
    });
});

describe('My Performance', () => {
    it('shows the person’s own figures with a link to their assignments', () => {
        render(<MyPerformance me={rows[0]} detailHref="/tasks" />);
        expect(screen.getByRole('heading', { name: 'My Performance' })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: /View my assignments/ })).toHaveAttribute('href', '/tasks');
        expect(screen.getByText('100%')).toBeInTheDocument();
    });

    it('says so when the person has no assignments', () => {
        render(<MyPerformance me={null} detailHref="/tasks" />);
        expect(screen.getByText('You have no assignments yet.')).toBeInTheDocument();
        expect(screen.queryByRole('link')).not.toBeInTheDocument();
    });
});
