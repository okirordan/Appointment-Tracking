import Compose from '@/pages/ememo/compose';
import { fireEvent, render, screen } from '@testing-library/react';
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
        types: [
            { value: 'internal_memo', label: 'Internal Memo' },
            { value: 'custom', label: 'Custom' },
        ],
        priorities: [{ value: 'normal', label: 'Normal', days: 5 }],
        actions: [{ value: 'for_action', label: 'For action' }],
        categories: [],
        letterheads: [],
        templates: [],
        from: [{ value: 6, label: 'ITO', mine: true, holder: 'Daniel Okello' }],
        subject_files: [],
    },
    limits: { subject: 250, attachment_kb: 20480, attachment_types: ['pdf'] },
    author: { name: 'Daniel Okello', role: 'ITO' },
};

describe('Compose (simplified form)', () => {
    it('asks for the memo type in words only when Custom is chosen', () => {
        render(<Compose {...props} />);
        expect(screen.queryByLabelText(/Your memo type/)).toBeNull();
        fireEvent.change(screen.getByLabelText(/^Memo type/), { target: { value: 'custom' } });
        fireEvent.change(screen.getByLabelText(/Your memo type/), { target: { value: 'Travel request' } });
        expect((screen.getByLabelText(/Your memo type/) as HTMLInputElement).value).toBe('Travel request');
        fireEvent.change(screen.getByLabelText(/^Memo type/), { target: { value: 'internal_memo' } });
        expect(screen.queryByLabelText(/Your memo type/)).toBeNull();
    });

    it('asks only for what a memo needs', () => {
        render(<Compose {...props} />);

        for (const gone of ['Category', 'Template', 'Letterhead', 'Priority', 'Action required', /Subject file/]) {
            expect(screen.queryByLabelText(gone)).toBeNull();
        }
        expect(screen.getByLabelText(/Memo type/)).toBeTruthy();
        // From is the person writing: name and short role title, read-only. Nobody reviews and signs on their behalf.
        expect(screen.getByLabelText('From').textContent).toBe('Daniel Okello – ITO');
        expect(screen.queryByLabelText(/Signed by/)).toBeNull();
        expect(screen.queryByText(/signs it/)).toBeNull();
        expect(screen.queryByText(/Grace Achieng|C\/LEIT reviews/)).toBeNull();
        expect(screen.getByText(/This memo goes from you, through the officers you select below, to the addressee/)).toBeTruthy();
        // No preview side panel: the form has the full width.
        expect(screen.queryByText('Route preview')).toBeNull();
        expect(screen.getByLabelText('Due date')).toBeTruthy();

        // The originator submits their own memo; there is no review step.
        expect(screen.getByRole('button', { name: 'Submit memo' })).toBeTruthy();
        expect(screen.queryByRole('button', { name: /Send for review/ })).toBeNull();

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

    it('spells out the route the originator chose under From', () => {
        const draft = {
            uuid: 'd1',
            status: 'draft',
            lock_version: 1,
            type: 'internal_memo',
            category_id: null,
            letterhead_id: null,
            template_id: null,
            from_position_id: 6,
            priority: 'normal',
            action_required: 'for_action',
            confidential: false,
            allow_cc_comment: false,
            require_acknowledgement: false,
            requested_due_on: null,
            subject_file_id: null,
            subject: 'Laptops',
            body_html: '<p>x</p>',
            to: [{ id: 1, label: 'C/LEIT' }],
            thru: [
                { id: 3, label: 'SITO' },
                { id: 4, label: 'PITO' },
                { id: 5, label: 'AC/ICT' },
            ],
            cc: [],
            thru_skips: [],
            saved_at: null,
        };
        render(<Compose {...props} draft={draft} />);
        expect(
            screen.getByText('Route: you → SITO → PITO → AC/ICT → C/LEIT. Each officer in the chain endorses it or returns it to you.'),
        ).toBeTruthy();
    });

    it('lets someone who holds no office write and sign as themselves', () => {
        const author = { name: 'Amina Nakato', role: 'Systems Administrator' };
        render(<Compose {...props} author={author} options={{ ...props.options, from: [] }} />);
        expect(screen.getByLabelText('From').textContent).toBe('Amina Nakato – Systems Administrator');
        fireEvent.click(screen.getByRole('button', { name: 'Submit memo' }));
        expect(screen.getByText('I confirm this memo is from me and I am signing it.')).toBeTruthy();
    });

    it('shows one Thru row by default and adds each further Thru on its own numbered line', () => {
        render(<Compose {...props} />);
        expect(screen.getByLabelText('Thru 1')).toBeTruthy();
        expect(screen.queryByLabelText('Thru 2')).toBeNull();

        fireEvent.click(screen.getByRole('button', { name: 'Add another Thru' }));
        fireEvent.click(screen.getByRole('button', { name: 'Add another Thru' }));
        // Three separate fields, never one field holding several offices.
        expect(screen.getByLabelText('Thru 1')).not.toBe(screen.getByLabelText('Thru 2'));
        expect(screen.getByLabelText('Thru 3')).toBeTruthy();
        expect(screen.getAllByRole('button', { name: /^Remove Thru/ })).toHaveLength(3);
    });

    it('lists Thru upwards by rank, removes any row, and swaps only officers of the same rank', () => {
        const draft = {
            uuid: 'd2',
            status: 'draft',
            lock_version: 1,
            type: 'internal_memo',
            category_id: null,
            letterhead_id: null,
            template_id: null,
            from_position_id: 6,
            priority: 'normal',
            action_required: 'for_action',
            confidential: false,
            allow_cc_comment: false,
            require_acknowledgement: false,
            requested_due_on: null,
            subject_file_id: null,
            subject: 'Laptops',
            body_html: '<p>x</p>',
            to: [{ id: 1, label: 'C/LEIT' }],
            thru: [
                { id: 3, label: 'SITO', level: 50 },
                { id: 4, label: 'PITO', level: 40 },
                { id: 5, label: 'AC/ICT', level: 30 },
            ],
            cc: [],
            thru_skips: [],
            saved_at: null,
        };
        render(<Compose {...props} draft={draft} />);
        expect(
            screen.getByText('Route: you → SITO → PITO → AC/ICT → C/LEIT. Each officer in the chain endorses it or returns it to you.'),
        ).toBeTruthy();

        fireEvent.click(screen.getByRole('button', { name: 'Remove Thru 2 (PITO)' }));
        expect(screen.getByText('Route: you → SITO → AC/ICT → C/LEIT. Each officer in the chain endorses it or returns it to you.')).toBeTruthy();
        expect(screen.queryByText('PITO')).toBeNull();

        // The most senior officer is at the top; SITO cannot be moved above AC/ICT.
        const rows = () => [...document.querySelectorAll('.em-thru-row')].map((row) => row.textContent?.replace(/\s+/g, ' ').trim());
        expect(rows()[0]).toContain('Thru 2');
        expect(rows()[0]).toContain('AC/ICT');
        expect(rows()[1]).toContain('SITO');
        expect(screen.queryByRole('button', { name: /^Move Thru/ })).toBeNull();
    });

    it('swaps two Thru officers of the same rank', () => {
        const draft = {
            ...({ uuid: 'd3', status: 'draft', lock_version: 1, type: 'internal_memo', from_position_id: 6, priority: 'normal' } as object),
            subject: 'Laptops',
            body_html: '<p>x</p>',
            to: [{ id: 1, label: 'C/LEIT' }],
            thru: [
                { id: 3, label: 'SITO', level: 50 },
                { id: 4, label: 'S/Librarian', level: 50 },
            ],
            cc: [],
            thru_skips: [],
        } as never;
        render(<Compose {...props} draft={draft} />);
        fireEvent.click(screen.getByRole('button', { name: 'Move Thru 1 up' }));
        expect(screen.getByText(/^Route: you → S\/Librarian → SITO → C\/LEIT\./)).toBeTruthy();
    });
});
