import AttachmentViewer, { AttachmentCards } from '@/components/ememo/attachment-viewer';
import MemoWhen from '@/components/ememo/memo-when';
import SignDialog from '@/components/ememo/sign-dialog';
import type { PreviewableFile, Specimen } from '@/types/ememo';
import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

const post = vi.fn();
vi.mock('@inertiajs/react', () => ({
    router: { post: (...args: unknown[]) => post(...args), get: vi.fn() },
    usePage: () => ({ props: { errors: {} } }),
}));

const file = (id: number, name: string, kind: PreviewableFile['preview']['kind']): PreviewableFile => ({
    id,
    name,
    size: '120 KB',
    extension: name.split('.').pop() ?? '',
    added_at: '9 Dec 2026, 09:05',
    added_by: 'Grace Namuli',
    download_url: `/download/${id}`,
    preview: { kind, url: kind === 'none' ? null : `/preview/${id}` },
});

/** The previewer frame (thumbnails carry the file name as a title too). */
const frame = () => document.querySelector('iframe.em-viewer-frame') as HTMLIFrameElement;

URL.createObjectURL = vi.fn(() => 'blob:signature');
URL.revokeObjectURL = vi.fn();

const files = [
    file(1, 'Quotation.pdf', 'pdf'),
    file(2, 'Site photo.jpg', 'image'),
    file(3, 'Budget.xlsx', 'sheet'),
    file(4, 'Old minutes.doc', 'none'),
];

describe('AttachmentViewer', () => {
    it('opens a file from its card and moves between files with the arrow keys', () => {
        render(<AttachmentCards files={files} />);
        fireEvent.click(screen.getByRole('button', { name: 'Preview Quotation.pdf' }));

        expect(screen.getByRole('dialog', { name: 'Quotation.pdf' })).toBeTruthy();
        expect(frame().getAttribute('src')).toBe('/preview/1#view=FitH');
        expect(screen.getByText('1 of 4')).toBeTruthy();

        fireEvent.keyDown(window, { key: 'ArrowRight' });
        expect(screen.getByRole('dialog', { name: 'Site photo.jpg' })).toBeTruthy();
        expect(screen.getByRole('img', { name: 'Site photo.jpg' }).getAttribute('src')).toBe('/preview/2');

        fireEvent.click(screen.getByRole('button', { name: 'Zoom in' }));
        expect(screen.getByText('125%')).toBeTruthy();
        expect(screen.getByRole('img', { name: 'Site photo.jpg' }).getAttribute('style')).toContain('scale(1.25)');

        fireEvent.keyDown(window, { key: 'ArrowLeft' });
        fireEvent.keyDown(window, { key: 'ArrowLeft' });
        expect(screen.getByRole('dialog', { name: 'Old minutes.doc' })).toBeTruthy();
    });

    it('shows converted documents in a sandbox and offers a download when there is no preview', () => {
        const { unmount } = render(<AttachmentViewer files={files} start={2} onClose={() => {}} />);
        expect(frame().getAttribute('sandbox')).toBe('');
        unmount();

        render(<AttachmentViewer files={files} start={3} onClose={() => {}} />);
        expect(screen.getByText('No preview for this file type')).toBeTruthy();
        expect(screen.getByRole('link', { name: /Download 120 KB/ }).getAttribute('href')).toBe('/download/4');
    });
});

describe('MemoWhen', () => {
    it('says when, with the time, and the full date for today', () => {
        render(
            <MemoWhen
                when={{
                    label: 'Received',
                    day: 'Today',
                    date: 'Wed 9 Dec 2026',
                    time: '09:05',
                    iso: '2026-12-09T09:05:00+03:00',
                    ago: '5 hours ago',
                }}
            />,
        );
        expect(screen.getByText('Received')).toBeTruthy();
        expect(screen.getByText('Today')).toBeTruthy();
        expect(screen.getByText('09:05')).toBeTruthy();
        expect(screen.getByText('Wed 9 Dec 2026')).toBeTruthy();
    });
});

describe('SignDialog', () => {
    const missing: Specimen = { on_file: false, required: true, image_url: null, upload_url: '/ememo/signature', store_url: '/ememo/signature' };

    it('cannot submit without a specimen, lets the officer add one here, and shows why a submission failed', () => {
        const onSign = vi.fn();
        render(
            <SignDialog
                office="IT Officer"
                specimen={missing}
                reload={['specimen']}
                problems={['This memo was changed in another window.']}
                processing={false}
                onCancel={() => {}}
                memoForCode={async () => 'm1'}
                onSign={onSign}
            />,
        );

        expect(screen.getByRole('alert').textContent).toContain('This memo was changed in another window.');
        expect(screen.getByText('You have no specimen signature on file.')).toBeTruthy();
        expect((screen.getByRole('button', { name: 'Sign & submit' }) as HTMLButtonElement).disabled).toBe(true);

        const signature = new File(['png'], 'signature.png', { type: 'image/png' });
        fireEvent.change(screen.getByLabelText(/Choose a PNG or JPG/), { target: { files: [signature] } });
        fireEvent.click(screen.getByRole('button', { name: 'Save signature' }));
        expect(post).toHaveBeenCalledWith(
            '/ememo/signature',
            expect.objectContaining({ file: signature }),
            expect.objectContaining({ only: ['specimen', 'flash'] }),
        );
        expect(onSign).not.toHaveBeenCalled();
    });

    it('shows why signing was refused even when a specimen is on file', () => {
        render(
            <SignDialog
                office="IT Officer"
                specimen={{ ...missing, on_file: true, image_url: '/ememo/signature/image' }}
                signatureError="The officer must first sign in and set their own password."
                processing={false}
                onCancel={() => {}}
                memoForCode={async () => 'm1'}
                onSign={() => {}}
            />,
        );

        expect(screen.getByRole('alert').textContent).toBe('The officer must first sign in and set their own password.');
    });
});
