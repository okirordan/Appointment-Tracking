import HeroIllustration, { type HeroIllustrationName } from '@/components/ats/hero-illustrations';
import PageHero from '@/components/ats/page-hero';
import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

const NAMES: HeroIllustrationName[] = ['office-exchange', 'envelope-checklist', 'org-tree', 'filing-tray', 'mail-routes'];

describe('PageHero', () => {
    it('renders the title, kicker, subtitle, stats and actions over the illustration', () => {
        const { container } = render(
            <PageHero
                illustration="office-exchange"
                kicker="Current office attachment"
                title="Jane Doe"
                subtitle="Office of the PS"
                actions={<button type="button">New assignment</button>}
            >
                <p>3 overdue</p>
            </PageHero>,
        );
        expect(screen.getByRole('heading', { level: 1, name: 'Jane Doe' })).toBeInTheDocument();
        expect(screen.getByText('Current office attachment')).toHaveClass('page-hero-kicker');
        expect(screen.getByText('Office of the PS')).toHaveClass('page-hero-sub');
        expect(screen.getByText('3 overdue')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'New assignment' }).closest('.page-hero-actions')).not.toBeNull();
        const art = container.querySelector('svg.page-hero-art')!;
        expect(art).toHaveAttribute('data-illustration', 'office-exchange');
    });

    it('marks the illustration as decoration', () => {
        const { container } = render(<PageHero illustration="org-tree" title="Admin Dashboard" />);
        const art = container.querySelector('svg.hero-art')!;
        expect(art).toHaveAttribute('aria-hidden', 'true');
        expect(art).toHaveAttribute('focusable', 'false');
        expect(screen.queryByRole('img')).not.toBeInTheDocument();
        // No empty wrappers when the optional parts are left out.
        expect(container.querySelector('.page-hero-kicker, .page-hero-sub, .page-hero-actions')).toBeNull();
    });

    it.each(NAMES)('draws %s in the shared style: one canvas, the dashed route, theme-class strokes only', (name) => {
        const { container } = render(<HeroIllustration name={name} />);
        const svg = container.querySelector('svg')!;
        expect(svg).toHaveAttribute('viewBox', '0 0 240 140');
        expect(svg.querySelector('path.d[d^="M8 112.5"]')).not.toBeNull();
        // Colours come from CSS classes tied to the theme tokens, never inline.
        for (const shape of svg.querySelectorAll('path, rect, circle')) {
            expect(shape.getAttribute('fill')).toBeNull();
            expect(shape.getAttribute('stroke')).toBeNull();
            expect(shape.getAttribute('class')).toMatch(/\b(l|d|p|a)\b/);
        }
        // Small enough to inline on every dashboard.
        expect(svg.outerHTML.length).toBeLessThan(4000);
    });
});
