import HeroImageCard from '@/components/ats/hero-image-card';
import { ConfirmProvider } from '@/hooks/use-confirm';
import Home from '@/pages/home';
import BasicHomePanel from '@/pages/mail/basic-home-panel';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const shared = vi.hoisted(() => ({ heroImage: null as string | null }));
const { post, setData, del } = vi.hoisted(() => ({ post: vi.fn(), setData: vi.fn(), del: vi.fn() }));
const form = vi.hoisted(() => ({ data: { image: null as File | null } }));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ children, href }: { children: ReactNode; href: string }) => <a href={href}>{children}</a>,
    usePage: () => ({
        url: '/home',
        props: {
            can: { viewReports: true, viewPerformance: false },
            basicFeatures: { mail: true, ememo: true },
            auth: { user: { first_name: 'Amina', full_name: 'Amina Nakato' } },
            branding: {
                system_title: 'Assignment Tracking System',
                ministry_full_name: 'Ministry of Education and Sports',
                hero_image_url: shared.heroImage,
            },
        },
    }),
    useForm: () => ({ data: form.data, setData, post, processing: false, errors: {}, reset: vi.fn() }),
    router: { get: vi.fn(), delete: del },
}));
vi.mock('@/components/ats/app-shell', () => ({ default: ({ children }: { children: ReactNode }) => <main>{children}</main> }));

beforeEach(() => {
    vi.stubGlobal('route', (name: string) => `/${name}`);
    shared.heroImage = null;
    form.data.image = null;
    post.mockReset();
    del.mockReset();
    window.localStorage.clear();
});

describe('home hero image: Full layout', () => {
    it('keeps the plain hero when no image is set', () => {
        const { container } = render(<Home q="" type="all" results={null} />);
        const intro = container.querySelector('.home-search-intro')!;
        expect(intro).not.toHaveClass('has-hero-image');
        expect(intro.querySelector('.hero-photo')).toBeNull();
        expect(screen.getByRole('heading', { name: 'Search ATS' })).toBeInTheDocument();
    });

    it('puts the image behind the heading, as decoration', () => {
        shared.heroImage = '/branding/hero-image?v=abc';
        const { container } = render(<Home q="" type="all" results={null} />);
        const intro = container.querySelector('.home-search-intro')!;
        expect(intro).toHaveClass('has-hero-image');
        const photo = intro.querySelector('img.hero-photo')!;
        expect(photo).toHaveAttribute('src', '/branding/hero-image?v=abc');
        expect(photo).toHaveAttribute('alt', '');
        // The heading still renders, after the photo so it paints on top.
        const heading = screen.getByRole('heading', { name: 'Search ATS' });
        expect(photo.compareDocumentPosition(heading) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    });
});

describe('home hero image: Basic layout', () => {
    it('keeps the plain greeting when no image is set', () => {
        const { container } = render(<BasicHomePanel q="" />);
        const greeting = container.querySelector('.ats-home-greeting')!;
        expect(greeting).not.toHaveClass('has-hero-image');
        expect(greeting.querySelector('.hero-photo')).toBeNull();
    });

    it('puts the image behind the greeting and date', () => {
        shared.heroImage = '/branding/hero-image?v=abc';
        const { container } = render(<BasicHomePanel q="" />);
        const greeting = container.querySelector('.ats-home-greeting')!;
        expect(greeting).toHaveClass('has-hero-image');
        expect(greeting.querySelector('img.hero-photo')).toHaveAttribute('src', '/branding/hero-image?v=abc');
        expect(greeting.querySelector('img.hero-photo')).toHaveAttribute('alt', '');
        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(/Amina\./);
        expect(greeting.querySelector('time')).toBeInTheDocument();
    });
});

describe('Settings: home page image card', () => {
    const withConfirm = (node: ReactNode) => render(<ConfirmProvider>{node}</ConfirmProvider>);

    it('previews the banner and offers saving only once a file is chosen', () => {
        withConfirm(<HeroImageCard currentUrl={null} />);
        const preview = screen.getByRole('img', { name: 'Preview of the home page banner' });
        expect(preview).not.toHaveClass('has-hero-image');
        expect(screen.getByRole('button', { name: /Save image/ })).toBeDisabled();
        expect(screen.queryByRole('button', { name: /Remove image/ })).not.toBeInTheDocument();

        const file = new File(['x'], 'campus.jpg', { type: 'image/jpeg' });
        fireEvent.change(screen.getByLabelText('Choose an image'), { target: { files: [file] } });
        expect(setData).toHaveBeenCalledWith('image', file);
    });

    it('uploads the chosen file as form data', () => {
        form.data.image = new File(['x'], 'campus.jpg', { type: 'image/jpeg' });
        vi.stubGlobal('URL', Object.assign(URL, { createObjectURL: () => 'blob:preview', revokeObjectURL: vi.fn() }));
        withConfirm(<HeroImageCard currentUrl={null} />);
        expect(screen.getByRole('img', { name: 'Preview of the home page banner' })).toHaveClass('has-hero-image');
        fireEvent.click(screen.getByRole('button', { name: /Save image/ }));
        expect(post).toHaveBeenCalledWith('/admin.settings.hero-image.update', expect.objectContaining({ forceFormData: true }));
    });

    it('shows the current image and removes it after confirmation', async () => {
        withConfirm(<HeroImageCard currentUrl="/branding/hero-image?v=abc" />);
        expect(screen.getByRole('img', { name: 'Preview of the home page banner' }).querySelector('img')).toHaveAttribute(
            'src',
            '/branding/hero-image?v=abc',
        );
        expect(screen.getByRole('button', { name: /Replace image/ })).toBeDisabled();
        fireEvent.click(screen.getByRole('button', { name: /Remove image/ }));
        const dialog = await screen.findByRole('alertdialog');
        fireEvent.click(within(dialog).getByRole('button', { name: 'Remove image' }));
        await waitFor(() => expect(del).toHaveBeenCalledWith('/admin.settings.hero-image.destroy', { preserveScroll: true }));
    });
});
