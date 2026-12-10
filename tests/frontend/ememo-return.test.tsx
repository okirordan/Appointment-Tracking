import ShowMemo from '@/pages/ememo/show';
import type { MemoDetail } from '@/types/ememo';
import { fireEvent, render, screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const post = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children }: { href: string; children: React.ReactNode }) => <a href={href}>{children}</a>,
    router: { post, get: vi.fn(), delete: vi.fn(), visit: vi.fn() },
    usePage: () => ({ props: { errors: {} } }),
}));
vi.mock('@/components/ememo/layout', () => ({ default: ({ children }: { children: React.ReactNode }) => <div>{children}</div> }));
(globalThis as unknown as { route: (name: string) => string }).route = (name: string) => `/${name}`;

const step = (label: string, role: string, state: string, mark: string | null = null, rounds = 0) => ({ label, role, state, mark, rounds });

function memo(overrides: Record<string, unknown>, can: Record<string, boolean>): MemoDetail {
    return {
        uuid: 'm1',
        reference: 'MoES/LEIT/MEMO/2026/0004',
        subject: 'Replacement of scanners',
        date: '9 December 2026',
        type: { value: 'internal', label: 'Internal memo', heading: 'INTERNAL MEMO' },
        status: { value: 'at_thru', label: 'With Thru officer' },
        action: { value: 'for_information', label: 'For information' },
        priority: { value: 'normal', label: 'Normal' },
        tag: { value: 'green', label: 'On time' },
        personal: { flagged: false, bring_up: null },
        specimen: { on_file: true, required: true, image_url: '/sig', upload_url: '/up', store_url: '/store', blocked: null },
        address: {
            to: ['C/LEIT'],
            thru: [
                { label: 'THRU 2:', officer: 'PITO', minute: null },
                { label: 'THRU 1:', officer: 'SITO', minute: null },
            ],
            cc: [],
            from: 'ITO',
        },
        letterhead: { address: 'P.O. Box 7063, Kampala', department: null },
        body_html: '<p>Body</p>',
        tracker: { steps: [], holder: null },
        attachments: [],
        decisions: [],
        endorsements: [],
        flow: [],
        submitted: null,
        route: [],
        clocks: [],
        tasks: [],
        history: [],
        versions: [],
        phrases: [],
        close_blockers: [],
        clarify_targets: [],
        clarification: null,
        outcome: null,
        thread: null,
        can,
        ...overrides,
    } as unknown as MemoDetail;
}

beforeEach(() => post.mockClear());

it('puts History first beside the memo, and opens on it', () => {
    const history = [{ sequence: 1, event: 'Submitted', actor: 'B. Officer', post: 'ITO', when: '9 Dec 2026, 10:00', detail: null, version: null }];
    render(<ShowMemo memo={memo({ history, thread: { messages: [] } }, {})} />);
    const tabs = within(screen.getByRole('tablist', { name: 'Memo details' })).getAllByRole('tab');
    expect(tabs.map((tab) => [tab.textContent?.trim(), tab.getAttribute('aria-selected')])).toEqual([
        ['History', 'true'],
        ['Thread', 'false'],
        ['Route', 'false'],
    ]);
    expect(within(screen.getByRole('tabpanel', { name: 'History' })).getByText('Submitted')).toBeTruthy();
});

it('shows each Thru officer who acted with their signature and comment beside the name', () => {
    const minute = {
        officer: 'A. Officer – SITO',
        name: 'A. Officer',
        comment: 'Supported, please approve.',
        signature_url: '/sig/3',
        status: 'Signed 9 Dec 2026, 10:05',
    };
    const thru = [
        { label: 'THRU 2:', officer: 'B. Officer – PITO', minute: null },
        { label: 'THRU 1:', officer: 'A. Officer – SITO', minute },
    ];
    render(<ShowMemo memo={memo({ address: { to: ['C. Officer – C/LEIT'], thru, cc: ['C/HRM'], from: 'ITO' } }, {})} />);
    // Upwards: Thru 1 is just above FROM, and the more senior officer above Thru 1.
    const labels = [...document.querySelectorAll('.em-fields dt')].map((label) => label.textContent);
    expect(labels.slice(0, 5)).toEqual(['TO:', 'THRU 2:', 'THRU 1:', 'FROM:', 'CC:']);
    const line = screen.getByText('A. Officer – SITO').closest('dd')!;
    expect(line.className).toBe('em-from');
    expect(within(line).getByAltText('Signature of A. Officer').getAttribute('src')).toBe('/sig/3');
    expect(within(line).getByText('Signed 9 Dec 2026, 10:05')).toBeTruthy();
    expect(within(line).getByText('Supported, please approve.')).toBeTruthy();
    // The next officer has not acted: only their name is there.
    expect(screen.getByText('B. Officer – PITO').closest('dd')!.children).toHaveLength(1);
});

