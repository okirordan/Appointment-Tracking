import DisposalLists from '@/pages/ememo/registry/disposal';
import RegistryDesk from '@/pages/ememo/registry/index';
import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const session = vi.hoisted(() => ({ impersonation: null as null | { user_name: string }, post: vi.fn() }));
vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, className }: { href: string; children: React.ReactNode; className?: string }) => (
        <a href={href} className={className}>
            {children}
        </a>
    ),
    router: { post: session.post, get: vi.fn() },
    useForm: (data: object) => ({ data, errors: {}, processing: false, setData: vi.fn(), post: vi.fn(), put: vi.fn() }),
    usePage: () => ({ url: '/ememo/registry', props: { mailMode: 'full', impersonation: session.impersonation, ememoRail: null } }),
}));
vi.mock('@/components/ats/app-shell', () => ({ default: ({ children }: { children: React.ReactNode }) => <div>{children}</div> }));
(globalThis as unknown as { route: (name: string, id?: string | number) => string }).route = (name, id) => `/${name}${id ? `/${id}` : ''}`;

const pages = { total: 1, page: 1, last_page: 1 };
const desk = {
    counts: { unfiled: 1, unfiled_confidential: 2, issued: 5, paper: 1, gaps: 0, year: 2026, due_for_disposal: 0 },
    unfiled: [
        { uuid: 'abc', reference: 'MoES/LEIT/MEMO/2026/0001', subject: 'Laptops', from: 'C/LEIT', date: '9 Dec 2026', suggested: 4, url: '/m' },
    ],
    pagination: pages,
    files: [{ value: 4, label: 'ICT/01 · Equipment', next_folio: 12 }],
    series: [],
    subjectFiles: [],
    edrmsConnected: false,
    maxScanMb: 10,
};
const list = {
    id: 3,
    title: 'Routine 2017',
    status: { value: 'draft', label: 'Waiting for approval' },
    prepared: 'A, 9 Dec 2026',
    approved: null,
    authority: null,
    carried_out: null,
    cancel_reason: null,
    memos: [],
};

describe('registry', () => {
    beforeEach(() => {
        session.impersonation = null;
        session.post.mockClear();
    });

    it('files a memo on the suggested file and counts confidential memos only', () => {
        render(<RegistryDesk {...desk} />);
        expect(screen.getByText(/2 confidential memos are also unfiled/)).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'File MoES/LEIT/MEMO/2026/0001 as folio 12' }));
        expect(session.post).toHaveBeenCalledWith('/ememo.registry.file/abc', { subject_file_id: '4' }, expect.anything());
    });

    it('says when every memo is filed', () => {
        render(<RegistryDesk {...desk} unfiled={[]} />);
        expect(screen.getByText('All memos are filed.')).toBeInTheDocument();
    });

    it('opens the scan-in form', () => {
        render(<RegistryDesk {...desk} />);
        fireEvent.click(screen.getByRole('button', { name: 'Scan in paper memo' }));
        expect(screen.getByLabelText(/Date on memo/)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Register memo' })).toBeInTheDocument();
    });

    it('is view only during Login As', () => {
        session.impersonation = { user_name: 'Admin' };
        render(<RegistryDesk {...desk} />);
        expect(screen.getByRole('button', { name: 'Scan in paper memo' })).toBeDisabled();
        expect(screen.getByRole('button', { name: /^File MoES/ })).toBeDisabled();
    });

    it('approves a list only with the reference of the approval, and hides it from whoever may not', () => {
        const props = { due: [], duePages: pages, dueConfidential: 0, pagination: pages };
        const { unmount } = render(<DisposalLists {...props} lists={[{ ...list, can: { approve: false, carry_out: false, cancel: true } }]} />);
        expect(screen.queryByRole('button', { name: 'Approve' })).toBeNull();
        unmount();

        render(<DisposalLists {...props} lists={[{ ...list, can: { approve: true, carry_out: false, cancel: true } }]} />);
        fireEvent.click(screen.getByRole('button', { name: 'Approve' }));
        const approve = screen.getByRole('button', { name: 'Approve list' });
        expect(approve).toBeDisabled();
        fireEvent.change(screen.getByLabelText(/Reference of the approval/), { target: { value: 'PS/1' } });
        fireEvent.click(approve);
        expect(session.post).toHaveBeenCalledWith('/ememo.registry.disposal.approve/3', { authority: 'PS/1' }, expect.anything());
    });
});
