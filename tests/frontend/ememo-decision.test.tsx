import { DecisionDialog } from '@/components/ememo/memo-work-dialogs';
import { decisionNeedsNote, decisionNoteLabel } from '@/lib/ememo';
import type { MemoDetail } from '@/types/ememo';
import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children }: { href: string; children: React.ReactNode }) => <a href={href}>{children}</a>,
    router: { post: vi.fn(), get: vi.fn() },
    usePage: () => ({ props: { errors: {} } }),
}));
(globalThis as unknown as { route: (name: string) => string }).route = (name: string) => `/${name}`;

const memo = {
    decision_outcomes: [
        { value: 'approved', label: 'Approved' },
        { value: 'approved_with_conditions', label: 'Approved with conditions' },
        { value: 'not_approved', label: 'Not approved' },
        { value: 'deferred', label: 'Deferred' },
    ],
    specimen: { on_file: true, required: true, image_url: '/ememo/signature/image', upload_url: '/ememo/signature', store_url: '/ememo/signature' },
} as unknown as MemoDetail;

describe('FR-6.1 decision notes', () => {
    it('asks for conditions, reasons or a deferral note, but not for a plain approval', () => {
        expect(decisionNeedsNote('approved')).toBe(false);
        expect(decisionNeedsNote('approved_with_conditions')).toBe(true);
        expect(decisionNeedsNote('not_approved')).toBe(true);
        expect(decisionNeedsNote('deferred')).toBe(true);
        expect(decisionNoteLabel('approved_with_conditions')).toBe('Conditions');
        expect(decisionNoteLabel('not_approved')).toBe('Reason');
        expect(decisionNoteLabel('approved')).toBe('Note (optional)');
    });
});

describe('DecisionDialog', () => {
    it('refuses to submit conditions without a note', () => {
        const onSubmit = vi.fn();
        render(<DecisionDialog memo={memo} processing={false} errors={{}} onCancel={() => {}} onSubmit={onSubmit} />);

        fireEvent.click(screen.getByLabelText('Approved with conditions'));
        fireEvent.click(screen.getByRole('button', { name: 'Record decision' }));
        expect(onSubmit).not.toHaveBeenCalled();
        expect(screen.getByText('Conditions is required for this decision.')).toBeTruthy();

        fireEvent.change(screen.getByLabelText(/Conditions/), { target: { value: 'Within budget.' } });
        fireEvent.click(screen.getByRole('button', { name: 'Record decision' }));
        expect(onSubmit).toHaveBeenCalledWith({ outcome: 'approved_with_conditions', note: 'Within budget.' });
    });

    it('opens on the outcome the addressee chose and shows the signature added to their minute', () => {
        const onSubmit = vi.fn();
        render(<DecisionDialog memo={memo} initialOutcome="approved" processing={false} errors={{}} onCancel={() => {}} onSubmit={onSubmit} />);

        expect((screen.getByLabelText('Approved') as HTMLInputElement).checked).toBe(true);
        expect(screen.getByAltText('Your specimen signature')).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Record decision' }));
        expect(onSubmit).toHaveBeenCalledWith({ outcome: 'approved', note: null });
    });

    it('asks for a specimen signature before the addressee can decide', () => {
        const without = {
            ...memo,
            specimen: { on_file: false, required: true, image_url: null, upload_url: '/ememo/signature', store_url: '/ememo/signature' },
        } as unknown as MemoDetail;
        render(<DecisionDialog memo={without} processing={false} errors={{}} onCancel={() => {}} onSubmit={vi.fn()} />);

        expect(screen.getByText(/no specimen signature on file/)).toBeTruthy();
        // The officer can add it right in the dialog, or open My signature.
        expect(screen.getByRole('button', { name: 'Save signature' })).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Open My signature' }).getAttribute('href')).toBe('/ememo/signature');
    });

    it('says why and disables the button when nothing can be signed from this session', () => {
        const blocked = { ...memo, specimen: { ...memo.specimen, blocked: 'You are using Login As.' } } as MemoDetail;
        for (const minister of [false, true]) {
            const { unmount } = render(
                <DecisionDialog memo={blocked} minister={minister} processing={false} errors={{}} onCancel={() => {}} onSubmit={() => {}} />,
            );
            expect(screen.getByRole('alert').textContent).toBe('You are using Login As.');
            expect((screen.getByRole('button', { name: 'Record decision' }) as HTMLButtonElement).disabled).toBe(true);
            expect(screen.queryByAltText('Your specimen signature')).toBeNull();
            unmount();
        }
    });

    it('records the Minister’s decision with who took it', () => {
        const onSubmit = vi.fn();
        render(<DecisionDialog memo={memo} minister processing={false} errors={{}} onCancel={() => {}} onSubmit={onSubmit} />);

        expect(screen.getByRole('heading', { name: 'Record the Minister’s decision' })).toBeTruthy();
        fireEvent.click(screen.getByLabelText('Approved'));
        fireEvent.click(screen.getByRole('button', { name: 'Record decision' }));
        expect(onSubmit).toHaveBeenCalledWith({ outcome: 'approved', note: null, decided_by: 'Hon. Minister of Education and Sports', file: null });
    });
});
