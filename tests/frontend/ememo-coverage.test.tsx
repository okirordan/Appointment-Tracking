import CircularCoverage from '@/pages/ememo/circular-coverage';
import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

const post = vi.fn();
vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children }: { href: string; children: React.ReactNode }) => <a href={href}>{children}</a>,
    router: { post: (...args: unknown[]) => post(...args) },
    usePage: () => ({ url: '/ememo', props: { mailMode: 'full', errors: {}, ememoRail: null } }),
}));
vi.mock('@/components/ats/app-shell', () => ({ default: ({ children }: { children: React.ReactNode }) => <div>{children}</div> }));
(globalThis as unknown as { route: (name: string, id?: string) => string }).route = (name: string, id?: string) => `/${name}${id ? `/${id}` : ''}`;

const memo = { uuid: 'm-1', reference: 'MoES/LEIT/CIR/2026/001', subject: 'ICT policy', type: 'Circular', url: '/memo' };
const coverage = {
    addressed: 2,
    acknowledged: 1,
    pending: 1,
    percent: 50,
    offices: [
        { office: 'C/HRM', role: 'To', acknowledged: true, by: 'Jane', when: '9 Dec' },
        { office: 'AC/ICT', role: 'To', acknowledged: false, by: null, when: null },
    ],
};

describe('Circular coverage', () => {
    it('offers Remind pending while offices still owe an acknowledgement', () => {
        render(<CircularCoverage memo={memo} coverage={coverage as never} canRemind />);
        fireEvent.click(screen.getByRole('button', { name: 'Remind pending' }));
        expect(post).toHaveBeenCalledWith('/ememo.circulars.remind/m-1', {}, expect.anything());
    });

    it('hides it when every office has acknowledged, or the person may not remind', () => {
        const { unmount } = render(<CircularCoverage memo={memo} coverage={{ ...coverage, pending: 0 } as never} canRemind />);
        expect(screen.queryByRole('button', { name: 'Remind pending' })).toBeNull();
        unmount();
        render(<CircularCoverage memo={memo} coverage={coverage as never} />);
        expect(screen.queryByRole('button', { name: 'Remind pending' })).toBeNull();
    });
});
