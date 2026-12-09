import MemoFolder from '@/pages/ememo/folder';

import type { MemoRow } from '@/types/ememo';
import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

const folders = [
    { key: 'drafts', label: 'Drafts', primary: true, count: 1, overdue: false, url: '/drafts' },
    { key: 'inbox', label: 'Inbox', primary: true, count: 3, overdue: true, url: '/inbox' },
    { key: 'sent', label: 'Sent', primary: true, count: null, url: '/sent' },
    { key: 'copied', label: 'Copied to me', primary: false, count: null, url: '/copied' },
];
vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, ...rest }: { href: string; children: React.ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    Head: () => null,
    router: { post: vi.fn(), get: vi.fn() },
    usePage: () => ({
        url: '/ememo/folders/inbox',
        props: { mailMode: 'full', errors: {}, auth: { user: null }, ememoRail: { folders, canCompose: true } },
    }),
}));
vi.mock('@/components/ats/app-shell', () => ({ default: ({ children }: { children: React.ReactNode }) => <div>{children}</div> }));
(globalThis as unknown as { route: (name: string) => string }).route = (name: string) => `/${name}`;

const row = (overrides: Partial<MemoRow>): MemoRow => ({
    uuid: Math.random().toString(),
    url: '/memo',
    reference: 'MoES/LEIT/MEMO/2026/0145',
    subject: 'Requisition',
    from: 'C/LEIT',
    type: 'Internal Memo',
    status: { value: 'with_holder', label: 'With holder' },
    tag: { value: 'green', label: 'On track' },
    priority: { value: 'normal', label: 'Normal' },
    confidential: false,
    date: null,
    due: null,
    ...overrides,
});
vi.mock('@/hooks/use-confirm', () => ({ useConfirm: () => vi.fn() }));

describe('e-Memo folder (prototype layout)', () => {
    it('lists Status, Subject, From, With and the date and time, filters in one row, and exports with the current filters', () => {
        render(
            <MemoFolder
                folder={{ key: 'inbox', label: 'Inbox', hint: 'Memos addressed to your office.' }}
                filters={{ tag: 'red' }}
                rows={[
                    row({
                        subject: 'ICT monitoring report',
                        type: 'Loose Minute',
                        attachments: 2,
                        with: 'C/LEIT',
                        when: {
                            label: 'Received',
                            day: 'Sun 6 Dec 2026',
                            date: 'Sun 6 Dec 2026',
                            time: '14:20',
                            iso: '2026-12-06T14:20:00+03:00',
                            ago: '3 days ago',
                        },
                    }),
                ]}
                pagination={{ total: 1, page: 1, last_page: 1, from: 1, to: 1 }}
                savedFilters={[]}
                options={{ tags: [{ value: 'red', label: 'Overdue' }], priorities: [], types: [], actions: [] }}
            />,
        );

        expect(screen.getAllByRole('columnheader').map((cell) => cell.textContent)).toEqual(['Status', 'Subject', 'From', 'With', 'Date & time']);
        const cells = screen.getAllByRole('cell');
        expect(cells[1].textContent).toContain('Loose Minute');
        expect(cells[1].textContent).toContain('2 attachments');
        expect(cells[4].textContent).toBe('ReceivedSun 6 Dec 202614:203 days ago');
        expect(screen.getByText(/1 memo · Memos addressed/)).toBeTruthy();

        // Priority, type, action and date sit behind "More filters".
        const more = screen.getByRole('button', { name: 'More filters' });
        expect(more.getAttribute('aria-expanded')).toBe('false');
        expect(screen.getByLabelText('Status')).toBeTruthy();

        const exportLink = screen.getByRole('link', { name: 'Export' });
        expect(exportLink.getAttribute('href')).toBe('/ememo.folders.export');
    });
});
