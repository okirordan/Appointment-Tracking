import Compose from '@/pages/ememo/compose';
import { render, screen } from '@testing-library/react';
import { readdirSync, writeFileSync } from 'node:fs';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, ...rest }: { href: string; children: React.ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    Head: () => null,
    router: { post: vi.fn(), get: vi.fn(), visit: vi.fn(), delete: vi.fn() },
    usePage: () => ({
        url: '/ememo/compose',
        props: { mailMode: 'full', errors: {}, auth: { user: null }, ememoRail: { folders: [], canCompose: true } },
    }),
}));
vi.mock('@/components/ats/app-shell', () => ({ default: ({ children }: { children: React.ReactNode }) => <div>{children}</div> }));
vi.mock('@/hooks/use-confirm', () => ({ useConfirm: () => vi.fn() }));
(globalThis as unknown as { route: (name: string) => string }).route = (name: string) => `/${name}`;
globalThis.fetch = vi.fn(() => Promise.resolve(new Response('{}', { status: 404 }))) as never;

const props = {
    draft: null,
    detail: null,
    options: {
        types: [{ value: 'internal_memo', label: 'Internal Memo' }],
        priorities: [{ value: 'normal', label: 'Normal', days: 5 }],
        actions: [{ value: 'for_action', label: 'For action' }],
        categories: [],
        letterheads: [],
        templates: [],
        from: [
            { value: 4, label: 'C/LEIT', mine: false, holder: 'Grace Achieng' },
            { value: 5, label: 'AC/ICT', mine: false, holder: null },
        ],
        subject_files: [],
    },
    limits: { subject: 250, attachment_kb: 20480, attachment_types: ['pdf'] },
    author: { name: 'Daniel Okello', position: 'IT Officer' },
};

describe('Compose (simplified form)', () => {
    it('asks only for what a memo needs', () => {
        render(<Compose {...props} />);

        for (const gone of ['Category', 'Template', 'Letterhead', 'Priority', 'Action required', /Subject file/]) {
            expect(screen.queryByLabelText(gone)).toBeNull();
        }
        expect(screen.getByLabelText(/Memo type/)).toBeTruthy();
        // From is the person writing and their post; the signing office is a separate choice.
        expect(screen.getByLabelText('From').textContent).toBe('Daniel Okello · IT Officer');
        const signedBy = screen.getByLabelText(/Signed by/) as HTMLSelectElement;
        expect([...signedBy.options].map((option) => option.text)).toEqual(['Grace Achieng · C/LEIT', 'AC/ICT']);
        // No preview side panel: the form has the full width.
        expect(screen.queryByText('Route preview')).toBeNull();
        expect(screen.getByLabelText('Due date')).toBeTruthy();

        // An office the person does not hold is signed by its holder after review.
        expect(screen.getByText('They review your draft, then sign and send it.')).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Send for review' })).toBeTruthy();
        expect(screen.queryByRole('button', { name: /Sign & send/ })).toBeNull();

        if (process.env.EMEMO_PREVIEW) {
            const css = readdirSync('public/build/assets')
                .filter((file) => file.endsWith('.css'))
                .map((file) => `<link rel="stylesheet" href="/build/assets/${file}">`)
                .join('');
            writeFileSync(
                'public/zz-compose.html',
                `<!doctype html><html><head>${css}</head><body>${renderToStaticMarkup(<Compose {...props} />)}</body></html>`,
            );
        }
    });
});
