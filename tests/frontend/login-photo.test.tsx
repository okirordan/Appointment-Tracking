import LoginPhotoCard from '@/components/ats/login-photo-card';
import { ConfirmProvider } from '@/hooks/use-confirm';
import Login from '@/pages/auth/login';
import { fireEvent, render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const { post, setData, del } = vi.hoisted(() => ({ post: vi.fn(), setData: vi.fn(), del: vi.fn() }));
const form = vi.hoisted(() => ({ data: { photo: null as File | null, username: '', password: '' } }));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    usePage: () => ({ props: { branding: { system_title: 'Assignment Tracking System', ministry_full_name: 'Ministry of Education and Sports' } } }),
    useForm: () => ({ data: form.data, setData, post, processing: false, errors: {}, reset: vi.fn() }),
    router: { delete: del },
}));
vi.mock('@/components/ats/theme-selector', () => ({ default: () => null }));

beforeEach(() => {
    vi.stubGlobal('route', (name: string) => `/${name}`);
    post.mockReset();
    del.mockReset();
    form.data.photo = null;
});

const withConfirm = (node: ReactNode) => render(<ConfirmProvider>{node}</ConfirmProvider>);

describe('login page photo', () => {
    it('keeps the plain panel with the crest and text when no photo is set', () => {
        const { container } = render(<Login status={null} />);
        const hero = container.querySelector('.login-hero')!;
        expect(hero).not.toHaveClass('has-photo');
        expect(hero.querySelector('.login-hero-photo')).toBeNull();
        expect(screen.getByRole('img', { name: 'MoES crest' })).toBeInTheDocument();
        expect(screen.getByRole('heading', { name: 'Assignment Tracking System' })).toBeInTheDocument();
    });

    it('puts the photo behind the crest and text, as decoration', () => {
        const { container } = render(<Login status={null} loginPhotoUrl="/branding/login-photo?v=abc" />);
        const hero = container.querySelector('.login-hero')!;
        expect(hero).toHaveClass('has-photo');
        const photo = hero.querySelector('.login-hero-photo')!;
        expect(photo).toHaveAttribute('src', '/branding/login-photo?v=abc');
        expect(photo).toHaveAttribute('alt', '');
        // The crest and title still render on top of the photo.
        expect(photo.compareDocumentPosition(screen.getByRole('img', { name: 'MoES crest' })) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
        expect(screen.getByRole('heading', { name: 'Assignment Tracking System' })).toBeInTheDocument();
    });
});

describe('Settings: login page photo card', () => {
    it('previews the panel and offers saving only once a file is chosen', () => {
        withConfirm(<LoginPhotoCard currentUrl={null} />);
        expect(screen.getByRole('img', { name: 'Preview of the sign-in panel' })).toHaveTextContent(
            'Assignment Tracking SystemMinistry of Education and Sports',
        );
        expect(screen.getByRole('button', { name: /Save photo/ })).toBeDisabled();
        expect(screen.queryByRole('button', { name: /Remove photo/ })).not.toBeInTheDocument();

        const file = new File(['x'], 'ministry.jpg', { type: 'image/jpeg' });
        fireEvent.change(screen.getByLabelText('Choose a photo'), { target: { files: [file] } });
        expect(setData).toHaveBeenCalledWith('photo', file);
    });

    it('uploads as form data and can remove the current photo after confirming', async () => {
        form.data.photo = new File(['x'], 'ministry.jpg', { type: 'image/jpeg' });
        vi.stubGlobal('URL', { ...URL, createObjectURL: () => 'blob:preview', revokeObjectURL: vi.fn() });
        withConfirm(<LoginPhotoCard currentUrl="/branding/login-photo?v=abc" />);

        fireEvent.click(screen.getByRole('button', { name: /Replace photo/ }));
        expect(post).toHaveBeenCalledWith('/admin.settings.login-photo.update', expect.objectContaining({ forceFormData: true }));

        fireEvent.click(screen.getByRole('button', { name: /Remove photo/ }));
        // Confirm in the dialog that opens: its button is the last "Remove photo".
        await screen.findByRole('button', { name: 'Cancel' });
        fireEvent.click(screen.getAllByRole('button', { name: 'Remove photo' }).at(-1)!);
        await vi.waitFor(() => expect(del).toHaveBeenCalledWith('/admin.settings.login-photo.destroy', { preserveScroll: true }));
    });
});
