import MemoTable from '@/components/ememo/memo-table';
import ThreadPanel from '@/components/ememo/memo-thread';
import { activeFilters, composerRule, minuteDueHint } from '@/lib/ememo';
import type { MemoRow, MemoThread } from '@/types/ememo';
import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, ...rest }: { href: string; children: React.ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    router: { post: vi.fn(), get: vi.fn() },
    usePage: () => ({ props: { errors: {} } }),
}));
(globalThis as unknown as { route: (name: string) => string }).route = (name: string) => `/${name}`;

describe('BR-12 hint', () => {
    it('explains when the requested date was limited to the holder’s deadline', () => {
        expect(minuteDueHint({ due: '18 Dec 2026, 17:00', ceiling: '18 Dec 2026, 17:00', clamped: true })).toBe(
            'Your own deadline is 18 Dec 2026, 17:00, so this minute falls due then, not on the date you chose.',
        );
    });

    it('states the ceiling when the date is within it, and the priority when there is none', () => {
        expect(minuteDueHint({ due: '10 Dec 2026, 17:00', ceiling: '18 Dec 2026, 17:00', clamped: false })).toContain(
            'cannot fall due after your own deadline',
        );
        expect(minuteDueHint({ due: '16 Dec 2026, 17:00', ceiling: null, clamped: false })).toBe('Due 16 Dec 2026, 17:00, from the memo’s priority.');
        expect(minuteDueHint(null)).toBe('');
    });
});

describe('thread composer rules', () => {
    it('sends a query to one office and inherits the audience for answers and corrections', () => {
        expect(composerRule('query')).toMatchObject({ audience: 'direct', needs: null });
        expect(composerRule('response')).toMatchObject({ audience: 'inherit', needs: 'query' });
        expect(composerRule('correction')).toMatchObject({ audience: 'inherit', needs: 'own' });
        expect(composerRule('reply')).toMatchObject({ audience: 'choose', needs: null });
    });

    it('keeps only the folder filters that are set', () => {
        expect(activeFilters({ q: ' ', tag: 'red', priority: undefined, type: '' })).toEqual({ tag: 'red' });
    });
});

const thread: MemoThread = {
    messages: [
        {
            id: 1,
            kind: { value: 'reply', label: 'Reply' },
            author: 'Jane Okello',
            office: 'C/LEIT',
            acting: null,
            when: '9 Dec 2026, 10:00',
            body: 'We need three units.',
            direct_to: null,
            quoted: null,
            corrects: null,
            corrected_by: [2],
            answers: null,
            answered: null,
            attachments: [],
            minute: null,
        },
        {
            id: 2,
            kind: { value: 'correction', label: 'Correction' },
            author: 'Jane Okello',
            office: 'C/LEIT',
            acting: null,
            when: '9 Dec 2026, 10:05',
            body: 'Correction: two units.',
            direct_to: 'AC/ICT',
            quoted: null,
            corrects: 1,
            corrected_by: [],
            answers: null,
            answered: null,
            attachments: [],
            minute: null,
        },
    ],
    locked: false,
    can_post: false,
    kinds: [],
    direct_offices: [],
    open_queries: [],
    own_messages: [],
};

describe('thread panel', () => {
    it('keeps the original next to its correction and marks direct messages', () => {
        render(<ThreadPanel uuid="m-1" thread={thread} />);
        expect(screen.getByText('We need three units.')).toBeInTheDocument();
        expect(screen.getByText('Corrected below')).toBeInTheDocument();
        expect(screen.getByText('Only for AC/ICT and you')).toBeInTheDocument();
        expect(screen.queryByRole('form')).not.toBeInTheDocument();
    });
});

describe('memo table', () => {
    it('says unread in words, not only in bold', () => {
        const row: MemoRow = {
            uuid: 'a',
            url: '/m/a',
            reference: 'MoES/LEIT/2026/0001',
            subject: 'Biometric systems',
            from: 'C/HRM',
            type: 'Internal memo',
            status: { value: 'with_holder', label: 'With holder' },
            tag: { value: 'orange', label: 'Due soon' },
            priority: { value: 'normal', label: 'Normal' },
            confidential: false,
            date: '9 Dec 2026',
            due: '11 Dec 2026',
            unread: true,
            attachments: 2,
        };
        render(<MemoTable rows={[row]} caption="Inbox" />);
        expect(screen.getByRole('link', { name: 'Unread: Biometric systems' })).toBeInTheDocument();
        expect(screen.getByText('Due soon')).toBeInTheDocument();
    });
});