describe('Clarification on the memo page', () => {
    it('asks only an officer who has already acted, with a question', () => {
        const targets = [
            { value: '7', label: 'SITO – A. Officer' },
            { value: 'originator', label: 'ITO – B. Officer (originator)' },
        ];
        render(<ShowMemo memo={memo({ clarify_targets: targets }, { endorse: true, return: true, clarify: true })} />);

        fireEvent.click(screen.getByRole('button', { name: 'Request clarification' }));
        const dialog = within(screen.getByRole('dialog'));
        expect(dialog.getAllByRole('option').map((option) => option.textContent)).toEqual([
            'Choose an officer who has already acted',
            'SITO – A. Officer',
            'ITO – B. Officer (originator)',
        ]);
        fireEvent.click(dialog.getByRole('button', { name: 'Sign and ask' }));
        expect(dialog.getByText('Choose the officer to ask.')).toBeTruthy();
        expect(dialog.getByText('Write your question.')).toBeTruthy();
        expect(post).not.toHaveBeenCalled();

        fireEvent.change(dialog.getByLabelText(/^Ask/), { target: { value: '7' } });
        fireEvent.change(dialog.getByLabelText(/Your question/), { target: { value: ' How many units? ' } });
        fireEvent.click(dialog.getByRole('button', { name: 'Sign and ask' }));
        expect(post.mock.calls[0].slice(0, 2)).toEqual(['/ememo.clarification.store', { target: '7', question: 'How many units?' }]);
    });

    it('shows the loop on the tracker and the question to the officer who replies', () => {
        render(
            <ShowMemo
                memo={memo(
                    {
                        status: { value: 'clarification', label: 'Clarification Requested by PITO' },
                        clarification: { asker: 'PITO', asked: 'SITO', question: 'How many units?', when: '9 Dec 2026, 10:10' },
                        tracker: {
                            steps: [
                                step('ITO', 'From', 'done'),
                                step('SITO', 'Thru', 'done'),
                                step('PITO', 'Thru', 'clarifying', 'awaiting clarification from SITO'),
                                step('C/LEIT', 'To', 'pending'),
                            ],
                            holder: { label: 'SITO', since: null, for: null },
                        },
                    },
                    { clarify_reply: true },
                )}
            />,
        );

        expect(screen.getByText('Clarification Requested by PITO')).toBeTruthy();
        expect(screen.getByText('(awaiting clarification from SITO)')).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: /Reply & send back/ }));
        const dialog = within(screen.getByRole('dialog'));
        expect(dialog.getByText('How many units?')).toBeTruthy();
        fireEvent.change(dialog.getByLabelText(/Your reply to PITO/), { target: { value: 'Two.' } });
        fireEvent.click(dialog.getByRole('button', { name: 'Sign and send back' }));
        expect(post.mock.calls[0].slice(0, 2)).toEqual(['/ememo.clarification.reply', { reply: 'Two.' }]);
    });
});

describe('A closed memo back with its originator', () => {
    const outcome = {
        decision: 'Approved',
        tone: 'good',
        office: 'C/LEIT',
        name: 'C. Officer',
        comment: 'Proceed.',
        when: '9 Dec 2026, 10:15',
        signature_url: '/sig/9',
        returned_to: 'ITO',
        received: null,
        copy: false,
    };
    const closed = {
        status: { value: 'closed_returned', label: 'Closed – Returned to Originator' },
        outcome,
        tracker: {
            steps: [
                step('ITO', 'From', 'done'),
                step('C/LEIT', 'To', 'done', 'Closed: Approved'),
                step('Returned to ITO', 'Return', 'current', 'not yet received'),
            ],
            holder: null,
        },
    };

    it('shows the signed decision and lets the originator mark it as received', () => {
        render(<ShowMemo memo={memo(closed, { receive: true })} />);

        const panel = within(screen.getByRole('region', { name: 'Decision: Approved' }));
        expect(panel.getByText('Proceed.')).toBeTruthy();
        expect(panel.getByAltText('Signature of C. Officer')).toBeTruthy();
        expect(panel.getByText('9 Dec 2026, 10:15')).toBeTruthy();
        expect(screen.getByText('(Closed: Approved)')).toBeTruthy();

        fireEvent.click(screen.getByRole('button', { name: 'Mark as received' }));
        fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Sign as received' }));
        expect(post.mock.calls[0][0]).toBe('/ememo.actions.receive');
    });

    it('marks a Thru officer’s copy as information and offers no action', () => {
        render(<ShowMemo memo={memo({ ...closed, outcome: { ...outcome, copy: true } }, { print: true })} />);

        expect(screen.getByText('For your information')).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Mark as received' })).toBeNull();
        expect(screen.queryByRole('button', { name: 'Request clarification' })).toBeNull();
    });
});
