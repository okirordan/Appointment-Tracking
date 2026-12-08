import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import { StatCard } from '@/components/ats/stat-card';
import { formatCount } from '@/lib/format-count';

vi.mock('@inertiajs/react', () => ({
    Link: ({ children, ...props }: React.AnchorHTMLAttributes<HTMLAnchorElement>) => <a {...props}>{children}</a>,
}));

describe('KPI counters', () => {
    it('zero-pads whole counts to three digits and leaves other values alone', () => {
        expect(formatCount(6)).toBe('006');
        expect(formatCount(67)).toBe('067');
        expect(formatCount(355)).toBe('355');
        expect(formatCount(1204)).toBe('1204');
        expect(formatCount('100%')).toBe('100%');
        expect(formatCount(2.5)).toBe(2.5);
    });

    it('shows the padded figure while screen readers hear the plain number', () => {
        render(<StatCard label="Overdue" value={6} warn />);

        expect(screen.getByText('006')).toHaveAttribute('aria-hidden', 'true');
        expect(screen.getByText('6')).toHaveClass('sr-only');
        expect(screen.getByText('006').closest('.stat-value')).toHaveClass('warn');
    });
});
