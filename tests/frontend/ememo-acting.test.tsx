import Acting from '@/pages/ememo/acting';
import { render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, ...rest }: { href: string; children: React.ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    Head: () => null,
    router: { post: vi.fn(), put: vi.fn() },
    usePage: () => ({
        url: '/ememo/acting',
        props: {
            mailMode: 'full',
            errors: {},
            auth: { user: null },
            ememoRail: {
                folders: [{ key: 'acting', label: 'Acting for', primary: false, count: null, url: '/acting-folder' }],
                canCompose: true,
                work: [
                    { key: 'circulars', label: 'Circulars', url: '/circulars' },
                    { key: 'delegation', label: 'Acting & delegation', url: '/acting' },
                ],
                acting: { office: 'AC/ICT', until: '18 Dec' },
            },
        },
    }),
}));
vi.mock('@/components/ats/app-shell', () => ({ default: ({ children }: { children: React.ReactNode }) => <div>{children}</div> }));
vi.mock('@/hooks/use-confirm', () => ({ useConfirm: () => vi.fn() }));
(globalThis as unknown as { route: (name: string) => string }).route = (name: string) => `/${name}`;

describe('Acting & delegation', () => {
    it('shows appointments, gaps, delegation scopes and the rail’s Work section and acting chip', () => {
        render(
            <Acting
                appointments={[
                    {
                        id: 1,
                        office: 'AC/ICT',
                        substantive: 'Assistant Commissioner',
                        acting: 'Principal IT Officer',
                        from: '9 Dec 2026',
                        to: '18 Dec 2026',
                        reason: 'Annual leave',
                        appointed_by: 'C/LEIT',
                        state: 'live',
                        can_end: true,
                    },
                ]}
                offices={[{ value: 3, label: 'AC/ICT' }]}
                gaps={[{ position_id: 9, office: 'AC/Library', open: 3, supervisor: 'C/LEIT' }]}
                delegations={[{ id: 4, principal: 'C/LEIT', delegate: 'PA LEIT', scopes: ['view', 'draft'], since: '1 Dec 2026' }]}
                scopes={[
                    { value: 'view', label: 'View' },
                    { value: 'draft', label: 'Draft' },
                    { value: 'confidential', label: 'Confidential' },
                ]}
                myActing={[]}
                isAdministrator={false}
            />,
        );

        expect(screen.getByRole('button', { name: 'New acting appointment' })).toBeTruthy();
        expect(screen.getByRole('button', { name: 'End now' })).toBeTruthy();
        expect(screen.getByText('Live').className).toContain('em-tag-good');
        expect(screen.getByRole('status').textContent).toContain('AC/Library has 3 open memos and no holder or acting officer.');

        const delegationRow = screen.getByRole('cell', { name: 'PA LEIT' }).closest('tr')!;
        expect(within(delegationRow).getAllByLabelText('Yes')).toHaveLength(2);
        expect(within(delegationRow).getAllByLabelText('No')).toHaveLength(1);

        const rail = screen.getByRole('navigation', { name: 'e-Memo' });
        expect(within(rail).getByRole('link', { name: 'Circulars' }).getAttribute('href')).toBe('/circulars');
        expect(within(rail).getByRole('link', { name: 'Acting & delegation' }).getAttribute('aria-current')).toBe('page');
        expect(within(rail).getByText(/Acting AC\/ICT/).textContent).toContain('until 18 Dec');
    });
});
