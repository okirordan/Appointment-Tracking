import { daysLabel, shortReference } from '@/lib/ememo';
import EMemoDashboard from '@/pages/ememo/dashboard';
import type { MemoRow } from '@/types/ememo';
import { render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

const folders = [
    { key: 'drafts', label: 'Drafts', primary: true, count: 1, overdue: false, url: '/drafts' },
    { key: 'inbox', label: 'Inbox', primary: true, count: 3, overdue: true, url: '/inbox' },
    { key: 'sent', label: 'Sent', primary: true, count: null, url: '/sent' },
    { key: 'copied', label: 'Copied to me', primary: false, count: null, url: '/copied' },
];
const session = vi.hoisted(() => ({ canCompose: true, impersonation: null as null | { user_name: string } }));
vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, ...rest }: { href: string; children: React.ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
    Head: () => null,
    router: { post: vi.fn(), get: vi.fn() },
    usePage: () => ({
        url: '/ememo/dashboard',
        props: {
            mailMode: 'full',
            errors: {},
            auth: { user: null },
            impersonation: session.impersonation,
            ememoRail: { folders, canCompose: session.canCompose },
        },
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

describe('New memo button', () => {
    const show = (canCompose: boolean, impersonation: null | { user_name: string }) => {
        Object.assign(session, { canCompose, impersonation });
        const view = render(
            <EMemoDashboard
                greeting={{ salutation: 'Good morning', name: 'ITO', today: 'Thursday 10 December 2026' }}
                canCompose={canCompose}
                query={null}
                results={null}
                cards={{ overdue: 0, due_soon: 0, on_track: 0, bring_ups_today: 0 }}
                needsAction={[]}
                waiting={[]}
            />,
        );
        const found = {
            links: screen.queryAllByRole('link', { name: 'New memo' }).length,
            off: screen.queryAllByRole('button', { name: 'New memo' }).filter((button) => (button as HTMLButtonElement).disabled).length,
        };
        view.unmount();
        Object.assign(session, { canCompose: true, impersonation: null });
        return found;
    };

    it('works for an officer, and stays visible but switched off during Login As', () => {
        expect(show(true, null)).toEqual({ links: 2, off: 0 });
        expect(show(false, { user_name: 'ITO' })).toEqual({ links: 0, off: 2 });
        // No office to send from.
        expect(show(false, null)).toEqual({ links: 0, off: 0 });
    });
});

describe('e-Memo dashboard (prototype layout)', () => {
    it('puts the folder rail beside the page, in the prototype order, with red counts for overdue folders', () => {
        const { container } = render(
            <EMemoDashboard
                greeting={{ salutation: 'Good morning', name: 'Commissioner LEIT', today: 'Wednesday 9 December 2026' }}
                canCompose
                query={null}
                results={null}
                cards={{ overdue: 1, due_soon: 1, on_track: 0, bring_ups_today: 2 }}
                needsAction={[row({ subject: 'ICT monitoring report', tag: { value: 'red', label: 'Overdue' }, days: 9, attachments: 1 })]}
                waiting={[row({ with: 'Office of the PS', status: { value: 'at_gateway', label: 'At gateway' }, waiting_days: 1 })]}
            />,
        );

        // The wrapper class must keep its space, or the side-by-side layout breaks.
        expect(container.querySelector('.ememo.em-with-rail')).not.toBeNull();
        const rail = screen.getByRole('navigation', { name: 'e-Memo' });
        expect(
            within(rail)
                .getAllByRole('link')
                .map((link) => link.textContent?.replace(/\d.*$/, '').trim()),
        ).toEqual(['New memo', 'Home', 'Inbox', 'Sent', 'Drafts', 'Copied to me']);
        expect(within(rail).getByText('3').closest('span')?.className).toBe('em-rail-count em-rail-count-bad');
        expect(within(rail).getByText('1').closest('span')?.className).toBe('em-rail-count');
        // The other folders are open by default; the toggle folds them away.
        expect(within(rail).getByRole('button', { name: 'Fewer folders' }).getAttribute('aria-expanded')).toBe('true');

        expect(screen.getByRole('heading', { name: 'Good morning, Commissioner LEIT' })).toBeTruthy();
        expect(screen.getByRole('link', { name: 'View all' }).getAttribute('href')).toBe('/ememo.folders.show');
        expect(screen.getByRole('columnheader', { name: 'Date & time' })).toBeTruthy();
        expect(screen.getByText('Office of the PS')).toBeTruthy();
        expect(screen.getByText('0145 · at gateway')).toBeTruthy();
        expect(screen.getByText('1 day')).toBeTruthy();
    });

    it('shortens references and counts days the way the prototype does', () => {
        expect(shortReference('MoES/LEIT/MEMO/2026/0146', 'x')).toBe('0146');
        expect(shortReference(null, 'Laptop inventory for regional offices')).toBe('Laptop inventory for…');
        expect(daysLabel(0)).toBe('Today');
        expect(daysLabel(1)).toBe('1 day');
        expect(daysLabel(5)).toBe('5 days');
    });
});
