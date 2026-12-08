import DashboardImagesCard from '@/components/ats/dashboard-images-card';
import HeroIllustration, { type HeroIllustrationName } from '@/components/ats/hero-illustrations';
import PageHero from '@/components/ats/page-hero';
import { ConfirmProvider } from '@/hooks/use-confirm';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const shared = vi.hoisted(() => ({ pictures: {} as Record<string, string | null> }));
const { post, setData, del } = vi.hoisted(() => ({ post: vi.fn(), setData: vi.fn(), del: vi.fn() }));
vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { branding: { dashboard_images: shared.pictures } } }),
    useForm: () => ({ data: { image: null }, setData, post, processing: false, errors: {}, reset: vi.fn() }),
    router: { delete: del },
}));

beforeEach(() => {
    shared.pictures = {};
    vi.stubGlobal('route', (name: string, key?: string) => `/${name}/${key ?? ''}`);
    del.mockReset();
});

const NAMES: HeroIllustrationName[] = ['office-exchange', 'envelope-checklist', 'org-tree', 'filing-tray', 'mail-routes'];

describe('PageHero', () => {
    it("shows a dashboard's built-in drawing until a picture is uploaded", () => {
        const { container } = render(<PageHero dashboard="officer" title="My Dashboard" />);
        expect(container.querySelector('.page-hero')).not.toHaveClass('has-picture');
        expect(container.querySelector('svg.page-hero-art')).toHaveAttribute('data-illustration', 'envelope-checklist');
        expect(container.querySelector('img')).toBeNull();
    });

    it('shows the uploaded picture instead, as decoration', () => {
        shared.pictures = { officer: '/branding/dashboard-image/officer?v=abc', admin: null };
        const { container } = render(<PageHero dashboard="officer" title="My Dashboard" />);
        expect(container.querySelector('.page-hero')).toHaveClass('has-picture');
        const picture = container.querySelector('img.page-hero-picture')!;
        expect(picture).toHaveAttribute('src', '/branding/dashboard-image/officer?v=abc');
        expect(picture).toHaveAttribute('alt', '');
        expect(container.querySelector('svg')).toBeNull();
        expect(screen.getByRole('heading', { level: 1, name: 'My Dashboard' })).toBeInTheDocument();
    });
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

describe('Settings: dashboard pictures', () => {
    const items = [
        { key: 'officer' as const, label: 'My Dashboard', url: null },
        { key: 'admin' as const, label: 'Admin Dashboard', url: '/branding/dashboard-image/admin?v=abc' },
    ];

    it('lists each dashboard with its drawing or picture, and offers removal only for pictures', () => {
        render(
            <ConfirmProvider>
                <DashboardImagesCard items={items} />
            </ConfirmProvider>,
        );
        const officer = screen.getByRole('img', { name: 'My Dashboard hero: built-in drawing' });
        expect(officer.querySelector('svg[data-illustration="envelope-checklist"]')).not.toBeNull();
        const admin = screen.getByRole('img', { name: 'Admin Dashboard hero: uploaded picture' });
        expect(admin.querySelector('img')).toHaveAttribute('src', '/branding/dashboard-image/admin?v=abc');

        const rows = screen.getAllByRole('listitem');
        expect(within(rows[0]).getByRole('button', { name: /Save/ })).toBeDisabled();
        expect(within(rows[0]).queryByRole('button', { name: /Remove/ })).not.toBeInTheDocument();
        expect(within(rows[1]).getByRole('button', { name: /Replace/ })).toBeInTheDocument();

        const file = new File(['x'], 'office.jpg', { type: 'image/jpeg' });
        fireEvent.change(screen.getByLabelText('Choose a picture for My Dashboard'), { target: { files: [file] } });
        expect(setData).toHaveBeenCalledWith('image', file);
    });

    it('removes a picture after confirmation', async () => {
        render(
            <ConfirmProvider>
                <DashboardImagesCard items={items} />
            </ConfirmProvider>,
        );
        fireEvent.click(screen.getByRole('button', { name: /Remove/ }));
        const dialog = await screen.findByRole('alertdialog');
        fireEvent.click(within(dialog).getByRole('button', { name: 'Remove picture' }));
        await waitFor(() => expect(del).toHaveBeenCalledWith('/admin.settings.dashboard-image.destroy/admin', { preserveScroll: true }));
    });
});
